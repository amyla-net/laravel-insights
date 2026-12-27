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
    /** Record a page with all five dimensions, or a confirmed contact when they are null. */
    public function record(string $site, string $day, ?array $dimensions = null): void;

    public function markZero(string $site, string $day): bool;

    /**
     * Lease each report as it is consumed, never the entire batch up front.
     *
     * @return iterable<Claim>
     */
    public function claim(int $limit, bool $completed = false): iterable;

    /** @param  Claim  $claim */
    public function settle(array $claim, Delivery $result): void;

    public function unblock(string $site, string $day): bool;

    /** @return list<array{string,string,int,string}> */
    public function pending(): array;

    public function prune(): int;
}
