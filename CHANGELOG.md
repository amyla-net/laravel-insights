# Changelog

## Unreleased

- Fix the project scope migration and rollback on MySQL, where schema changes commit the transaction implicitly. Applications keep their previously published migration files.
- Support Laravel 13 from 13.25 alongside Laravel 12 from 12.66. Test both with PHP 8.4 and 8.5.
- Guide migration publication with `insights:install` and verify local settings with `insights:doctor`. The explicit `--connect` option verifies project and site access without sending counters.
- Add optional background delivery on a stable second per site every 15 minutes. Share up to 16 requests per run across due sites and give missed sites priority next time. Retry pending work during regular runs and honor `Retry-After`. Scheduling stays off by default and requires no queue worker.
- Coordinate manual sends, scheduled delivery and connection checks through a shared cache with atomic locks. Limit each project to 20 requests per rolling minute.
- Batch up to 1,000 v4 events within 512 KiB including delivery diagnostics. Split rejected batches and report idle sites every six hours through the managed schedule. Upgrade the receiver first.
- Add opt-in v4 event delivery with distinct IDs, UTC timestamps, a durable outbox and explicit per-event acknowledgements. Existing configurations retain their daily report format.
- Record individual v4 gross payments and refunds in EUR cents for explicitly configured sites.

## 0.3.0 - 2026-12-29

- **Breaking change** · `AMYLA_INSIGHTS_ENABLED` opts into capture, including production. Delivery also requires `AMYLA_INSIGHTS_SEND_ENABLED`. Both default to false. [Disable both switches before upgrading](docs/operations.md#upgrading-to-03) and remove the obsolete live switch.
- Keep pending report inspection and scheduled cleanup available while capture or delivery is paused. Production still requires debug mode off. The runtime environment must match the configured environment.
- Block production capture and delivery with a stale `insights.live_enabled` key and explain how to clear it in `insights:status`.

## 0.2.0 - 2026-12-28

- Discover canonical sites, www aliases and Laravel route templates without per-route configuration.
- Preserve external referring hosts and trusted two-letter country codes in v2 daily totals.
- Resolve v2 countries from a trusted attribute, optional per-proxy headers or a locally supplied MMDB. Deployments can install a database explicitly with `vendor/bin/ip-lookup`. No provider data ships with the package.
- Count custom events on successful requests and in console workers.
- Support v2 delivery up to 2 MiB and retain the original v1 contract for existing configurations.
- Default the reviewed HTTPS pin to `https://insights.amyla.net`. Collection, live mode and sending remain off by default.

## 0.1.0 - 2026-12-27

- Resolve the daily report store through Laravel's container. Default to the database independently of the cache store.
- Skip redundant insert attempts on existing PostgreSQL days and preserve SQLite write locking.
- Count eligible, named Laravel navigations and explicitly confirmed contacts in daily UTC aggregates.
- Configure the project, allowed sites, page categories, referrers, countries and HTTPS receiver per application.
- Partition the database outbox by environment and project. Support closed-day delivery, duplicate acknowledgements, review and expiration.
- Upgrade existing counters after checking ownership and preserve revision and retry state.
- Keep production credentials outside Laravel's configuration cache and send from the CLI only.
