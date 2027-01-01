<?php

declare(strict_types=1);

namespace Amyla\Insights\Console;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\Delivery;
use Amyla\Insights\DeliverySchedule;
use Amyla\Insights\EventOutbox;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Illuminate\Console\Command;

final class SendReports extends Command
{
    protected $signature = 'insights:send
                            {--limit=10 : Maximum number of reports or batches per run (1-20)}
                            {--group= : Run one site group from the managed schedule}
                            {--completed : Only send completed UTC days}';

    protected $description = 'Deliver pending reports or events to Amyla Insights';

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
            $sites = $index === false ? null : (DeliverySchedule::groups()[$index - 1] ?? null);
            if ($sites === null || $this->option('completed')) {
                $this->error('Use a configured schedule group without --completed.');

                return self::INVALID;
            }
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

        if (Contract::version() === 4) {
            if (! app(EventOutbox::class)->send($transport, $limit, $sites, $this->option('completed'))) {
                $this->error('Unconfirmed events remain in the outbox.');

                return self::FAILURE;
            }

            return self::SUCCESS;
        }
        $failed = false;
        foreach ($reports->claim($limit, $this->option('completed'), $sites) as $claim) {
            $result = $transport->send($claim['payload']);
            $reports->settle($claim, $result);
            $this->line(sprintf('%s %s %s', $claim['site'], $claim['day'], $result->value));

            if (! in_array($result, [Delivery::Accepted, Delivery::Duplicate], true)) {
                $failed = true;
            }
            // A bad credential or sleeping receiver can affect every remaining day.
            if (in_array($result, [Delivery::Retry, Delivery::Unavailable, Delivery::Rejected], true)) {
                break;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
