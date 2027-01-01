# Laravel Insights

> **In development.** New releases are paused while Amyla tests the package in its own projects. The API, configuration and report format may change. See the [release criteria](https://github.com/amyla-net/laravel-insights/blob/main/RELEASING.md) and [unreleased changes](CHANGELOG.md#unreleased).

Count HTML navigations and confirmed business events in Laravel 12 and 13. The application stores UTC daily totals locally. An Artisan command delivers revised snapshots to a compatible Amyla Insights receiver. Website requests never contact the receiver.

Collection and delivery start disabled. No project or credential is bundled. The default production destination is `https://insights.amyla.net`. Delivery requires an independently configured matching origin and a credential for your project. You can pin your own receiver instead.

**Upgrading from 0.1 or 0.2** · First switch off collection and delivery in production. The old production switch no longer protects a deployment that has collection enabled. Follow the [switch migration](docs/operations.md#upgrading-to-03) before updating, including when moving directly to `dev-main`.

## Install for evaluation

This branch supports PHP 8.4 or later within PHP 8, Laravel 12 from 12.66 or Laravel 13 from 13.25, and a transactional database. CI exercises PHP 8.4 and 8.5 with both Laravel versions, SQLite and PostgreSQL.

These instructions use `dev-main` for local tests and Amyla's internal rollout. The last published version, [v0.3.0](https://github.com/amyla-net/laravel-insights/tree/v0.3.0), supports Laravel 12 only and requires manual installation.

```sh
composer require amyla/laravel-insights:dev-main
php artisan insights:install --project=example-shop
php artisan migrate
```

Use the project slug from the dashboard or omit `--project` to enter it interactively. The installer publishes migrations, keeps existing files and prints the next steps. Add `--config` to publish the optional configuration. Review the migrations before running them. The installer leaves environment settings and middleware unchanged. Check [existing installations](docs/operations.md#upgrading-from-03) before upgrading.

Commit the application's `composer.json` and `composer.lock`. Deploy with `composer install` to use the reviewed commit. For each update, run `composer update amyla/laravel-insights` in a separate pull request, review the lockfile diff and test the application. Leave the project's minimum stability at `stable`.

Set `AMYLA_INSIGHTS_PROJECT`, verify the canonical site and refresh cached configuration. Run `php artisan insights:doctor` for local checks. With a configured receiver and credential, explicitly run `php artisan insights:doctor --connect` to verify access before turning on collection. Select a domain with `--site=example.com` for multi-site projects. [Connection checks](docs/operations.md#connection-checks) send no metrics.

## Collection and delivery

| `AMYLA_INSIGHTS_ENABLED` | `AMYLA_INSIGHTS_SEND_ENABLED` | Behaviour |
| --- | --- | --- |
| `false` | either | No new counts or deliveries |
| `true` | `false` | Store daily totals on the application server |
| `true` | `true` | Store daily totals and allow the CLI to send pending reports |

For automatic delivery, enable `AMYLA_INSIGHTS_SCHEDULE=true` on a production application with a running Laravel scheduler. It sends changed UTC daily totals every 15 minutes when both switches are enabled. Remove any previous manual schedule first. Each revision replaces the previous snapshot, and an unchanged day requires no request.

Pausing collection or delivery leaves existing totals and pending revisions in place. Keep [scheduled cleanup](docs/operations.md#scheduling-and-hibernation) running to enforce the 180-day retention window. Local and test environments only deliver to loopback.

## Start locally

Set `APP_ENV=local` and use the application's actual local DNS name in `APP_URL`. This example uses a local shop.

```dotenv
APP_URL=https://shop.example.test
AMYLA_INSIGHTS_PROJECT=example-shop
AMYLA_INSIGHTS_ENABLED=true
```

In `bootstrap/app.php`, add this line inside the existing `withMiddleware` callback, or attach the middleware to selected public routes.

```php
$middleware->web(append: [\Amyla\Insights\Http\Middleware\TrackPageview::class]);
```

Visit a page with a browser and run `php artisan insights:status`. Local delivery is optional and restricted to loopback. Review the [production steps](docs/operations.md#production-activation) before enabling any live data.

## Sites and routes

One project can contain several domains. By default the host in `APP_URL` supplies the canonical site. An initial `www.` is removed. To set multiple sites, publish the optional configuration with `php artisan vendor:publish --tag=amyla-insights-config` and edit the relevant entries in `config/insights.php`.

```php
'sites' => ['example.com', 'example.org'],
```

Each domain also accepts its exact `www.` alias. An empty list disables all sites. Configure trusted hosts and proxies in the application. Production requests must use HTTPS. Configure the same canonical sites at the receiver.

A request to `/products/42?ref=summer` matching the named route `products.show` counts under `products.show /products/{product}`. Unnamed routes use just their URI template. The package never fills placeholders with request values. Use stable public route names and templates. Keep private routes outside the middleware or add them to `except`.

## Custom events

Call the helper after the application has confirmed an action. Pass a fixed event name without any input, user identifier, amount or other properties.

```php
use Amyla\Insights\Insights;

Insights::event('newsletter.subscribed');
```

The terminating middleware counts each name once on a successful response or a 302/303 redirect. Events are independent of page views. A POST can report several actions with zero views. The name `contact.submitted` preserves the receiver's contact comparison. The old `Insights::contactSucceeded()` call also works.

For a console worker handling a confirmed renewal, call the following in the same database transaction that applies the business change exactly once.

```php
Insights::recordEvent('subscription.renewed', 'example.com');
```

Pass a canonical configured site. The worker API writes immediately and participates in the default connection's transaction. Applications must enforce consent and deduplicate inbound webhooks or job retries before calling it. Replaying a delivery of an already counted day is safe.

## Data and storage

The middleware accepts successful HTML GET navigations. It ignores common bots, previews, prefetches, AJAX navigations, excluded paths and requests with DNT or GPC set to 1. Reloads count again. Bot detection is approximate.

Reports contain independent totals by page, referring host, country, device and browser family, plus event counts. External referrers retain their full DNS host, including subdomains. Missing or internal referrers count as `direct`. Malformed or unavailable values become `other`. Only the country code or `other` enters the country totals.

In v2, `AMYLA_INSIGHTS_COUNTRY_PROVIDER=auto` tries a trusted application attribute, an explicitly trusted proxy header and an optional local country database in that order. Headers are disabled by default. No database is bundled or fetched automatically. Without a usable source the view counts under `other`.

The [amyla/ip-lookup](https://packagist.org/packages/amyla/ip-lookup) dependency supplies the offline reader and deployment CLI. To enable local lookups, supply your own country MMDB or review the provider's license for your use case and run `vendor/bin/ip-lookup install iplocate` during deployment. Lookups stay on the application server. Use `attribute` to skip headers and IP lookups, or `off` to skip country detection. See [country sources and deployment](docs/operations.md#country-source).

The package sets no tracking cookies. It does not store or send IP addresses, resolved URLs, query strings, raw user agents or form fields. Route metadata, event names, subdomains and small counts may still reveal sensitive information. Review collection, consent, retention and logging for your deployment.

`AMYLA_INSIGHTS_DRIVER=database` uses Laravel's default connection. One row holds the counters, revisions and delivery state for each environment, project, site and UTC day. Changing `CACHE_STORE` leaves that data intact. See [operations and wire contracts](docs/operations.md) for scheduling, concurrency, retries and recovery.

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
