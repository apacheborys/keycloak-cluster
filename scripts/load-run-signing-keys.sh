#!/usr/bin/env bash
# Load run for ADR 0008 Addendum 1 (TASK-020). Parallel PHP processes verify real tokens against the
# shared cache.app pool of the "loadrun" environment (ttl 60 s, refresh interval 5 s, discovery ttl 60 s),
# starting from an empty pool. Requests that reach Keycloak are counted in the nginx access log.
#
# Do not run scripts/watch-keycloak-cluster.sh at the same time: it requests JWKS and discovery too.
#
# Usage: ./scripts/load-run-signing-keys.sh [--warm] [workers=8] [duration=300]
#   --warm  fill the pool first, as the cache warmer does on deploy, instead of starting cold
set -euo pipefail
cd "$(dirname "$0")/.."

warm=0
if [[ "${1:-}" == "--warm" ]]; then warm=1; shift; fi
workers="${1:-8}"
duration="${2:-300}"
ttl=60
interval=5
console=(docker compose exec -T -e XDEBUG_MODE=off symfony php bin/console --env=loadrun)

"${console[@]}" cache:clear --no-warmup -q
"${console[@]}" cache:pool:clear cache.app -q
since="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
sleep 1
if (( warm )); then "${console[@]}" keycloak:signing-keys:refresh -q; fi

status=0
"${console[@]}" keycloak:signing-keys:load-run --workers="$workers" --duration="$duration" || status=$?

sleep 1
log="$(docker compose logs --no-log-prefix --since "$since" nginx)"
count() { grep -c "\"GET $1" <<<"$log" || true; }
times() { grep "\"GET $1" <<<"$log" | sed -E 's/.*\[[^:]+:([0-9:]+) .*/\1/'; }

jwks_path='/realms/[^/ ]*/protocol/openid-connect/certs'
discovery_path='/realms/[^/ ]*/.well-known/openid-configuration'
jwks="$(count "$jwks_path")"
discovery="$(count "$discovery_path")"

# The first fetch and the fetches less than one refresh interval after it are the start (cold or warm-up).
# Any later fetch less than one refresh interval after the previous one is a duplicate: two processes
# refreshed at once (the PSR-6 race, ADR 0008).
analyse() {
    times "$1" | awk -F: -v gap="$interval" '
        { t = $1 * 3600 + $2 * 60 + $3 }
        NR == 1 { first = t; start = 1; refreshes = 1; prev = t; next }
        t - first < gap { start++; prev = t; next }
        t - prev < gap { dup++ } t - prev >= gap { refreshes++ }
        { prev = t }
        END { printf "%d %d %d", start + 0, refreshes + 0, dup + 0 }'
}
read -r jwks_start jwks_refreshes jwks_dup <<<"$(analyse "$jwks_path")"
read -r disc_start disc_refreshes disc_dup <<<"$(analyse "$discovery_path")"

# Distinct fetches: the start plus one per refresh. Refresh ahead starts at 0.8 of the ttl, so about
# duration / (0.8 * ttl) refreshes.
budget=$(( duration * 10 / (ttl * 8) + 2 ))

echo
echo "Keycloak requests during ${duration} s with ${workers} workers (ttl ${ttl} s, warm start: ${warm}):"
printf '  %-10s total %3d | at start %d | distinct fetches %d (budget %d) | later duplicates %d\n' \
    JWKS "$jwks" "$jwks_start" "$jwks_refreshes" "$budget" "$jwks_dup" \
    discovery "$discovery" "$disc_start" "$disc_refreshes" "$budget" "$disc_dup"
echo "  JWKS fetch times:"; times "$jwks_path" | sed 's/^/    /'

if (( jwks_refreshes > budget || disc_refreshes > budget || jwks_dup > 0 || disc_dup > 0 )); then
    echo "FAIL: refreshes over budget or duplicate refreshes; revisit ADR 0008 option A (distributed lock)." >&2
    status=1
fi
exit "$status"
