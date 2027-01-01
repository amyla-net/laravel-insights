# Releasing Laravel Insights

Composer derives versions from Git tags. Do not set a version in `composer.json`.

## Beta checks

1. Run `composer test:all` and the distribution comparison on both Laravel 12 and 13. Verify PHP 8.4 and 8.5 with SQLite, Redis, MySQL and PostgreSQL.
2. Install into clean Laravel 12 and 13 applications. Run `insights:install` twice, check for one copy of each migration, migrate, refresh cached configuration and run the offline doctor.
3. Exercise the connection check against a disposable loopback receiver. Confirm the outbox stays unchanged. Check upgrades with pending revisions and verify a single active schedule in each test application.
4. Review the changelog and install instructions against the actual release. Obtain approval for the exact tag and for each consumer switch separately.

## Before public access

1. Confirm publishing rights, the copyright notice, GitHub owner, repository URL and control of the `amyla` vendor on Packagist. Check ownership before asking anyone to install the package.
2. Review every reachable branch, tag, commit, author address, deleted file, workflow log, artifact, issue and review for credentials, personal data and internal details. Rotate any exposed credential. If earlier material should stay private, publish only the reviewed source tree in a fresh repository. A distribution archive omits tests and CI and cannot replace a full source snapshot.
3. Recheck the public tree and repository settings. Keep Actions read-only and use disposable test data. Review changes in the changelog and run CI for PHP 8.4 and 8.5, including the archive and Compose checks. Exercise the CLI and the published migrations in a fresh Laravel app.
4. For a release, replace the Unreleased heading with the version and date. Obtain approval for public access, the exact tagged commit and registration. Never publish from a working directory containing local configuration or credentials.

## First release

1. Make only the approved source available at the reviewed repository URL. Verify anonymous access. Create the approved annotated tag on a green commit.
2. Use [Packagist submission](https://packagist.org/packages/submit) with the reviewed public GitHub URL. Check that the default branch declares `amyla/laravel-insights` in `composer.json` before submitting. Verify the owner, license, source commit, distribution URL and version. Enable the GitHub integration for package updates.
3. In a clean Laravel 12 application with no custom repositories or GitHub credentials, require `amyla/laravel-insights:^0.1.0`. Check package discovery, migrations, configuration caching, `insights:status` and an opt-in count. Run a fresh locked install.
4. Update consumers to the verified release and check their lock diffs. Never move a published tag. Use a new version for corrections.
