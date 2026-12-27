#!/usr/bin/env bash
# Creates a throwaway database, starts the API, runs the tests, cleans up.
# Needs a PostgreSQL user allowed to create databases (see README).
set -euo pipefail
cd "$(dirname "$0")/.."
export PGHOST="${PGHOST:-127.0.0.1}" PGPORT="${PGPORT:-5432}"
export DB_USER="${DB_USER:-school}" DB_PASSWORD="${DB_PASSWORD:-school}"
export PGPASSWORD="$DB_PASSWORD"
name="school_test_$$"
export DB_DSN="pgsql:host=$PGHOST;port=$PGPORT;dbname=$name"
export API_KEYS="tester:test-key" API_KEY="test-key" BASE_URL="http://127.0.0.1:${TEST_PORT:-8765}"

createdb -U "$DB_USER" "$name"
server=""
trap 'if [ -n "$server" ]; then kill -- -"$server" 2>/dev/null || true; fi; sleep 0.5; dropdb -U "$DB_USER" --force "$name"' EXIT
php bin/migrate.php
PHP_CLI_SERVER_WORKERS=6 setsid php -S "${BASE_URL#http://}" public/index.php >/tmp/school-test-server.log 2>&1 &
server=$!
sleep 1
php tests/run.php