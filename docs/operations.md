# Operations and wire contracts

## Configuration boundaries

Use a lowercase project slug of at most 64 ASCII letters, digits and single internal hyphens. Sites are lowercase DNS names of at most 64 characters. Legacy v1 page categories start with a lowercase ASCII letter, followed by up to 63 lowercase letters, digits, dots, underscores or hyphens. Choose stable categories that cannot reveal customer or content identifiers. Referrers are DNS names, countries are uppercase two-letter codes. Set `country_attribute` only when a trusted integration sets that request attribute. Do not copy untrusted headers into it.

The outbox stores independent revisions by environment, project, site and UTC day. Changing the project hides the old project's rows, including from pruning. Drain or explicitly retire them before switching. Keep one authoritative writer database per project and site. A receiver change under the same project redirects its pending reports, so review outstanding data before changing the pin.

## Country source

The `country_provider` setting uses `AMYLA_INSIGHTS_COUNTRY_PROVIDER` by default. Review the setting before enabling capture or switching to v2 or v3.

| Value | v2 and v3 behaviour |
| --- | --- |
| `auto` (default) | Try the server attribute, explicitly trusted headers and a local database in order. Count unresolved views as `other`. |
| `attribute` | Read only the configured request attribute. Missing or invalid values become `other`. |
| `off` or unrecognized | Count every view under `other` without resolving the client address. |

A trusted attribute can supply a two-letter code such as `es`, which becomes `ES`. Placeholder codes `XX` and `ZZ` are treated as missing. Legacy v1 never uses an IP lookup and keeps its country vocabulary.

Only eligible HTML page views reach country resolution. Opt-outs and event-only actions skip it. Country lookup requests Laravel's client IP only when the earlier sources have no usable code and a readable database exists. The optional v3 visitor estimate uses the client address independently, even when country lookup is off. It uses the address in memory on the application server. No location service is called. Configure Laravel's trusted proxies carefully so the resolved address belongs to the intended client. VPNs and proxies can affect the estimate. Review application, proxy and error-reporting logs separately.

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

With v1 and v2 on PostgreSQL a repeat visit reads only the totals and revision under a row lock, then updates both. If two writers find no row, the unique key permits one insert. The other writer locks the resulting row and applies its own increment. SQLite ignores row locks, so the first operation remains an insert attempt to acquire a write lock before reading. All five breakdowns and the total change in one transaction. Concurrent requests for the same day still share a row. Monitor transaction time and lock waits under load.

## Upgrading from 0.3

