# 0008. Signing keys are cached as a set, with a short TTL and bounded refresh

## Status

Accepted (2026-12-24), including Addendum 1 (rules 8–10). Addendum 2 accepted 2026-12-25.

## Context

Every authenticated request verifies a JWT. The client needs the realm's signing keys (JWKS) and the
discovery document. How it caches them decides three things that pull in different directions:

- **Freshness:** after a key is rotated or removed in the realm, tokens signed with it should stop
  verifying quickly.
- **Load on Keycloak:** verification must not turn application traffic into Keycloak traffic, whatever
  the token header says.
- **Availability:** a short Keycloak outage should not become an authentication outage for every
  application that uses the bridge.

How it works today (client 0.2.0):
- One cache entry per key id (`kid`), with a fixed 24 h TTL. On a miss the whole JWKS is downloaded,
  but only the requested key is stored.
- The discovery document is cached for 24 h.
- In the bundle, `cache_pool` defaults to none, and then nothing is cached.
- A key is selected by `kid` alone. `use` and `alg` are not checked, and the key is built only from
  `x5c`.

Two facts checked on Keycloak 26.0.5 (2026-12-24):
- The JWKS endpoint answers `Cache-Control: no-cache`, and discovery answers `no-store`. Following
  the headers would mean caching nothing.
- A realm's JWKS also contains an encryption key (`use: enc`, `alg: RSA-OAEP`) next to the signing
  key.

The owner decided (2026-12-24) that `0.1` is not maintained, so this lands on `main` only.

## Alternatives

| Option | For | Against |
|--------|-----|---------|
| A. Keep per-kid entries, shorten the TTL | Smallest change | Each unknown `kid` still means a download; no protection for Keycloak; no outage tolerance |
| B. Follow HTTP cache headers | Standard behavior | Keycloak sends `no-cache` / `no-store`, so every request would go to Keycloak |
| C. **Cache the whole set per realm with a configured short TTL; refresh on an unknown `kid` at most once per interval; serve the last good set for a bounded time when a refresh fails** | Bounded load on Keycloak whatever the token says; rotation is picked up within the TTL; survives short outages | More moving parts (set entry, refresh marker, stale window); the TTLs need sensible defaults |
| D. Push: Keycloak notifies on rotation | Instant | Needs the event channel from step 4; still needs a cache underneath |

Bottom line: C. D can complement it after step 4.

## Decision

We will cache the JWKS **as one entry per realm**, and verification will follow these rules:

1. **TTL.** The set is fresh for a configured TTL (default 10 min, allowed 1 min – 24 h). HTTP cache
   headers are ignored, because Keycloak disables caching through them.
2. **Unknown `kid`.** If the fresh set has no key for the token's `kid`, the client refetches the set,
   but at most once per minimum refresh interval per realm (default 30 s). Inside the interval the
   token is rejected without a network call. The interval is tracked in the cache, so it holds
   across PHP processes; races between processes can only add a few fetches per interval.
3. **Stale on error.** If a refresh fails (network, 5xx, malformed answer), the last good set is
   used for a bounded grace period after it expires (default 1 h, configurable, 0 disables it). The
   failure is logged at warning level. Every refresh attempt, failed or not and whatever triggered
   it (expiry or an unknown `kid`), starts rule 2's interval. So during an outage the client retries,
   and logs, at most once per interval per realm, not once per request. After the grace period,
   verification fails closed.
4. **Discovery.** The discovery document gets its own TTL (default 1 h). It is refetched early when
   the JWKS URI it gave returns 404.
5. **Key selection.** The key must match the `kid`, have `kty` RSA, and have `use` `sig` when `use` is
   present. When the key carries `alg`, it must equal the token's `alg`. The key is built from `x5c`
   or from `n`/`e`. The accepted algorithms stay RS256/384/512. PS/ES support is a feature for a
   later step.
6. **Cache scope.** Cache keys include a hash of the base URL and the realm. The documentation
   states that the pool must be private to the application, because cached keys are trusted.
