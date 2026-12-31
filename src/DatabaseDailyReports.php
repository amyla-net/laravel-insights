<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** @internal One durable outbound snapshot per environment, project, site and UTC day. */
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

    private function payload(string $site, string $day, int $revision, array $totals): array
    {
        // The stored keys uniquely identify the wire version without rewriting pre-upgrade rows.
        $version = array_key_exists('measurement', $totals) ? 3 : (array_key_exists('events', $totals) ? 2 : 1);
        $expected = Contract::blank($version);
        if (array_diff_key($totals, $expected) || array_diff_key($expected, $totals)) {
            return [];
        }

        return [
            'schema_version' => $version,
            'revision' => $revision,
            'site' => $site,
            'date' => $day,
        ] + $totals;
    }

    private function increment(array $totals, ?array $dimensions, array $events): array
    {
        if ($dimensions !== null) {
            $totals['views']++;
            foreach ($dimensions as $key => $bucket) {
                $totals[$key][$bucket] = ($totals[$key][$bucket] ?? 0) + 1;
            }
        } elseif (Contract::version() === 1) {
            $totals['contacts']++;
        }

        foreach ($events as $name) {
            $totals['events'][$name] = ($totals['events'][$name] ?? 0) + 1;
        }

        return $totals;
    }

    /** @param  list<string>  $events */
    public function record(string $site, string $day, ?array $dimensions = null, array $events = []): void
    {
        if (! Insights::enabled()) {
            return;
        }
        if ($dimensions !== null && array_diff_key($dimensions, array_flip(Contract::DIMENSIONS))) {
            throw new InvalidArgumentException('Unknown breakdown.');
        }
        if ((Contract::version() === 1 && $events !== [])
            || (Contract::version() >= 2 && $events === [] && $dimensions === null)) {
            throw new InvalidArgumentException('Invalid action.');
        }
        $first = $this->increment(Contract::blank(Contract::version()), $dimensions, $events);
        if (! Contract::valid($this->payload($site, $day, 1, $first))) {
            throw new InvalidArgumentException('Invalid counter.');
        }

        if (Contract::version() === 3) {
            $this->measure($site, $day, fn (array $totals) => $this->increment($totals, $dimensions, $events));

            return;
        }

        DB::transaction(function () use ($site, $day, $first, $dimensions, $events): void {
            $query = $this->row($site, $day);
            $locked = (clone $query)->select(['totals', 'revision'])->lockForUpdate();
            // SQLite ignores FOR UPDATE. Write first to avoid upgrading a shared read lock under contention.
            $row = $query->getConnection()->getDriverName() === 'sqlite' ? null : $locked->first();
            if ($row === null) {
                if ($this->insert($site, $day, $first)) {
                    return;
                }

                // The unique key also handles a competing writer creating this day after our first read.
                $row = $locked->firstOrFail();
            }

            $stored = json_decode($row->totals, true, flags: JSON_THROW_ON_ERROR);
            $this->requireCurrentVersion($site, $day, $stored);
            $totals = $this->increment($stored, $dimensions, $events);
            $revision = $row->revision + 1;
            if (! Contract::valid($this->payload($site, $day, $revision, $totals))) {
                throw new LogicException('Invalid daily totals.');
            }
            $query->update(['totals' => json_encode($totals, JSON_THROW_ON_ERROR), 'revision' => $revision]);
        }, attempts: 3);
    }

    private function requireCurrentVersion(string $site, string $day, array $totals): void
    {
        if (($this->payload($site, $day, 1, $totals)['schema_version'] ?? null) !== Contract::version()) {
            throw new LogicException('Cannot mix Insights schemas within a UTC day.');
        }
    }

    public function measure(string $site, string $day, callable $update): void
    {
        if (! Insights::enabled() || Contract::version() !== 3) {
            return;
        }
        if (! Contract::validDay($day) || ! in_array($site, Contract::sites(), true)) {
            throw new InvalidArgumentException('Invalid site or day.');
        }

        DB::transaction(function () use ($site, $day, $update): void {
            // Reserve the day before touching any visitor rows. This also acquires SQLite's write lock.
            $created = $this->insert($site, $day, Contract::blank(3));
            $row = $this->row($site, $day)->lockForUpdate()->firstOrFail();
            $totals = json_decode($row->totals, true, flags: JSON_THROW_ON_ERROR);
            $this->requireCurrentVersion($site, $day, $totals);
            if (($totals['measurement']['state'] ?? null) !== 'pending') {
                throw new LogicException('The measurement for this day is closed.');
            }

            $next = $update($totals);
            if ($next === $totals) {
                if ($created) {
                    $this->row($site, $day)->delete();
                }

                return;
            }
            if (($next['measurement']['state'] ?? null) !== 'pending') {
                throw new LogicException('Only a completed UTC day can be finalized.');
            }
            $revision = $created ? 1 : $row->revision + 1;
            $this->saveMeasurement($site, $day, $revision, $next);
        }, attempts: 3);
    }

    public function finalize(string $site, string $day, callable $update): bool
    {
        if (! Insights::storageAllowed() || ! Contract::validDay($day)
            || $day >= Date::today('UTC')->toDateString() || ! in_array($site, Contract::sites(), true)) {
            return false;
        }

        return DB::transaction(function () use ($site, $day, $update): bool {
            $query = $this->row($site, $day);
            if ($query->getConnection()->getDriverName() === 'sqlite') {
                $query->update(['revision' => DB::raw('revision')]);
            }
            $row = $query->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }
            $totals = json_decode($row->totals, true, flags: JSON_THROW_ON_ERROR);
            if (($totals['measurement']['state'] ?? null) !== 'pending') {
                return false;
            }
            $next = $update($totals);
            if (($next['measurement']['state'] ?? null) === 'pending'
                || array_replace($next, ['measurement' => $totals['measurement']]) !== $totals) {
                throw new LogicException('Only a pending measurement may be finalized.');
            }
            $this->saveMeasurement($site, $day, $row->revision + 1, $next);

            return true;
        }, attempts: 3);
    }

    private function saveMeasurement(string $site, string $day, int $revision, array $totals): void
    {
        $payload = $this->payload($site, $day, $revision, $totals);
        if (($payload['schema_version'] ?? null) !== 3 || ! Contract::valid($payload, archived: true)) {
            throw new LogicException('Invalid measurement totals.');
        }
        // Drop the optional block as a unit before persisting a revision that would exceed the wire limit.
        if (isset($payload['measurement']['analysis'])
            && strlen(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) > 2_097_152) {
            unset($totals['measurement']['analysis']);
        }
        $this->row($site, $day)->update([
            'totals' => json_encode($totals, JSON_THROW_ON_ERROR), 'revision' => $revision,
        ]);
    }

    public function hasSchemaConflict(): bool
    {
        $today = $this->rows()->where('day', Date::today('UTC')->toDateString())->whereIn('site', Contract::sites());

        // Test the distinguishing keys on the writer, avoiding a download of every site's counters.
        return match (Contract::version()) {
            1 => $today->whereJsonDoesntContainKey('totals->contacts')->exists(),
            2 => $today->where(fn (Builder $row) => $row->whereJsonDoesntContainKey('totals->events')
                ->orWhereJsonContainsKey('totals->measurement'))->exists(),
            default => $today->whereJsonDoesntContainKey('totals->measurement')->exists(),
        };
    }

    public function markZero(string $site, string $day): bool
    {
        $totals = Contract::blank(Contract::version());
        if (Contract::version() === 3) {
            $totals['measurement'] = ['state' => 'unavailable'];
        }

        return Insights::enabled() && Contract::valid($this->payload($site, $day, 1, $totals))
            && $day < Date::today('UTC')->toDateString() && $this->insert($site, $day, $totals);
    }

    private function due(bool $completed, bool $retriesOnly = false): Builder
    {
        $through = Date::today('UTC');
        if ($completed) {
            $through = $through->subDay();
        }

        return $this->rows()->whereIn('site', Contract::sites())
            ->whereBetween('day', [Contract::earliest(), $through->toDateString()])
            ->whereColumn('revision', '>', 'acknowledged')
            ->when($retriesOnly, fn (Builder $rows) => $rows->where('failures', '>', 0))
            ->whereNull('blocked')
            ->where('available_at', '<=', Date::now('UTC')->timestamp);
    }

    private function sitesByDueTime(bool $retriesOnly): Builder
    {
        return $this->due(false, $retriesOnly)->groupBy('site')
            ->orderByRaw('MIN(available_at)')->orderBy('site');
    }

    public function pendingSites(array $sites): array
    {
        if (! Insights::enabled() || $sites === []) {
            return [];
        }

        return $this->sitesByDueTime(false)->whereIn('site', $sites)->pluck('site')->all();
    }

    public function retrySites(int $limit = 20): array
    {
        if (! Insights::enabled() || $limit < 1) {
            return [];
        }

        return $this->sitesByDueTime(true)->limit($limit)->pluck('site')->all();
    }

    /**
     * @param  list<string>|null  $sites
     * @return iterable<array{site:string, day:string, lease:string, revision:int, failures:int, payload:array}>
     */
    public function claim(int $limit, bool $completed = false, ?array $sites = null, bool $retriesOnly = false): iterable
    {
        if (! Insights::enabled()) {
            return;
        }

        $query = $this->due($completed, $retriesOnly);
        if ($sites !== null) {
            $query->whereIn('site', $sites);
        }
        if ($sites !== null && ! $retriesOnly) {
            // Reserve capacity for current totals even while draining an old backlog.
            $query->orderByRaw('CASE WHEN day = ? THEN 0 ELSE 1 END', [Date::today('UTC')->toDateString()]);
        }
        $candidates = $query->orderBy('available_at')->orderBy('day')->orderBy('site')
            ->limit($limit)->get(['day', 'site', 'revision', 'acknowledged', 'failures', 'available_at']);
        foreach ($candidates as $candidate) {
            $lease = (string) Str::uuid();
            $row = DB::transaction(function () use ($completed, $candidate, $sites, $lease, $retriesOnly) {
                // Claim on the writer and read one snapshot under the same lock. The network
                // request happens after commit. Never undo a competing worker's acknowledgement or backoff.
                $claim = $this->due($completed, $retriesOnly)->where('site', $candidate->site)->where('day', $candidate->day)
                    ->where('acknowledged', $candidate->acknowledged)->where('failures', $candidate->failures)
                    ->where('available_at', $candidate->available_at);
                if ($sites === null && ! $retriesOnly) {
                    // Manual runs retain their original selection. Scheduled groups take the latest
                    // revision so traffic during a slow earlier request cannot starve a busy site.
                    $claim->where('revision', $candidate->revision);
                }
                $updated = $claim->update(['lease' => $lease, 'available_at' => Date::now('UTC')->timestamp + 120]);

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
                'payload' => is_array($totals)
                    ? $this->payload($row->site, $row->day, (int) $row->revision, $totals)
                    : [],
            ];
        }
    }

    private function retryDelay(int $failures, ?int $retryAfter): int
    {
        $half = min(1800, 30 * (2 ** min(6, $failures)));
        // Keep jitter even if every sender gets the same Retry-After. A delay beyond
        // the 180-day retention window already outlives the row and must not overflow.
        $minimum = min($retryAfter ?? 0, 180 * 86400);

        return max($half, $minimum) + random_int(0, $half);
    }

    public function settle(array $claim, Delivery $result, ?int $retryAfter = null): void
    {
        $changes = match ($result) {
            Delivery::Accepted, Delivery::Duplicate => [
                // A busy site goes behind older due rows when its next revision arrives.
                'acknowledged' => $claim['revision'], 'failures' => 0, 'available_at' => Date::now('UTC')->timestamp,
            ],
            Delivery::Retry, Delivery::Unavailable => [
                'failures' => $claim['failures'] + 1,
                // available_at has second precision. Never round a server minimum down.
                'available_at' => Date::now('UTC')->ceilSecond()->timestamp + $this->retryDelay($claim['failures'], $retryAfter),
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
                $row->available_at <= Date::now('UTC')->timestamp => 'due',
                $row->lease !== null => 'sending',
                default => 'backoff',
            };
            $result[] = [$row->site, $row->day, (int) $row->revision, $state];
        }

        return $result;
    }

    public function prune(): int
    {
        return $this->rows()->where('day', '<', Contract::earliest())->delete();
    }
}
