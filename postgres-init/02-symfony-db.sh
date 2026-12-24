#!/bin/bash
set -euo pipefail

# Runs automatically only on first init of the Postgres volume.
# Safe to re-run manually: docker compose exec postgres bash /docker-entrypoint-initdb.d/02-symfony-db.sh
# CREATE DATABASE cannot run inside a DO block/function, so it is emitted conditionally via \gexec.
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<-EOSQL
DO \$\$
BEGIN
   IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '${POSTGRES_USER_SYM}') THEN
      CREATE ROLE "${POSTGRES_USER_SYM}" LOGIN PASSWORD '${POSTGRES_PASSWORD_SYM}';
   END IF;
END
\$\$;

SELECT 'CREATE DATABASE "${POSTGRES_DB_SYM}" OWNER "${POSTGRES_USER_SYM}"'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = '${POSTGRES_DB_SYM}')\gexec
EOSQL