7. **Bundle.** `cache_pool` defaults to `cache.app` when it exists. Without a pool, the client keeps
   the set in memory. That helps only long-running workers (RoadRunner, Messenger consumers); under
   PHP-FPM it lasts one request. So the bundle warns at container build when no pool is configured.
   The TTL, refresh interval and grace period are bundle options.

The change ships as client 0.3.0 and bundle 0.3.0 (ADR 0005: behavior and configuration change on
`0.x`).

## Consequences

- Keycloak load from verification is bounded per realm and per refresh interval, whatever tokens
  arrive.
- A removed or rotated key stops verifying within the TTL (default 10 min instead of 24 h), unless
  Keycloak is unreachable. In that case the grace period applies on purpose: availability is
  chosen over freshness, for a bounded time.
- During the refresh interval a token signed with a key that was just added may be rejected. Keycloak
  publishes new keys before it uses them, so in practice this happens only for forged or broken
  tokens.
- Symfony applications get a shared cache by default. Without a pool, only long-running workers
  benefit from the in-memory fallback, and the bundle says so at build time.
- `KeycloakHttpClientInterface::getJwk()` / `getJwks()` change their semantics or their signature.
  This is a BC break, listed in the 0.3.0 CHANGELOG.

## Compliance

- Atomic, triggered (local CI): unit tests with a counting HTTP fake.
  - N tokens with distinct unknown `kid`s within one interval cause ≤ 1 JWKS fetch.
  - A fresh set causes 0 fetches.
  - Expiry causes exactly 1 fetch.
  - A failed refresh within the grace period verifies; after it, verification fails.
  - An `enc` key or an `alg` mismatch is never used for verification.
- Holistic, triggered (client e2e, before release): rotate the realm key and remove the old one.
  With a short TTL, a token signed with the old key is rejected after the TTL, and a new token
  verifies.
- Holistic, triggered (stand suite): the JWT flows stay green with the bundle's default pool.

## Addendum 1 (Accepted, 2026-12-24): stampede protection and scheduled refresh

### Context

The owner asked whether the cache prevents an avalanche of requests to Keycloak from many nodes at once.
Reading the implementation of rules 1–7 showed three gaps:
- PSR-6 has no atomic "set if absent". Every process that reads the pool before the first one writes the
  refresh marker refreshes too.
- All processes that share a pool see the same fetch time, so the set expires for all of them in the
  same second. The race above then repeats every TTL.
- With no usable set (cold start after a deploy or a cache clear, or past the grace period), processes
  that lose the claim find no keys and reject valid tokens until the winner has stored the set.

The owner also asked that refreshing can run from a scheduled command (cron), in any framework.

### Alternatives

| Option | For | Against |
|--------|-----|---------|
| A. Distributed lock (for example Symfony Lock on Redis) | Exactly one fetch | New dependency and infrastructure; still needs a waiting strategy |
| B. **Refresh ahead with jitter, a bounded wait when nothing is usable, and an explicit refresh call for schedulers** | No new dependencies; spreads refreshes over time; removes the cold-start 401s | Not exactly one fetch: rare coincidences remain |
| C. Scheduler only | Simple | Request path still needs protection when the scheduler is missing or late |

Bottom line: B. A stays possible later if load tests on the stand show that B is not enough.

### Decision

8. **Refresh ahead.** In the last part of the TTL (default 20 %, configurable 0–50 %, 0 disables it), each lookup
   triggers a refresh with a probability that rises linearly from 0 at the start of that window to 1 at the
   TTL. The refresh marker (rule 2) still admits one refresh per interval. Lookups that do not refresh keep
   using the fresh set, so refreshes spread out in time and no longer coincide at expiry. The same applies
   to the discovery document.
9. **Bounded wait when nothing is usable.** When a process finds no usable set or discovery document and
   another process holds the refresh marker, it polls the pool every 50 ms for up to the cold-start wait
   (default 1 s, configurable 0–5 s, never longer than the refresh interval, after which a stuck marker
   expires anyway), then gives up. Discovery and the key set are waited for separately, so a cold start
   costs a request at most twice the wait. A usable entry, even stale within grace, is never waited for. The marker records whether that refresh failed. If it
   did, waiting stops at once, so an outage does not block every request for the full wait.
