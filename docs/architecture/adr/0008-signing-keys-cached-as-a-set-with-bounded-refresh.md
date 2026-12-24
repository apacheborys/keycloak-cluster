# 0008. Signing keys are cached as a set, with a short TTL and bounded refresh

## Status

Accepted (2026-12-24)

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

## Notes

- Author: Claude
- Created: 2026-12-24
- Approved by / date: Borys (owner), 2026-12-24
- Related: ADR 0005 (versioning), 0006 (e2e); EPIC-003; TDD-002; roadmap H1 / milestone M2
