<?php

declare(strict_types=1);

namespace Amyla\Insights;

/**
 * Durable counters and delivery state for the current environment and project.
 *
 * @internal
 *
 * @phpstan-type Counts array<string, int>
 * @phpstan-type LegacyTotals array{
 *     views: int, contacts: int,
 *     pages: Counts, referrers: Counts, countries: Counts, devices: Counts, browsers: Counts
 * }
 * @phpstan-type EventTotals array{
 *     views: int, events: Counts,
 *     pages: Counts, referrers: Counts, countries: Counts, devices: Counts, browsers: Counts
 * }
 * @phpstan-type Totals LegacyTotals|EventTotals
 * @phpstan-type LegacyPayload array{
 *     schema_version: 1, revision: int, site: string, date: string, views: int, contacts: int,
 *     pages: Counts, referrers: Counts, countries: Counts, devices: Counts, browsers: Counts
 * }
 * @phpstan-type EventPayload array{
 *     schema_version: 2, revision: int, site: string, date: string, views: int, events: Counts,
 *     pages: Counts, referrers: Counts, countries: Counts, devices: Counts, browsers: Counts
 * }
 * @phpstan-type Payload LegacyPayload|EventPayload
 * @phpstan-type Claim array{
 *     site: string, day: string, lease: string, revision: int,
 *     failures: int, available_at: int, payload: Payload|array{}
 * }
 */
interface DailyReports
{
    /**
     * @param  array<string, string>|null  $dimensions
     * @param  list<string>  $events  Confirmed names, independent of the optional page view.
     */
    public function record(string $site, string $day, ?array $dimensions = null, array $events = []): void;

    public function markZero(string $site, string $day): bool;

    /**
     * @param  list<string>  $sites
     * @return array<string, int> Earliest availability per site up to the given timestamp, without a lease.
     */
    public function pendingSites(array $sites, int $through): array;

    /**
     * Lease each report as it is consumed, never the entire batch up front.
     *
     * @param  list<string>|null  $sites  Optional managed schedule group.
     * @return iterable<Claim>
     */
    public function claim(int $limit, bool $completed = false, ?array $sites = null, bool $preferFresh = true): iterable;

    /** @param  Claim  $claim */
    public function settle(array $claim, Delivery $result, ?int $retryAfter = null): void;

    public function unblock(string $site, string $day): bool;

    /** @return list<array{string,string,int,string}> */
    public function pending(): array;

    public function prune(): int;
}
