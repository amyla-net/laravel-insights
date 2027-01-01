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

On MySQL, `ALTER TABLE` commits implicitly. Pause writers while applying or reverting the project scope migration. Package updates leave published migrations in place. If you have an older, pending copy of `*_scope_amyla_insights_days_by_project.php`, compare it with the package version before applying it. If an earlier run failed with `There is no active transaction`, check the table, keys and migration history before retrying. The schema changes may already have taken effect.

## Upgrading from 0.3

Keep the existing project, sites and outbox. This version adds no database migration. Check pending revisions with `php artisan insights:status` before and after the upgrade. The installer recognises already published migrations even when Laravel changed their timestamps. If the migration set is partial, or the database contains an outbox with no corresponding files, it stops for manual review. Keep any application-specific middleware and exclusions.

Laravel 12.66+ and Laravel 13.25+ within their respective major versions supply the HTTP client isolation used by this package. Test the upgrade on a copy of the application first. Refresh cached configuration and restart workers. Existing manual schedules continue unchanged. When moving to [managed scheduling](#scheduling-and-hibernation), remove the manual tasks before enabling the new setting. Confirm that the receiver can display today's provisional totals first.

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
2. Review the default `live_origin` of `https://insights.amyla.net` or override it in application code. Independently set `AMYLA_INSIGHTS_ORIGIN` to that exact HTTPS origin. Use a lowercase DNS host with no path, trailing slash, credentials, port, query or fragment. Only pin a receiver you operate or trust. Never derive either setting from a request.
3. Provision a project-scoped `AMYLA_INSIGHTS_LIVE_TOKEN` through the scheduler's secret store. Use the prefix `web_prd_` followed by 64 cryptographically random lowercase hex characters. The receiver must authenticate the complete credential and authorize the project and sites. Keep it out of source, logs, command arguments, browser code and Laravel configuration.
4. Run [local checks and a connection test](#connection-checks) in the scheduler environment. Keep capture and delivery off until you have approval.
5. Set `AMYLA_INSIGHTS_ENABLED=true`. Leave `AMYLA_INSIGHTS_SEND_ENABLED=false`. Refresh cached configuration and restart long-lived processes. Check local counting and `php artisan insights:status`.
6. Enable `AMYLA_INSIGHTS_SEND_ENABLED=true` and configure [scheduling](#scheduling-and-hibernation). Refresh cached configuration and restart long-lived processes after changing settings. Check the first acknowledgement in the scheduler environment.

Production delivery runs only in the CLI. A process variable takes precedence, including an empty value, which disables delivery. If absent, the sender reads only the live token from the application's environment file using a private phpdotenv repository. Use a literal value. This supports a managed environment file with `config:cache` without copying the live token into configuration. Restrict access to the environment, builds and host. Check redaction in proxies, APM and error reporting.

In local and testing environments, the sender accepts only HTTP or HTTPS on `127.0.0.1` with an optional port, defaulting to `http://127.0.0.1:8001`. Use a disposable `AMYLA_INSIGHTS_TOKEN` with prefix `web_` and 64 random lowercase hex characters. This lab credential can be present in cached configuration. Never reuse live credentials.

## Connection checks

`php artisan insights:doctor` checks the project, sites, runtime, driver and database schema locally. Inspect the reported capture and delivery states. Verify middleware placement on selected public routes and confirm that the scheduler actually runs. A local check alone cannot prove delivery.

`php artisan insights:doctor --connect --site=example.com` explicitly requests one credential check. You may omit `--site` for a single configured site. With both switches off, this command still sends the project slug in the path, a bearer token in the authorization header and only `{"site":"example.com"}` in the body to `POST /api/v2/apps/{project}/analytics/check`. The usual origin pin, runtime and credential rules apply. Local tests stay on loopback. The command accepts only HTTP 200 JSON with exactly `{"status":"connected","project":"example-shop","site":"example.com"}` for the requested project and domain. No daily report is created, leased or acknowledged. The endpoint must support v2 connection checks. On failure verify the domain, project status, token, approved origin and receiver version without printing the credential.

## Scheduling and hibernation

Choose a single schedule per sender database. On [Laravel Cloud](https://laravel.com/cloud/docs/scheduled-tasks), redeploy after schedule changes and verify `php artisan schedule:list`.

**Shared request limit** · Use the same Laravel cache store and key prefix across all instances sending for a project. The store must support atomic locks. Manual sends, scheduled deliveries and explicit connection checks share a limit of 20 requests per project in a rolling 60-second window. Requests count as soon as they start, even across a minute boundary. The lock is released before HTTP. A full budget, a busy lock or a failed reservation leaves unsent data pending without adding a failure. No command waits for the budget to refill. Clearing or isolating the cache breaks coordination.

**Managed scheduling** · Set `AMYLA_INSIGHTS_SCHEDULE=true` to opt in. Production requires a valid project, driver and database schema. With capture and delivery enabled, the scheduler starts background commands for pending events or changed daily reports. With either switch off it only schedules `insights:prune` at 02:15 UTC. Rebuild cached configuration and confirm the registered tasks. Set the schedule option back to false to remove these tasks. Maintain daily cleanup while the database contains retained reports.

- Run `php artisan schedule:run` once a minute. The host must allow Laravel's `runInBackground()` commands to finish after the scheduler exits. No queue connection or worker is needed. If the host cannot keep child processes running, use manual scheduling.
- Each project ID and canonical domain pair gets a stable offset from 0 to 899 seconds after the start of each UTC quarter-hour. For example, project `beta-1` and site `site-1.beta-1.test` give 328 seconds. The command starts in minutes 05, 20, 35 and 50 and targets second 28 each time. Adding another site preserves this assignment.
- The command exits without waiting when nothing is due. It visits sites in target order and gives priority to sites that missed their first turn in a previous run. A site always waits until its target second. All sites in a command share the same minute, so the planned waits total at most 59 seconds. HTTP requests can extend the overall runtime. The command claims the latest data just before sending and holds no database transaction or delivery lease while waiting. A missed minute or a start at least 60 seconds past a site's target leaves the work pending.
- A regular command can start up to 16 requests. Each due site gets one turn before any site gets a second. Busy sites share spare requests in rounds. The starting site rotates for a partial round. If a site only had time to send new data, due retries get priority on its next turn.
- A single busy v4 site can use all 16 requests for up to 16,000 events per quarter-hour when the receiver responds quickly and the project has enough capacity. A single event is also eligible.
- Failed deliveries stay in the database until an eligible regular run. There is no minute retry task. A site scheduled for 10:05:28 that receives a 20-minute pause skips 10:20:28 and can send again at 10:35:28. No process sleeps through the pause.
- Today's counts are provisional. A later revision replaces an earlier total, even across a UTC day boundary. A quiet site with no pending revision sends nothing. A missing day is different from a verified zero.
- Test cold starts, lock contention and timeouts. More frequent runs can prevent hibernation. Allow up to 30 seconds for each production HTTP request, including a five-second connect timeout. The sender verifies TLS and refuses redirects. The schedule is a target cadence. A sleeping receiver, backoff or a missed run can delay updates.

**Manual scheduling** · Leave `AMYLA_INSIGHTS_SCHEDULE=false` to manage tasks in your application. `insights:send --limit=10` accepts 1 to 20 reports or event batches per invocation. With `--group`, quiet sites consume no requests. Add `--completed` to skip today on an ungrouped run. Allow room for all domains and delayed days. Each enabled production send also prunes expired rows. Schedule `insights:prune` daily when sending is paused.

Each report receives a two-minute lease and a consistent snapshot in a short database transaction. Delivery runs after commit. The command settles each result before claiming another report. Timeouts, unusable acknowledgements, 408, 429 and server errors leave work pending. With managed scheduling, a 60-second minimum guards against immediate manual repeats and the next regular run handles eligible work. With manual scheduling, the initial 30–60 second delay doubles up to 30–60 minutes. A valid `Retry-After` in seconds or HTTP date format sets a minimum for failed rows, capped at 180 days. A shared cache also pauses other sends for that project. Monitor missed schedules, failed runs, pending revisions and counter warnings. A database outage can lose counts. The site response remains independent of delivery.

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

Run `composer install` in a Git checkout. The integration commands use Bash and a local Docker Engine with `docker compose up --wait` support. PHPUnit runs on the host. Install the matching PDO drivers and PCNTL for concurrent database tests. Redis tests use the Predis development dependency and also exercise PhpRedis when its PHP extension is loaded.

| Command | Coverage |
| --- | --- |
| `composer test` | Fast SQLite and array cache tests without Docker |
| `composer test:redis` | Redis 7.4 with SQLite, scheduled heartbeats, shared request limits and retry deadlines |
| `composer test:mysql` | MySQL 8.4 migrations, rollback, concurrent writers, outbox leases and shared delivery budget |
| `composer test:postgres` | The same database tests on PostgreSQL 18 |
| `composer test:integration` | Both database suites and Redis tests against each SQL engine |
| `composer test:all` | Fast suite followed by the full Compose run |

The runner starts only the requested services with temporary storage, per-run credentials and dynamic ports on `127.0.0.1`. It waits for health checks and removes its containers on exit, including test failures. The heartbeat tests advance Laravel's clock and simulate HTTP acknowledgements. Redis expiry still follows wall time.

To reuse a disposable PostgreSQL server for `composer test:postgres` only, set `AMYLA_TEST_PG_PASSWORD` and optionally `AMYLA_TEST_PG_PORT` (default 5432). This uses the loopback database `amyla_insights_ci` as `postgres` with a random table prefix. Unset the password to have Compose start PostgreSQL again.

### Separate receiver tests

- For `composer test:lab`, run an empty compatible v1 and v2 receiver with the v2 connection check on loopback port 8001 or specify `AMYLA_TEST_LAB_PORT`. Set `AMYLA_TEST_LAB_TOKEN` and optionally `AMYLA_TEST_LAB_PROJECT`, `AMYLA_TEST_LAB_SITE` and `AMYLA_TEST_LAB_SECOND_SITE`. Defaults are `example-site`, `example.org` and `example.com`. It must accept the sample categories in the test fixture. This test writes synthetic reports.
- The production client is isolated from global HTTP middleware and events. In tests call `Http::preventStrayRequests()` before resolving the client and fake the bound `LiveHttp` instance separately.

## Individual events

The unreleased v4 pilot stores each eligible observation in a separate database row. The preceding daily reporting instructions apply to v1 and v2. A batch groups requests for transport only. The package computes no v4 session, visitor, campaign, conversion or daily totals and has no minimum group size.

1. For an internal test, pin the reviewed commit of `dev-main` in the application's Composer lockfile. Use an isolated test database and a matching loopback receiver. Keep both switches off while preparing. Drain any legacy outbox before changing protocols. Switch at a UTC day boundary to keep reports comparable.
2. Run `php artisan insights:install --config --events --project=example-shop` and review the migrations before migrating. Set the integer `schema_version` to `4` in `config/insights.php`. Publishing the additional migration alone leaves the protocol unchanged. Preserve existing project and site bindings. Clear stale configuration and restart workers.
3. Attach TrackPageview to selected public routes. Check `insights:doctor --connect` for each site before enabling capture in the test. The v4 probe sends only the site. Check pending event counts with `insights:status` before enabling delivery. The optional scheduler and `insights:send` use the event outbox in this mode.

### Reverting the v4 pilot

The event migration **refuses automatic rollback even when the table looks empty**. A replica can lag and a writer can commit after an empty check. Laravel stops when it reaches this migration and keeps its history entry. Run unrelated migrations in a separate batch if they need independent rollback.

To return to daily reports, pause incoming traffic and producers, let in-flight writes finish and drain the outbox with the v4 sender. Check pending events for each environment and project. Then disable capture and delivery, restore the previous application configuration and restart workers. Keep the table and migration in place. If delivery is unavailable, preserve the pending rows for later recovery.

If you published an earlier pilot migration, compare its `down()` method with the current package and update that method in the application before any rollback. Keep the published filename. Package updates and repeated installs preserve existing migration files.

### Capture and data handling

Each event gets a random UUIDv4 and UTC time with microseconds. Page time is taken at middleware entry. Each valid call to `Insights::event()` on a tracked request represents a confirmed action, even when two names match or the response later fails. Use `Insights::recordEvent()` in an idempotent worker transaction for business events. A fresh call creates a new ID. HTTP collection happens at termination, so an interrupted request or unavailable database can still prevent the first write. Monitor the generic persistence warning.

Routes, site scope, DNT, GPC, previews and explicit exclusions still apply. An optional trusted server attribute configured in `exclude_attribute` can veto capture. A suspected crawler is marked with an automated flag. An unsupported route template retains the view under the fallback page /unclassified-route. No resolved request path is sent.

The daily visitor key is a keyed digest scoped to the environment, project, site, UTC day, browser class, device and public client address. A missing key or ambiguous proxy chain leaves the key null and preserves the observation. Shared addresses can group people and changing networks can split one person. Treat these pseudonyms and timestamps as sensitive. No raw address or user agent is stored. The five standard UTM fields accept single public campaign codes of 1–64 ASCII letters, digits, dots, underscores or hyphens starting with an alphanumeric character. Avoid identity-bearing codes. Other query values are excluded. Review notices, consent, access controls and storage before any live use.

### Delivery and recovery

### Batches and acknowledgements

Upgrade the v4 receiver and apply its receipt migration before enabling this sender. POST up to 1,000 events for one canonical site to `/api/v4/apps/{project}/analytics/events`. The uncompressed JSON body includes `schema_version`, `site`, `events` and `meta`. It must fit in 512 KiB (524,288 bytes), so large observations can reduce the batch size. Any unsent suffix retains its previous eligibility and failure count. The check endpoint uses the same prefix and ends in /check.

A successful event reply contains only an `acknowledged` list of submitted IDs. The receiver must commit before replying and treat identical retries as idempotent. Unknown IDs, conflicts and malformed replies leave events pending. Partial acknowledgements remove only the listed events. A lost lease cannot remove another worker's rows.

On HTTP 409, 413 or 422 a rejected group is divided into two independently eligible halves. The existing lease field marks each group with a distinct expired lease. They remain separate even across command restarts. Each attempt still uses a request slot. A rejected single event stays in the outbox with backoff. Investigate permanent rejections. Rate limits, timeouts and server errors keep the batch together. An unsuccessful scheduled attempt can make the command report failure even if subsequent requests recover some events.

### Delivery metadata and heartbeats

Each v4 outbox request reports a release number (or `dev` or `unknown`), random run ID per site, UTC send time, batch number, scheduled target when applicable, pending count before sending, oldest pending age in seconds, number of retrying rows and a heartbeat flag. Pending counts include leased and delayed events for this site. An optional snapshot of the previous run gives request and failure counts, acknowledged events and elapsed milliseconds from the first batch preparation through the last response. It is repeated within the current run. Never add private branch names, paths, credentials, exception text or personal data.

After six hours without a confirmed upload the managed schedule sends a heartbeat in the site's regular slot if the outbox is empty. The first idle slot starts this timer. A heartbeat has an empty event list and requires the exact JSON acknowledgement `{"heartbeat":true}`. It consumes the same run and rolling request budgets. Successful batches and heartbeats restart the quiet period. Manual runs send data only. Connection probes leave the heartbeat timer unchanged. The existing capture, delivery, environment and schedule gates still apply. The shared cache holds the timer and previous-run summary for seven days. A cache reset restarts observation, and hibernation or a pause can delay a heartbeat.

### Loopback load test

Use an isolated, migrated v4 lab and synthetic credentials. Set `AMYLA_TEST_LAB_PROJECT`, `AMYLA_TEST_LAB_SITE`, `AMYLA_TEST_LAB_PORT` and `AMYLA_TEST_LAB_TOKEN`. Supply `AMYLA_TEST_PG_PASSWORD` and optionally `AMYLA_TEST_PG_PORT` for the disposable local PostgreSQL database `amyla_insights_ci`. Each PHP process creates a separate prefixed sender table. Use a separate database for the receiver. Run each size in a fresh process, allowing for the receiver's request limits.

```sh
AMYLA_TEST_BATCH_SIZE=500 vendor/bin/phpunit tests/Integration/EventLoadTest.php
AMYLA_TEST_BATCH_SIZE=1000 vendor/bin/phpunit tests/Integration/EventLoadTest.php
```

The test confirms an idle heartbeat and drains 8,000 preloaded synthetic pageviews. Timings include claiming, metadata, encoding, loopback HTTP, receiver processing, acknowledgements and local settlement. They exclude fixture generation, startup, the heartbeat and any scheduled wait. Compare delivered IDs, receipts, body sizes and database time on the receiver. Results depend on the host, authentication cost, database and payload.

### Retention

Daily cleanup never deletes pending v4 rows. Monitor backlog age, failures and free space. A receiver can reject events outside its retention window. Investigate these with the receiver operator before any manual cleanup. Keep the application database protected and backed up. Run the separate Laravel-to-Rust test with a disposable event lab and the existing lab environment variables using `vendor/bin/phpunit tests/Integration/EventLabTest.php`.

### Individual payments and refunds

Only v4 supports monetary observations. They are disabled by default. In the pilot configuration, set `commerce_since` to a map of canonical sites and first eligible UTC dates, such as `['shop.example.org' => '2027-01-01']`. The site must also be configured for regular capture. Keep both switches disabled until the separate payment receiver has been verified.

```php
use Amyla\Insights\Insights;

// Call once inside the transaction that confirms and deduplicates this operation.
$recorded = Insights::revenue('order.paid', 6750, 'EUR', 'shop.example.org');

// A later partial refund has its own ID and occurrence time.
$refunded = Insights::revenue('order.refunded', 250, 'EUR', 'shop.example.org', $refundedAt);
```

Use positive integer gross cents up to 1,000,000,000,000. An optional DateTimeInterface supplies the actual instant and is converted to UTC. Future instants, dates outside the 180-day receiver window, disabled sites, unsupported currencies and invalid amounts return false. Check the result in your application. Database failures propagate to the caller. Use the same database connection as the business transaction. Keep provider IDs and deduplication in the shop. Never send order or customer identifiers.

A worker can record a payment without a request or visitor key. A direct HTTP call checks request scope and opt-outs. A supplied historical timestamp leaves the visitor key null. A refund may arrive alone. Multiple partial refunds and identical payments remain separate. A regular event with the same name stays a separate observation without an amount. For a single payment use only the revenue call. The receiver can calculate totals from payment events. The package creates no monetary totals or synthetic zeros.

Removing a commerce start date stops new monetary capture for that site. Drain the v4 outbox before changing protocols or removing a site. Previously stored events remain eligible for delivery while sending is enabled.
