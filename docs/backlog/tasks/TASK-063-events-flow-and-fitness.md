# TASK-063. Stand: event flow into the Symfony app, and the fitness functions

| | |
|---|---|
| Status | Done 2026-12-27 — stand PR #64 merged |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) §4.10 and §6 (amended), [ADR 0015](../../architecture/adr/0015-catch-up-through-keycloak-stored-events.md), rollout step 7 |
| Repos | `keycloak-cluster` |
| Size | L |

## Scope

- **Apps** (`symfony/`, `symfony8/`, the same code): on client 0.8 and bundle 0.6, with `keycloak_bridge.events`
  on: the webhook route (firewall `security: false`), the catch-up with the reader client, the reconcile with
  `LocalUserCopyIds`, and a database cache pool `cache.keycloak_events` for handled ids and the cursor, so
  neither is lost on deploy.
  - `UserCopySynchronizer` listens to every event type and to the reconcile's events. It reads the user from
    Keycloak and stores what it finds in `keycloak_user_copies`, or marks it deleted. Every event is logged with
    a count in `keycloak_received_events`. Migration `Version20261227120000`.
  - `keycloak:events:flow --via=webhook|catch-up|reconcile`: creates a user, changes the first name, the email,
    a role and the password, deletes the user, and checks the copy and that each event arrived once.
- **Stand:**
  - `make events-bootstrap` (`scripts/bootstrap-events.py`): event storage in the demo realm, the reader client
    `events-reader` with only `view-events`, and delivery to `http://symfony:8000/keycloak/events`;
    `--delivery off` for the catch-up and reconcile runs.
  - `make events-flow` (`scripts/test-events-flow.py`): the three paths; delivery is on again at the end.
  - `make events-fitness` (`scripts/test-events-fitness.py`): fitness functions 1, 2, 4 and 5 of TDD-004 §6, and
    the throughput with one connection per event.
  - `scripts/eventstand.py`: the helpers the event scripts share (taken out of `test-events.py`). The stand
    receiver keeps each body for the payload check. The overlay's operator policy allows `symfony` and
    `symfony8`. `.env.example` has the demo secrets of the route and the reader client.

## Checks done

- `make events-flow`, twice in a row (the second time with a stored cursor): webhook, catch-up and reconcile OK.
  The webhook copy followed each change within 0.2–0.6 s. The first catch-up also met the webhook run's events
  again (6 duplicates, dropped); a third read dispatched nothing.
- `make events-fitness` on 26.8.4, both nodes:
  - latency, 500 logins and 200 admin updates per run, p50/p95 in ms: logins 27.0/36.8 (delivery off), 25.5/32.7
    (target down), 25.9/33.5 (target answering after 30 s); updates 9.8/17.1, 9.3/14.4, 9.7/15.9;
  - 20 users created while the target answered 503, both nodes stopped and started: all 20 `user.created`
    delivered, each with one event id, no dead rows;
  - 200 events recorded and delivered in 4.5 s (45/s), one connection per event (TASK-060's open question);
  - 681 envelopes: no email address, credential key or representation value;
  - 100 500 due rows in a paused realm: another realm's event delivered in 0.3 s (TASK-059's open question);
    housekeeping dropped the oldest down to 100 000 and logged the ERROR.
- `make events-e2e`: 8/8 after the helpers moved. `make suite` and `make suite-sf8`: green with events on.
  `make lint`: green.

## Moved

- **`truststore-paths` with a TLS receiver** (TASK-060): to TASK-064, which adds the second transport and its
  TLS endpoint override; the overlay then gets a TLS receiver.
- **A live `UPDATE_CREDENTIAL` with `credential_type=password`** (TASK-058): it needs a user changing the
  password in the account console (an application-initiated action in the browser); the admin reset is covered.
  Stays unit-tested; to the backlog of the post-M6 audit.
- **The SQS and Pub/Sub flow runs** with TASK-064 and TASK-065.

## Review (five roles)

- **Prototyper.** The stand app's copy is a plain DBAL projection, on purpose: it shows the listener pattern
  without ORM entities. Nothing temporary.
- **Builder.** The listener is order-insensitive and idempotent: it stores Keycloak's current state, and a 404
  marks the user deleted. The flow fails with the event list it saw and the one it expected. Found and fixed: the
  fitness user lacked a last name, so Keycloak refused its logins (profile not complete).
- **Sweeper.** The three event scripts share one helper module instead of three copies of the HTTP, compose and
  psql code.
- **Grower.** One command per path, readable output (how long each change took to arrive), and the fitness
  numbers printed for comparison.
- **Maintainer.** Demo secrets only, named "not-for-production"; nothing prints a secret. The fitness run stops
  and starts both Keycloak nodes and inserts 100 500 outbox rows, which it removes at the end; the docs say so.
  Residual: the app runs on PHP's built-in server, one request at a time, so webhook deliveries queue behind
  other requests; fine for the stand, not a production pattern.
