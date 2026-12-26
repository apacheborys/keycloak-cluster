#!/usr/bin/env bash
# Idempotently prepares Keycloak for the demo flows (ADR 0009):
#   - the realm from KEYCLOAK_BRIDGE_CLIENT_REALM (default "demo"), created if missing; sslRequired=none
#     there and in master (plain HTTP on localhost)
#   - confidential client used by the Symfony bridge (service account + direct access grants)
#   - least privilege: the service account holds exactly the realm-management roles in SERVICE_ACCOUNT_ROLES,
#     never "admin" or "realm-admin"; a stand bootstrapped before ADR 0009 loses the old grant in master
#   - Keycloak 26.8+: the client gets the default client scope kc-admin-api (Admin API audience)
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

REALM=${KEYCLOAK_BRIDGE_CLIENT_REALM:-demo}
CLIENT_ID=${KEYCLOAK_BRIDGE_CLIENT_ID:?KEYCLOAK_BRIDGE_CLIENT_ID is required}
CLIENT_SECRET=${KEYCLOAK_BRIDGE_CLIENT_SECRET:?KEYCLOAK_BRIDGE_CLIENT_SECRET is required}
SERVICE=${KEYCLOAK_SERVICE:-keycloak-1}
SERVICE_ACCOUNT="service-account-$CLIENT_ID"

# What the bridge needs from the admin API of its realm (ADR 0009). Each "manage" role also grants the matching
# "view"/"query" rights. Overridable only to prove the list is minimal (TASK-025).
read -r -a SERVICE_ACCOUNT_ROLES <<<"${BOOTSTRAP_SERVICE_ACCOUNT_ROLES:-manage-users manage-clients manage-realm}"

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

if ! kcadm get "realms/$REALM" --fields realm >/dev/null 2>&1; then
  echo "Creating realm $REALM"
  kcadm create realms -s "realm=$REALM" -s enabled=true >/dev/null
fi
for realm in master "$REALM"; do
  echo "Realm $realm: sslRequired=none"
  kcadm update "realms/$realm" -s sslRequired=none
done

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

# Keycloak 26.8 accepts only Admin API tokens whose audience names the Admin API; the built-in client scope
# `kc-admin-api` adds it. Earlier versions have no such scope and need nothing.
admin_api_scope=$(kcadm get client-scopes -r "$REALM" --fields id,name --format csv --noquotes | tr -d '\r' \
  | awk -F, '$2 == "kc-admin-api" { print $1 }')
if [ -n "$admin_api_scope" ]; then
  client_uuid=$(kcadm get clients -r "$REALM" -q clientId="$CLIENT_ID" --fields id --format csv --noquotes | head -n1 | tr -d '\r')
  if ! kcadm get "clients/$client_uuid/default-client-scopes" -r "$REALM" --fields name --format csv --noquotes \
      | tr -d '\r' | grep -x kc-admin-api >/dev/null; then
    echo "Adding default client scope kc-admin-api to $CLIENT_ID (Admin API audience, Keycloak 26.8+)"
    kcadm update "clients/$client_uuid/default-client-scopes/$admin_api_scope" -r "$REALM" >/dev/null
  fi
fi

# Reconcile the service account's realm-management roles to exactly the list above.
assigned=$(kcadm get-roles -r "$REALM" --uusername "$SERVICE_ACCOUNT" --cclientid realm-management \
  --fields name --format csv --noquotes | tr -d '\r')
for role in $assigned; do
  if [[ " ${SERVICE_ACCOUNT_ROLES[*]} " != *" $role "* ]]; then
    echo "Removing realm-management role '$role' from $SERVICE_ACCOUNT"
    kcadm remove-roles -r "$REALM" --uusername "$SERVICE_ACCOUNT" --cclientid realm-management --rolename "$role"
  fi
done
echo "Granting realm-management roles to $SERVICE_ACCOUNT: ${SERVICE_ACCOUNT_ROLES[*]}"
role_args=()
for role in "${SERVICE_ACCOUNT_ROLES[@]}"; do role_args+=(--rolename "$role"); done
kcadm add-roles -r "$REALM" --uusername "$SERVICE_ACCOUNT" --cclientid realm-management "${role_args[@]}"

# A realm "admin" role (master has one) must not be held.
if kcadm get-roles -r "$REALM" --uusername "$SERVICE_ACCOUNT" --fields name --format csv --noquotes | tr -d '\r' | grep -x admin >/dev/null; then
  echo "Removing realm role 'admin' from $SERVICE_ACCOUNT in $REALM"
  kcadm remove-roles -r "$REALM" --uusername "$SERVICE_ACCOUNT" --rolename admin
fi

# Stands bootstrapped before ADR 0009 kept the client in master with server-wide "admin". The old client stays
# (it may hold an operator's settings); its grant does not.
if [ "$REALM" != master ] \
  && kcadm get-roles -r master --uusername "$SERVICE_ACCOUNT" --fields name --format csv --noquotes 2>/dev/null \
     | tr -d '\r' | grep -x admin >/dev/null; then
  echo "Removing server-wide role 'admin' from the old $SERVICE_ACCOUNT in master (ADR 0009)."
  echo "  The old client $CLIENT_ID in master is kept; delete it in the admin console if nothing uses it."
  kcadm remove-roles -r master --uusername "$SERVICE_ACCOUNT" --rolename admin
fi

# Compliance check (ADR 0009): no broad role, directly or through a composite.
effective=$(kcadm get-roles -r "$REALM" --uusername "$SERVICE_ACCOUNT" --effective --fields name --format csv --noquotes | tr -d '\r'
  kcadm get-roles -r "$REALM" --uusername "$SERVICE_ACCOUNT" --cclientid realm-management --effective --fields name --format csv --noquotes | tr -d '\r')
if grep -qxE 'admin|realm-admin' <<<"$effective"; then
  echo "error: $SERVICE_ACCOUNT still holds admin or realm-admin" >&2
  exit 1
fi

echo "Keycloak bootstrap done."
