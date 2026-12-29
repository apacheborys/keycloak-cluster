# TASK-080. keycloak-bridge-core 0.2.0: the shared configuration and assembly

| | |
|---|---|
| Status | In review: keycloak-bridge-core #3 (unreleased; the merge and the 0.2.0 release need the owner's approval) |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Design | [TDD-006](../../architecture/tdd/TDD-006-psr15-middleware-psr16-and-yii3.md) §4.6, decision §9 Q6 (the owner, 2026-12-29, option A) |
| Repos | `keycloak-bridge-core`; this stand (docs) |
| Size | S |

## Goal

The Yii3 bridge (TASK-078), and the Laravel bridge from 0.2.0, take their configuration and services from the
core, so the about 470 framework-free lines of the Laravel bridge 0.1 are not copied.

## Done

- **`Config\BridgeConfig`**, from the Laravel bridge 0.1 without its Laravel keys (`cache_store`,
  `security.user`):
  - `fromArray($config, $prefix = 'keycloak')`, with the Laravel bridge's keys and defaults;
  - errors name the full key under the prefix;
  - `clientConfig()` and `catchUpClientConfig()` build the client's `KeycloakClientConfig`. The second throws a
    `LogicException` naming `<prefix>.events.catch_up.enabled` when the catch-up is off.
- **`Config\ConfigReader`** is public (it was internal in the Laravel bridge). It has a new method,
  `oneOf($key, $allowed, $default)`, for a bridge's own modes. The messages match the Laravel bridge's.
- **`Assembly\BridgeServices`**, built from the config, a PSR-18 client, PSR-17 factories, a PSR-6 pool or a
  PSR-16 cache (wrapped once in `SimpleCachePool`), an event sink, a logger, and two optional closures (the app's
  mapper by class, the property reader by user class).
  - It builds the client, its service and every core service on the first call and shares them.
  - `reconciler()` and `catchUp()` are built on each call, so the app can give its own iterator and cursor store.
  - Nothing calls Keycloak until a service is used.
- **Requirements**: the client is now `^0.9` (was `^0.8 || ^0.9`), with `psr/http-client`, `psr/http-factory`
  and `psr/simple-cache` added. That makes this a minor: 0.2.0. The Laravel bridge 0.1 keeps the core `^0.1`.
- **Docs**: the README section "A bridge in one object", and the CHANGELOG's Unreleased section.

## Checks

- **Tests.**
  - `BridgeConfigTest` takes the Laravel bridge's cases, plus the prefix, both client configs and `oneOf`.
  - `BridgeServicesTest` runs on a fake Keycloak, ported from the Laravel bridge, that signs real RS256 tokens. It
    checks:
    - each service is built once, and nothing calls Keycloak on build;
    - a real token is accepted;
    - a PSR-6 pool is used as given, and a PSR-16 cache is wrapped and deduplicates;
    - a wrong secret gets 401, the deduplication TTL is the configured one, and no secret is refused;
    - the mapper resolver is called once even when two user classes share a mapper, and a wrong mapper or a
      missing resolver is refused;
    - the property reader closure is used;
    - the catch-up is refused when off, and uses the app's cursor store when given one.
- **Local CI** (`make test REPO=keycloak-bridge-core`): PHP 8.4, 8.5 and 8.6 green, 235 tests, line coverage
  98.68%, covered MSI 95% (floor 94).
- **Not run here: a real Keycloak.** The Yii3 bridge (TASK-078) and the stand's `yii3` app (TASK-079) run it.

## Five-role review (product-lifecycle-5-roles, 2026-12-29)

- **Prototyper.** The API has one consumer so far, the Laravel bridge's code it came from. The Yii3 bridge is
  the second, next.
- **Builder.** The services are lazy and shared, and the errors name their keys. The tests go through the real
  JWT path. No blocking finding.
- **Sweeper.**
  - The null checks in `catchUpClientConfig()` only narrow types and are kept.
  - `FakeKeycloak` now exists in the core's tests and in the Laravel bridge's. Packages do not share test code,
    so this is accepted. Laravel 0.2.0 can drop its own config tests.
- **Grower.** The Yii3 bridge reduces to its container wiring, and all bridges give the same configuration
  errors.
- **Maintainer.**
  - The narrowed client constraint is a minor and is noted in the CHANGELOG.
  - No secret is logged.
  - The timeouts stay with the bridge's HTTP client.
  - Deferred: raising the core's Infection floor from 94 to 95.
