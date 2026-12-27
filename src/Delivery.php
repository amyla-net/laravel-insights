<?php

declare(strict_types=1);

namespace Amyla\Insights;

enum Delivery: string
{
    case Accepted = 'accepted';
    case Duplicate = 'duplicate';
    case Conflict = 'conflict';
    case Retry = 'retry';
    case Rejected = 'rejected';
    case Unavailable = 'unavailable';
}
