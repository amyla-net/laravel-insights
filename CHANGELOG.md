# Changelog

## 0.1.0 - 2026-12-27

- Resolve the daily report store through Laravel's container. Default to the database independently of the cache store.
- Skip redundant insert attempts on existing PostgreSQL days and preserve SQLite write locking.
- Count eligible, named Laravel navigations and explicitly confirmed contacts in daily UTC aggregates.
- Configure the project, allowed sites, page categories, referrers, countries and HTTPS receiver per application.
- Partition the database outbox by environment and project. Support closed-day delivery, duplicate acknowledgements, review and expiration.
- Upgrade existing counters after checking ownership and preserve revision and retry state.
- Keep production credentials outside Laravel's configuration cache and send from the CLI only.
