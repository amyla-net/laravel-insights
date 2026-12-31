<?php

declare(strict_types=1);

namespace Amyla\Insights\Console;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\DeliveryBatch;
use Amyla\Insights\Insights;
use Amyla\Insights\Measurement;
use Amyla\Insights\Transport;
use Illuminate\Console\Command;

final class SendReports extends Command
{
    protected $signature = 'insights:send
                            {--limit=10 : Maximum number of reports per run (1-20)}
                            {--group= : Manually send one legacy group of 16 sites}
                            {--completed : Only send completed UTC days}';

    protected $description = 'Deliver pending daily snapshots to Amyla Insights';

    public function handle(DailyReports $reports, Transport $transport): int
    {
        if (! Insights::enabled() || config('insights.send_enabled') !== true) {
            $this->line('Amyla Insights delivery is disabled.');

            return self::SUCCESS;
        }
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 20],
        ]);
        if ($limit === false) {
            $this->error('Choose a limit between 1 and 20.');

            return self::INVALID;
        }

        $sites = null;
        if (($group = $this->option('group')) !== null) {
            $index = filter_var($group, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $configured = array_unique(Contract::sites());
            sort($configured, SORT_STRING);
            $sites = $index === false ? null : (array_chunk($configured, 16)[$index - 1] ?? null);
            if ($sites === null || $this->option('completed')) {
                $this->error('Use a configured schedule group without --completed.');

                return self::INVALID;
            }
        }

        app(Measurement::class)->purge();
        if ($reports->hasSchemaConflict()) {
            $this->error('Today already contains a different schema. Restore the original version until midnight UTC.');

            return self::FAILURE;
        }
        // A hibernating sender can miss the daily pruning schedule. Expire old
        // rows on the next live run, even while the credential is being rotated.
        if (app()->isProduction()) {
            $reports->prune();
        }
        if (! $transport->ready()) {
            $this->error('Check the receiver origin and server credential.');

            return self::FAILURE;
        }

        $batch = new DeliveryBatch($reports, $transport);

        return $batch->send($limit, $sites, completed: $this->option('completed'), output: $this->line(...))
            ? self::SUCCESS : self::FAILURE;
    }
}
