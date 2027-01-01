<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * @internal A lease is temporary. Only explicit acknowledgements remove events.
 *
 * @phpstan-import-type Metadata from DeliveryRun
 * @phpstan-import-type Event from TrackingEvent
 *
 * @phpstan-type Rows Collection<int, \stdClass>
 * @phpstan-type Availability Collection<int, int>
 */
final class EventOutbox
{
    public const TABLE = 'amyla_insights_events';

    public function __construct(private readonly int $batchSize = Transport::MAX_EVENTS)
    {
        if ($batchSize < 1 || $batchSize > Transport::MAX_EVENTS) {
            throw new InvalidArgumentException('Invalid batch size.');
        }
    }

    /** @return array{environment: string, project: string} */
    private function scope(): array
    {
        $project = Contract::project();
        if ($project === null || ! Insights::storageAllowed()) {
            throw new LogicException('Insights storage is disabled.');
        }

        return ['environment' => app()->environment(), 'project' => $project];
    }

    private function rows(): Builder
    {
        return DB::table(self::TABLE)->useWritePdo()->where($this->scope());
    }

    public function pending(): int
    {
        return $this->rows()->count();
    }

    /** @param  list<Event>  $events */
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

    /** @param  list<string>|null  $sites */
    private function due(?array $sites, bool $completed, ?int $availableBy = null): Builder
    {
        return $this->rows()->whereIn('site', Contract::sites())
            ->when($sites !== null, fn (Builder $query) => $query->whereIn('site', $sites))
            ->when($completed, fn (Builder $query) => $query->where('day', '<', Date::today('UTC')->toDateString()))
            ->where('available_at', '<=', $availableBy ?? Date::now('UTC')->getTimestamp());
    }

    /**
     * @param  list<string>  $sites
     * @return array<string, int> Earliest availability per site, without a lease.
     */
    public function pendingSites(array $sites, int $through): array
    {
        return $this->due($sites, false, $through)
            ->selectRaw('site, MIN(available_at) AS due_at')->groupBy('site')
            ->orderBy('due_at')->orderBy('site')->pluck('due_at', 'site')->all();
    }

    /**
     * @param  list<string>|null  $sites
     * @return array{string, string, Rows, Availability, string|null}|null
     */
    private function claim(?array $sites, bool $completed, bool $preferFresh): ?array
    {
        // Fresh rows have available_at = 0. Reserve a turn for due retries and expired leases.
        // A failed retry moves behind other waiting events on its next attempt.
        $due = $this->due($sites, $completed);
        if (! $preferFresh && (clone $due)->where('available_at', '>', 0)->exists()) {
            $due->where('available_at', '>', 0);
        }
        $due->orderBy('available_at')->orderBy('id');
        $first = (clone $due)->first(['site', 'failures', 'lease']);
        if ($first === null) {
            return null;
        }
        $site = $first->site;
        // A split leaves two distinct, immediately expired leases. Keep the halves
        // separate across process restarts without adding a column to existing installs.
        $availability = $due->where('site', $site)->where('failures', $first->failures)
            ->where('lease', $first->lease)->limit($this->batchSize)->pluck('available_at', 'id');
        $ids = $availability->keys();
        $lease = (string) Str::uuid();
        // Compare availability again under the write lock. Workers never share an active lease.
        $this->due([$site], $completed)->where('lease', $first->lease)->whereIntegerInRaw('id', $ids)->update([
            'lease' => $lease, 'available_at' => Date::now('UTC')->getTimestamp() + 120,
        ]);
        $rows = $this->rows()->whereIntegerInRaw('id', $ids)->where('lease', $lease)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return null;
        }

