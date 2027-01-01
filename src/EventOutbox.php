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

    private function due(?array $sites, bool $completed, ?int $availableBy = null): Builder
    {
        return $this->rows()->whereIn('site', Contract::sites())
            ->when($sites !== null, fn (Builder $query) => $query->whereIn('site', $sites))
            ->when($completed, fn (Builder $query) => $query->where('day', '<', Date::today('UTC')->toDateString()))
            ->where('available_at', '<=', $availableBy ?? Date::now('UTC')->timestamp);
    }

    /** @return array<string, int> Earliest availability per site, without a lease. */
    public function pendingSites(array $sites, int $through): array
    {
        return $this->due($sites, false, $through)
            ->selectRaw('site, MIN(available_at) AS due_at')->groupBy('site')
            ->orderBy('due_at')->orderBy('site')->pluck('due_at', 'site')->all();
    }

    private function claim(?array $sites, bool $completed, bool $preferFresh): ?array
    {
        // Fresh rows have available_at = 0. Reserve a turn for due retries and expired leases.
        // A failed retry moves behind other waiting events on its next attempt.
        $due = $this->due($sites, $completed);
        if (! $preferFresh && (clone $due)->where('available_at', '>', 0)->exists()) {
            $due->where('available_at', '>', 0);
        }
        $due->orderBy('available_at')->orderBy('id');
        $first = (clone $due)->first(['site', 'failures']);
        if ($first === null) {
            return null;
        }
        $site = $first->site;
        // Isolate repeated failures and keep fresh events out of a rejected batch.
        $size = $first->failures >= 2 ? 1 : 100;
        $availability = $due->where('site', $site)->where('failures', $first->failures)->limit($size)->pluck('available_at', 'id');
        $ids = $availability->keys();
        $lease = (string) Str::uuid();
        // Compare availability again under the write lock. Workers never share an active lease.
        $this->due([$site], $completed)->whereIn('id', $ids)->update([
            'lease' => $lease, 'available_at' => Date::now('UTC')->timestamp + 120,
        ]);
        $rows = $this->rows()->whereIn('id', $ids)->where('lease', $lease)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return null;
        }

        return [$lease, $site, $rows, $availability];
    }

    public function send(
        Transport $transport,
        int $limit,
        ?array $sites,
        bool $completed = false,
        ?bool $preferFresh = null,
    ): bool {
        if (Contract::version() !== 4 || ! Insights::enabled() || config('insights.send_enabled') !== true) {
            return false;
        }
        $nextSite = 0;
        $claimed = 0;
        while ($claimed < $limit && ! DeliveryAttempt::paused()) {
            // Try each site once before using the remaining requests for the group's backlog.
            $scope = isset($sites[$nextSite]) ? [$sites[$nextSite++]] : $sites;
            $claim = $this->claim($scope, $completed, preferFresh: $claimed === 0 && ($preferFresh ?? $limit > 1));
            if ($claim === null) {
                if ($scope === $sites) {
                    break;
                }

                continue;
            }
            $claimed++;
            [$lease, $site, $rows, $availability] = $claim;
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
            if ($attempt->result === Delivery::Deferred) {
                // No request left this process. Restore each row's original eligibility.
                foreach ($availability->groupBy(fn ($at) => $at, preserveKeys: true) as $at => $group) {
                    (clone $owned)->whereIn('id', $group->keys())->update(['lease' => null, 'available_at' => $at]);
                }

                return true;
            }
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
