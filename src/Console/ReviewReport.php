<?php

declare(strict_types=1);

namespace Amyla\Insights\Console;

use Amyla\Insights\DailyReports;
use Illuminate\Console\Command;

final class ReviewReport extends Command
{
    protected $signature = 'insights:review {action : retry or zero} {site} {date : UTC day YYYY-MM-DD}';

    protected $description = 'Retry one reviewed rejection or record a verified empty past day';

    public function handle(DailyReports $reports): int
    {
        $site = $this->argument('site');
        $day = $this->argument('date');
        if (! is_string($site) || ! is_string($day)) {
            $this->error('Provide a site and a UTC date.');

            return self::INVALID;
        }
        $changed = match ($this->argument('action')) {
            'retry' => $reports->unblock($site, $day),
            'zero' => $reports->markZero($site, $day),
            default => false,
        };
        if (! $changed) {
            $this->error('No change. Check the environment, action, site, day and report state.');

            return self::FAILURE;
        }

        $this->info('Report pending for the next delivery run.');

        return self::SUCCESS;
    }
}
