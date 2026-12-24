# TDD-002. Signing-key cache: one set per realm, bounded refresh, stale on error

| | |
|---|---|
| Status | Accepted 2026-12-24 — implementation in progress |
| Epic | [EPIC-003](../../backlog/epics/EPIC-003-signing-key-cache-hardening.md) |
| Decisions | [0008](../adr/0008-signing-keys-cached-as-a-set-with-bounded-refresh.md), [0005](../adr/0005-release-identifier-requirement-change-as-0-2-0.md) (versioning), [0006](../adr/0006-prove-keycloak-semantics-with-e2e.md) (e2e) |
| Repos | `keycloak-php-client`, `symfony-keycloak-bundle`, `keycloak-cluster` |
| Author / date | Claude, 2026-12-24 |

## 1. Problem

Client 0.2.0 caches signing keys one `kid` at a time for 24 h, caches discovery for 24 h and has
no cache at all unless a pool is passed. A token with an unknown `kid` always causes a JWKS download.
When Keycloak is unreachable, every key whose entry has expired becomes unusable at once. A key is
selected by `kid` alone. A JWKS that contains any key without `use`, `alg`, `n` or `e` (an EC key,
for example) fails to parse as a whole, so one such key breaks verification for the whole realm.

## 2. Goals and non-goals

Goals, as ADR 0008 rules 1–7:
- one cached set per realm; fresh for a TTL; HTTP cache headers ignored;
- at most one refresh attempt per realm per refresh interval, whatever triggered it;
- the last good set is served for a bounded grace period when a refresh fails;
- discovery has its own TTL and is refetched early when the JWKS URI returns 404;
- strict key selection; keys built from `n`/`e`;
- a working cache without configuration in both the client and the bundle.

Non-goals (flashlight rule): PS/ES algorithms, push invalidation (step 4), the service-account
token cache, the realm-list cache. Those keep their current behavior.

## 3. Current state

```
KeycloakJwtVerificationService::verifyJwt()
 ├─ httpClient.getOpenIdConfiguration(realm)        cache 24 h, or none without a pool
 └─ httpClient.getJwk(realm, kid, jwksUri)
      ├─ cache hit by (baseUrl, realm, kid) → key    24 h
      └─ miss → GET jwks_uri → findByKid → store that key only
```

## 4. Target design

### 4.1 Client API (0.3.0)

New value object `ValueObject\SigningKeyCachePolicy` (final readonly), validated in the constructor:

| Field | Default | Allowed |
|-------|---------|---------|
| `jwksTtl` | 600 s | 60 – 86 400 |
| `refreshInterval` | 30 s | 1 – `jwksTtl` |
| `staleGrace` | 3 600 s | 0 – 86 400 (0 disables) |
| `discoveryTtl` | 3 600 s | 60 – 86 400 |

- `KeycloakClientConfig` gets an optional trailing `?SigningKeyCachePolicy $signingKeyCachePolicy`.
  `getSigningKeyCachePolicy()` returns the defaults when it is null.
- `KeycloakHttpClientFactory::create()` gets optional trailing `?LoggerInterface $logger` and
  `?ClockInterface $clock` (PSR-20, new dependency `psr/clock ^1.0`). When `$cache` is null, the
  signing-key cache uses an in-memory pool that lives as long as the client object.
- `KeycloakHttpClientInterface`:
  - `getJwk()` is **removed**;
  - new `findSigningKey(string $realm, string $kid, string $alg): ?JwkDto`, which applies rules 1–5;
  - `getJwks(string $realm, string $jwksUri)` becomes `getJwks(string $realm): JwksDto`, which returns the
    set the cache currently trusts and refreshes it by rules 1–3;
  - `getOpenIdConfiguration(string $realm, bool $allowToUseCache = true)` keeps its signature;
    its TTL comes from the policy.
- `OidcInteractionHttpClientInterface::getJwk()` is **removed** (the uncached layer has no use for it).
- `JwkDto`: `use` and `alg` become `?string` (RFC 7517 makes them optional); `toArray()` omits
  them when null.
- `JwksDto::fromArray()` skips entries that are not usable RSA keys (`kty` other than `RSA`, or
  missing `n` / `e`) instead of failing the whole set. A missing or non-list `keys` still fails.
  New `JwksDto::findSigningKey(string $kid, string $alg): ?JwkDto` implements rule 5.
- `KeycloakJwtVerificationService` rejects an unsupported `alg` before any lookup, so `none`, `HS*`
  or unknown algorithms never cause a network call. It builds the public key from `n`/`e`
  (SubjectPublicKeyInfo DER), not from `x5c`.

### 4.2 Cache entries

All keys carry `sha1(baseUrl . '|' . realm)` (rule 6).

| Key | Value | Pool expiry |
|-----|-------|-------------|
| `keycloak.jwks.<h>` | JSON `{"fetched_at": int, "jwks": {...}}` | `jwksTtl + staleGrace` |
| `keycloak.jwks_refresh.<h>` | int, time of the last refresh attempt | `refreshInterval` |
| `keycloak.openid_configuration.<h>` | discovery JSON | `discoveryTtl` |

Freshness is decided by `fetched_at` and the clock, not by pool expiry, so the same entry serves
both the fresh window and the grace window. A cached value that cannot be decoded counts as a miss.

### 4.3 Algorithm: `findSigningKey(realm, kid, alg)`

