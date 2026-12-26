# TASK-055. Spike: settle ADR 0012's open questions

| | |
|---|---|
| Status | Done 2026-12-26 — findings below; ADR 0013 accepted by the owner the same day |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md), first step of M6 |
| Repos | none (throwaway code, not kept) |
| Size | S |

## Setup

- **Throwaway extension.** It has:
  - a JPA entity with a Liquibase changelog;
  - an `EventListenerProvider` that persists one outbox row per event, logging whether a transaction is active
    and how long the insert takes;
  - a task scheduled with `TimerProvider` through `ClusterAwareScheduledTaskRunner`.
- **Builds.** Built against Keycloak 26.0.5 and 26.8.4 in `maven:3-eclipse-temurin-17`.
- **Cluster.** Each version ran its own throwaway two-node cluster with its own Postgres, separate from the stand,
  on loopback ports with test passwords:
  - 26.8.4 used the `jdbc-ping` stack;
  - 26.0.5 used the `tcp` stack;
  - in both, Infinispan reported a cluster view of 2.
- **Events driven.** Admin create, update, duplicate (409), invalid update (400), reset password and delete of a
  user. Password-grant login, wrong password, unknown user, refresh and logout. A temporary brute-force lockout.

## Answers

1. **Events outside a transaction: none seen.**
   - On both versions every event above reached `onEvent` inside an active transaction that was not marked
     rollback-only, and its row committed. That includes `LOGIN_ERROR` for a wrong password and for an unknown
     user.
   - On 26.0.5, `USER_DISABLED_BY_TEMPORARY_LOCKOUT` arrives on a background thread (`kc-bruteforce-*`), but in
     that thread's own active transaction. On 26.8.4 it arrives on the request thread.
   - Failed admin operations (409, 400) fire no event.
   - Admin events reach listeners even when the realm's `adminEventsEnabled` is false; the flag only controls
     storage. So the extension does not need Keycloak to store events.
   - Not covered: browser-flow events (`CODE_TO_TOKEN`, account-console `UPDATE_PROFILE`), `REGISTER`, and
     federation.
2. **`TimerProvider` in a cluster: mutual exclusion only.**
   - With a 3-second task the two nodes never ran at the same time, on either version.
   - There is no "once per interval across the cluster". On 26.8.4, with an instant task, both nodes ran in every
     10-second interval (21 runs in 100 s).
   - The runner's lock lasts only as long as the run, so a lease on the rows in the database is required, as
     ADR 0012 already says. Claiming due rows with `SELECT … FOR UPDATE SKIP LOCKED` (Hibernate lock timeout -2)
     is the candidate. Its support on every database Keycloak supports goes to the TDD.
3. **JPA entity: compile-time only.**
   - `keycloak-model-jpa` and `keycloak-services` in `provided` scope are enough, and the jar holds only its own
     classes.
   - Keycloak runs the extension's Liquibase changelog at start on both versions.
   - Keycloak warns at build time that `jpa-entity-provider` and `eventsListener` are internal SPIs that "may
     change without notice". The extension must test on the oldest and latest supported Keycloak; ADR 0012
     already requires this.

## New finding: a failing outbox insert breaks the user's request

- With the row in the same transaction (ADR 0012 rule 1), the insert reaches the database only at commit.
  `try`/`catch` in `onEvent` cannot catch the failure.
- Shown on 26.8.4 by shrinking a column so the insert fails:
  - a login answered 500;
  - an admin create answered 500, and the user was not created.
- Variant tried: the row is written after the main commit, in its own transaction, through `enlistAfterCompletion`
  and `KeycloakModelUtils.runJobInTransaction`.
  - With the same broken table, the login answered 200 and the user was created. The outbox failure was logged,
    nothing else.
  - A rolled-back change records nothing.
- Cost per event on the request thread: 30–90 µs in the same transaction, 2–3 ms in its own transaction.
- Trade-off: an event is lost if the node dies between the two commits. The reconcile command of ADR 0012 rule 4
  closes that gap.
- This changes ADR 0012 rule 1, so it became
  [ADR 0013](../../architecture/adr/0013-outbox-row-in-its-own-transaction-after-commit.md), accepted by the owner
  on 2026-12-26.

## Review (five roles)

- **Prototyper:** the three questions are answered with numbers from both versions. The code was thrown away, and
  nothing was committed to a library.
- **Builder:** the new finding changes a design rule, so it goes to an ADR rather than straight into the TDD.
- **Sweeper:** the spike's compose file and jar stay in the scratch directory.
- **Grower:** a service learns about changes within one dispatcher interval after commit; the latency is
  unchanged.
- **Maintainer:**
  - The spike ran on loopback ports only, with passwords used nowhere else, and did not touch the stand.
  - Its containers are removed. Their anonymous database volumes are left for the owner to delete.
  - Internal SPIs are the main upgrade risk, and the oldest/latest CI matrix covers it.
- **Review finding, fixed in ADR 0013:**
  - in its own transaction, a *locked* outbox table would still hold the request, because Postgres waits for
    locks forever by default;
  - ADR 0013 now asks for a short statement and lock timeout on that transaction, with a test.
- **Deferred to the TDD:** the browser-flow events; `SKIP LOCKED` on MySQL, MariaDB, MSSQL and Oracle; a node
  crash during dispatch.
