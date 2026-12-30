# TASK-081. The Laravel bridge on core 0.2; one line of versions

| | |
|---|---|
| Status | In review: laravel-keycloak-bridge #3 (0.2.0 proposed), symfony-keycloak-bundle #42 (0.7.1 proposed), this stand's branch `docs/task-081-laravel-on-core-02` |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Origin | Post-M7 audit C1 and C9 (roadmap review log, 2026-12-30); the owner accepted it on 2026-12-30, before M7 closes |
| Design | [TDD-006](../../architecture/tdd/TDD-006-psr15-middleware-psr16-and-yii3.md) §4.6, the core's shared assembly |
| Size | S |

## Goal

EPIC-009 criterion 3: no bridge repeats what the core covers. The audit found that laravel-keycloak-bridge 0.1.1
still had `BridgeConfig` and `ConfigReader`, which moved into core 0.2, and repeated the assembly that core 0.2's
`BridgeServices` does. The bundle and the Laravel bridge were also on client 0.8 and core 0.1, and the Yii3 bridge on
0.9 and 0.2.

## Done

- **laravel-keycloak-bridge 0.2** (#3):
  - `BridgeServices` builds the client, its service, the event handler, the webhook handler, the reconciler and
    the catch-up;
  - the guard's authenticator and the bootstrapper take the client interfaces from the container, so an app that
    rebinds one still reaches them, as before;
  - `Settings` reads the bridge's two keys (`security.user`, `cache_store`) with the core's `ConfigReader`, as the
    Yii3 bridge does;
  - the Laravel store goes to the core as PSR-16. `symfony/cache` and `psr/cache` are dropped;
  - every 0.1 container entry still resolves, and a test checks each one.

  `src/` loses 334 lines net: 142 added, 476 removed. The provider went from 413 lines to 311. The config tests of the
  core's keys now live only in the core.
- **symfony-keycloak-bundle 0.7.1** (#42): accepts core `^0.1 || ^0.2` and client `^0.8 || ^0.9`, with no code change.
  The quick start asks for a PSR-18 client with timeouts (audit C2).
- **The stand:**
  - all four apps run client 0.9.0 and core 0.2.0. The Symfony apps' composer.json require the client `^0.9`;
  - `check-one-copy.sh` lists no known copy.

## As built

- The stand's advanced suite found a regression that the bridge's tests had missed: the first 0.2 provider no
  longer registered `CallsignValuePrefixer`, which the stand's Laravel app injects. The entry is back, with a test
  over every 0.1 container entry.
- The cache keys change: SimpleCachePool stores plain keys, where symfony's Psr16Adapter used a `keycloak` namespace.
  After the upgrade the signing keys are fetched again once, and event deduplication starts empty. The CHANGELOG
  says so.

## Checks

- laravel-keycloak-bridge local CI passed on PHP 8.4, 8.5 and 8.6, on the final commit: 111 tests, line coverage
  96.86%, mutation code coverage 100%, covered MSI 97%.
- symfony-keycloak-bundle local CI passed on PHP 8.4, 8.5 and 8.6 with Symfony 7.4 and 8.2: 244 tests, on core
  0.2.0 and client 0.9.0. The same tests also pass on core 0.1.1 and client 0.8.0.
- The stand, with all apps on core 0.2.0:
  - `make suite`, `jwt-policy`, `legacy-hash`, `suite-sf8`, `suite-laravel` and `suite-yii3`;
  - `events-flow`, `events-flow-laravel` and `events-flow-yii3`;
  - `make lint`.

  The results are in the roadmap review log of 2026-12-30.
- **Temporary.** The stand takes the bundle and the Laravel bridge from their PR branches. They move to the releases
  before this is merged.

## Five-role review (product-lifecycle-5-roles, 2026-12-30)

- **Prototyper.** The two PR branches are temporary, and Next lists them. The outbox idea is recorded as Step 6
  and not designed yet.
- **Builder.** The 0.1 container entries keep resolving, with a test. The upgrade steps for the removed classes are
  in the CHANGELOG. Both lines of the bundle are tested.
- **Sweeper.** 334 lines and two dependencies (`symfony/cache`, `psr/cache`) leave the Laravel bridge. The core
  keeps the config tests of its own keys. The stand has one line of versions.
- **Grower.** A Symfony app can now take the same client and core as the other bridges, and the bundle's quick start
  shows the timeouts.
- **Maintainer.**
  - The cache keys change once (CHANGELOG).
  - The client's keys hold URLs, so SimpleCachePool hashes them (`kc.` + xxh128). The core's keys start with
    `keycloak_bridge.`. Neither can collide with an app's own keys in a shared Laravel store.
  - The admin token stays in the app's cache, as in 0.1.

## Next

1. The owner merges laravel-keycloak-bridge #3 and symfony-keycloak-bundle #42, and approves 0.2.0 and 0.7.1.
2. The stand moves to the releases, with new locks, and `docs/stack.md` shows one line of versions. `make demo`, `demo-laravel` and `demo-yii3` run on a fresh clone
   with empty volumes.
3. The owner decides whether to close EPIC-009 and M7.
