# TASK-083. Spike: what the stand keeps about its processes, and how to join it

| | |
|---|---|
| Status | Done 2026-12-30 — findings below; the design is ADR 0017 and TDD-008 (Proposed) |
| Epic | [EPIC-011](../epics/EPIC-011-stand-console.md), first step of M9 |
| Repos | none (read only; no code kept) |
| Size | S |

## Question

Can a console show the path of each Keycloak change to every app's copy from what the stand already keeps, without
changing the apps? If not, what is missing?

## Setup

`make events-flow` on the stand (Symfony app), then the containers' logs and the PostgreSQL tables read by hand.

## Findings

- **Logs hold little.** The Symfony dev server logs one line per request (`POST /keycloak/events 200`). Keycloak
  logs its start-up and warnings, not deliveries. `events-receiver` logs nothing. nginx logs each admin API call.
- **The tables hold the chain:**
  - `admin_event_entity` (database `keycloak`): each admin change, with id, time, operation and resource type
    (`USER`, `REALM_ROLE_MAPPING`, …);
  - `evd_outbox`: id, type, status, attempts, last error. A delivered row is deleted: after the run, only 137 `DEAD`
    rows from the failure tests were left;
  - `keycloak_received_events` in each app's database: event id, type, user, `received_count`;
  - `keycloak_user_copies`: the copy, `source` (the event type or `reconcile`) and `updated_at`.
- **One key joins them.** The admin event ids `1c642ad8…` (`DELETE USER`), `b6d20827…` (`ACTION USER`, the password)
  and `d9bc9e3b…` (`CREATE REALM_ROLE_MAPPING`) are the `event_id` of the app's `user.deleted`,
  `user.password_changed` and `user.roles_changed`.
- **All four apps** (databases `symfony`, `symfony8`, `laravel`, `yii3`) keep the same three tables.
- **Traces later.** Keycloak 26.8 lists `opentelemetry` among its installed features at start-up.
- **Roles.** The stand's `postgres-init` scripts run only on an empty volume, and these tables are created later,
  so a read-only role needs its own idempotent script (TDD-008 §4.2).

## Answer

Yes: the chain needs no change to the apps. The console reads five tables and Docker. The only gap is the time of
receipt in the apps, which the console observes when it polls.
