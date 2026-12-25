# TDD-002. Signing-key cache: one set per realm, bounded refresh, stale on error

| | |
|---|---|
| Status | Accepted 2026-12-24 — implementation in progress |
| Epic | [EPIC-003](../../backlog/epics/EPIC-003-signing-key-cache-hardening.md) |
| Decisions | [0008](../adr/0008-signing-keys-cached-as-a-set-with-bounded-refresh.md) incl. Addendum 1 (rules 8–10, accepted), [0005](../adr/0005-release-identifier-requirement-change-as-0-2-0.md) (versioning), [0006](../adr/0006-prove-keycloak-semantics-with-e2e.md) (e2e) |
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
| `refreshAheadRatio` | 0.2 | 0 – 0.5 (0 disables) |
| `coldStartWaitMs` | 1 000 ms | 0 – 5 000 (0 disables) |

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
    its TTL comes from the policy;
  - new `refreshSigningKeys(string $realm): JwksDto` (rule 10): refetches discovery and the key set,
    stores both, starts the refresh interval; throws on failure and leaves the last good set in place
    (0.3.1, ADR 0008 Addendum 2: a failure does not hold the interval).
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
| `keycloak.jwks_refresh.<h>` | JSON `{"at": int, "failed": bool}`, the last refresh attempt | `refreshInterval` |
| `keycloak.openid_configuration.<h>` | JSON `{"fetched_at": int, "configuration": {...}}` | `discoveryTtl + staleGrace` |
| `keycloak.openid_configuration_refresh.<h>` | as the key-set marker | `refreshInterval` |

Freshness is decided by `fetched_at` and the clock, not by pool expiry, so the same entry serves
both the fresh window and the grace window. A cached value that cannot be decoded counts as a miss.

### 4.3 Algorithm

The key set and the discovery document follow one algorithm, `obtain(kind, realm, insufficient)`.
`insufficient` is set only for key lookups: it reports that the set has no key for the token's `kid`
and `alg`.

```
entry = read(kind)                                       // null on miss or undecodable value
if entry is fresh (age < ttl):
    if insufficient(entry):                              // unknown kid
        return claim() ? refresh() ?? entry : entry      // ≤ 1 refresh per interval (AC2)
    if refreshAheadDue(age) and claim():                 // rule 8
        return refresh() ?? entry                        // failure keeps the fresh entry
    return entry                                         // AC1: no HTTP call
// expired or missing
if claim():
    fresh = refresh(); if fresh: return fresh
else:
    entry = waitForOther(entry)                          // rule 9
    if entry is fresh: return entry
return entry within grace ? entry : null                 // stale on error (AC4), then fail closed
```

- `refreshAheadDue(age)`: with `window = ttl × refreshAheadRatio` and `start = ttl − window`,
  false before `start`, otherwise `random() < (age − start) / window`.
- `claim()` returns false when the marker exists and is younger than the interval. Otherwise it writes
  `{"at": now, "failed": false}` and returns true. PSR-6 has no compare-and-set, so concurrent
  processes may each claim once; rule 8 makes such coincidences rare.
- `refresh()` fetches and stores the entry. On failure it sets `failed: true` in the marker, logs a
  warning with realm, exception class and age of the last good entry, and returns null. The key-set
  refresh reads discovery through `obtain` and handles a JWKS 404 by refetching discovery once,
  bypassing the cache, and retrying if the URI changed.
- `waitForOther(entry)`: if a usable entry exists (fresh or within grace), it returns it immediately.
  Otherwise it polls every 50 ms, up to `min(coldStartWaitMs, refreshInterval)`, until a usable entry
  appears or the marker says the refresh failed. Discovery and the key set wait separately (worst case
  twice the wait on a cold start).
- Results: `findSigningKey` returns null for no entry; `getJwks` throws
  `SigningKeysUnavailableException`; `getOpenIdConfiguration` rethrows the last fetch failure, or throws
  `SigningKeysUnavailableException` when it did not fetch.
- `refreshSigningKeys(realm)`: fetch discovery (bypass), write the key-set marker, fetch and store the set.
  The first failure propagates; stored entries are untouched. The marker it writes then says
  `failed: true` (waiting processes stop) with `at = now − refreshInterval`, so the next lookup may claim
  at once (0.3.1, ADR 0008 Addendum 2).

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
- Command `keycloak:signing-keys:refresh [--realm=...]` calls `refreshSigningKeys()` for every realm
  derived from `security.allowed_issuers` (or the given ones). It exits non-zero if any realm failed,
  so cron reports it.
- Cache warmer (owner's request, 2026-12-24): with `signing_keys.warm_up: true` (default), `cache:warmup` and
  `cache:clear` call `refreshSigningKeys()` for the same realms. The warmer is optional and never fails. Failures are
  logged, and requests then fetch the keys themselves. It is skipped with a warning when there is no pool.
- A compiler pass handles the no-pool case, and warns when the pool is APCu (not shared by the CLI and PHP-FPM). If the pool is the default `cache.app` and it is not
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
- refresh ahead: none before the window; inside it, driven by an injected random source; keeps the
  fresh set on failure; with 1 000 lookups across the window, one fetch per interval;
- wait: the loser picks up the set a "concurrent" winner stores while it waits (injected sleeper);
  stops at once when the marker says failed; stops after `coldStartWaitMs`;
- `refreshSigningKeys`: request path then sees a fresh set with 0 fetches; failure throws, keeps the
  last good set, and marks the marker failed without holding the interval: after a failed warm-up the
  first request within the interval fetches and verifies, without waiting (0.3.1);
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
