<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Throwable;

/** @internal */
final readonly class DeliveryAttempt
{
    /** @param list<string> $acknowledged */
    public function __construct(public Delivery $result, public ?int $retryAfter = null, public array $acknowledged = [], public bool $split = false) {}

    private static function key(): string
    {
        return 'amyla:insights:pause:'.app()->environment().':'.Contract::project();
    }

    public static function paused(): bool
    {
        return self::pausedUntil() > Date::now('UTC')->getTimestamp();
    }

    public static function pausedUntil(): int
    {
        try {
            return (int) Cache::get(self::key(), 0);
        } catch (Throwable) {
            // The row-level delay remains durable even when shared cache is unavailable.
            return 0;
        }
    }

    public function deferProject(): void
    {
        if (! $this->retryAfter) {
            return;
        }
        try {
            $key = self::key();
            $until = Date::now('UTC')->ceilSecond()->getTimestamp() + min($this->retryAfter, 180 * 86400);
            Cache::lock($key.':lock', 5)->block(1, static function () use ($key, $until): void {
                if ($until > (int) Cache::get($key, 0)) {
                    Cache::put($key, $until, Date::createFromTimestampUTC($until));
                }
            });
        } catch (Throwable) {
            // Settle the durable lease even when the shared cache fails.
        }
    }

    public static function retryDelay(int $failures, ?int $retryAfter): int
    {
        $minimum = min($retryAfter ?? 0, 180 * 86400);
        if (config('insights.schedule') === true) {
            // The staggered schedule already spaces retries. Guard against immediate manual repeats.
            return max(60, $minimum);
        }
        $half = min(1800, 30 * (2 ** min(6, $failures)));

        return max($half, $minimum) + random_int(0, $half);
    }
}
