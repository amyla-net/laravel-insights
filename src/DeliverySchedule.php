<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

/** @internal */
final class DeliverySchedule
{
    // Reserve four of the project's 20 requests per minute for failed deliveries.
    public const RETRY_LIMIT = 4;

    private const REGULAR_LIMIT = 20 - self::RETRY_LIMIT;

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

    /**
     * @param  list<string>  $sites  Sites with due work, oldest first.
     * @return list<array{site: string, at: int, limit: int}>
     */
    public static function plan(string $project, array $sites, int $minuteStart, bool $retry): array
    {
        // Rotate before sorting by time so early seconds cannot monopolize a crowded slot.
        if (! $retry && count($sites) * 2 > self::REGULAR_LIMIT) {
            $start = intdiv($minuteStart, 900) % count($sites);
            $sites = array_slice([...$sites, ...$sites], $start, min(12, count($sites)));
        }

        // Reserve one request per site, then spend any spare capacity on backlog.
        $plan = [];
        foreach ($sites as $index => $site) {
            $plan[] = [
                'site' => $site,
                'at' => $minuteStart + self::offset($project, $site) % 60,
                'limit' => ! $retry && $index < self::REGULAR_LIMIT - count($sites) ? 2 : 1,
            ];
        }
        usort($plan, static fn ($a, $b) => $a['at'] <=> $b['at']);

        return $plan;
    }

    public static function register(Schedule $schedule): void
    {
        if (config('insights.schedule') !== true || ! app()->isProduction() || ! Insights::storageAllowed()) {
            return;
        }

        $slots = self::slots();
        if (! Insights::enabled() || config('insights.send_enabled') !== true || $slots === []) {
            $cleanup = $schedule->command('insights:prune')->timezone('UTC')->onOneServer()->withoutOverlapping(10);
            $cleanup->dailyAt('02:15');

            return;
        }

        // The parent scheduler returns before a background command reports its exit code.
        $warn = static fn () => Log::warning('Amyla Insights delivery deferred or blocked. Check insights:status.');
        foreach (array_keys($slots) as $minute) {
            $minutes = implode(',', range($minute, 59, 15));
            $schedule->command('insights:dispatch '.$minute)
                ->cron($minutes.' * * * *')->timezone('UTC')
                ->onOneServer()->withoutOverlapping(15)->runInBackground()->onFailure($warn);
        }

        $schedule->command('insights:dispatch retry')->everyMinute()->timezone('UTC')
            ->onOneServer()->withoutOverlapping(5)->runInBackground()->onFailure($warn);
    }
}
