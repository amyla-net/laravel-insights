<?php

declare(strict_types=1);

namespace Amyla\Insights\Console;

use Amyla\Insights\DailyReports;
use Amyla\Insights\Insights;
use Illuminate\Console\Command;

final class PruneReports extends Command
{
    protected $signature = 'insights:prune';

    protected $description = 'Remove Amyla Insights reports outside the 180-day UTC window';

    public function handle(DailyReports $reports): int
    {
        if (! Insights::storageAllowed()) {
            return self::FAILURE;
        }
        $this->info('Pruned reports: '.$reports->prune());

        return self::SUCCESS;
    }
}
