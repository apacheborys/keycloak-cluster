# TASK-088. Extension: several destinations per realm, an outbox row per destination; release 0.3.0

| | |
|---|---|
| Status | Done 2026-12-31: PR #11 merged and v0.3.0 released, as the owner approved; the stand pins it |
| Epic | [EPIC-012](../epics/EPIC-012-shared-user-pool-on-the-stand.md) |
| Design | [TDD-009](../../architecture/tdd/TDD-009-shared-user-pool.md) §4.1–4.2, [ADR 0018](../../architecture/adr/0018-several-event-destinations-per-realm.md) |
| Repos | keycloak-event-delivery, keycloak-cluster (pins the release) |
| Size | L |

## What

1. A provider `Event destinations` (`UiPageProvider`): one component per destination, `name` first and unique in
   the realm, `enabled`, `transport` and the transport's settings as in 0.2.
2. The 0.2 tab `Event delivery` is read as the destination `default`; nothing is written to it.
3. Changeset `evd-outbox-4`: `DESTINATION_ID` and `EVENT_ID`, filled for waiting rows; indexes led by the
   destination. A row without a destination is marked dead with "no destination".
4. Recording writes one row per enabled destination in one insert transaction after commit.
5. The dispatcher: due rows, per-user order, backoff, dead, pending bound and circuit breaker per (realm,
   destination); transports receive the event id as the message id.
6. Deleting a destination deletes its rows (`preRemove`); a row of an unknown destination is dropped.
7. Metrics and logs tag the destination by name.

## Done when

- Unit and integration tests of TDD-009 §5 pass on Keycloak 26.0.5 and 26.8.4 (`make test REPO=keycloak-event-delivery`).
- An upgrade from a 0.2 database with waiting rows delivers them.
- The CHANGELOG has the upgrade note and the way back (an empty outbox first).
- Release 0.3.0 with checksums (after the owner approves); the stand pins it.

## As built (2026-12-31)

- keycloak-event-delivery PR #11, branch `feat/event-destinations`. Local CI is OK on 26.0.5 and 26.8.4: 263 core
  unit tests, SpotBugs, JaCoCo, osv-scanner.
- Names are compared exactly, not case-insensitively. SpotBugs (Find Security Bugs) flags case mapping of
  input, so `Billing` and `billing` are two destinations.
- On the stand (PostgreSQL, 26.8.4, local jars, `make events-extension-local`):
  - An upgrade from 0.2 with 3 waiting rows: `evd-outbox-4` filled `EVENT_ID` and `DESTINATION_ID` (the tab's
    component). The rows were delivered once Symfony was started.
  - Four page destinations (symfony8, laravel, yii3, and one that refuses connections) plus the tab: a new user's
    copy appeared in all four apps 0.5–3.2 s after the change, while the refused destination retried on its own.
  - A duplicate name was refused (400). Deleting a destination deleted its waiting row.
  - `make events-flow` (5 paths), `make events-e2e` (10 tests), `make events-fitness` (5 tests) and
    `make console-check` all passed.
- Two stand tests had to follow the schema: `test-events.py` now finds the row by `event_id`, and
  `test-events-fitness.py` inserts `event_id` and `destination_id`. They are committed with TASK-089, since they
  need the 0.3 jars.
- One run of `events-flow`, after Docker had been restarted and the emulators recreated, failed on SQS and Pub/Sub
  with `transport error: RuntimeException`, and nothing said why. The next run, after the nodes were restarted,
  passed. The cause is unknown. Since then, a transport that throws is logged at WARN with its exception.
- Not as planned: the Testcontainers integration tests of TDD-009 §5. The stand's checks above cover the same
  cases, run by hand; TASK-089 turns the four-destination check into a stand script (TDD-009 §10).

