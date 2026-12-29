# TASK-076. Client 0.9.0: PSR-16 caches

| | |
|---|---|
| Status | Done 2026-12-29: keycloak-php-client #58 merged by the owner; client 0.9.0 and core 0.1.1 released |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Design | [TDD-006](../../architecture/tdd/TDD-006-psr15-middleware-psr16-and-yii3.md) §4.2, §9 Q1 (accepted 2026-12-29) |
| Repos | `keycloak-php-client`; this stand (docs) |
| Size | S |

## Goal

Laravel and Yii3 apps can give the client their PSR-16 cache, with no `symfony/cache`. The same adapter serves
keycloak-bridge-core's two PSR-6 users.

## Done

- **`Cache\SimpleCachePool`** (public): a PSR-6 pool over a PSR-16 cache.
  - A cached `null` or `false` stays a hit: a miss is told apart by an object only the pool knows.
  - PSR-16 guarantees only keys of up to 64 characters without `{}()/\@:`. Longer keys, keys with those
    characters, empty keys and keys starting with `kc.` are stored as `kc.` + xxh128.
    - Stored as they are: the client's access-token, realm-list and JWKS keys (up to 62 characters).
    - Hashed: the discovery keys (70 and 78) and the core's keys (86 and 89).
  - The expiry becomes a TTL in whole seconds, rounded up. An expiry in the past deletes the key.
  - `saveDeferred()` writes at once.
  - `clear()` returns `false`, because it would empty the app's whole cache.
  - **A failing store** (found in the review): a read is a miss, a write or delete returns `false`. A warning is
    logged with the operation and the exception class, never the message, which can carry a connection string.
    This keeps the behaviour of symfony/cache's adapters, which the Laravel bridge uses today. Without it a
    Redis outage would turn token checks into errors.
- **`KeycloakHttpClientFactory`**: `create()`, `createClientCredentialsTokenProvider()` and
  `createEventStoreHttpClient()` take `CacheItemPoolInterface|CacheInterface|null`. A PSR-16 cache is wrapped, and
  `create()` passes its logger to the pool. This widens a parameter type, so no call changes.
- **Dependencies**: `psr/simple-cache ^3.0`.
- **Docs**: the CHANGELOG (Unreleased) and `docs/signing-key-cache.md` ("Choosing the cache pool").

## Checks

- **Tests.** `SimpleCachePoolTest` runs against `StrictArraySimpleCache`, a PSR-16 test cache that refuses keys
  PSR-16 does not guarantee and records each TTL. It covers:
  - hits, misses and falsy values;
  - the three expiry forms, clearing an expiry, and zero or past expiry;
  - plain and hashed keys;
  - deletes and `getItems()`;
  - deferred saves, the refused `clear()` and a foreign item;
  - a failing store, with and without a logger, checking that the message is not logged.

  A factory test reads the access token from a PSR-16 cache without an HTTP call.
- **Mutation testing.** The Infection filter includes the two new classes; covered MSI 97%, above the floor.
- **Local CI** (`make test REPO=keycloak-php-client`): PHP 8.4, 8.5 and 8.6 green, 944 tests.
- **Not run here.** No check against a real Laravel or Yii3 store. That comes with TASK-078 and TASK-079, and
  with the Laravel bridge 0.2.0 (TDD-006 §9 Q2).

## Five-role review (product-lifecycle-5-roles, 2026-12-29)

- **Prototyper.** The design was not new to the stand: `symfony/cache`'s `Psr16Adapter` has done this job in the
  Laravel bridge since 0.1.0. The pool keeps the parts the client uses.
- **Builder.**
  - The tests cover each PSR-6 path the client and the core call.
  - Found and fixed: a failing store threw through the pool, unlike `Psr16Adapter`. It now degrades and logs.
- **Sweeper.**
  - `SimpleCacheItem` repeats `InMemoryCacheItem`'s two expiry setters, about 15 lines. That is kept: a shared
    trait for two small internal classes would cost more to read than it saves.
  - No tags, no namespace option, no deferred queue.
- **Grower.** A Laravel or Yii3 app passes `Cache::store()` or its `CacheInterface` straight to the factory. The
  docs say which keys are hashed and why `clear()` is refused.
- **Maintainer.**
  - No breaking change: the parameter type only widens, and 0.9.0 is a minor with "no upgrade steps".
  - Logs carry no store messages.
  - The core's `^0.8` does not pull 0.9. Core 0.1.1 widens it to `^0.8 || ^0.9` after this release (TDD-006 §9
    Q2).

## Next

1. ~~The owner merges the client PR and approves the 0.9.0 release.~~ Done 2026-12-29.
2. ~~Core 0.1.1: `apacheborys/keycloak-php-client ^0.8 || ^0.9`.~~ Done 2026-12-29 (keycloak-bridge-core #2): the
   core's suite passes on client 0.9.0 and, with `--prefer-lowest`, on 0.8.0.
3. TASK-077: `keycloak-psr15-middleware` 0.1.0.
