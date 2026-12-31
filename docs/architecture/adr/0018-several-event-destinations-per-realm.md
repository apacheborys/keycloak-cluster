# 0018. Several event destinations per realm, each with its own outbox rows

## Status

Accepted by the owner on 2026-12-31, option A, with the recommendations of TDD-009 §9 (proposed the same day, after the TASK-087 spike). The owner asked on 2026-12-31 for every app on the stand to be told
of each change; this answers the "several destinations per realm later" left open by ADR 0014. The design is
[TDD-009](../tdd/TDD-009-shared-user-pool.md) (Accepted).

## Context

- keycloak-event-delivery 0.2 sends a realm's events to one destination: one transport (http, aws-sqs or
  gcp-pubsub) set in a realm tab (ADR 0014). The tab is one component, and a second one is refused.
- In production several services share one realm. Each must learn of every change to the users it copies. With
  one destination only one service gets push; the others rely on their catch-up (TDD-007), minutes late, or on a
  relay the operator has to build and run.
- The stand shows the same gap: the realm pushes to the Symfony app; Symfony 8, Laravel and Yii3 never receive a
  push (EPIC-012).
- The outbox (TDD-004, ADR 0012, ADR 0013) keeps one row per event, whose id is the event id. The dispatcher
  keeps each user's order, retries with backoff, marks a row dead, bounds the pending rows and opens a circuit
  breaker, all per realm.
- The spike (TASK-087) showed that Keycloak 26.0 and 26.8 hold a list of components of one provider per realm,
  validate each, mask its secrets, and show the list as a page of the admin console (`UiPageProvider`), with no
  custom UI.

## Options

**A. One outbox row per destination, written when the event is recorded.** The listener writes one row for each
enabled destination, together, after the change commits (ADR 0013). Each row is delivered, retried, ordered and marked dead on its own.
- For: one destination down or slow never delays another; the dispatcher's logic stays per row, only keyed by
  destination too; an operator sees per destination what waits or died.
- Against: N rows per event (a migration of 100,000 users to 4 apps writes 400,000 rows; each delivered row is
  deleted at once); a destination added later does not receive the events recorded before it (its app catches up).

**B. One row per event, and a delivery state per destination in a second table.**
- For: the payload is stored once.
- Against: every query of the dispatcher joins two tables; a row can only be deleted when all destinations are
  done; ordering, backoff and the bound become per (row, destination) anyway. More code for a saving the outbox
  does not need, since delivered rows are deleted.

**C. One destination that sends to several addresses.**
- For: no change to the outbox.
- Against: one slow app holds up the others; a failure at one address re-sends to all; one transport for all.

**D. No change: the other apps rely on their catch-up, or on a relay the operator runs.**
- For: no work in the extension.
- Against: not real time for any app but one; a relay is one more service to secure and run; the stand would show a
  set-up that production should not copy.

## Decision

**Option A.** A realm has a list of destinations, each a component with a name, a transport and that transport's
settings, managed on an admin console page "Event destinations" or over the Admin REST API. Recording writes one
outbox row per enabled destination; the dispatcher delivers, orders, retries, bounds and breaks per destination.
The envelope, its id (the event id) and the signature do not change, so the apps' de-duplication works as before.

The settings of 0.2 carry over without action from the operator (TDD-009 §4.1: the old tab is read as the destination
`default`, chosen by the owner in TDD-009 §9 Q1).

## Consequences

- The extension's 0.3.0 changes its outbox table (a new changeset; released changesets are never edited) and its
  settings model. TDD-009 §7 gives the upgrade and the way back.
- Every metric and log line that names a realm also names the destination.
- Each app receives the changes it made itself. The apps already treat an event as a fact and write the copy
  idempotently, so this is a no-op write, which the console shows as such.
- Writing N rows per event multiplies the recording cost by N. The insert has a short timeout and runs after commit
  (ADR 0013), so a slow insert never fails the user's request.
- ADR 0014 stays: its transports and their settings are reused per destination.
