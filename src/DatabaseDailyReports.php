<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * @internal One durable outbound snapshot per environment, project, site and UTC day.
 *
 * @phpstan-import-type Totals from DailyReports
 * @phpstan-import-type Payload from DailyReports
 */
final class DatabaseDailyReports implements DailyReports
{
    private function rows(): Builder
    {
        if (! Insights::storageAllowed()) {
            throw new LogicException('Amyla Insights storage is disabled in this environment.');
        }

        return DB::table('amyla_insights_days')->useWritePdo()
            ->where('environment', app()->environment())->where('project', Contract::project());
    }

    private function row(string $site, string $day): Builder
    {
        return $this->rows()->where('site', $site)->where('day', $day);
    }

    /** @return Totals */
    private function blank(): array
    {
        $actions = Contract::version() === 1 ? ['contacts' => 0] : ['events' => []];

        return ['views' => 0] + $actions + array_fill_keys(Contract::DIMENSIONS, []);
    }

    /** @param  Totals  $totals */
    private function insert(string $site, string $day, array $totals): bool
    {
        return $this->rows()->insertOrIgnore([
            'environment' => app()->environment(),
            'project' => Contract::project(),
            'site' => $site,
            'day' => $day,
            'totals' => json_encode($totals, JSON_THROW_ON_ERROR),
            'revision' => 1,
        ]) === 1;
    }

    /**
     * @param  array<array-key, mixed>  $totals
     * @return Payload|array{} Empty if stored fields cannot be included in the report.
     */
    private function payload(string $site, string $day, int $revision, array $totals): array
    {
        if (array_diff_key($totals, $this->blank())) {
            return [];
        }

        $payload = [
            'schema_version' => Contract::version(),
            'revision' => $revision,
            'site' => $site,
            'date' => $day,
        ] + $totals;

        return Contract::valid($payload) ? $payload : [];
    }

    /**
     * @param  Totals  $totals
     * @param  array<string, string>|null  $dimensions
     * @param  list<string>  $events
     * @return Totals
     */
    private function increment(array $totals, ?array $dimensions, array $events): array
    {
        if ($dimensions !== null) {
            $totals['views']++;
            foreach ($dimensions as $key => $bucket) {
                if (! in_array($key, Contract::DIMENSIONS, true)) {
                    throw new InvalidArgumentException('Unknown breakdown.');
                }
                $totals[$key][$bucket] = ($totals[$key][$bucket] ?? 0) + 1;
            }
        } elseif (isset($totals['contacts'])) {
            $totals['contacts']++;
        }

        if (isset($totals['events'])) {
            foreach ($events as $name) {
                $totals['events'][$name] = ($totals['events'][$name] ?? 0) + 1;
            }
        }

        return $totals;
    }

    public function record(string $site, string $day, ?array $dimensions = null, array $events = []): void
    {
        if (! Insights::enabled()) {
            return;
        }
        if ((Contract::version() === 1 && $events !== [])
            || (Contract::version() === 2 && $events === [] && $dimensions === null)) {
            throw new InvalidArgumentException('Invalid action.');
        }
        $first = $this->increment($this->blank(), $dimensions, $events);
        if ($this->payload($site, $day, 1, $first) === []) {
            throw new InvalidArgumentException('Invalid counter.');
        }

        DB::transaction(function () use ($site, $day, $first, $dimensions, $events): void {
            $query = $this->row($site, $day);
            $locked = (clone $query)->select(['totals', 'revision'])->lockForUpdate();
            // SQLite ignores FOR UPDATE. Write first to avoid upgrading a shared read lock under contention.
            $row = DB::getDriverName() === 'sqlite' ? null : $locked->first();
            if ($row === null) {
                if ($this->insert($site, $day, $first)) {
                    return;
                }

                // The unique key also handles a competing writer creating this day after our first read.
                $row = $locked->firstOrFail();
            }

            $totals = $this->increment(json_decode($row->totals, true, flags: JSON_THROW_ON_ERROR), $dimensions, $events);
            $revision = $row->revision + 1;
            if ($this->payload($site, $day, $revision, $totals) === []) {
                throw new LogicException('Invalid daily totals.');
            }
            $query->update(['totals' => json_encode($totals, JSON_THROW_ON_ERROR), 'revision' => $revision]);
        }, attempts: 3);
    }

    public function markZero(string $site, string $day): bool
    {
        $totals = $this->blank();

        return Insights::enabled() && $this->payload($site, $day, 1, $totals) !== []
            && $day < Date::today('UTC')->toDateString() && $this->insert($site, $day, $totals);
    }

    private function due(bool $completed, ?int $availableBy = null): Builder
    {
        $through = Date::today('UTC');
        if ($completed) {
            $through = $through->subDay();
        }

        return $this->rows()->whereIn('site', Contract::sites())
            ->whereBetween('day', [Contract::earliest(), $through->toDateString()])
            ->whereColumn('revision', '>', 'acknowledged')
            ->whereNull('blocked')
            ->where('available_at', '<=', $availableBy ?? Date::now('UTC')->getTimestamp());
    }

