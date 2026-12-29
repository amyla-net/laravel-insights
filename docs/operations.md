# Operations and wire contracts

## Configuration boundaries

Use a lowercase project slug of at most 64 ASCII letters, digits and single internal hyphens. Sites are lowercase DNS names of at most 64 characters. Legacy v1 page categories start with a lowercase ASCII letter, followed by up to 63 lowercase letters, digits, dots, underscores or hyphens. Choose stable categories that cannot reveal customer or content identifiers. Referrers are DNS names, countries are uppercase two-letter codes. Set `country_attribute` only when a trusted integration sets that request attribute. Do not copy untrusted headers into it.

The outbox stores independent revisions by environment, project, site and UTC day. Changing the project hides the old project's rows, including from pruning. Drain or explicitly retire them before switching. Keep one authoritative writer database per project and site. A receiver change under the same project redirects its pending reports, so review outstanding data before changing the pin.

## Country source

The `country_provider` setting uses `AMYLA_INSIGHTS_COUNTRY_PROVIDER` by default. Review the setting before enabling capture or switching to v2.

| Value | v2 behaviour |
| --- | --- |
| `auto` (default) | Try the server attribute, explicitly trusted headers and a local database in order. Count unresolved views as `other`. |
| `attribute` | Read only the configured request attribute. Missing or invalid values become `other`. |
| `off` or unrecognized | Count every view under `other` without resolving the client address. |

A trusted attribute can supply a two-letter code such as `es`, which becomes `ES`. Placeholder codes `XX` and `ZZ` are treated as missing. Legacy v1 never uses an IP lookup and keeps its country vocabulary.

Only eligible HTML page views reach country resolution. Opt-outs and event-only actions skip it. The middleware requests Laravel's client IP only when the earlier sources have no usable code and a readable database exists. It uses the address in memory on the application server. No location service is called. Configure Laravel's trusted proxies carefully so the resolved address belongs to the intended client. VPNs and proxies can affect the estimate. Review application, proxy and error-reporting logs separately.

### Optional proxy headers

Leave `country_headers` empty unless the direct proxy authenticates the upstream source and strips or overwrites client-supplied values. Restrict access to the origin and ensure every intermediate proxy preserves this guarantee. Laravel must trust the direct peer and its `REMOTE_ADDR` must match an IP or CIDR configured **for that header**. A forwarded address cannot grant access. If the origin can also receive unsanitized requests from the same peer, keep this option disabled.

The following example uses documentation-only networks. Replace the entries with your verified direct peers. Enable only the sources you operate.

```php
'country_headers' => [
    'CF-IPCountry' => ['192.0.2.10'],
    'CloudFront-Viewer-Country' => ['2001:db8:1::/48'],
],
```

Only these two names are supported, in the order shown. Repeated values, lists, invalid codes and placeholders are skipped. The package does not configure proxy trust or fetch provider ranges.

### Optional local database

`amyla/ip-lookup` ships without a database. Provide a compatible MMDB with `country.iso_code` or `country_code` fields, or use its optional installer. An unavailable file or failed lookup still counts the page. A customer-managed file is never replaced by the installer.

The default location is `storage/app/private/ip-lookup/country.mmdb` under the application root with standard Laravel storage. A relative `country_database` setting resolves from the project root. For custom storage, set `IP_LOOKUP_DATABASE` to the same absolute path at deployment and runtime. Export it to the shell because the standalone CLI does not load Laravel's `.env`. Keep the file and adjacent installation record outside the web root and source control.

