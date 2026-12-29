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

    /** @param  callable(array):array  $update  Atomically update v3 counters and temporary measurement state. */
    public function measure(string $site, string $day, callable $update): void;

    /** @param  callable(array):array  $update  Close a pending v3 day once, even while delivery is paused. */
    public function finalize(string $site, string $day, callable $update): bool;

    public function hasSchemaConflict(): bool;

    public function markZero(string $site, string $day): bool;

    /**
     * Lease each report as it is consumed, never the entire batch up front.
     *
     * @param  list<string>|null  $sites  Optional managed schedule group.
     * @return iterable<Claim>
     */
    public function claim(int $limit, bool $completed = false, ?array $sites = null): iterable;

    /** @param  Claim  $claim */
    public function settle(array $claim, Delivery $result): void;

    public function unblock(string $site, string $day): bool;

    /** @return list<array{string,string,int,string}> */
    public function pending(): array;

    public function prune(): int;
}
