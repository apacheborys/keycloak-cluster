# TASK-082. Catch-up on a schedule: lock, status, recipes, the stand

| | |
|---|---|
| Status | Done 2026-12-30: keycloak-bridge-core 0.3.0 (#4), keycloak-psr15-middleware 0.1.3 (#4), laravel-keycloak-bridge 0.3.0 (#4), yii3-keycloak-bridge 0.2.0 (#2) and symfony-keycloak-bundle 0.8.0 (#43) released with the owner's approval; the stand on them (keycloak-cluster #89) |
| Epic | [EPIC-010](../epics/EPIC-010-catch-up-on-a-schedule.md) (milestone M8) |
| Origin | The owner, 2026-12-30 (roadmap Step 7) |
| Design | [TDD-007](../../architecture/tdd/TDD-007-catch-up-on-a-schedule.md) (Accepted) |
| Size | M |

## Goal

EPIC-010: catch-up runs unattended, at most once at a time per realm, and a dead schedule is noticed.

## Plan

1. keycloak-bridge-core 0.3: `JobLockInterface`, `JobStatusStoreInterface` and its cache store, both taken by
   `EventsCatchUp` and `EventsReconciler` through `BridgeServices`.
2. The bridges: the lock adapter, `keycloak:events:status`, the warning without a lock, the recipes in the README.
   Bundle 0.8.0, Laravel bridge 0.3.0, Yii3 bridge 0.2.0.
3. The stand: a background runner in each app, `scripts/test-catch-up-schedule.py`, `keycloak:events:status` in
   the parity check.
4. Local CI for each library, the stand's full regression, and a fresh clone with empty volumes.
5. Five-role review; then the owner approves the releases.

## Progress

- **Core 0.3.0** (draft PR keycloak-bridge-core#4): `JobLockInterface`, `JobLeaseInterface`, `JobStatus`,
  `JobStatusStoreInterface`, `CacheJobStatusStore`, `JobRunner`, `JobReport`, `BridgeServices::jobRunner()`,
  `events.lock_ttl`.
- **Laravel bridge 0.3.0** (draft PR laravel-keycloak-bridge#4): `LaravelJobLock` on the cache store's locks,
  `keycloak:events:status`, the `keycloak:check` warning, the scheduler recipe.
- **Yii3 bridge 0.2.0** (draft PR yii3-keycloak-bridge#2) on **middleware 0.1.3** (draft PR
  keycloak-psr15-middleware#4): `YiiMutexJobLock`, `keycloak:events:status`, the `keycloak:check` warning, the cron
  recipe.
- **Bundle 0.8.0** (draft PR symfony-keycloak-bundle#43): `SymfonyJobLock` on `lock.factory`,
  `keycloak:events:status`, `events.lock_ttl`, `events.status_store`, `events.status_pool`, the Scheduler and cron
  recipe. The 0.7 aliases, `DeprecatedServiceIdsPass`, `EventDispatcherSink` and the deprecated reason code are gone.
- **The stand:**
  - `symfony-scheduler`, `laravel-scheduler` and `yii3-scheduler` (profile `schedule`);
  - `make catch-up-schedule` and its `-laravel` and `-yii3` variants (`scripts/test-catch-up-schedule.py`);
  - `keycloak:events:flow --via=schedule`, `keycloak:events:hold-lock`, the parity entries for
    `keycloak:events:status`;
  - the stand's own status command renamed `keycloak:events:copies`.
- Until the releases, the bridges and the stand require the branches under the release versions
  (`dev-<branch> as 0.3.0`). Local CI ran with the same aliases in `.github/consumer`, reverted afterwards.

As built, and where it differs from the design: TDD-007 §11.

