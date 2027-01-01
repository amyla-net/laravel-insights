<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** @internal A lease is temporary. Only explicit acknowledgements remove events. */
final class EventOutbox
{
    public const TABLE = 'amyla_insights_events';

    private function scope(): array
    {
        if (! Insights::storageAllowed()) {
            throw new LogicException('Insights storage is disabled.');
        }

        return ['environment' => app()->environment(), 'project' => Contract::project()];
    }

    private function rows(): Builder
    {
        return DB::table(self::TABLE)->useWritePdo()->where($this->scope());
    }

    public function pending(): int
    {
        return $this->rows()->count();
    }

    public function append(string $site, array $events): void
    {
        if (! Insights::enabled() || Contract::version() !== 4 || ! in_array($site, Contract::sites(), true)) {
            throw new LogicException('Invalid Insights event scope.');
        }
        $scope = $this->scope() + ['site' => $site];
        $rows = [];
        foreach ($events as $event) {
            if (! TrackingEvent::valid($event)) {
                throw new InvalidArgumentException('Invalid Insights event.');
            }
            $rows[] = $scope + [
                'event_id' => $event['id'], 'day' => substr($event['at'], 0, 10),
                'payload' => json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ];
        }
        DB::transaction(function () use ($rows): void {
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table(self::TABLE)->insert($chunk);
            }
        }, attempts: 3);
    }

    private function due(?array $sites, bool $completed, bool $retriesOnly): Builder
    {
        return $this->rows()->whereIn('site', Contract::sites())
            ->when($sites !== null, fn (Builder $query) => $query->whereIn('site', $sites))
            ->when($retriesOnly, fn (Builder $query) => $query->where('failures', '>', 0))
            ->when($completed, fn (Builder $query) => $query->where('day', '<', Date::today('UTC')->toDateString()))
            ->where('available_at', '<=', Date::now('UTC')->timestamp);
    }

    public function pendingSites(array $sites): array
    {
        return $this->due($sites, false, false)->groupBy('site')
            ->orderByRaw('MIN(available_at)')->orderBy('site')->pluck('site')->all();
    }

    public function retrySites(int $limit): array
    {
        return $this->due(null, false, true)->groupBy('site')
            ->orderByRaw('MIN(available_at)')->orderBy('site')->limit($limit)->pluck('site')->all();
    }

    private function claim(?array $sites, bool $completed, bool $retriesOnly): ?array
    {
        $due = $this->due($sites, $completed, $retriesOnly);
        $first = (clone $due)->orderBy('available_at')->orderBy('id')->first(['site', 'failures']);
        if ($first === null) {
            return null;
        }
        $site = $first->site;
        // Repeatedly rejected batches must not keep an unrelated observation stuck forever.
        $size = $first->failures >= 2 ? 1 : 100;
        $ids = $due->where('site', $site)->orderBy('available_at')->orderBy('id')->limit($size)->pluck('id');
        $lease = (string) Str::uuid();
        // Compare availability again under the write lock. Workers never share an active lease.
        $this->due([$site], $completed, $retriesOnly)->whereIn('id', $ids)->update([
            'lease' => $lease, 'available_at' => Date::now('UTC')->timestamp + 120,
        ]);
        $rows = $this->rows()->whereIn('id', $ids)->where('lease', $lease)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return null;
        }

        return [$lease, $site, $rows];
    }

    public function send(Transport $transport, int $limit, ?array $sites, bool $completed = false, bool $retriesOnly = false): bool
    {
        if (Contract::version() !== 4 || ! Insights::enabled() || config('insights.send_enabled') !== true) {
            return false;
        }
        for ($i = 0; $i < $limit; $i++) {
            if (DeliveryAttempt::paused()) {
                break;
            }
            // Give each site one batch before spending the rest of a shared slot on backlog.
            $scope = $sites !== null && isset($sites[$i]) ? [$sites[$i]] : $sites;
            $claim = $this->claim($scope, $completed, $retriesOnly);
            if ($claim === null) {
                if ($sites !== null && isset($sites[$i + 1])) {
                    continue;
                }
                if ($scope === $sites || ($claim = $this->claim($sites, $completed, $retriesOnly)) === null) {
                    break;
                }
            }
            [$lease, $site, $rows] = $claim;
            $events = [];
            foreach ($rows as $row) {
                $event = json_decode($row->payload, true);
                if (is_array($event) && ($event['id'] ?? null) === $row->event_id && TrackingEvent::valid($event)) {
                    $events[] = $event;
                }
            }
            $attempt = $events === [] ? new DeliveryAttempt(Delivery::Rejected) : $transport->attemptEvents($site, $events);
            $attempt->deferProject();
            $ack = $attempt->acknowledged;
            $owned = $this->rows()->where('lease', $lease)->whereIn('id', $rows->pluck('id'));
            if ($ack !== []) {
                (clone $owned)->whereIn('event_id', $ack)->delete();
            }
            if (count($ack) !== $rows->count()) {
                $owned->update([
                    'lease' => null, 'failures' => DB::raw('failures + 1'),
                    'available_at' => Date::now('UTC')->ceilSecond()->timestamp
                        + DeliveryAttempt::retryDelay((int) $rows->max('failures'), $attempt->retryAfter),
                ]);

                return false;
            }
        }

        return true;
    }
}
