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

-- The Symfony 8 app (ADR 0010); make demo-sf8 re-runs this script, so an older volume gets it too.
SELECT 'CREATE DATABASE "${POSTGRES_DB_SYM8:-symfony8}" OWNER "${POSTGRES_USER_SYM}"'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = '${POSTGRES_DB_SYM8:-symfony8}')\gexec

-- The Laravel app (TASK-073); make demo-laravel re-runs this script as well.
SELECT 'CREATE DATABASE "${POSTGRES_DB_LARAVEL:-laravel}" OWNER "${POSTGRES_USER_SYM}"'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = '${POSTGRES_DB_LARAVEL:-laravel}')\gexec

-- The Yii3 app (TASK-079); make demo-yii3 re-runs this script as well.
SELECT 'CREATE DATABASE "${POSTGRES_DB_YII3:-yii3}" OWNER "${POSTGRES_USER_SYM}"'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = '${POSTGRES_DB_YII3:-yii3}')\gexec
EOSQL
