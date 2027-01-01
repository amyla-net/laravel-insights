# Releasing Laravel Insights

**Releases are paused.** Keep GitHub public and Packagist registered. Do not push new version tags or publish GitHub releases, including 0.x and prereleases. Leave v0.1.0, v0.2.0 and v0.3.0 intact. Composer derives versions from Git tags. Do not set a version in `composer.json`.

## During development

- Merge reviewed changes into `main`. Record changes under [Unreleased](CHANGELOG.md#unreleased), including breaking changes, migration steps and receiver compatibility.
- Amyla applications require `amyla/laravel-insights:dev-main` and commit their lockfiles. Review each new commit range and lockfile diff in an application PR. Test the upgrade and deploy with `composer install`.
- Approve each application rollout, collection and delivery separately. Keep Pirsch active through the comparison.

### Changes that need a matching receiver

Test both commits together before updating an application. Deploy and verify the compatible receiver first. Once the sender changes are on `main`, update the application's lockfile. No package release is required. Keep the receiver compatible until pending revisions have drained, including during rollback.

- [Per-site delivery (#7)](https://github.com/amyla-net/laravel-insights/pull/7) builds on #5 and #6. Check throttling, `Retry-After` and recovery with the receiver, including delayed jobs if enabled.
- [Payments and refunds (#8)](https://github.com/amyla-net/laravel-insights/pull/8) starts from v2. Test duplicate deliveries, partial refunds and days with zero amounts. When combining the branches, verify v2 and v3 validation, pending and closed days, and concurrent updates to the same daily report.

## When to reconsider a release

Record the projects, dates, tested commits and results internally. All of the following must hold before proposing another version.

- [ ] At least two distinct Amyla-owned applications have each used the package in production for at least 30 days. Multiple domains of one application count once.
- [ ] The parallel comparison with Pirsch has passed for at least 14 complete, comparable UTC days per comparison domain. Retiring Pirsch is a separate decision.
- [ ] The sender and receiver agree on the report format, acknowledgements and retries. No fundamental breaking changes are planned.
- [ ] Fresh installs, updates and migrations have been tested in practice, including preservation of pending reports.

Once these checks pass, decide whether to propose a further 0.x release or 1.0. Meeting the criteria does not authorize publication.

## Release checks

1. Run the package suite, distribution comparison and PostgreSQL integration on both Laravel 12 and 13. Verify PHP 8.4 and 8.5.
2. Install into clean Laravel 12 and 13 applications. Run `insights:install` twice, check for one copy of each migration, migrate, refresh cached configuration and run the offline doctor.
3. Exercise the connection check against a disposable loopback receiver. Confirm the outbox stays unchanged. Check upgrades with pending revisions and verify a single active schedule in each test application.
4. Review the changelog and install instructions against the actual release. Obtain approval for the exact tag and for each consumer switch separately.

## Before publication

1. Confirm publishing rights, the copyright notice, GitHub owner, repository URL and control of the `amyla` vendor on Packagist. Check ownership before asking anyone to install the package.
2. Review every reachable branch, tag, commit, author address, deleted file, workflow log, artifact, issue and review for credentials, personal data and internal details. Rotate any exposed credential. If earlier material should stay private, publish only the reviewed source tree in a fresh repository. A distribution archive omits tests and CI and cannot replace a full source snapshot.
3. Recheck the public tree and repository settings. Keep Actions read-only and use disposable test data. Review changes in the changelog and run CI for PHP 8.4 and 8.5, including the archive and PostgreSQL checks. Exercise the CLI and the published migrations in a fresh Laravel app.
4. Move the reviewed changes into a dated version section and keep an empty Unreleased section. Obtain approval for the exact tag and commit. Never publish from a working directory containing local configuration or credentials.

## After explicit approval

1. Verify anonymous access and create the approved annotated tag on the tested commit. Publish the release notes on GitHub.
2. Verify the owner, license, source commit, distribution URL and version in the [Packagist index](https://repo.packagist.org/p2/amyla/laravel-insights.json).
3. Install the exact approved version in clean applications on each supported Laravel major without custom repositories or GitHub credentials. Check package discovery, migrations, configuration caching, `insights:status` and an opt-in count. Run a fresh locked install.
4. Update consumers to the verified release and check their lock diffs. Never move a published tag. Use a new version for corrections.
