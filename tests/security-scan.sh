#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

image=semgrep/semgrep:1.190.0@sha256:7addb2e70ff1a67e571b3b5ace219c6148b3cb0ba533008a6e1cf5d6ef164402
revision=58d30412abfcfc47500ad2c6ffd5915741b18916

# Fetch public rules separately so the scanner never needs network access.
rules=$(mktemp -d)
trap 'rm -rf "$rules"' EXIT
git init --quiet "$rules"
git -C "$rules" fetch --quiet --depth=1 https://github.com/semgrep/semgrep-rules.git "$revision"
git -C "$rules" checkout --quiet "$revision" -- php/lang/security php/laravel/security

targets=(src config database/migrations tests)
mounts=()
for path in "${targets[@]}"; do
    mounts+=(--mount "type=bind,src=$PWD/$path,dst=/src/$path,readonly")
done

docker run --rm --network none "${mounts[@]}" \
    --mount "type=bind,src=$rules/php,dst=/rules,readonly" \
    "$image" semgrep scan --oss-only --metrics=off --disable-version-check \
    --config /rules/lang/security --config /rules/laravel/security \
    --no-rewrite-rule-ids --error --strict --include '*.php' "${targets[@]}"
