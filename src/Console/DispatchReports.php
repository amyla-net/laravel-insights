<?php

declare(strict_types=1);

namespace Amyla\Insights\Console;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\DeliveryAttempt;
use Amyla\Insights\DeliveryBatch;
use Amyla\Insights\DeliveryRun;
use Amyla\Insights\DeliverySchedule;
use Amyla\Insights\EventOutbox;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Sleep;

/** @internal */
final class DispatchReports extends Command
{
    private const REQUEST_LIMIT = 16;

    protected $signature = 'insights:dispatch {slot : UTC minute within a quarter-hour (0–14)}';

    protected $description = 'Process one managed Insights delivery slot';

    private function enabled(): bool
    {
        return config('insights.schedule') === true && Insights::enabled() && config('insights.send_enabled') === true;
    }

    private function inWindow(int $at): bool
    {
        // Wait only in the background command, without a lease or an open transaction.
        if (Date::now('UTC')->getTimestamp() < $at) {
            Sleep::until($at);
        }
        $now = Date::now('UTC')->getTimestamp();

        return $now >= $at && $now < $at + 60;
    }

    public function handle(DailyReports $reports, Transport $transport): int
    {
        if (! $this->enabled()) {
            return self::SUCCESS;
        }

        $minute = Date::now('UTC')->startOfMinute();
        $project = Contract::project();
        $slot = $this->argument('slot');
        if ($project === null || (! is_string($slot) && ! is_int($slot))) {
            return self::INVALID;
        }
        $environment = app()->environment();
        $version = Contract::version();
        $outbox = $version === 4 ? app(EventOutbox::class) : $reports;
        $configured = DeliverySchedule::slots()[$slot] ?? [];
        if ($configured === []) {
            return self::INVALID;
        }
        if ((int) $slot !== $minute->minute % 15) {
            // A background process that missed its minute must not replay old work in a new slot.
            return self::SUCCESS;
        }
        if (app()->isProduction()) {
            $reports->prune();
        }

        // A pause may expire between the start of this minute and a site's target second.
        $minuteStart = $minute->getTimestamp();
        $available = $outbox->pendingSites($configured, $minuteStart + 59);
        if ($version === 4) {
            foreach ($configured as $site) {
                $target = $minuteStart + DeliverySchedule::offset($project, $site) % 60;
                $available[$site] ??= DeliveryRun::heartbeatAt($site, $target);
            }
        }
        $plan = DeliverySchedule::plan($project, $available, $minuteStart);
        if ($plan === []) {
            return self::SUCCESS;
        }
        if (! $transport->ready()) {
            $this->error('Check the receiver origin and server credential.');

            return self::FAILURE;
        }

        // Carry over the order of sites that missed their first turn, never their old timestamps.
        $key = "amyla:insights:turns:$environment:$project:$slot";
        $previous = Cache::get($key, []);
        $waiting = array_replace(array_intersect_key($previous['missed'] ?? [], $plan), $plan);
        $backlog = array_intersect_key($previous['backlog'] ?? [], $plan);
        $round = $waiting;
        $remaining = self::REQUEST_LIMIT;
        $batch = new DeliveryBatch($reports, $transport, $plan);
        $status = self::SUCCESS;
        while ($round !== []) {
            $next = [];
            foreach ($round as $site => $at) {
                if (! $this->inWindow($at)) {
                    continue;
                }
                if (! $this->enabled() || $project !== Contract::project() || $environment !== app()->environment()
                    || $version !== Contract::version() || DeliveryAttempt::paused()) {
                    break 2;
                }
                if (! in_array($site, Contract::sites(), true)) {
                    continue;
                }

                $preferFresh = isset($waiting[$site]) && ! isset($backlog[$site]);
                $before = $transport->budget->used;
                $ok = $batch->send(1, [$site], output: $this->line(...), preferFresh: $preferFresh);
                if (! $ok) {
                    $status = self::FAILURE;
                }
                if ($transport->budget->used === $before) {
                    if (! $transport->budget->deferred) {
                        unset($backlog[$site]);
                    }

                    continue;
                }

                unset($waiting[$site], $backlog[$site]);
                $remaining--;
                // A rejected event must not block its healthy siblings for another quarter-hour.
                if ($ok || $batch->run->continueAfterRejection) {
                    $next[$site] = $at;
                    // If there is no second turn, old work goes first in the next slot.
                    if ($preferFresh) {
                        $backlog[$site] = true;
                    }
                }
                if ($remaining === 0 || DeliveryAttempt::paused()) {
                    break 2;
                }
            }
            // Rotate the extra turns when only part of the next round will fit.
            if (count($next) > $remaining) {
                $start = intdiv($minuteStart, 900) % count($next);
                $next = array_slice($next, $start) + array_slice($next, 0, $start);
            }
            $round = $next;
        }
        if ($waiting !== [] || $backlog !== []) {
            Cache::put($key, ['missed' => $waiting, 'backlog' => $backlog], 86400);
        } elseif ($previous !== []) {
            Cache::forget($key);
        }

        return $status;
    }
}
