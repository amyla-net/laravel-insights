<?php

declare(strict_types=1);

namespace Amyla\Insights;

/**
 * Durable counters and delivery state for the current environment and project.
 *
 * @internal
 *
 * @phpstan-type Claim array{site: string, day: string, lease: string, revision: int, failures: int, payload: array}
 */
interface DailyReports
{
    /** @param  list<string>  $events  Confirmed names, independent of the optional page view. */
    public function record(string $site, string $day, ?array $dimensions = null, array $events = []): void;

    public function markZero(string $site, string $day): bool;

    /**
     * @param  list<string>  $sites
     * @return list<string> Sites with at least one due revision, oldest due first, without acquiring a lease.
     */
    public function pendingSites(array $sites): array;

    /** @return list<string> Sites with a due failure, oldest retry first. */
    public function retrySites(int $limit = 20): array;

    /**
     * Lease each report as it is consumed, never the entire batch up front.
     *
     * @param  list<string>|null  $sites  Optional managed schedule group.
     * @return iterable<Claim>
     */
    public function claim(int $limit, bool $completed = false, ?array $sites = null, bool $retriesOnly = false): iterable;

    /** @param  Claim  $claim */
    public function settle(array $claim, Delivery $result, ?int $retryAfter = null): void;

    public function unblock(string $site, string $day): bool;

    /** @return list<array{string,string,int,string}> */
    public function pending(): array;

    public function prune(): int;
}