Keep the existing project, sites and outbox. V1 and v2 need no further migration. Only the optional [v3 setup](#opting-into-v3) adds tables. Check pending revisions with `php artisan insights:status` before and after the upgrade. The installer recognises already published migrations even when Laravel changed their timestamps. If the migration set is partial, or the database contains an outbox with no corresponding files, it stops for manual review. Keep any application-specific middleware and exclusions.

Laravel 12.66+ and Laravel 13.25+ within their respective major versions supply the HTTP client isolation used by this package. Test the upgrade on a copy of the application first. Refresh cached configuration and restart workers. Existing manual schedules continue unchanged. When moving to [managed scheduling](#scheduling-and-hibernation), remove the manual tasks before enabling the new setting. Confirm that the receiver can display today's provisional totals first.

## Upgrading to 0.3

**Breaking change** · In production, `AMYLA_INSIGHTS_ENABLED=true` now opts into capture. This matters even if you previously omitted `AMYLA_INSIGHTS_LIVE_ENABLED` or set it to `false`.

1. Before updating, set `AMYLA_INSIGHTS_ENABLED=false` and `AMYLA_INSIGHTS_SEND_ENABLED=false` in production. Check any application overrides, refresh cached configuration, restart workers and confirm that capture and delivery have stopped.
2. Remove `AMYLA_INSIGHTS_LIVE_ENABLED` from environment settings and `live_enabled` from published configuration. Install 0.3, rebuild the config cache and restart long-lived processes. An obsolete `insights.live_enabled` key in published or cached configuration blocks production capture and delivery regardless of its value. The old environment variable alone has no effect.
3. Check `php artisan insights:status` and `php artisan schedule:list`. With a valid project, driver and schema, inspection and cleanup are available even with both switches off. Review pending revisions before re-enabling delivery. Expired revisions are removed on cleanup even when unsent.
4. Follow [production activation](#production-activation) when ready. The switch change requires no new database migration or wire protocol. On rollback to 0.2, restore its production switch and verify that cleanup resumes.

## Upgrading from 0.1

The same project-scoped outbox migrations work for v1 and v2. Follow the [0.3 switch migration](#upgrading-to-03) even when retaining v1. The presence of any legacy key (`hosts`, `routes`, `pages`, `contact_routes`, `referrers` or `countries`) keeps v1 behaviour, including the category restrictions and the POST route check. An explicit integer `schema_version` of 1, 2 or 3 overrides detection.

1. Confirm that the receiver supports v2. Review public route metadata and exclusions, referring subdomains, country source and the application's event calls.
2. Finish the last v1 UTC day. Pause inbound traffic or workers at the day boundary, drain pending revisions with the v1 configuration and check `insights:status`. Do not mix formats in a site-day. If a v1 revision remains pending, retain its explicit site and category lists until the sender has acknowledged it. A changed vocabulary can cause local rejection. Restore the original lists and review the blocked day before retrying it.
3. Remove the six legacy keys, set canonical `sites` or use the `APP_URL` fallback, and check the receiver pin. Refresh cached configuration and restart workers. Start v2 counting on a fresh UTC day. Review delivery separately. The same day-boundary rule applies to rollback.

## Upgrading an unscoped outbox

New installations run both migrations in order. An installation with an existing `amyla_insights_days` table and no `project` column needs only the new `scope_amyla_insights_days_by_project` migration. Stop writes and delivery, back up the database, and copy only that migration to the application's migrations directory with a later timestamp. Leave the original create migration in place. If Laravel rewrote its timestamp, publishing the whole directory again can duplicate it.

For a nonempty outbox, verify that every environment and site belongs to the same original project. Configure its site list and set `legacy_project` in the application configuration to the verified `project` slug for this migration. Refresh cached configuration and migrate. Missing confirmation, a different project or an unlisted site stops the migration before changing the table. Check revisions, acknowledgements and retry state, remove the temporary confirmation and refresh configuration before resuming. A rollback with multiple projects is blocked to protect ownership.

## Opting into v3

The application can estimate daily visitors and sessions without changing the existing daily outbox. Check data handling, infrastructure and receiver compatibility first. The ordinary connection probe checks access only. Confirm v3 support separately on an isolated receiver.

1. Keep the existing project, site list, switches and schema while preparing the upgrade. In an application with a configured slug, run the following commands. Inspect the migration before applying it.

   ```sh
   php artisan insights:install --config --measurement
   php artisan migrate
   ```

   On a new application add `--project=example-shop`. The installer retains existing configuration and migration files. The extra migration creates `amyla_insights_measurement` and `amyla_insights_visitors`. Provision a valid Laravel `APP_KEY` and keep it consistent across application instances.

2. Exclude both temporary tables from backups, replication exports, debugging tools and SQL logging. Treat their contents as sensitive. Review the [measurement lifecycle](#measurement-lifecycle) and test regular cleanup before introducing traffic. Check that the application controls proxy headers and enforces consent and exclusions.
3. At a UTC day boundary pause capture and delivery, finish pending HTTP requests and workers, and run `php artisan insights:prune`. Change `config/insights.php` on all instances before the new day receives traffic. Set the integer `'schema_version' => 3` explicitly. The optional settings below show how to count one goal and a funnel.

   ```php
   'schema_version' => 3,
   'measurement' => [
       'goals' => ['contact.submitted'],
       'funnel' => [
           'name' => 'contact.v1',
           'pages' => ['/', 'contact /contact'],
           'goal' => 'contact.submitted',
       ],
       'exclude_attribute' => 'exclude_from_insights',
   ],
   ```

   Use up to 64 fixed event names. The default goal is `contact.submitted`. Set `goals` to an empty list to disable conversions. The default `funnel` is null. A funnel takes one to seven exact page keys in order and ends in a configured goal. Change its name when changing the definition. The first page request freezes these rules for the site and day. With `exclude_attribute` set, mark excluded requests in trusted application code by setting that attribute to true. This excludes their views and HTTP events. Handle worker events separately.
4. Refresh cached configuration and restart long-lived processes. Run `php artisan insights:doctor`, check `php artisan schedule:list` and follow [production activation](#production-activation). A different schema on today's row blocks further writes for that site-day. Restore the original schema until the next midnight UTC. Check other instances for an old configuration cache.
5. For rollback, repeat the boundary procedure and choose the previous integer schema. Keep this package version, both temporary tables and all configured sites until finalization and outstanding retries have finished. Run `insights:prune` immediately after midnight, even with both switches off. Inspect `insights:status`. Prior days retain their original format and endpoint, determined by the stored counter keys. Keep the original v1 vocabulary while v1 retries remain. Reports already accepted as complete or suppressed are closed.

## Measurement lifecycle

- V3 uses a fresh random secret for each environment, project, site and UTC day. Laravel encrypts it with the application's key. The server combines the resolved client address, browser family, major version when available and device class into a keyed daily marker. An independent marker represents the last path for reload detection. Neither marker, the secret, individual times nor a sequence of pages enters a report. Route templates and fixed event names still appear in the ordinary aggregate totals.
- An eligible address must be globally routable. A trusted direct proxy must pass a single unambiguous `X-Forwarded-For` address matching Laravel's resolution. Ambiguous chains and conflicting address headers leave requests unassigned. Direct loopback requests can verify page totals but produce no assigned visitor. Shared addresses can combine visitors, and address or browser changes can split a visitor. Daily estimates cannot identify unique people across days or domains.
- Every eligible HTML request increments `views`. Assigned requests also increment `tracked_views`. Consecutive requests for the same path count once in `pageviews` and leave the session clock and funnel unchanged. Different paths can share a route template. Sessions close after 30 minutes without a new page or at the end of the UTC day. One page is a bounce. Duration is the time between the first and last counted page in seconds. A single page contributes zero seconds.
- A confirmed goal in an active session counts once per visitor per day for conversions. Funnel counts are sessions reaching each step in order. Other page visits may intervene. Events alone never open or extend a session. Worker events remain aggregate counts, without visitor attribution.
- Run the scheduler every minute and verify finalization at least every 15 minutes. On the first run after midnight, the sender or `insights:prune` saves the final aggregate and deletes the private rows. The outbox lock serializes updates with visitor state. A late acknowledgement can cover only its claimed revision. Measurement does not depend on a successful delivery.
- A stopped scheduler or database outage can delay erasure. Check for overdue measurement warnings and run `php artisan insights:prune` on recovery. Review retention independently in logs and backups. Never restore temporary tables alongside an older outbox. If the private state is lost, finalization reports unavailable coverage.

## Optional session analysis

Enable this extension only after confirming receiver support. It uses the two existing v3 measurement tables. The default `measurement.analysis` value is null. A v3 project can enable the four additional breakdowns by configuring only a versioned `definition`. For named segments, add the following settings under `measurement` in `config/insights.php`, alongside `goals` and `funnel`.

```php
'analysis' => [
    'definition' => 'acquisition.v1',
    'referrers' => [
        'news.example.org' => ['channel' => 'email', 'source' => 'newsletter'],
    ],
    'campaigns' => [[
        'match' => ['utm_source' => 'SpringTeam', 'utm_medium' => 'cpc', 'utm_campaign' => 'March2027'],
        'labels' => ['channel' => 'paid', 'source' => 'google', 'utm_campaign' => 'spring'],
    ]],
    'segments' => [
        'direct.v1' => ['channel' => 'direct'],
        'newsletter.v1' => ['source' => 'newsletter'],
        'spring.v1' => ['channel' => 'paid', 'utm_campaign' => 'spring', 'page' => 'contact /contact'],
    ],
],
```

Run `php artisan insights:doctor` before activation. Change the definition and the affected segment names when changing classifications, goals, funnel steps or filters. Apply changes at a UTC day boundary. Each site's first eligible page freezes that day's rules. The name `all` is reserved for the unfiltered day. Definition, segment and alias names follow the [event grammar](#wire-contract-v2).

### First touch

The first page of each session determines the source. A later referral or campaign URL leaves the active session unchanged. A new session receives its own source, including a direct return on the same day. Ordinary referrer counts still describe each individual request. Only the opted-in, assigned sessions contribute to these extra breakdowns.

- A campaign must match the complete set of supplied UTM tags with case-sensitive values. The supported names are `utm_source`, `utm_medium`, `utm_campaign`, `utm_content` and `utm_term`. Use fixed values of at most 64 ASCII letters, digits, dots, underscores or hyphens, beginning with a letter or digit. Labels require `channel` and `source`. A tag alias may be included only for a tag in the match. The application stores a lookup digest of the approved combination and the reviewed aliases. Query strings, free text and click IDs stay out of visitor state and reports.
- Repeated tags, arrays, unknown UTM names, unapproved combinations or a query longer than 8 KiB produce the `other` classification. Unrelated query parameters are ignored. Without UTM tags, configured referral hosts match exactly. The defaults recognize Google and Bing on their bare and `www` .com hosts and DuckDuckGo on its bare .com host as organic. Other external hosts are referrals with source `other`. Missing or internal referrers are direct. Invalid referrers count as `other`.
- Configure at most 64 referral hosts, 64 campaign definitions and 16 segments. Each segment requires an exact, nonempty combination of `channel`, `source`, the five UTM aliases, `entry`, `exit` or `page`. Supported channels are `direct`, `organic`, `social`, `paid`, `referral`, `email` and `other`. Route values are exact page keys. Browser, device, country, user identifiers and customer-specific search terms are excluded from these selectors.

### What each group measures

Every criterion in a segment must hold for the same session. Entry and exit are the first and last route keys. A page criterion selects sessions containing that route. It retains the whole session's entrance, exit, assigned request hours, pageviews, duration and bounce. The page audience list for this selection contains only the requested page. A success before that page was reached cannot be attributed to the selected page.

Each matching visitor contributes once per segment per UTC day. Multiple sessions can count for the same visitor. A visitor returning via another source can appear in both groups. Only the session in which the goal occurred receives its conversion. Never sum groups, pages or hours to calculate unique visitors. The application retains bounded local counters, page membership sets and active-session markers until cleanup. It never keeps an ordered page history.

- `entries` and `exits` count sessions. `hours` counts assigned requests including reloads in UTC buckets `00` through `23`. `page_visitors` counts distinct estimated visitors per route.
- Each visible group needs at least five distinct visitors. Temporary counters group sessions by exactly which filters matched. They keep only the number of sessions for each combination, including sessions that matched none. The sender checks that each visible combination has at least five sessions from five distinct visitors. It also checks visitor overlap across filters and the unselected remainder of mutually exclusive segments. Unsafe overlaps can suppress the segment list.
- A page, entry or exit criterion must include its full matching count. A withheld entry, exit or hour bucket withholds that entire segment breakdown. Conversion and funnel checks also protect the people or sessions left outside each step. If a returning visitor converts in another session, some segment comparisons can remain unavailable. A missing value cannot establish a zero.
- These checks reduce disclosure risk. They cannot guarantee anonymity, especially when combining multiple reports, ordinary page totals and outside knowledge. Review the selected groups and the data available to recipients before deployment.
- Each route map is limited to 128 keys. The active-session and daily analysis counters each have a 64 KiB budget per visitor. More than 64 session membership combinations per visitor or 1,024 distinct membership combinations per day, incomplete counters, excess keys or an analysis block that takes the envelope above 2 MiB can withhold the entire optional block. The independent v3 totals remain available. The [v2 wire limit](#wire-contract-v2) still applies to the remaining report.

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

Choose a single schedule per sender database. A working Laravel scheduler must run every minute. Use a shared lock-capable cache across instances. On [Laravel Cloud](https://laravel.com/cloud/docs/scheduled-tasks), redeploy after schedule changes and verify `php artisan schedule:list`.

**Managed scheduling** · Set `AMYLA_INSIGHTS_SCHEDULE=true` to opt in. Production requires a valid project, driver and database schema. With capture and delivery enabled, the package schedules changed snapshots for each site every 15 minutes in UTC. With either switch off it schedules `insights:prune` every 15 minutes for v3 and at 02:15 UTC for legacy installations. Keeping the published measurement migration file retains the 15-minute cleanup cadence after switching back to a legacy schema. Rebuild cached configuration and confirm the registered tasks. Set the schedule option back to false to remove these tasks. Maintain daily cleanup while the database contains retained reports.

- The sender assigns each canonical site one stable start per UTC quarter-hour. The unsigned CRC32 of the project slug, a zero byte and the site name, modulo 900, selects a second. Adding another site preserves existing assignments. With the default `AMYLA_INSIGHTS_QUEUE=false`, sites in the same minute share one direct command. For example, an offset of 328 seconds selects minutes 05, 20, 35 and 50. A quiet site makes no HTTP request.
- Each regular run prioritizes today, with up to 16 reports for up to 12 active sites in that minute. Crowded minutes rotate sites across successive runs to leave room for older days. A separate `insights:dispatch retry` command checks the outbox every minute for up to four due failed reports. It skips new reports, active leases and blocked rows. This adds a local database check even when traffic is low. A missed run, many collisions or a backlog can increase delivery time.
- For second-level staggering, **optionally** set `AMYLA_INSIGHTS_QUEUE=true` with an asynchronous default Laravel queue supporting delayed jobs and an active worker. Avoid synchronous connections, SQS FIFO and failover targets without delayed jobs. The example above makes the job available at second 28. Queue congestion can delay execution. Use a shared cache for unique jobs, set the connection retry interval or visibility timeout above the 75-second job timeout, and provide the live credential to the worker. Check `insights:doctor` and worker health, rebuild the configuration cache and restart workers after changes.
- A queued job carries scope and timing information. It reads the latest counters on the worker, rechecks the switches and project, and acquires the lease immediately before sending. Each regular job sends at most two snapshots. Jobs that start 60 seconds or more after their planned second leave the report pending for a later run. This prevents a worker restart from replaying every missed slot at once. Transient delivery failures stay in the outbox for the scheduler. To resume direct delivery, turn the queue option off, refresh configuration and restart workers. Manual `insights:send` remains synchronous.
- Today's counts are provisional. A later revision replaces an earlier total, even across a UTC day boundary. A quiet site with no pending revision sends nothing. A missing day is different from a verified zero.
- Test cold starts, lock contention and timeouts. More frequent runs can prevent hibernation. Allow up to 30 seconds for each production HTTP request, including a five-second connect timeout. The sender verifies TLS and refuses redirects. The schedule is a target cadence. A sleeping receiver, backoff or a missed job can delay updates.

**Manual scheduling** · Leave `AMYLA_INSIGHTS_SCHEDULE=false` to manage tasks in your application. `insights:send --limit=10` accepts 1 to 20 reports per invocation. Add `--completed` to skip today. Allow room for all domains and delayed days. Each enabled production send also prunes expired rows. When sending is paused, schedule `insights:prune` every 15 minutes for v3 and daily for v1 or v2. Keep the more frequent cadence through the first cleanup after leaving v3.

Each report receives a two-minute lease and a consistent snapshot in a short database transaction. Delivery runs after commit. The command settles each result before claiming another report. Timeouts, unusable acknowledgements, 408, 429 and server errors defer the next attempt by a random 30–60 seconds at first. The window doubles up to 30–60 minutes. A valid `Retry-After` in seconds or HTTP date format sets a minimum, with additional jitter. The actual retry waits for the next eligible run. The normal retention deadline still applies. Monitor missed schedules, failed runs, pending revisions and counter warnings. A database outage can lose counts. The site response remains independent of delivery.

## Wire contract v3

POST the same daily envelope as v2 to `/api/v3/apps/{project}/analytics/daily` with integer `schema_version` set to 3, the same Bearer credential and the same 2 MiB limit. Devices are `desktop`, `mobile` or `other`. Tablet signals count under mobile. The mandatory `measurement` object accepts the following states.

| State | Meaning |
| --- | --- |
| `pending` | The day is still being measured. No additional keys. |
| `unavailable` | No reliable assignment or the private state was lost. No additional keys. |
| `suppressed` | The completed day had fewer than five estimated visitors. No additional keys. |
| `complete` | A closed UTC day with at least five estimated visitors. |

For a complete day, a valid measurement object can look like this.

```json
{
    "state": "complete",
    "visitors": 10,
    "tracked_views": 24,
    "pageviews": 21,
    "sessions": 15,
    "bounces": 9,
    "duration_seconds": 634,
    "browser_versions": {"chrome.142": 10},
    "conversions": {"contact.submitted": 5},
    "funnel": {"name": "contact.v1", "steps": [10, 5, 5]}
}
```

The example requires at least 24 total views, compatible browser totals and at least five `contact.submitted` events. Browser versions count assigned requests, conversions count distinct converted visitors, and funnel steps count sessions. Version and conversion maps are always objects, including `{}` when withheld. Each has at most 64 entries. The optional funnel contains two to eight nonincreasing counts. A disclosed group needs at least five visitors. Details are withheld when a subtraction would reveal a positive remainder below five. These safeguards apply to the additional measurement object. They do not suppress the ordinary v2 categories.

A complete measurement may additionally contain `analysis` with its `definition`, the four [breakdown maps](#what-each-group-measures) and a `segments` object. Each segment includes its `filters`, the six numeric measurement fields, `conversions`, the four maps and an optional `funnel`. Empty maps are JSON objects. Only the unfiltered measurement may report browser versions. The sender produces this block once at UTC closure. The source checkout includes a synthetic example in `tests/Fixtures/analysis-v3.json` generated from the configuration above.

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
- For `composer test:lab`, run an empty compatible v1, v2 and v3 receiver supporting session analysis and the v2 connection check on loopback port 8001 or specify `AMYLA_TEST_LAB_PORT`. Set `AMYLA_TEST_LAB_TOKEN` and optionally `AMYLA_TEST_LAB_PROJECT`, `AMYLA_TEST_LAB_SITE` and `AMYLA_TEST_LAB_SECOND_SITE`. Defaults are `example-site`, `example.org` and `example.com`. For the default project, configure the local Rust lab with `cargo run --locked -- insights:web-project example-site Example --sites example.org,example.com --pages home,contact` so it accepts the v1 fixture. This test writes synthetic reports.
- The production client is isolated from global HTTP middleware and events. In tests call `Http::preventStrayRequests()` before resolving the client and fake the bound `LiveHttp` instance separately.
