<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/** @internal All senders and connection checks share the receiver's project limit. */
final class DeliveryBudget
{
    public private(set) int $used = 0;

    public private(set) bool $deferred = false;

    public function take(): bool
    {
        $this->deferred = ! $this->reserve();
        if ($this->deferred) {
            return false;
        }
        $this->used++;

        return true;
    }

    private function reserve(): bool
    {
        $key = 'amyla:insights:requests:'.app()->environment().':'.Contract::project();

        try {
            // Count starts in a rolling minute, including requests still in flight.
            // Release the lock before HTTP and never sleep for the next permit.
            return Cache::lock($key.':lock', 5)->get(static function () use ($key): bool {
                $now = (float) Date::now('UTC')->format('U.u');
                $recent = array_filter(Cache::get($key, []), static fn ($at) => $at > $now - 60);
                if (count($recent) >= 20) {
                    return false;
                }

                return Cache::put($key, [...$recent, $now], 61);
            });
        } catch (Throwable) {
            Log::warning('Amyla Insights delivery deferred. Check the shared cache and lock support.');

            return false;
        }
    }
}
