# Laravel Insights

Count HTML navigations and confirmed business events in Laravel 12 and 13. The application stores UTC daily totals locally. An Artisan command delivers revised snapshots to a compatible Amyla Insights receiver. Website requests never contact the receiver.

Collection and delivery start disabled. No project or credential is bundled. The default production destination is `https://insights.amyla.net`. Delivery requires an independently configured matching origin and a credential for your project. You can pin your own receiver instead.

**Upgrading to 0.3** · First switch off collection and delivery in production. The old production switch no longer protects a deployment that has collection enabled. Follow the [upgrade steps](docs/operations.md#upgrading-to-03) before updating.

## Install

This branch supports PHP 8.4 or later within PHP 8, Laravel 12 from 12.66 or Laravel 13 from 13.25, and a transactional database. CI exercises PHP 8.4 and 8.5 with both Laravel versions, SQLite, MySQL, PostgreSQL and Redis.

**Beta branch** · The commands below target the new package version. The published 0.3.0 release supports Laravel 12 only and uses the [manual installation steps](https://github.com/amyla-net/laravel-insights/tree/v0.3.0).

```sh
composer require amyla/laravel-insights
php artisan insights:install --project=example-shop
php artisan migrate
```

Use the project slug from the dashboard or omit `--project` to enter it interactively. The installer publishes migrations, keeps existing files and prints the next steps. Add `--config` to publish the optional configuration. Review the migrations before running them. The installer leaves environment settings and middleware unchanged. Check [existing installations](docs/operations.md#upgrading-from-03) before upgrading.

Set `AMYLA_INSIGHTS_PROJECT`, verify the canonical site and refresh cached configuration. Run `php artisan insights:doctor` for local checks. With a configured receiver and credential, explicitly run `php artisan insights:doctor --connect` to verify access before turning on collection. Select a domain with `--site=example.com` for multi-site projects. [Connection checks](docs/operations.md#connection-checks) send no metrics.

## Individual events under development

The [v4 pilot](docs/operations.md#individual-events) records each eligible pageview and confirmed event separately, including a single visit. It needs an additional migration and a matching receiver. It also introduces a daily visitor pseudonym and optional campaign metadata. Review the data policy before testing. The defaults and daily reporting instructions below continue to apply to existing installations.

## Collection and delivery

| `AMYLA_INSIGHTS_ENABLED` | `AMYLA_INSIGHTS_SEND_ENABLED` | Behaviour |
| --- | --- | --- |
| `false` | either | No new counts or deliveries |
| `true` | `false` | Store daily totals on the application server |
| `true` | `true` | Store daily totals and allow the CLI to send pending reports |

Use a shared Laravel cache with atomic locks for all senders of a project. Manual sends, scheduled runs and connection checks share a limit of 20 requests in any 60 seconds.

For [automatic delivery](docs/operations.md#scheduling-and-hibernation), remove any manual Insights schedule and set `AMYLA_INSIGHTS_SCHEDULE=true` in production. Run the Laravel scheduler once a minute and allow background commands. With capture and delivery enabled, each site gets a fixed target second every 15 minutes. Each run gives due sites a turn before sharing the remaining requests among busy sites. Failed deliveries stay pending until a regular run can send them again, respecting `Retry-After`. No queue worker or separate retry task is required.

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

## Pilot payments

For the optional v4 pilot, see [individual payments and refunds](docs/operations.md#individual-payments-and-refunds). Each confirmed amount is one event. Use one call per business operation and handle webhook deduplication in the application.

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
composer analyse
composer test
```

`composer analyse` runs PHPStan with Larastan on the package, configuration, migrations and tests. CI runs the same check on pull requests and pushes to `main` for Laravel 12 and 13 on PHP 8.4 and 8.5.

Run `composer security:scan` from a source checkout with Git and Docker to see the details of the **Static checks** job. It fetches pinned PHP and Laravel rules and runs Semgrep Community Edition offline against the package, configuration, migrations and tests. CI reports only pass or fail. Findings and scanner errors both fail the check. Keep detailed output out of public issues and pull requests.

`composer test` runs the fast SQLite suite without Docker. From a source checkout, use `composer test:integration` to start disposable Redis, MySQL and PostgreSQL containers and run the [integration tests](docs/operations.md#integration-tests). Use `composer test:all` for both suites. The live loopback receiver tests run separately.

## License

[MIT](LICENSE)
