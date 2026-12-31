# TASK-088. Extension: several destinations per realm, an outbox row per destination; release 0.3.0

| | |
|---|---|
| Status | In progress (TDD-009 accepted 2026-12-31) |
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