Before selecting IPLocate, review [the provider's terms](https://www.iplocate.io/legal/terms) and `vendor/bin/ip-lookup license iplocate`. The free data is licensed under [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/). Credit [IPLocate.io](https://www.iplocate.io/) with a link in your application or site. Include the license and any required notices when distributing data. The installer cannot do this for you.

After Composer install, a deployment that uses this source can run the following from the application root.

```sh
set -eu
vendor/bin/ip-lookup install iplocate
vendor/bin/ip-lookup status
```

The installer reuses identical data. For scheduled refreshes of an existing installation use `vendor/bin/ip-lookup update`. To pin a release, pass both `--revision` and `--sha256` on every install or update. Refresh cached configuration after changing settings and restart long-lived workers after replacing a file.

## Storage and concurrency

Middleware and Artisan commands resolve the same `DailyReports` interface through Laravel's container. The `database` driver stores counts, revisions, leases and acknowledgements together. An unsupported `AMYLA_INSIGHTS_DRIVER` value disables collection and scheduling through the package guards. Resolving the store from a command reports a configuration error. Restore `database`, refresh cached configuration and verify `insights:status` before resuming.

On PostgreSQL a repeat visit reads only the totals and revision under a row lock, then updates both. If two writers find no row, the unique key permits one insert. The other writer locks the resulting row and applies its own increment. SQLite ignores row locks, so the first operation remains an insert attempt to acquire a write lock before reading. All five breakdowns and the total change in one transaction. Concurrent requests for the same day still share a row. Monitor transaction time and lock waits under load.

## Upgrading to 0.3

**Breaking change** · In production, `AMYLA_INSIGHTS_ENABLED=true` now opts into capture. This matters even if you previously omitted `AMYLA_INSIGHTS_LIVE_ENABLED` or set it to `false`.

1. Before updating, set `AMYLA_INSIGHTS_ENABLED=false` and `AMYLA_INSIGHTS_SEND_ENABLED=false` in production. Check any application overrides, refresh cached configuration, restart workers and confirm that capture and delivery have stopped.
2. Remove `AMYLA_INSIGHTS_LIVE_ENABLED` from environment settings and `live_enabled` from published configuration. Install 0.3, rebuild the config cache and restart long-lived processes. An obsolete `insights.live_enabled` key in published or cached configuration blocks production capture and delivery regardless of its value. The old environment variable alone has no effect.
3. Check `php artisan insights:status` and `php artisan schedule:list`. With a valid project, driver and schema, inspection and cleanup are available even with both switches off. Review pending revisions before re-enabling delivery. Expired revisions are removed on cleanup even when unsent.
4. Follow [production activation](#production-activation) when ready. The switch change requires no new database migration or wire protocol. On rollback to 0.2, restore its production switch and verify that cleanup resumes.

## Upgrading from 0.1

The same project-scoped database migrations work for both protocols. Follow the [0.3 switch migration](#upgrading-to-03) even when retaining v1. The presence of any legacy key (`hosts`, `routes`, `pages`, `contact_routes`, `referrers` or `countries`) keeps v1 behaviour, including the category restrictions and the POST route check. An explicit integer `schema_version` of 1 or 2 overrides detection.

1. Confirm that the receiver supports v2. Review public route metadata and exclusions, referring subdomains, country source and the application's event calls.
2. Finish the last v1 UTC day. Pause inbound traffic or workers at the day boundary, drain pending revisions with the v1 configuration and check `insights:status`. Do not mix formats in a site-day. The client refuses to reinterpret old counters under a different schema. Restore the old config to process an outstanding v1 report.
3. Remove the six legacy keys, set canonical `sites` or use the `APP_URL` fallback, and check the receiver pin. Refresh cached configuration and restart workers. Start v2 counting on a fresh UTC day. Review delivery separately. The same day-boundary rule applies to rollback.

## Upgrading an unscoped outbox

New installations run both migrations in order. An installation with an existing `amyla_insights_days` table and no `project` column needs only the new `scope_amyla_insights_days_by_project` migration. Stop writes and delivery, back up the database, and copy only that migration to the application's migrations directory with a later timestamp. Leave the original create migration in place. If Laravel rewrote its timestamp, publishing the whole directory again can duplicate it.

For a nonempty outbox, verify that every environment and site belongs to the same original project. Configure its site list and set `legacy_project` in the application configuration to the verified `project` slug for this migration. Refresh cached configuration and migrate. Missing confirmation, a different project or an unlisted site stops the migration before changing the table. Check revisions, acknowledgements and retry state, remove the temporary confirmation and refresh configuration before resuming. A rollback with multiple projects is blocked to protect ownership.

## Production activation

1. Configure the project, canonical domains and exclusions, run the migrations and verify your host and proxy configuration. Use `APP_ENV=production` and `APP_DEBUG=false`. Staging and unrecognised environments are disabled.
2. With the necessary approvals, set `AMYLA_INSIGHTS_ENABLED=true`. Leave `AMYLA_INSIGHTS_SEND_ENABLED=false`. Refresh cached configuration and restart long-lived processes. Check local counting and `php artisan insights:status`.
3. Review the default `live_origin` of `https://insights.amyla.net` or override it in application code. Independently set `AMYLA_INSIGHTS_ORIGIN` to that exact HTTPS origin. Use a lowercase DNS host with no path, trailing slash, credentials, port, query or fragment. Only pin a receiver you operate or trust. Never derive either setting from a request.
4. Provision a project-scoped `AMYLA_INSIGHTS_LIVE_TOKEN` through the scheduler's secret store. Use the prefix `web_prd_` followed by 64 cryptographically random lowercase hex characters. The receiver must authenticate the complete credential and authorize the project and sites. Keep it out of source, logs, command arguments, browser code and Laravel configuration.
5. Enable `AMYLA_INSIGHTS_SEND_ENABLED=true`. Refresh cached configuration and restart long-lived processes after changing settings. Check the command in the actual scheduler environment and verify the first acknowledgement.

Production delivery runs only in the CLI. A process variable takes precedence, including an empty value, which disables delivery. If absent, the sender reads only the live token from the application's environment file using a private phpdotenv repository. Use a literal value. This supports a managed environment file with `config:cache` without copying the live token into configuration. Restrict access to the environment, builds and host. Check redaction in proxies, APM and error reporting.

In local and testing environments, the sender accepts only HTTP or HTTPS on `127.0.0.1` with an optional port, defaulting to `http://127.0.0.1:8001`. Use a disposable `AMYLA_INSIGHTS_TOKEN` with prefix `web_` and 64 random lowercase hex characters. This lab credential can be present in cached configuration. Never reuse live credentials.

## Scheduling and hibernation

For production, register the following in the application's console schedule. Use a shared lock-capable cache for multiple instances and a working Laravel scheduler. With either switch off, schedule cleanup at 02:15 UTC. With both on, each delivery run also cleans up expired rows.

```php
use Amyla\Insights\Insights;
use Illuminate\Support\Facades\Schedule;

if (app()->isProduction() && Insights::storageAllowed()) {
    if (Insights::enabled() && config('insights.send_enabled') === true) {
        Schedule::command('insights:send --limit=5 --completed')
            ->cron('15 */6 * * *')->timezone('UTC')
            ->onOneServer()->withoutOverlapping(10);
    } else {
        Schedule::command('insights:prune')->dailyAt('02:15')->timezone('UTC')
            ->onOneServer()->withoutOverlapping(10);
    }
}
```

On [Laravel Cloud](https://laravel.com/cloud/docs/scheduled-tasks), redeploy after schedule changes and verify `php artisan schedule:list`. Four runs six hours apart let a sender sleep between jobs. No pending revision means no network request. A production attempt allows five seconds to connect and 30 seconds overall, with TLS verification enabled and redirects disabled. Allow time for five sequential requests and database work. Test an actual cold start before relying on your schedule.

Set a batch limit from 1 to 20 reports (default 10). `--completed` excludes today. One HTTP attempt happens outside the database transaction. Each report receives its own two-minute lease immediately before sending. The command settles it before claiming the next report. Timeouts, unusable acknowledgements, 408, 429 and server errors defer another attempt for one minute, doubling up to an hour. The next actual run handles due revisions. Monitor missed schedules, failed runs, pending revisions and counter warnings. A database outage can lose counts. The site response remains independent of delivery.

## Wire contract v2

POST JSON to `/api/v2/apps/{project}/analytics/daily` with the project Bearer credential. The maximum encoded body is 2 MiB. The sender blocks an oversized snapshot for review and never silently truncates categories. Monitor the size and cardinality of high-traffic sites. Daily reports include the same five balanced view dimensions as v1 plus an independent `events` object. Use an empty object for each empty map.

```json
{
    "schema_version": 2,
    "revision": 3,
    "site": "example.com",
    "date": "2026-12-27",
    "views": 1,
    "pages": {"products.show /products/{product}": 1},
    "referrers": {"news.example.es": 1},
    "countries": {"ES": 1},
    "devices": {"mobile": 1},
    "browsers": {"safari": 1},
    "events": {"newsletter.subscribed": 1, "subscription.renewed": 2}
}
```

- A page key has up to 192 ASCII characters. A stable route name and a space may precede the slash-prefixed URI template. Literal segments use letters, digits, dot, underscore and hyphen. Placeholders occupy whole segments, for instance `{post}` or `{section?}`. A generated or unsupported name falls back to the template. An unsupported template is skipped.
- Referrers use lowercase DNS hosts up to 253 characters with alphabetic top-level domains, `direct` or `other`. Country codes use two uppercase ASCII letters or `other`. Never trust a client-supplied country header.
- Event names start with a lowercase ASCII letter and contain lowercase letters and digits with single internal dots, hyphens or underscores, up to 64 characters. Use fixed names. Keep retry identifiers in the application. No properties are sent.
- Authentication, UTC dates, revision rules, counters, acknowledgements and retry behaviour are shared with v1. No `contacts` field is sent in v2.

## Wire contract v1

POST JSON to `/api/v1/apps/{project}/analytics/daily` with a Bearer credential and a maximum body of 16 KiB. Send absolute daily totals. For example, a single view produces this snapshot.

```json
{
    "schema_version": 1,
    "revision": 1,
    "site": "example.com",
    "date": "2026-12-26",
    "views": 1,
    "contacts": 0,
    "pages": {"product": 1},
    "referrers": {"direct": 1},
    "countries": {"other": 1},
    "devices": {"mobile": 1},
    "browsers": {"safari": 1}
}
```

Use a current UTC date for testing. Each of the five breakdown objects must sum to `views`. Empty breakdowns are JSON objects. Counts are integers from 0 to 4,294,967,295. Device categories are `desktop`, `mobile`, `tablet` and `other`. Browser categories are `chrome`, `safari`, `firefox`, `edge` and `other`.

A receiver must atomically accept a higher revision, acknowledge an identical repeat, and reject a stale or divergent revision with HTTP 409. Only HTTP 200 with `application/json` and exactly `{"status":"accepted"}` or `{"status":"duplicate"}` acknowledges delivery. A lost acknowledgement can cause a repeat. Conflicts and other permanent failures block that day for review.

## Recovery, retention and rotation

- `php artisan insights:status` inspects pending revisions without sending anything.
- After resolving a rejection, use `php artisan insights:review retry example.com YYYY-MM-DD` to unblock that day. Verify the authoritative revision before retrying a conflict.
- Use `php artisan insights:review zero example.com YYYY-MM-DD` only for a verified empty past day. A missing measurement must remain a gap.
- `php artisan insights:prune` deletes rows older than the current 180-day UTC window, including unsent rows. Each enabled production send also prunes before checking credentials. Nothing is pruned while all jobs are stopped. Manage backups, logs and receiver retention separately.
- To rotate credentials, pause delivery, wait for in-flight work, provision the new receiver credential and sender secret, reload processes, verify delivery and retire the old credential. Investigate blocked reports after an authentication error.
- Turn off `AMYLA_INSIGHTS_SEND_ENABLED` to pause sending. Turn off `AMYLA_INSIGHTS_ENABLED` to stop both collection and sending. Leave scheduled cleanup in place until the remaining production data has been handled.

## Integration tests

- For `composer test:postgres`, use a disposable PostgreSQL database named `amyla_insights_ci` on loopback with user `postgres`, `AMYLA_TEST_PG_PASSWORD`, optional `AMYLA_TEST_PG_PORT`, PDO PostgreSQL and PCNTL. The test uses an isolated table prefix.
- For `composer test:lab`, run an empty compatible v1 and v2 receiver on loopback port 8001. Set `AMYLA_TEST_LAB_TOKEN` and optionally `AMYLA_TEST_LAB_PROJECT`, `AMYLA_TEST_LAB_SITE` and `AMYLA_TEST_LAB_SECOND_SITE`. Defaults are `example-site`, `example.org` and `example.com`. It must accept the sample categories in the test fixture. This test writes synthetic reports.
- The production client is isolated from global HTTP middleware and events. In tests call `Http::preventStrayRequests()` before resolving the client and fake the bound `LiveHttp` instance separately.
