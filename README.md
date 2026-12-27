# Laravel Insights

Count HTML page views and confirmed contact submissions in Laravel 12. A terminating middleware updates one database row per environment, project, site and UTC day. An Artisan command delivers revised totals to a compatible **Amyla Insights v1** receiver. Website requests never contact the receiver.

This package provides the client. You supply a database, a scheduler and, for delivery, a compatible receiver with a project and credential. Collection, live mode and delivery all start disabled. The package ships with no site names, project or production destination configured.

## Install

Requires PHP 8.4 or newer within PHP 8, Laravel 12.66 or newer within Laravel 12, and a transactional database. The test suite exercises SQLite and PostgreSQL. Once a release is on Packagist, install it with Composer.

```sh
composer require amyla/laravel-insights:^0.1.0
php artisan vendor:publish --tag=amyla-insights-config
php artisan vendor:publish --tag=amyla-insights-migrations
php artisan migrate
```

Laravel discovers the service provider automatically. Publish the migrations once. The middleware and schedule are opt-in.

When upgrading an older installation, [review existing data first](docs/operations.md#upgrading-an-unscoped-outbox).

## Map your application

Edit the following entries in `config/insights.php`. Keep the switch, credential and exclusion settings from the published file. All values below are examples.

```php
'project' => 'example-shop',
'live_origin' => 'https://collector.example.org',
'sites' => ['example.com'],
'hosts' => [
    'example.com' => 'example.com',
    'www.example.com' => 'example.com',
],
'pages' => ['home', 'product'],
'routes' => ['home' => 'home', 'products.show' => 'product'],
'contact_routes' => ['contact.submit'],
'referrers' => ['search.example.org'],
'countries' => ['FR', 'GB'],
```

Use one project per configuration. Match the receiver's vocabulary exactly. Routes and hosts are literal lookup keys. Only approved page categories and sites can be stored. In production the incoming request must use HTTPS and the host must equal its configured site or its `www.` alias. Configure trusted proxies and hosts in your app.

In `bootstrap/app.php`, add this line inside your existing `withMiddleware` callback, or attach the middleware to selected routes.

```php
$middleware->web(append: [\Amyla\Insights\Http\Middleware\TrackPageview::class]);
```

After the contact handler has confirmed a successful action, call `\Amyla\Insights\Insights::contactSucceeded();` on that POST request. A successful response or a 302/303 redirect must follow. No form fields are passed to the package.

For a local check, set `AMYLA_INSIGHTS_ENABLED=true` with `APP_ENV=local` and add a local hostname to the host map. Visit a mapped route with a browser, then run `php artisan insights:status`. Local delivery is optional and restricted to loopback.

## Storage

`AMYLA_INSIGHTS_DRIVER=database` is the default and the only supported driver in this release. It uses Laravel's default database connection. Changing `CACHE_STORE` or clearing the application cache leaves counts and delivery state intact. Existing project-scoped installations can keep their migrations and settings.

On PostgreSQL an ordinary repeat visit locks the existing row and updates it in two statements within one transaction. SQLite acquires its write lock before reading the counters. See [storage and concurrency](docs/operations.md#storage-and-concurrency) for details.

## What gets counted

The middleware accepts successful HTML navigations to named GET routes. It ignores common bots, previews, prefetches, AJAX navigations, excluded paths and requests with DNT or GPC set to 1. Reloads count again. Bot detection is approximate.

Reports contain counts by page, referring domain category, country category, device category and browser family. Contacts are a separate total. Unknown values fall back to `other`. Missing or internal referrers count as `direct`. Countries require an explicitly configured, trusted server-side request attribute. The package does no IP lookup.

The package sets no tracking cookies and stores no raw URLs, IPs, user agents, identifiers or message contents. It cannot measure unique visitors or sessions. Review small counts, logging, consent and retention for your deployment.

## Delivery and operations

Read [Operations and the v1 protocol](docs/operations.md) before enabling production. It covers the independent HTTPS origin pin, secret provisioning, closed-day scheduling, retry behaviour, retention and incident handling. The package never schedules a job automatically.

## Development

```sh
composer install
composer validate --strict
composer lint
composer test
```

Optional [integration tests](docs/operations.md#integration-tests) exercise concurrent PostgreSQL writes and a real loopback receiver. The source repository also includes a release checklist.

## License

[MIT](LICENSE)
