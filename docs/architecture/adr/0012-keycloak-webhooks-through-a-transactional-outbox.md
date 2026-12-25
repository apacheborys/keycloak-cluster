# 0012. Keycloak sends webhooks through a transactional outbox, never from the request thread

## Status

Accepted

## Context

The owner wants a second Keycloak extension that sends user and admin events to an HTTP endpoint of the services,
so they can keep local user copies in step (roadmap step 4). The owner's hard constraint is that a slow or dead
endpoint must never slow down Keycloak, and so must never slow down a login. The calls must be non-blocking,
preferably through an outbox.

Keycloak calls an `EventListenerProvider` synchronously, on the request thread, for every user event (login,
update profile and so on) and every admin event. Anything slow in `onEvent` adds to the user's response time. An
HTTP call there is the classic way to let a broken consumer take down the identity provider.

## Alternatives

| Option | For | Against |
|--------|-----|---------|
| A. HTTP call in `onEvent` | Simplest | Blocks logins on the consumer's latency; rejected by the constraint |
| B. In-memory queue + async executor | No request-thread I/O | Events lost on restart or crash; unbounded queue → heap pressure; a dead endpoint means dropped events or memory growth |
| C. **Transactional outbox** in Keycloak's database + background dispatcher | Request thread does one `INSERT` in the transaction that already runs; survives restarts; at-least-once; a dead endpoint only grows a bounded table | Own table and Liquibase changelog; a cluster-aware dispatcher; more code than B |
| D. No extension: services poll the admin events API | Zero risk to Keycloak | Needs stored events with expiry; polling latency; user events are visible only if stored; every service polls |

## Decision

We will build option C, a separate extension (`keycloak-event-webhook`):

1. **Recording.** `onEvent` maps the event to a small payload and persists it as an outbox row through Keycloak's
   own `EntityManager`, so the row commits or rolls back with the change that caused it. No network I/O and no
   locks beyond the insert. Credentials and representations are never copied in; only ids and changed field names.
2. **Dispatching.** A background task, scheduled with Keycloak's `TimerProvider` and cluster-aware, claims a batch
   of due rows with a lease, so one node sends each row. It sends them with `java.net.http.HttpClient` with connect
   and read timeouts. Each request is signed:
   `X-Keycloak-Signature: t=<ts>,v1=<HMAC-SHA256(secret, ts.body)>`.
   - On failure: exponential backoff with jitter.
   - After N attempts the row goes to a dead-letter state, kept for inspection.
   - A delivered row is deleted. A retention job bounds the table by age and by row count. Hitting the bound drops
     the oldest rows and logs an ERROR; Keycloak keeps working.
3. **Isolation.** The dispatcher has its own small thread pool. A circuit breaker per endpoint stops sending to an
   endpoint that keeps failing, and probes it again later. Nothing in the request path waits for it.
4. **Delivery contract.** At-least-once delivery with a stable event id, and consumers deduplicate. Order holds per
   user only within a batch; the payload carries `occurredAt`. The PHP side ships a signature verifier, a parser
   into typed DTOs, and, in the bridges, a webhook route. A reconcile command closes any gap.
5. **Configuration.** The endpoint URL, the secret and the event filters are set per realm. Without configuration
   the listener records nothing.

## Consequences

- A dead endpoint cannot slow down Keycloak. It only delays delivery and grows a bounded table.
- The extension owns a table and a Liquibase changelog. Upgrades must keep the changelog compatible, and removing the
  extension leaves the table behind (documented).
- The second jar has the same quality gates as keycloak-legacy-hash (Spotless, SpotBugs, JaCoCo, enforcer,
  reproducible build), and tests on the oldest and the latest supported Keycloak.
- Webhook delivery is eventually consistent. Services that need the current truth still read the Admin API.

## Compliance

- **Fitness function, holistic, stand.** With the endpoint down, or answering after 30 s, login latency stays within
  the no-listener baseline plus a small margin. Events are delivered once the endpoint is back.
- **Unit and integration tests:**
  - `onEvent` performs no I/O apart from the insert, checked by a test double for the HTTP client;
  - the lease prevents double sending on two nodes;
  - the retention bound holds.

## Notes

- Author: Claude (for the owner)
- Created: 2026-12-25
- Approved by / date: Borys, 2026-12-25
- Related: roadmap step 4 (M6), EPIC-008; supersedes the "async bounded executor" in the step 4 plan.
- To verify in the spike before the TDD:
  - which events Keycloak fires outside a running transaction (for example some login errors), and how to
    record them;
  - the `TimerProvider` cluster behaviour on 26.0 and 26.8;
  - whether a JPA entity in an extension needs `keycloak-model-jpa` at compile time only.
- Last modified: 2026-12-25
