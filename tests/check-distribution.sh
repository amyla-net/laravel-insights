#!/usr/bin/env bash
set -euo pipefail

# Compare the actual exports with the intended tracked package files.
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cd "$(git rev-parse --show-toplevel)"
git archive --format=zip --output="$work/source.zip" HEAD
composer archive --format=zip --dir="$work" --file=package
mkdir "$work/source" "$work/package"
unzip -q "$work/source.zip" -d "$work/source"
unzip -q "$work/package.zip" -d "$work/package"
git ls-tree -r --name-only HEAD | grep -E '^(LICENSE|README\.md|CHANGELOG\.md|composer\.json|config/insights\.php|docs/operations\.md|database/migrations/[^/]+\.php|src/.+\.php)$' | LC_ALL=C sort > "$work/expected"
(cd "$work/source" && find . -type f -printf '%P\n' | LC_ALL=C sort) > "$work/actual"
diff -u "$work/expected" "$work/actual"
diff -ru "$work/source" "$work/package"
for file in LICENSE README.md CHANGELOG.md composer.json config/insights.php docs/operations.md src/InsightsServiceProvider.php; do
    test -s "$work/package/$file"
done
test -n "$(find "$work/package/database/migrations" -name '*.php' -print -quit)"
