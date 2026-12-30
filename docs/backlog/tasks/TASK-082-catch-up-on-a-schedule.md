# TASK-082. Catch-up on a schedule: lock, status, recipes, the stand

| | |
|---|---|
| Status | Planned: waits for the owner's decision on TDD-007 |
| Epic | [EPIC-010](../epics/EPIC-010-catch-up-on-a-schedule.md) (milestone M8) |
| Origin | The owner, 2026-12-30 (roadmap Step 7) |
| Design | [TDD-007](../../architecture/tdd/TDD-007-catch-up-on-a-schedule.md) (Proposed) |
| Size | M |

## Goal

EPIC-010: catch-up runs unattended, at most once at a time per realm, and a dead schedule is noticed.

## Plan (after TDD-007 is accepted)

1. keycloak-bridge-core 0.3: `JobLockInterface`, `JobStatusStoreInterface` and its cache store, both taken by
   `EventsCatchUp` and `EventsReconciler` through `BridgeServices`.
2. The bridges: the lock adapter, `keycloak:events:status`, the warning without a lock, the recipes in the README.
   Bundle 0.8.0, Laravel bridge 0.3.0, Yii3 bridge 0.2.0.
3. The stand: a background runner in each app, `scripts/test-catch-up-schedule.py`, `keycloak:events:status` in
   the parity check.
4. Local CI for each library, the stand's full regression, and a fresh clone with empty volumes.
5. Five-role review; then the owner approves the releases.
