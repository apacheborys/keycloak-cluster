#!/bin/sh
# The stand console's read-only role and its column grants (console/grants.sql, TDD-008 §4.2), in every database
# the console reads. Run by `make console`; idempotent. Stand only.
set -eu
cd "$(dirname "$0")/.."
pw="${CONSOLE_DB_PASSWORD:-stand-console-not-for-production}"
user="$(sed -n 's/^POSTGRES_USER=//p' .env)"
for db in keycloak "$(sed -n 's/^POSTGRES_DB_SYM=//p' .env)" symfony8 laravel yii3; do
  if docker compose exec -T postgres psql -U "$user" -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname = '$db'" | grep -q 1; then
    docker compose exec -T postgres psql -q -v ON_ERROR_STOP=1 -v pw="$pw" -v db="$db" -U "$user" -d "$db" -f - < console/grants.sql
  fi
done
echo "stand_console: read-only grants applied."