    public function pendingSites(array $sites, int $through): array
    {
        if (! Insights::enabled() || $sites === []) {
            return [];
        }

        return $this->due(false, $through)->whereIn('site', $sites)
            ->selectRaw('site, MIN(available_at) AS due_at')->groupBy('site')
            ->orderBy('due_at')->orderBy('site')->pluck('due_at', 'site')->all();
    }

    public function claim(int $limit, bool $completed = false, ?array $sites = null, bool $preferFresh = true): iterable
    {
        if (! Insights::enabled() || Contract::version() === 4) {
            return;
        }

        $query = $this->due($completed);
        if ($sites !== null) {
            // Reserve capacity for current totals even while draining an old backlog.
            $query->whereIn('site', $sites);
            if ($preferFresh) {
                $query->orderByRaw('CASE WHEN day = ? THEN 0 ELSE 1 END', [Date::today('UTC')->toDateString()]);
            }
        }
        $candidates = $query->orderBy('available_at')->orderBy('day')->orderBy('site')
            ->limit($limit)->get(['day', 'site', 'revision', 'acknowledged', 'failures', 'available_at']);
        foreach ($candidates as $candidate) {
            // Another sender may have received Retry-After while the previous report was in flight.
            if (DeliveryAttempt::paused()) {
                return;
            }
            $lease = (string) Str::uuid();
            $row = DB::transaction(function () use ($completed, $candidate, $sites, $lease) {
                // Claim on the writer and read one snapshot under the same lock. The network
                // request happens after commit. Never undo a competing worker's acknowledgement or backoff.
                $claim = $this->due($completed)->where('site', $candidate->site)->where('day', $candidate->day)
                    ->where('acknowledged', $candidate->acknowledged)->where('failures', $candidate->failures)
                    ->where('available_at', $candidate->available_at);
                if ($sites === null) {
                    // Manual runs retain their original selection. Scheduled groups take the latest
                    // revision so traffic during a slow earlier request cannot starve a busy site.
                    $claim->where('revision', $candidate->revision);
                }
                $updated = $claim->update(['lease' => $lease, 'available_at' => Date::now('UTC')->getTimestamp() + 120]);

                return $updated === 1 ? $this->row($candidate->site, $candidate->day)->firstOrFail() : null;
            }, attempts: 3);
            if ($row === null) {
                continue;
            }

            $totals = json_decode($row->totals, true);
            yield [
                'site' => $row->site,
                'day' => $row->day,
                'lease' => $lease,
                'revision' => (int) $row->revision,
                'failures' => (int) $row->failures,
                'available_at' => (int) $candidate->available_at,
                'payload' => is_array($totals)
                    ? $this->payload($row->site, $row->day, (int) $row->revision, $totals)
                    : [],
            ];
        }
    }

    public function settle(array $claim, Delivery $result, ?int $retryAfter = null): void
    {
        $changes = match ($result) {
            Delivery::Deferred => ['available_at' => $claim['available_at']],
            Delivery::Accepted, Delivery::Duplicate => [
                // A busy site goes behind older due rows when its next revision arrives.
                'acknowledged' => $claim['revision'], 'failures' => 0, 'available_at' => Date::now('UTC')->getTimestamp(),
            ],
            Delivery::Retry, Delivery::Unavailable => [
                'failures' => $claim['failures'] + 1,
                // available_at has second precision. Never round a server minimum down.
                'available_at' => Date::now('UTC')->ceilSecond()->getTimestamp() + DeliveryAttempt::retryDelay($claim['failures'], $retryAfter),
            ],
            Delivery::Conflict, Delivery::Rejected => ['blocked' => $result->value, 'available_at' => 0],
        };

        // A late response cannot release a replacement worker's lease or acknowledge
        // a visit recorded during the HTTP request.
        $this->row($claim['site'], $claim['day'])->where('lease', $claim['lease'])
            ->update(['lease' => null] + $changes);
    }

    public function unblock(string $site, string $day): bool
    {
        return Insights::enabled() && in_array($site, Contract::sites(), true) && Contract::validDay($day)
            && $this->row($site, $day)->whereNotNull('blocked')
                ->update(['blocked' => null, 'failures' => 0, 'available_at' => 0]) === 1;
    }

    /** @return list<array{string,string,int,string}> */
    public function pending(): array
    {
        $rows = $this->rows()->whereBetween('day', [Contract::earliest(), Date::today('UTC')->toDateString()])
            ->whereIn('site', Contract::sites())->whereColumn('revision', '>', 'acknowledged')
            ->orderBy('day')->orderBy('site')
            ->get(['site', 'day', 'revision', 'blocked', 'lease', 'available_at']);

        $result = [];
        foreach ($rows as $row) {
            $state = match (true) {
                $row->blocked === Delivery::Conflict->value => 'conflict',
                $row->blocked !== null => 'rejected',
                $row->available_at <= Date::now('UTC')->getTimestamp() => 'due',
                $row->lease !== null => 'sending',
                default => 'backoff',
            };
            $result[] = [$row->site, $row->day, (int) $row->revision, $state];
        }

        return $result;
    }

    public function prune(): int
    {
        return $this->rows()->where('day', '<', Contract::earliest())
            ->when(Contract::version() === 4, fn ($query) => $query->whereColumn('revision', 'acknowledged'))
            ->delete();
    }
}
