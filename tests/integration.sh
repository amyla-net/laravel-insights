#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

suite=${1:-}
case $suite in
    all) services=(redis mysql postgres) ;;
    redis|mysql|postgres) services=("$1") ;;
    *) echo "Usage: $0 all|redis|mysql|postgres" >&2; exit 2 ;;
esac
shift

php=${PHP_BINARY:-php}
# Keep the existing opt-in loopback PostgreSQL workflow for developers with a test server.
if [[ $suite == postgres && -n ${AMYLA_TEST_PG_PASSWORD:-} ]]; then
    export AMYLA_TEST_DB_DRIVER=pgsql AMYLA_TEST_DB_PORT=${AMYLA_TEST_PG_PORT:-5432}
    export AMYLA_TEST_PASSWORD=$AMYLA_TEST_PG_PASSWORD
    exec "$php" vendor/bin/phpunit "$@" tests/Integration/DatabaseTest.php
fi

# Give concurrent runs separate containers, credentials and ephemeral loopback ports.
AMYLA_TEST_PASSWORD=$("$php" -r 'echo bin2hex(random_bytes(16));')
export AMYLA_TEST_PASSWORD
compose=(docker compose --env-file /dev/null -f compose.test.yaml -p "insights-test-$$-$RANDOM")
trap '"${compose[@]}" down --volumes' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
"${compose[@]}" up --detach --wait --wait-timeout 120 "${services[@]}"

port() {
    local address
    address=$("${compose[@]}" port "$1" "$2")
    [[ $address =~ ^127\.0\.0\.1:([0-9]+)$ ]] || return 1
    echo "${BASH_REMATCH[1]}"
}

tests=(tests/Integration/DatabaseTest.php)
if [[ $suite == redis || $suite == all ]]; then
    AMYLA_TEST_REDIS_PORT=$(port redis 6379)
    export AMYLA_TEST_REDIS_PORT
    if [[ $suite == redis ]]; then
        AMYLA_TEST_DB_DRIVER=sqlite "$php" vendor/bin/phpunit "$@" tests/Integration/RedisTest.php
        exit
    fi
    tests+=(tests/Integration/RedisTest.php)
fi

if [[ $suite == mysql || $suite == all ]]; then
    echo "Running integration tests with MySQL"
    AMYLA_TEST_DB_PORT=$(port mysql 3306)
    export AMYLA_TEST_DB_PORT
    AMYLA_TEST_DB_DRIVER=mysql "$php" vendor/bin/phpunit "$@" "${tests[@]}"
fi
if [[ $suite == postgres || $suite == all ]]; then
    echo "Running integration tests with PostgreSQL"
    AMYLA_TEST_DB_PORT=$(port postgres 5432)
    export AMYLA_TEST_DB_PORT
    AMYLA_TEST_DB_DRIVER=pgsql "$php" vendor/bin/phpunit "$@" "${tests[@]}"
fi
