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
    public function __construct(public Delivery $result, public ?int $retryAfter = null, public array $acknowledged = []) {}

    private static function key(): string
    {
        return 'amyla:insights:pause:'.app()->environment().':'.Contract::project();
    }

    public static function paused(): bool
    {
        try {
            return (int) Cache::get(self::key(), 0) > Date::now('UTC')->timestamp;
        } catch (Throwable) {
            // The row-level delay remains durable even when shared cache is unavailable.
            return false;
        }
    }

    public function deferProject(): void
    {
        if (! $this->retryAfter) {
            return;
        }
        try {
            $key = self::key();
            $until = Date::now('UTC')->ceilSecond()->timestamp + min($this->retryAfter, 180 * 86400);
            Cache::lock($key.':lock', 5)->block(1, static function () use ($key, $until): void {
                if ($until > (int) Cache::get($key, 0)) {
                    Cache::put($key, $until, Date::createFromTimestampUTC($until));
                }
            });
        } catch (Throwable) {
            // Do not lose the lease settlement when an optional cache fails.
        }
    }

    public static function retryDelay(int $failures, ?int $retryAfter): int
    {
        $half = min(1800, 30 * (2 ** min(6, $failures)));
        // Keep jitter even if every sender gets the same Retry-After. A delay beyond
        // the receiver retention window is clamped to avoid timestamp overflow.
        $minimum = min($retryAfter ?? 0, 180 * 86400);

        return max($half, $minimum) + random_int(0, $half);
    }
}
