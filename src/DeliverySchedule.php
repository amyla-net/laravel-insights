<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Console\Scheduling\Schedule;

/** @internal */
final class DeliverySchedule
{
    public static function offset(string $project, string $site): int
    {
        // Keep assignments stable when other sites join or leave the project.
        $crc = crc32($project."\0".$site);

        return $crc < 0 ? (int) fmod($crc + 4294967296.0, 900) : $crc % 900;
    }

    /** @return array<int,list<string>> Canonical sites by minute of the UTC quarter-hour. */
    public static function slots(): array
    {
        $slots = [];
        $project = Contract::project();
        if ($project !== null) {
            foreach (array_unique(Contract::sites()) as $site) {
                $slots[intdiv(self::offset($project, $site), 60)][] = $site;
            }
        }
        ksort($slots);

        return $slots;
    }

    public static function queueReady(): bool
    {
        return self::supportsDelay(config('queue.default'), config('queue.connections', []));
    }

    private static function supportsDelay(mixed $name, array $connections): bool
    {
        if (! is_string($name) || ! isset($connections[$name])) {
            return false;
        }
        $connection = $connections[$name];
        unset($connections[$name]);
        $driver = $connection['driver'] ?? null;
        if ($driver === 'failover') {
            $targets = $connection['connections'] ?? [];

            return is_array($targets) && $targets !== []
                && array_all($targets, fn ($target) => self::supportsDelay($target, $connections));
        }
        if ($driver === 'sqs' && str_ends_with($connection['queue'] ?? '', '.fifo')) {
            return false;
        }

        return is_string($driver) && ! in_array($driver, ['', 'sync', 'null', 'background', 'deferred'], true);
    }

    public static function frequentCleanup(): bool
    {
        // A rollback can leave private state outstanding. Avoid a database query during application boot.
        return Contract::version() === 3 || (bool) glob(database_path('migrations/*_create_amyla_insights_measurement_tables.php'));
    }

    public static function register(Schedule $schedule): void
    {
        if (config('insights.schedule') !== true || ! app()->isProduction() || ! Insights::storageAllowed()) {
            return;
        }

        $slots = self::slots();
        if (! Insights::enabled() || config('insights.send_enabled') !== true || $slots === []) {
            $cleanup = $schedule->command('insights:prune')->timezone('UTC')->onOneServer()->withoutOverlapping(10);
            if (self::frequentCleanup()) {
                // Expire private visitor state even when there is no traffic or no credential.
                $cleanup->everyFifteenMinutes();
            } else {
                $cleanup->dailyAt('02:15');
            }

            return;
        }

        foreach (array_keys($slots) as $minute) {
            $minutes = implode(',', range($minute, 59, 15));
            $schedule->command('insights:dispatch '.$minute)
                ->cron($minutes.' * * * *')->timezone('UTC')
                ->onOneServer()->withoutOverlapping(15);
        }

        $schedule->command('insights:dispatch retry')->everyMinute()->timezone('UTC')
            ->onOneServer()->withoutOverlapping(5);
    }
}
