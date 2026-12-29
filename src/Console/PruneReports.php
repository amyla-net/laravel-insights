<?php

declare(strict_types=1);

namespace Amyla\Insights\Console;

use Amyla\Insights\DailyReports;
use Amyla\Insights\Insights;
use Amyla\Insights\Measurement;
use Illuminate\Console\Command;

final class PruneReports extends Command
{
    protected $signature = 'insights:prune';

    protected $description = 'Close pending measurements, erase temporary state and prune reports outside the 180-day UTC window';

    public function handle(DailyReports $reports): int
    {
        if (! Insights::storageAllowed()) {
            return self::FAILURE;
        }
        app(Measurement::class)->purge();
        $this->info('Pruned reports: '.$reports->prune());

        return self::SUCCESS;
    }
}
