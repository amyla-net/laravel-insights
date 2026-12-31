<?php

declare(strict_types=1);

namespace Amyla\Insights\Console;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\DeliveryBatch;
use Amyla\Insights\DeliverySchedule;
use Amyla\Insights\Insights;
use Amyla\Insights\Measurement;
use Amyla\Insights\SendSiteReports;
use Amyla\Insights\Transport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;

/** @internal */
final class DispatchReports extends Command
{
    protected $signature = 'insights:dispatch {slot : UTC minute within a quarter-hour (0–14), or retry}';

    protected $description = 'Process one managed Insights delivery slot';

    public function handle(DailyReports $reports, Transport $transport): int
    {
        if (config('insights.schedule') !== true || ! Insights::enabled() || config('insights.send_enabled') !== true) {
            return self::SUCCESS;
        }

        $slot = $this->argument('slot');
        $retry = $slot === 'retry';
        // Share the 20-request project budget between normal delivery and recovery.
        $limit = $retry ? 4 : 16;
        if ($retry) {
            $sites = $reports->retrySites($limit);
            if ($sites === []) {
                return self::SUCCESS;
            }
        } else {
            $sites = DeliverySchedule::slots()[$slot] ?? [];
            if ($sites === []) {
                return self::INVALID;
            }
        }

        // Finalize yesterday even without visits, a running worker or a valid credential.
        app(Measurement::class)->purge();
        if (! $retry && app()->isProduction()) {
            $reports->prune();
        }
        if ($reports->hasSchemaConflict()) {
            $this->error('Today already contains a different schema. Restore the original version until midnight UTC.');

            return self::FAILURE;
        }
        $minute = Date::now('UTC')->startOfMinute();
        if (! $retry) {
            $sites = $reports->pendingSites($sites);
            // Rotate crowded slots so the same domains cannot monopolize backlog capacity.
            if (count($sites) > 8) {
                $start = intdiv($minute->timestamp, 900) % count($sites);
                $sites = array_slice([...$sites, ...$sites], $start, min(12, count($sites)));
            }
            $limit = min($limit, 2 * count($sites));
        }
        if (config('insights.queue') === true) {
            if (! DeliverySchedule::queueReady()) {
                $this->error('Configure an asynchronous queue or disable AMYLA_INSIGHTS_QUEUE.');

                return self::FAILURE;
            }
            foreach ($sites as $index => $site) {
                // Leave room for every busy site before allocating a second request for backlog.
                $size = ! $retry && $index < $limit - count($sites) ? 2 : 1;
                $start = $minute->copy()->addSeconds(DeliverySchedule::offset(Contract::project(), $site) % 60);
                $job = new SendSiteReports(app()->environment(), Contract::project(), $site, $size, $retry, $start->timestamp);
                dispatch($job->delay($start));
            }

            return self::SUCCESS;
        }

        if ($sites === []) {
            return self::SUCCESS;
        }
        if (! $transport->ready()) {
            $this->error('Check the receiver origin and server credential.');

            return self::FAILURE;
        }
        $batch = new DeliveryBatch($reports, $transport);

        return $batch->send($limit, $sites, retriesOnly: $retry, output: $this->line(...))
            ? self::SUCCESS : self::FAILURE;
    }
}