        return [$lease, $site, $rows, $availability, $first->lease];
    }

    /** @param  Availability  $availability  Original timestamps keyed by row ID. */
    private function restore(Builder $owned, Collection $availability, ?string $previous): void
    {
        foreach ($availability->groupBy(fn ($at) => $at, preserveKeys: true) as $at => $group) {
            (clone $owned)->whereIntegerInRaw('id', $group->keys())->update(['lease' => $previous, 'available_at' => $at]);
        }
    }

    /** @return Metadata */
    private function metadata(DeliveryRun $run, string $site): array
    {
        $rows = $this->rows()->where('site', $site)->select(['failures', 'payload->at as occurred_at']);
        $stats = DB::query()->useWritePdo()->fromSub($rows, 'events')
            ->selectRaw('COUNT(*) AS pending, SUM(CASE WHEN failures > 0 THEN 1 ELSE 0 END) AS retries, MIN(occurred_at) AS oldest')
            ->firstOrFail();
        $oldest = is_string($stats->oldest) ? strtotime($stats->oldest) : false;
        $age = $oldest === false ? 0 : Date::now('UTC')->getTimestamp() - $oldest;

        return $run->meta($site, (int) $stats->pending, (int) $stats->retries, $age);
    }

    /**
     * Count the exact JSON envelope, event bytes and separating commas.
     *
     * @param  Metadata  $meta
     * @param  Rows  $rows
     * @param  Availability  $availability
     * @return array{list<Event>, Rows}
     */
    private function pack(string $site, array $meta, Collection $rows, Builder $owned, Collection $availability, ?string $previous): array
    {
        $bytes = strlen(Transport::encodeBatch($site, [], $meta));
        $events = [];
        foreach ($rows as $index => $row) {
            $event = json_decode($row->payload, true);
            if (is_array($event) && ($event['id'] ?? null) === $row->event_id && TrackingEvent::valid($event)) {
                $bytes += strlen(json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) + (int) ($events !== []);
                if ($bytes > Transport::MAX_BATCH_BYTES && $index > 0) {
                    // The unsent suffix never participated in this attempt.
                    $tail = $availability->only($rows->slice($index)->pluck('id')->all());
                    $this->restore($owned, $tail, $previous);
                    $rows = $rows->take($index);
                    break;
                }
                $events[] = $event;
            }
        }

        return [$events, $rows];
    }

    /** @param  Rows  $rows */
    private function split(Builder $owned, Collection $rows): void
    {
        DB::transaction(function () use ($owned, $rows): void {
            foreach ($rows->split(2) as $half) {
                (clone $owned)->whereIntegerInRaw('id', $half->pluck('id'))->update([
                    'lease' => (string) Str::uuid(), 'failures' => DB::raw('failures + 1'),
                    'available_at' => Date::now('UTC')->getTimestamp(),
                ]);
            }
        });
    }

    private function heartbeat(Transport $transport, DeliveryRun $run, string $site): bool
    {
        if (! $run->reserveHeartbeat($site) || $this->rows()->where('site', $site)->exists()) {
            return true;
        }

        $attempt = $transport->attemptEvents($site, [], $run->meta($site, 0, 0, 0, heartbeat: true));
        $attempt->deferProject();
        $run->record($site, $attempt);

        return in_array($attempt->result, [Delivery::Accepted, Delivery::Deferred], true);
    }

    /** @param  list<string>|null  $sites */
    public function send(
        Transport $transport,
        int $limit,
        ?array $sites,
        bool $completed = false,
        ?bool $preferFresh = null,
        ?DeliveryRun $run = null,
    ): bool {
        if (Contract::version() !== 4 || ! Insights::enabled() || config('insights.send_enabled') !== true) {
            return false;
        }
        $run ??= new DeliveryRun;
        $success = true;
        $nextSite = 0;
        $claimed = 0;
        while ($claimed < $limit && ! DeliveryAttempt::paused()) {
            // Try each site once before using the remaining requests for the group's backlog.
            $scope = isset($sites[$nextSite]) ? [$sites[$nextSite++]] : $sites;
            $claim = $this->claim($scope, $completed, preferFresh: $claimed === 0 && ($preferFresh ?? $limit > 1));
            if ($claim === null) {
                if ($scope === $sites) {
                    if ($claimed === 0 && isset($sites[0]) && count($sites) === 1 && ! $completed) {
                        return $this->heartbeat($transport, $run, $sites[0]);
                    }
                    break;
                }

                continue;
            }
            $claimed++;
            [$lease, $site, $rows, $availability, $previous] = $claim;
            $owned = $this->rows()->where('lease', $lease)->whereIntegerInRaw('id', $rows->pluck('id'));
            $meta = $this->metadata($run, $site);
            [$events, $rows] = $this->pack($site, $meta, $rows, $owned, $availability, $previous);
            $attempt = $events === [] ? new DeliveryAttempt(Delivery::Rejected) : $transport->attemptEvents($site, $events, $meta);
            $attempt->deferProject();
            $ack = $attempt->acknowledged;
            if ($attempt->result === Delivery::Deferred) {
                $this->restore($owned, $availability, $previous);

                return $success;
            }
            if ($events !== []) {
                $run->record($site, $attempt);
            }
            if ($ack !== []) {
                $confirmed = array_flip($ack);
                $ids = $rows->filter(fn ($row) => isset($confirmed[$row->event_id]))->pluck('id');
                (clone $owned)->whereIntegerInRaw('id', $ids)->delete();
            }
            if (count($ack) !== $rows->count()) {
                if ($attempt->split && $rows->count() > 1) {
                    $this->split($owned, $rows);
                    if ($claimed === $limit) {
                        return false;
                    }

                    continue;
                }
                $owned->update([
                    'lease' => $previous, 'failures' => DB::raw('failures + 1'),
                    'available_at' => Date::now('UTC')->ceilSecond()->getTimestamp()
                        + DeliveryAttempt::retryDelay((int) $rows->max('failures'), $attempt->retryAfter),
                ]);
                if (! $attempt->split) {
                    return false;
                }
                $success = false;
            }
        }

        return $success;
    }
}
