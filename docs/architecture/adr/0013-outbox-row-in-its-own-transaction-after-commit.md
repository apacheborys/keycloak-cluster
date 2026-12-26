# 0013. The outbox row is written after the change commits, in its own transaction

## Status

Proposed (amends rule 1 of ADR 0012)

## Context

- ADR 0012 rule 1 writes the outbox row in the transaction that already runs, so it commits or rolls back with the
  change that caused it.
- The M6 spike (TASK-055) showed what this costs on Keycloak 26.8.4. The row reaches the database only at commit,
  so if its insert fails, the commit fails:
  - a login answered 500;
  - an admin user creation answered 500 and was rolled back.
- `try`/`catch` in `onEvent` cannot prevent this.
- The owner's hard constraint for the webhook extension is that it must never slow down or break Keycloak.

## Alternatives

| Option | For | Against |
|--------|-----|---------|
| A. Same transaction (ADR 0012 rule 1) | Atomic: no committed change without its row; 30–90 µs per event | Any insert failure (our bug, a schema drift after an upgrade, a dropped or locked table) fails logins and admin changes |
| B. Same transaction, rows made "unfailable" (no constraints beyond the UUID key, sizes clamped in code) | Keeps atomicity | Reduces, does not remove, the failure modes: a missing or locked table still fails logins |
| C. **After commit, own transaction** (`enlistAfterCompletion` + `runJobInTransaction`), failures logged and counted | A failing outbox never fails the user's request; a rolled-back change records nothing | 2–3 ms per event on the request thread; an event is lost if the node dies between the two commits |
| D. After commit, handed to an in-memory queue | No added latency | ADR 0012 rejected this (option B there): lost on restart, heap growth |

## Decision (proposed)

- We will use option C. The listener enlists an after-completion transaction. Only when the change committed, it
  inserts the row in its own short transaction.
- A failure is caught, logged at ERROR with the event id and type (never the payload), and counted, and the
  request carries on.
- The gap this opens, an event lost when the node dies between the two commits, is closed by the reconcile path
  that ADR 0012 rule 4 already requires.
- The delivery contract becomes at-least-once for every row that was written, with reconcile for the rest.
- ADR 0012's other rules are unchanged.

## Consequences

- Keycloak keeps working when the outbox table is missing, locked, full or broken. Events stop, the log says so,
  and reconcile catches up.
- Each recorded event adds one short transaction, measured at 2–3 ms on the spike stand. The stand's fitness
  function measures the real figure against the no-listener baseline (EPIC-008, criterion 1).
- The insert still runs on the request thread, after the response is decided but before it is sent. A locked
  outbox table would make it wait, and Postgres has no lock timeout by default. The outbox transaction therefore
  sets a short statement and lock timeout (about 200 ms; exact mechanism per database in the TDD). Hitting the
  timeout counts as a failure: logged, counted, and the request carries on.
- Reconcile is no longer optional: it is part of the contract, so it is built in M6, not later.

## Compliance

- **Integration test:** with the outbox table broken, login and admin user creation succeed, and an ERROR is
  logged.
- **Integration test:** a rolled-back admin change records no row.
- **Integration test:** with the outbox table locked by another session, login finishes within the timeout plus
  its baseline.
- **Fitness function:** login latency with the listener on stays within the no-listener baseline plus 10 %.

## Notes

- Author: Claude (for the owner)
- Created: 2026-12-26
- Approved by / date: pending
- Related: ADR 0012, EPIC-008, TASK-055 (spike numbers).
