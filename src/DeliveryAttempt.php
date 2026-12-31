<?php

declare(strict_types=1);

namespace Amyla\Insights;

/** @internal Only the outcome and a server-specified minimum delay in seconds leave the transport. */
final readonly class DeliveryAttempt
{
    public function __construct(public Delivery $result, public ?int $retryAfter = null) {}
}
