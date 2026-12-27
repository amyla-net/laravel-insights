<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/** @internal Keep the production bearer out of application HTTP events and global middleware. */
final class LiveHttp extends Factory
{
    public function __construct()
    {
        parent::__construct();
        $this->preventStrayRequests(Http::preventingStrayRequests());
    }
}
