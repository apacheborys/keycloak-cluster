# TASK-031. Client 0.3.1: a failed explicit refresh does not hold the interval

| | |
|---|---|
| Status | Done 2026-12-25 — client PR #36, release 0.3.1; stand on `^0.3.1` |
| Epic | EPIC-004 |
| Repo | keycloak-php-client, keycloak-cluster |
| Depends on | TASK-025 (found it), ADR 0008 Addendum 2 (accepted 2026-12-25) |
| Implements | ADR 0008 Addendum 2 |
| Size | S |

## What

`refreshSigningKeys()` (cron, the bundle's cache warmer) still throws on failure and keeps the stored entries.
The marker it writes on failure says `failed: true` but is dated one refresh interval back:
- waiting processes read the failure and stop at once (rule 9);
- `claim()` sees an expired attempt, so the next request may fetch.

A request-path failure is unchanged: it holds the interval, which is what bounds Keycloak load.

## Tests (red first)

- `testFailedWarmUpDoesNotBlockTheFirstRequestOnceKeycloakIsBack`: warm-up fails, Keycloak is back, a lookup
  5 s later verifies; no waiting; two JWKS calls in all. Red on 0.3.0 (the lookup returned null).
- `testFailedScheduledRefreshThrowsAndKeepsTheLastGoodSet` changed: after a failed cron run one request may
  fetch, and that request's attempt then holds the interval (3 calls, not 2). Red on 0.3.0.
- `testFailedExplicitRefreshStillStopsWaitingProcessesAtOnce`: the marker is still readable and says failed.

## Result

- Client 0.3.1 released. The stand requires `^0.3.1`.
- On the stand with the released 0.3.1: refresh with nginx stopped fails, nginx starts, the JWT flow passes at
  once (on 0.3.0 it got 401). `make demo` green, `make e2e` 46/46.

The stand The suite keeps refreshing the keys right after bootstrap: that is
the order a deploy should use anyway.
