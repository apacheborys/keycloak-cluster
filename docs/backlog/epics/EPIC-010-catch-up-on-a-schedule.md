# EPIC-010. Catch-up on a schedule, in the background

| | |
|---|---|
| Status | Done — closed by the owner 2026-12-30 (milestone M8); criteria checked in the post-M8 audit (roadmap review log, 2026-12-30). Opened by the owner 2026-12-30; [TDD-007](../../architecture/tdd/TDD-007-catch-up-on-a-schedule.md) accepted 2026-12-30; TASK-082 done (the releases of 2026-12-30); post-M8 audit (#90) |
| Roadmap | Step 7 / milestone M8 |
| Decision | [ADR 0015](../../architecture/adr/0015-catch-up-through-keycloak-stored-events.md) (Accepted); [ADR 0016](../../architecture/adr/0016-shared-bridge-core-for-framework-adapters.md) (Accepted) |
| Design | [TDD-007](../../architecture/tdd/TDD-007-catch-up-on-a-schedule.md) (Accepted) |
| Repos | `keycloak-bridge-core`, `symfony-keycloak-bundle`, `laravel-keycloak-bridge`, `yii3-keycloak-bridge`, keycloak-cluster |

## Goal

The owner's request of 2026-12-30: a job in the background, for example every 10 minutes, takes every event since
its previous run, and applies what push missed through the same handlers as the webhook. It must be safe to run on
several hosts, and its failure must be visible.

## Scope

In:
- a lock against overlapping runs, in the core, with an adapter in each bridge;
- the last run of catch-up and reconcile, and a status command that exits non-zero for monitoring;
- schedule recipes for Symfony, Laravel and Yii3, the reconcile on a slower schedule;
- the stand runs catch-up in the background in every app, and a check proves it.

Out:
- a scheduler of our own;
- Keycloak 26.0, which has no events API (ADR 0015): there only the scheduled reconcile helps;
- the outbox for the app's writes to Keycloak (roadmap Step 6, deferred).

## Acceptance criteria (draft)

1. On the stand, with push off, changes made in Keycloak reach each app's local copy through the scheduled run,
   each exactly once.
2. Two runs started at once: one dispatches, the other reports a run in progress and exits 0.
3. The status command exits 0 while runs succeed, and 1 once none has succeeded within `--max-age`.
4. The lock, the status and the run logic live only in the core (`check-one-copy.sh`).

## Tasks

| Task | What | Status |
|---|---|---|
| [TASK-082](../tasks/TASK-082-catch-up-on-a-schedule.md) | TDD-007: the core, the three bridges, the stand | Done |
