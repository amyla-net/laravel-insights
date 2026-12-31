<?php

declare(strict_types=1);

return [
    // Independent of CACHE_STORE. The driver owns both counters and pending deliveries.
    'driver' => env('AMYLA_INSIGHTS_DRIVER', 'database'),

    // Capture is opt-in. Delivery also requires the capture switch.
    'enabled' => env('AMYLA_INSIGHTS_ENABLED', false),
    'send_enabled' => env('AMYLA_INSIGHTS_SEND_ENABLED', false),
    // Opt in only after removing any manual Insights schedule.
    'schedule' => env('AMYLA_INSIGHTS_SCHEDULE', false),
    // Use the application's asynchronous queue for per-second delivery.
    'queue' => env('AMYLA_INSIGHTS_QUEUE', false),
    'origin' => env('AMYLA_INSIGHTS_ORIGIN', 'http://127.0.0.1:8001'),
    // Lab only. The live sender reads its credential at runtime, outside config:cache.
    'token' => env('AMYLA_INSIGHTS_TOKEN'),

    // The deploy-time origin must also match this reviewed HTTPS destination.
    'live_origin' => 'https://insights.amyla.net',
    'project' => env('AMYLA_INSIGHTS_PROJECT'),

    // Opt into v3 only at a UTC day boundary after installing its migration. See docs/operations.md.
    // 'schema_version' => 3,
    'measurement' => [
        'goals' => ['contact.submitted'],
        'funnel' => null,
        'exclude_attribute' => null,
        // Optional versioned session analysis. See docs/operations.md for the reviewed selectors.
        'analysis' => null,
    ],

    // Canonical domains also accept www. By default use the host from APP_URL.
    'sites' => null,
    'except' => [
        'telescope', 'telescope/*', 'horizon', 'horizon/*',
        'robots.txt', 'sitemap.xml',
        'up', 'livewire/*', 'api/*', 'admin', 'admin/*',
    ],

    // Auto checks a trusted attribute, explicitly trusted proxies and a local MMDB in order.
    // Use attribute to skip proxies and IP lookups, or off to count all countries as other.
    'country_provider' => env('AMYLA_INSIGHTS_COUNTRY_PROVIDER', 'auto'),
    // Optional name of a trusted server-populated request attribute, never a header.
    'country_attribute' => null,
    // Opt in per header and direct proxy IP or CIDR. See docs/operations.md before enabling.
    'country_headers' => [],
    // Defaults to storage/app/private/ip-lookup/country.mmdb. The application supplies this file.
    'country_database' => env('IP_LOOKUP_DATABASE'),
];
