<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Console\Scheduling\Schedule;

/** @internal */
final class DeliverySchedule
{
    /** @return array<int,list<string>> */
    public static function groups(): array
    {
        $sites = array_unique(Contract::sites());
        sort($sites, SORT_STRING);

        // A 20-report run reserves at least four slots for delayed days.
        return array_chunk($sites, 16);
    }

    public static function register(Schedule $schedule): void
    {
        if (config('insights.schedule') !== true || ! app()->isProduction() || ! Insights::storageAllowed()) {
            return;
        }

        $groups = self::groups();
        if (! Insights::enabled() || config('insights.send_enabled') !== true || $groups === []) {
            $schedule->command('insights:prune')->dailyAt('02:15')->timezone('UTC')
                ->onOneServer()->withoutOverlapping(10);

            return;
        }

        // Spread projects across UTC minutes, and separate groups sharing one client network.
        foreach (array_keys($groups) as $index) {
            $offset = (abs(crc32(Contract::project())) + 7 * $index) % 15;
            $minutes = implode(',', range($offset, 59, 15));
            $schedule->command('insights:send --limit=20 --group='.($index + 1))
                ->cron($minutes.' * * * *')->timezone('UTC')
                ->onOneServer()->withoutOverlapping(15);
        }
    }
}