10. **Scheduled refresh.** The client exposes `refreshSigningKeys(realm)`. It refetches discovery and the key
    set, stores both, starts the refresh interval, and throws when Keycloak cannot be reached. The last good
    set stays in the pool, and a failed call does not hold the interval (Addendum 2). Frameworks wrap it in a command (the bundle: `keycloak:signing-keys:refresh`). Run
    every TTL / 2 or more often, so request paths never see an expired set. This only helps when the
    command and the web processes share the pool. APCu does not share memory between CLI and PHP-FPM.

### Consequences

- At the steady state, Keycloak sees about one fetch per realm per TTL per shared pool; with a scheduler,
  one per run.
- A cold start costs at most the wait (default 1 s) for requests that lose the claim, instead of a 401.
- Two more policy values (refresh-ahead ratio, cold-start wait), and one new method on the client facade.

### Compliance

- Unit: refresh ahead happens only inside the window, keeps serving the fresh set, and on failure keeps
  the set; a waiting process picks up the set another process stored; waiting stops when the marker says
  the refresh failed; `refreshSigningKeys()` makes the request path see a fresh set and throws on failure
  without losing the last good set.
- Unit (simulated concurrency): many lookups across the refresh-ahead window cause one fetch per interval,
  and the shared set never reaches expiry (mutation-checked: fails with refresh ahead disabled).
- Holistic (stand, TASK-020): parallel workers against one shared pool; requests to the JWKS endpoint are
  counted. Unit tests run sequentially and cannot show a true race.

## Addendum 2 (Accepted 2026-12-25): a failed explicit refresh does not hold back requests

### Context

Rule 10 says that `refreshSigningKeys()` "starts the refresh interval", on failure too: it writes the refresh
marker with `failed: true`. Requests that find no usable set then may not fetch for `refresh_interval` (30 s by
default), and they fail closed.

The bundle calls `refreshSigningKeys()` from the cache warmer, and the warmer runs where Keycloak is often not
reachable yet: `composer install`, container start, deploy. The TASK-025 fresh clone showed it:
1. the warmer ran before Keycloak was up;
2. the first token verifications after bootstrap failed for 30 s.

The bundle docs promise the opposite: "If Keycloak cannot be reached, it logs a warning, and requests fetch the
keys themselves." So the warmer makes a cold start worse in exactly the case it exists for.

The interval protects Keycloak from many request processes at once. An explicit refresh is one caller (cron,
warm-up), so its failure is no stampede to guard against.

### Decision

A failed `refreshSigningKeys()` writes a marker that still reports `failed`, so waiting processes stop at once
(rule 9), but does not hold the interval: its time is set one interval back. The next request may claim the
refresh and fetch. Success is unchanged: the set is stored and requests make no call.

### Consequences

- The warmer and the cron command can no longer block request paths. After a failed warm-up, the first request
  fetches the keys (one fetch; further requests follow rules 2 and 9).
- A failing cron run while Keycloak is down adds at most one request-path attempt per interval. That is the
  same as without cron.
- Client 0.3.1 (patch: behaviour fix, no API change). Rule 10's wording, TDD-002 §4.3 and the test
  `testFailedScheduledRefreshThrowsAndKeepsTheLastGoodSet` change. A new red test covers the cold-start case:
  a failed explicit refresh, then Keycloak is back, and a request within the interval verifies.
- Until then the stand refreshes the keys right after bootstrap (`keycloak:signing-keys-refresh` is the
  second step of the advanced suite). That is the order a deploy should use anyway.

## Notes

- Author: Claude
- Created: 2026-12-24
- Approved by / date: Borys (owner), 2026-12-24 (rules 1–7); Addendum 1: Borys (owner), 2026-12-24
- Related: ADR 0005 (versioning), 0006 (e2e); EPIC-003; TDD-002; roadmap H1 / milestone M2
