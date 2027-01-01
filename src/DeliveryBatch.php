<?php

declare(strict_types=1);

namespace Amyla\Insights;

/** @internal Acquire each lease only when the transport is ready to send. */
final class DeliveryBatch
{
    public function __construct(private DailyReports $reports, private Transport $transport) {}

    /**
     * @param  list<string>|null  $sites
     * @param  callable(string):void|null  $output
     */
    public function send(
        int $limit,
        ?array $sites,
        bool $completed = false,
        bool $retriesOnly = false,
        ?callable $output = null,
    ): bool {
        if (DeliveryAttempt::paused()) {
            return true;
        }
        if (Contract::version() === 4) {
            $ok = app(EventOutbox::class)->send($this->transport, $limit, $sites, $completed, $retriesOnly);
            if (! $ok && $output !== null) {
                $output('Unconfirmed events remain in the outbox.');
            }

            return $ok;
        }
        $success = true;
        foreach ($this->reports->claim($limit, $completed, $sites, $retriesOnly) as $claim) {
            $attempt = $this->transport->attempt($claim['payload']);
            $attempt->deferProject();
            $this->reports->settle($claim, $attempt->result, $attempt->retryAfter);
            if ($output !== null) {
                $output(sprintf('%s %s %s', $claim['site'], $claim['day'], $attempt->result->value));
            }
            if (! in_array($attempt->result, [Delivery::Accepted, Delivery::Duplicate], true)) {
                $success = false;
            }

            // A sleeping receiver or invalid credential can affect the entire batch.
            if (in_array($attempt->result, [Delivery::Retry, Delivery::Unavailable, Delivery::Rejected], true)) {
                return false;
            }
        }

        return $success;
    }
}
