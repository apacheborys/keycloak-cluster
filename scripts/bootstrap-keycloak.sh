#!/usr/bin/env bash
# Idempotently prepares a fresh Keycloak database for the demo flows:
#   - realm sslRequired=none (plain HTTP on localhost)
#   - confidential client used by the Symfony bridge (service account + direct access grants)
#   - realm "admin" role for the client's service account (user/role/user-profile management)
#
# Reads KEYCLOAK_BRIDGE_* and KC_BOOTSTRAP_ADMIN_* from .env. Run from the repository root:
#   ./scripts/bootstrap-keycloak.sh
set -euo pipefail

cd "$(dirname "$0")/.."

if [ ! -f .env ]; then
  echo "error: .env not found (copy .env.example first)" >&2
  exit 1
fi

# .env is a Docker Compose env file (values may contain unquoted spaces), so read keys instead of sourcing it.
env_value() {
  grep -E "^$1=" .env | tail -n1 | cut -d= -f2- | sed -e 's/^["'\'']//' -e 's/["'\'']$//'
}
KC_BOOTSTRAP_ADMIN_USERNAME=${KC_BOOTSTRAP_ADMIN_USERNAME:-$(env_value KC_BOOTSTRAP_ADMIN_USERNAME)}
KC_BOOTSTRAP_ADMIN_PASSWORD=${KC_BOOTSTRAP_ADMIN_PASSWORD:-$(env_value KC_BOOTSTRAP_ADMIN_PASSWORD)}
KEYCLOAK_BRIDGE_CLIENT_REALM=${KEYCLOAK_BRIDGE_CLIENT_REALM:-$(env_value KEYCLOAK_BRIDGE_CLIENT_REALM)}
KEYCLOAK_BRIDGE_CLIENT_ID=${KEYCLOAK_BRIDGE_CLIENT_ID:-$(env_value KEYCLOAK_BRIDGE_CLIENT_ID)}
KEYCLOAK_BRIDGE_CLIENT_SECRET=${KEYCLOAK_BRIDGE_CLIENT_SECRET:-$(env_value KEYCLOAK_BRIDGE_CLIENT_SECRET)}

REALM=${KEYCLOAK_BRIDGE_CLIENT_REALM:-master}
CLIENT_ID=${KEYCLOAK_BRIDGE_CLIENT_ID:?KEYCLOAK_BRIDGE_CLIENT_ID is required}
CLIENT_SECRET=${KEYCLOAK_BRIDGE_CLIENT_SECRET:?KEYCLOAK_BRIDGE_CLIENT_SECRET is required}
SERVICE=${KEYCLOAK_SERVICE:-keycloak-1}

if [ "$CLIENT_ID" = "your-client-id" ] || [ "$CLIENT_SECRET" = "your-client-secret" ]; then
  echo "error: set KEYCLOAK_BRIDGE_CLIENT_ID / KEYCLOAK_BRIDGE_CLIENT_SECRET in .env" >&2
  exit 1
fi

kcadm() {
  docker compose exec -T "$SERVICE" /opt/keycloak/bin/kcadm.sh "$@"
}

echo "Waiting for Keycloak ($SERVICE)..."
for _ in $(seq 1 60); do
  if kcadm config credentials --server http://localhost:8080 --realm master \
      --user "$KC_BOOTSTRAP_ADMIN_USERNAME" --password "$KC_BOOTSTRAP_ADMIN_PASSWORD" >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 3
done
[ "${ready:-0}" = 1 ] || { echo "error: Keycloak admin login failed" >&2; exit 1; }

echo "Realm $REALM: sslRequired=none"
kcadm update "realms/$REALM" -s sslRequired=none

existing=$(kcadm get clients -r "$REALM" -q clientId="$CLIENT_ID" --fields id --format csv --noquotes | head -n1 | tr -d '\r')

# Reconciled on every run: the client must exist, be enabled, use the configured secret and keep its service
# account. Flows are set on create only, so an operator's change to an existing client is never undone.
reconciled_fields=(
  -s enabled=true
  -s publicClient=false
  -s clientAuthenticatorType=client-secret
  -s "secret=$CLIENT_SECRET"
  -s serviceAccountsEnabled=true
)
initial_flow_fields=(
  -s directAccessGrantsEnabled=true
  -s standardFlowEnabled=false
)

if [ -z "$existing" ]; then
  echo "Creating client $CLIENT_ID"
  kcadm create clients -r "$REALM" -s "clientId=$CLIENT_ID" "${reconciled_fields[@]}" "${initial_flow_fields[@]}" >/dev/null
else
  echo "Updating client $CLIENT_ID ($existing): secret and service account; flows are left as they are"
  kcadm update "clients/$existing" -r "$REALM" "${reconciled_fields[@]}"
fi

echo "Granting realm role 'admin' to service-account-$CLIENT_ID"
kcadm add-roles -r "$REALM" --uusername "service-account-$CLIENT_ID" --rolename admin

echo "Keycloak bootstrap done."
