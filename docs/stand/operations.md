# Failover and load runs

## Observe failover when a Keycloak node is stopped

Start the full stack and wait until both Keycloak nodes are healthy:

```bash
docker compose up -d
docker compose ps
./scripts/watch-keycloak-cluster.sh
```

While the monitor runs, stop either `keycloak-1` or `keycloak-2` in Docker Desktop.
You can also use a second terminal:

```bash
docker compose stop keycloak-1
# Observe node1=DOWN, node2=UP, Nginx=OK in the monitor.
docker compose start keycloak-1
```

Repeat with `keycloak-2` after the first node has recovered. Keep Nginx and
PostgreSQL running. The monitor never stops or starts containers itself.
`UP`/`DOWN` means direct HTTP reachability, not Docker container status.
Each `Nginx=OK` requires HTTP 200 from both OIDC discovery and JWKS through
`localhost:8080`. Failures, curl exit codes (`rc`) and request times are shown
without client retries. Press Ctrl+C for totals, including checks observed
with exactly one responding node. Single-node success demonstrates HTTP
failover; it does not verify login, refresh tokens or session replication.

For a finite run: `CHECKS=5 ./scripts/watch-keycloak-cluster.sh`.
Use `--help` for URL, realm, interval and timeout settings. The script requires
Bash and curl; it reads no credentials and changes no application data.
It exits with code 1 if any load balancer check failed during the run.

## Signing-key load run

`./scripts/load-run-signing-keys.sh [--warm] [workers] [duration]` checks the signing-key cache of
client/bundle 0.3 under concurrency (ADR 0008 Addendum 1). Parallel PHP processes verify real tokens for
`duration` seconds (default 8 workers, 300 s). They use the `loadrun` environment: TTL 60 s, refresh interval
5 s, an empty pool at the start. With `--warm` the pool is filled first, as the cache warmer does on deploy.
The script then counts JWKS and discovery requests in the nginx log. It reports the fetches at the start,
the scheduled refreshes against a budget, and duplicate refreshes. It exits 1 if a valid token was not
accepted, if there were more refreshes than the budget, or if a later refresh was duplicated. Do not run the
cluster monitor at the same time.
