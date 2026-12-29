<?php

declare(strict_types=1);

namespace Amyla\Insights\Console;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Illuminate\Console\Command;

final class ReportStatus extends Command
{
    protected $signature = 'insights:status';

    protected $description = 'Show capture and delivery settings and pending reports without sending data';

    public function handle(DailyReports $reports, Transport $transport): int
    {
        if (Insights::hasObsoleteLiveSwitch()) {
            $this->warn('Disable capture and delivery, remove insights.live_enabled from published configuration and rebuild the config cache.');
        }
        $this->line('Capture: '.(Insights::enabled() ? 'enabled' : 'disabled'));
        $this->line('Delivery configured: '.($transport->ready() ? 'yes' : 'no'));
        if (! Insights::storageAllowed()) {
            return self::SUCCESS;
        }
        $this->line('Capture schema: v'.Contract::version());
        if ($reports->hasSchemaConflict()) {
            $this->warn('Today already contains a different schema. Restore the original version until midnight UTC.');
        }
        $pending = $reports->pending();
        if ($pending === []) {
            $this->line('No pending reports in the current window.');
        } else {
            $this->table(['Site', 'UTC day', 'Revision', 'State'], $pending);
        }

        return self::SUCCESS;
    }
}
