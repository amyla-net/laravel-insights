<?php

declare(strict_types=1);

namespace Amyla\Insights\Console;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\DeliveryAttempt;
use Amyla\Insights\DeliveryBatch;
use Amyla\Insights\DeliverySchedule;
use Amyla\Insights\EventOutbox;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Sleep;

/** @internal */
final class DispatchReports extends Command
{
    protected $signature = 'insights:dispatch {slot : UTC minute within a quarter-hour (0–14)}';

    protected $description = 'Process one managed Insights delivery slot';

    private function enabled(): bool
    {
        return config('insights.schedule') === true && Insights::enabled() && config('insights.send_enabled') === true;
    }

    public function handle(DailyReports $reports, Transport $transport): int
    {
        if (! $this->enabled()) {
            return self::SUCCESS;
        }

        $minute = Date::now('UTC')->startOfMinute();
        $project = Contract::project();
        $environment = app()->environment();
        $version = Contract::version();
        $outbox = $version === 4 ? app(EventOutbox::class) : $reports;
        $slot = $this->argument('slot');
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
        $available = $outbox->pendingSites($configured, $minute->timestamp + 59);
        $plan = DeliverySchedule::plan($project, $available, $minute->timestamp);
        if ($plan === []) {
            return self::SUCCESS;
        }
        if (! $transport->ready()) {
            $this->error('Check the receiver origin and server credential.');

            return self::FAILURE;
        }

        $batch = new DeliveryBatch($reports, $transport);
        $status = self::SUCCESS;
        foreach ($plan as $delivery) {
            // Wait only in the background command, without a lease or an open transaction.
            $at = $delivery['at'];
            if (Date::now('UTC')->timestamp < $at) {
                Sleep::until($at);
            }
            $now = Date::now('UTC')->timestamp;
            if ($now < $at || $now >= $at + 60) {
                continue;
            }
            if (! $this->enabled() || $project !== Contract::project() || $environment !== app()->environment()
                || $version !== Contract::version() || DeliveryAttempt::paused()) {
                break;
            }
            $site = $delivery['site'];
            if (! in_array($site, Contract::sites(), true)) {
                continue;
            }
            if (! $batch->send($delivery['limit'], [$site], output: $this->line(...))) {
                $status = self::FAILURE;
                if (DeliveryAttempt::paused()) {
                    break;
                }
            }
        }

        return $status;
    }
}
