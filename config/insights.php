<?php

declare(strict_types=1);

return [
    // Independent of CACHE_STORE. The driver owns both counters and pending deliveries.
    'driver' => env('AMYLA_INSIGHTS_DRIVER', 'database'),

    // Live capture requires an explicit production opt-in in addition to "enabled".
    'enabled' => env('AMYLA_INSIGHTS_ENABLED', false),
    'live_enabled' => env('AMYLA_INSIGHTS_LIVE_ENABLED', false),
    'send_enabled' => env('AMYLA_INSIGHTS_SEND_ENABLED', false),
    'origin' => env('AMYLA_INSIGHTS_ORIGIN', 'http://127.0.0.1:8001'),
    // Lab only. The live sender reads its credential at runtime, outside config:cache.
    'token' => env('AMYLA_INSIGHTS_TOKEN'),

    // Pin the production HTTPS origin in reviewed application code, independently of "origin".
    'live_origin' => null,
    'project' => null,

    // The receiver's vocabulary. Unlisted referrers and countries become "other".
    'sites' => [],
    'pages' => [],
    'referrers' => [],
    'countries' => [],

    // Literal host => site and Laravel route name => page mappings.
    'hosts' => [],
    'routes' => [],
    'contact_routes' => [],
    'except' => [
        'telescope', 'telescope/*', 'horizon', 'horizon/*',
        'robots.txt', 'sitemap.xml',
        'up', 'livewire/*', 'api/*', 'admin', 'admin/*',
    ],

    // Optional name of a trusted server-populated request attribute, never a header.
    'country_attribute' => null,
];
