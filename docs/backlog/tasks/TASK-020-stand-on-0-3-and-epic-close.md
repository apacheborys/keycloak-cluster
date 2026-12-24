# TASK-020. Stand on 0.3; epic review and close

| | |
|---|---|
| Status | Done 2026-12-24 |
| Epic | EPIC-003 |
| Repo | keycloak-cluster |
| Depends on | TASK-019 |
| Implements | EPIC-003 AC7 |
| Size | S |

## What

- Stand requires `^0.3`; fresh-volume run; advanced suite and client e2e green.
- Load run (ADR 0008 Addendum 1 compliance): parallel workers verifying tokens against one shared pool
  across several TTLs, cold start included; count requests to the JWKS and discovery endpoints (nginx or
  Keycloak access log). Expected: about one per realm per TTL and no 401 for valid tokens. If not, revisit
  option A (distributed lock).
- Five-role review of the epic; close EPIC-003; roadmap review log.

## Acceptance criteria

- AC7 evidence recorded in the epic.

## Tests

Stand advanced suite; client e2e.

## Result

- The stand requires client `^0.3.0` and bundle `^0.3.0`. The advanced suite runs `keycloak:signing-keys:refresh`.
- Fresh-volume run: a separate compose project, so the stand's data is untouched. Bootstrap, migrations,
  the warmer on `cache:clear` (key set in the pool), the advanced suite, and client e2e 46/46 are green.
- Load run (`scripts/load-run-signing-keys.sh`, `loadrun` env: ttl 60 s, interval 5 s, discovery ttl 60 s;
  separate PHP processes on the shared filesystem `cache.app`):

| Run | Verifications | Rejected / errors | Slowest, ms | JWKS requests | Discovery requests |
|---|---|---|---|---|---|
| cold, 8 workers, 300 s | 69 407 | 0 / 0 | 91 | 9: 3 in the first second, then one every 49 s | 9: 3 at start, then one every 49 s |
| cold, 8 workers, 180 s | 40 975 | 0 / 0 | 236 | 6: 3 at start, then 3 refreshes | 11: **8 at start**, then 3 refreshes |
| warm, 8 workers, 180 s | 41 170 | 0 / 0 | 138 | 4: warm-up, then 3 refreshes | 4 |

- Steady state, in all three runs: exactly one fetch per realm per refresh-ahead cycle (0.8 × ttl, 49 s) and no
  duplicate refresh. No valid token was rejected.
- Cold start: processes that start in the same millisecond hit the PSR-6 read-then-write race on the refresh
  marker. ADR 0008 calls this race rare; on a synchronised cold start it is not. Between 3 and **all 8**
  processes fetched (discovery, second run). The cost is bounded by the number of processes cold at the same
  instant and paid once. The first verifications took up to 236 ms; nobody got a 401.
- The cache warmer removes the cold start on deploy: in the warm run there is one fetch at the start.
- Limit of the measurement: one host, filesystem `cache.app`. Several hosts on Redis were not measured; the
  race is the same, with network latency widening the window.
- Recommendation: keep option A (distributed lock) deferred; production deploys run the warmer, and steady
  state is exact. A cheaper narrowing of the cold-start race is in the roadmap hardening backlog: write a
  unique marker, re-read it after a short random delay, and refresh only if it is still yours. It needs an
  ADR 0008 addendum and the owner's approval.

## Review (product-lifecycle-5-roles, via the skill)

See the roadmap review log, 2026-12-24 "TASK-020".
