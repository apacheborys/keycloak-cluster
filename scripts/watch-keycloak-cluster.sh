#!/usr/bin/env bash
set -euo pipefail

# Read-only HTTP monitoring. Containers are stopped/started manually by the user.
BASE_URL=${BASE_URL:-http://localhost:8080}
NODE1_URL=${NODE1_URL:-http://localhost:8081}
NODE2_URL=${NODE2_URL:-http://localhost:8082}
REALM=${REALM:-master}
INTERVAL=${INTERVAL:-1}
TIMEOUT=${TIMEOUT:-3}
CHECKS=${CHECKS:-0}

if [[ ${1:-} == --help ]]; then
    cat <<'HELP'
Usage: ./scripts/watch-keycloak-cluster.sh
Stop/start keycloak-1 or keycloak-2 in Docker while the script runs.
Ctrl+C prints a summary. No containers or application data are changed.

Environment: BASE_URL, NODE1_URL, NODE2_URL, REALM,
             INTERVAL=1 (seconds), TIMEOUT=3 (seconds), CHECKS=0 (unlimited).
Example: CHECKS=5 ./scripts/watch-keycloak-cluster.sh

Checks OIDC discovery and JWKS availability, not login/session replication.
Exit status: 0 if all load balancer checks passed, 1 if any failed, 2 on bad input.
HELP
    exit 0
fi

if [[ $# -ne 0 || ! $CHECKS =~ ^(0|[1-9][0-9]*)$ || ! $INTERVAL =~ ^[0-9]+([.][0-9]+)?$ || ! $TIMEOUT =~ ^[1-9][0-9]*$ ]]; then
    printf 'Invalid arguments/settings. Use --help.\n' >&2
    exit 2
fi
command -v curl >/dev/null || { printf 'curl is required.\n' >&2; exit 2; }

total=0
passed=0
failed=0
single_total=0
single_passed=0
streak=0
max_streak=0
discovery_path="/realms/${REALM}/.well-known/openid-configuration"
jwks_path="/realms/${REALM}/protocol/openid-connect/certs"

probe() {
    local metrics rc=0
    # No retries: every failed request remains visible in the counters.
    metrics=$(curl --silent --connect-timeout 1 --max-time "$TIMEOUT" \
        --output /dev/null --write-out '%{http_code} %{time_total}' "$1") || rc=$?
    printf '%s %s\n' "$metrics" "$rc"
}

summary() {
    printf '\nLoad balancer: checks=%d OK=%d FAIL=%d; longest failure streak=%d\n' \
        "$total" "$passed" "$failed" "$max_streak"
    printf 'With exactly one responding node: OK=%d / %d checks\n' "$single_passed" "$single_total"
    if (( single_total == 0 )); then
        printf 'Single-node availability has not been observed in this run.\n'
    fi
}

finish() {
    summary
    if (( failed > 0 )); then exit 1; fi
    exit 0
}
trap finish INT TERM

printf 'Monitoring %s (realm=%s). Stop either Keycloak node in Docker.\n' "$BASE_URL" "$REALM"
printf 'UP/DOWN = direct HTTP probes; each OK requires discovery + JWKS HTTP 200 through Nginx.\n'
printf 'This checks HTTP failover; login/session replication is outside this check. Ctrl+C = summary.\n\n'

while :; do
    read -r n1_http n1_time n1_rc < <(probe "${NODE1_URL%/}${discovery_path}")
    read -r n2_http n2_time n2_rc < <(probe "${NODE2_URL%/}${discovery_path}")
    read -r oidc_http oidc_time oidc_rc < <(probe "${BASE_URL%/}${discovery_path}")
    read -r jwks_http jwks_time jwks_rc < <(probe "${BASE_URL%/}${jwks_path}")

    n1=DOWN; n2=DOWN; alive=0; result=FAIL
    if [[ $n1_http == 200 && $n1_rc == 0 ]]; then n1=UP; alive=$((alive + 1)); fi
    if [[ $n2_http == 200 && $n2_rc == 0 ]]; then n2=UP; alive=$((alive + 1)); fi
    total=$((total + 1))
    if (( alive == 1 )); then single_total=$((single_total + 1)); fi

    if [[ $oidc_http == 200 && $oidc_rc == 0 && $jwks_http == 200 && $jwks_rc == 0 ]]; then
        result=OK
        passed=$((passed + 1))
        streak=0
        if (( alive == 1 )); then single_passed=$((single_passed + 1)); fi
    else
        failed=$((failed + 1))
        streak=$((streak + 1))
        if (( streak > max_streak )); then max_streak=$streak; fi
    fi

    printf '%s node1=%-4s node2=%-4s Nginx=%-4s OIDC=%s(%ss,rc=%s) JWKS=%s(%ss,rc=%s) OK=%d FAIL=%d\n' \
        "$(date '+%H:%M:%S')" "$n1" "$n2" "$result" \
        "$oidc_http" "$oidc_time" "$oidc_rc" "$jwks_http" "$jwks_time" "$jwks_rc" "$passed" "$failed"

    if (( CHECKS > 0 && total >= CHECKS )); then break; fi
    sleep "$INTERVAL" || true
done

finish
