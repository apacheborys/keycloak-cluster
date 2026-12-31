#!/usr/bin/env bash
# Each app's own client in the demo realm (TDD-009 §4.3, TASK-089): backend-symfony, backend-symfony8,
# backend-laravel and backend-yii3, made by bootstrap-keycloak.sh with the same service-account roles as the
# shared client. Keycloak then records, in each admin event, which app made the change.
#
# Reads KEYCLOAK_<APP>_CLIENT_ID and _SECRET from .env, with the compose defaults. Run from the repository root.
set -euo pipefail

cd "$(dirname "$0")/.."

# A key missing from .env (a stand older than TASK-089) gives the compose default.
env_value() {
  { grep -E "^$1=" .env || true; } | tail -n1 | cut -d= -f2- | sed -e 's/^["'\'']//' -e 's/["'\'']$//'
}

for app in symfony symfony8 laravel yii3; do
  key=$(echo "$app" | tr '[:lower:]' '[:upper:]')
  id=$(env_value "KEYCLOAK_${key}_CLIENT_ID")
  secret=$(env_value "KEYCLOAK_${key}_CLIENT_SECRET")
  echo "== client of the $app app"
  KEYCLOAK_BRIDGE_CLIENT_ID=${id:-backend-$app} \
    KEYCLOAK_BRIDGE_CLIENT_SECRET=${secret:-local-$app-secret-not-for-production} \
    ./scripts/bootstrap-keycloak.sh
done
