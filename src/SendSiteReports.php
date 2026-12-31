<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** @internal Queue only the scope. The outbox owns snapshots, leases and retries. */
final class SendSiteReports implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 75;

    public int $uniqueFor = 900;

    public function __construct(
        public readonly string $environment,
        public readonly string $project,
        public readonly string $site,
        public readonly int $limit,
        public readonly bool $retry,
        public readonly int $scheduledAt,
    ) {}

    public function uniqueId(): string
    {
        return implode(':', [$this->environment, $this->project, $this->site, $this->retry ? 'retry' : 'regular']);
    }

    public function handle(DailyReports $reports, Transport $transport): void
    {
        // After an outage, leave missed slots in the outbox instead of replaying them all at once.
        $now = Date::now('UTC')->timestamp;
        if ($now < $this->scheduledAt || $now >= $this->scheduledAt + 60) {
            return;
        }
        if (config('insights.queue') !== true || config('insights.schedule') !== true
            || ! Insights::enabled() || config('insights.send_enabled') !== true
            || $this->environment !== app()->environment() || $this->project !== Contract::project()
            || ! in_array($this->site, Contract::sites(), true)) {
            return;
        }
        if (! $transport->ready() || $reports->hasSchemaConflict()) {
            throw new RuntimeException('Check the Insights worker credentials, origin and schema.');
        }

        $batch = new DeliveryBatch($reports, $transport);
        if (! $batch->send($this->limit, [$this->site], retriesOnly: $this->retry)) {
            // Expected delivery failures are already durable. Avoid a second queue of failed jobs.
            Log::warning('Amyla Insights delivery deferred or blocked. Check insights:status.');
        }
    }
}
