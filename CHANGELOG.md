# Changelog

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