```
set = read(jwks)                       // null on miss
if set is fresh (now - fetched_at < jwksTtl):
    key = set.findSigningKey(kid, alg)
    if key: return key                                   // AC1: no HTTP call
    if not claimRefresh(): return null                   // unknown kid inside the interval (AC2)
    return refresh()?.findSigningKey(kid, alg)           // on failure: warn, keep the fresh set, null
// expired or missing
if claimRefresh():
    fresh = refresh()                                    // on failure: warn
    if fresh: return fresh.findSigningKey(kid, alg)
else:
    set = read(jwks)                                     // another process may have refreshed
    if set is fresh: return set.findSigningKey(kid, alg)
if set within grace (now - fetched_at < jwksTtl + staleGrace):
    return set.findSigningKey(kid, alg)                  // stale on error (AC4)
return null                                              // fail closed, warning logged
```

- `claimRefresh()` returns false when the refresh marker exists. Otherwise it writes the marker and
  returns true. PSR-6 has no compare-and-set, so concurrent processes may each refresh once per interval
  (accepted in ADR 0008).
- `refresh()` reads discovery (cached), GETs `jwks_uri`, stores the set with `fetched_at = now`. On a
  404 from `jwks_uri` it refetches discovery bypassing the cache and, if the URI changed, retries once.
  Network errors, non-2xx answers and malformed bodies are failures.
- A failure is logged at `warning` with realm, exception class and how long the set has been stale.
  Because refreshes are claimed per interval, warnings are rate-limited the same way.
- `getJwks(realm)` follows the same path without a `kid`. A fresh set is returned as is. When the
  set is expired, it refreshes if it can claim; otherwise it returns the set within grace or throws
  `KeycloakSigningKeysUnavailableException`.

### 4.4 Key selection (rule 5)

`JwksDto::findSigningKey(kid, alg)` returns the first key where:
- `kid` matches;
- `kty === 'RSA'` (guaranteed by parsing);
- `use` is null or `'sig'`;
- `alg` is null or equals the token's `alg`.

### 4.5 Bundle (0.3.0)

```yaml
keycloak_bridge:
    cache_pool: cache.app           # default; null = in-memory per process
    signing_keys:
        ttl: 600
        refresh_interval: 30
        stale_grace: 3600
        discovery_ttl: 3600
```

- The config node validates the same ranges as the policy, so errors appear at container build.
- `KeycloakClientConfig` gets a `SigningKeyCachePolicy` built from `signing_keys`. The factory gets
  `logger_service` and the clock (`clock` service when present, otherwise the system clock).
- A compiler pass handles the no-pool case. If the pool is the default `cache.app` and it is not
  defined, the pass falls back to no pool. When there is no pool, explicit `null` included, it writes
  a warning to the container build log. The message names the effect: under PHP-FPM, keys are cached
  for one request only.

### 4.6 Sequence after the change

```
verifyJwt(jwt)
 ├─ alg not RS256/384/512 → false (no HTTP)
 ├─ getOpenIdConfiguration(realm)                  discovery TTL 1 h
 └─ findSigningKey(realm, kid, alg)
      ├─ fresh set has key → key                   0 HTTP
      ├─ fresh set lacks key → ≤ 1 refresh / 30 s  realm-wide
      └─ expired → refresh, or stale ≤ 1 h on error, then fail closed
```

## 5. Test plan (test pyramid)

Unit (counting HTTP fake + mutable clock + in-memory pool), red first:
- warm cache: 0 fetches (AC1);
- 20 tokens with distinct unknown `kid`s within one interval: ≤ 1 JWKS fetch; after the interval
  one more is allowed (AC2);
- expiry: exactly 1 fetch; the new set is used;
- refresh fails within grace: verifies, 1 warning; repeated calls inside the interval: no extra
  fetch or warning; after grace: fails closed (AC4);
- staleGrace 0: fails closed right after expiry when the refresh fails;
- JWKS 404 → discovery refetched once, new URI used;
- cache keys differ by base URL and realm;
- undecodable cache value counts as a miss;
- selection: `enc` key, `alg` mismatch and non-RSA keys are never returned (AC5); keys without
  `use` / `alg` are accepted; a set with an EC key still parses;
- verification: unsupported `alg` makes no HTTP call; a key from `n`/`e` without `x5c` verifies;
- policy validation ranges.

E2E (client, provisioned mode only, because rotating keys needs an administrator; the library is
still called with the API client's credentials only): rotate the realm key and delete the old
provider. With a mutable clock, the old token verifies inside the TTL, is rejected after it, and a
new token verifies (AC3).

Bundle: default pool is `cache.app`; explicit pool; null pool logs a build warning; the
`signing_keys` ranges are validated; options reach the client config (AC6).

Stand: advanced suite green on 0.3 (AC7).

## 6. Fitness functions

| Function | Kind | Where |
|----------|------|-------|
| Fetch counts per scenario (§5 unit) | atomic, triggered | `scripts/ci-local.sh` |
| Rotation e2e | holistic, triggered | client e2e before release |
| JWT flows on the stand with default pool | holistic, triggered | stand advanced suite |

## 7. Rollout

1. Client: TASK-015…017 on one branch, one commit per task; TASK-018 adds the e2e and the CHANGELOG
   and releases 0.3.0.
2. Bundle: TASK-019 requires `^0.3`, releases 0.3.0.
3. Stand: TASK-020 moves to `^0.3` and runs the fresh-volume suite.

0.1 and 0.2 get no backport (owner decision 2026-12-24).

## 8. Risks

| Risk | Mitigation |
|------|------------|
| A shared pool lets another application plant keys | Docs: the pool must be private; keys are namespaced by base URL and realm |
| A clock jump makes a set look fresh for too long | Fresh window is computed from `fetched_at`; pool expiry still caps the entry at TTL + grace |
| Many FPM workers refresh at the same moment | Bounded by the marker; at most a few fetches per interval |
| BC break for direct users of `getJwk()` | CHANGELOG with replacement `findSigningKey()`; library has no users yet |

## 9. Open questions

None blocking. PS/ES support and push invalidation are tracked in the roadmap.
