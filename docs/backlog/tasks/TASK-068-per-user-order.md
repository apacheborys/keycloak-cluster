# TASK-068. Keep each user's events in order (post-M6 audit B1)

| | |
|---|---|
| Status | Done 2026-12-28 — keycloak-event-delivery #9 merged, released in 0.2.0 (release PR #10); stand #70 pins 0.2.0 |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) (closed; this is the audit's follow-up) |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) §1, §4.2, §4.3 and §4.4 (amended) |
| Repos | `keycloak-event-delivery`, `keycloak-cluster` |
| Size | M |

## Problem

The post-M6 audit (B1) found that the dispatcher of 0.1.0 claimed due rows by `NEXT_ATTEMPT_AT`, and never held
a user's later rows. A retried event was overtaken by the user's next one, and two nodes could send a user's
events at once. That contradicted TDD-004 §1 and the README, which promised order on a FIFO queue. It was
reproduced on the stand two times out of two.

## Scope

- **Dispatcher claim** (`OutboxStore.claim`):
  - oldest first (`CREATED_AT`, `ID`);
  - in the query, a user's row is held while an earlier `PENDING` row of that user is in backoff or leased.
    Held rows therefore never fill the batch, and other users are not delayed;
  - after the select, a second query drops any row behind an earlier pending row of its user that is not in the
    claim. That closes the race in which another node had just locked the earlier row and `SKIP LOCKED` hid it;
  - a `DEAD` row holds nothing. Rows without a user, and two rows of one user in the same millisecond, have no
    order.
- **`aws-sqs`:** a FIFO call carries at most one event per message group. SQS may refuse one entry of a call and
  take the next, which would swap two of a user's events.
- **Schema:** new changeSets.
  - `evd-outbox-2`: an index on (`REALM_ID`, `USER_ID`, `CREATED_AT`).
  - `evd-outbox-3`: an index on (`STATUS`, `CREATED_AT`).
  - These are two changeSets, not one, because the stand database had already applied the first.
- **Version** 0.2.0, released 2026-12-28 with the owner's approval; the stand pins it with checksums. CHANGELOG: Fixed and Changed. README: Delivery → *Order per user*, and the HTTP and
  SQS sections.
- **Stand:**
  - `make events-e2e` test 9b: ten updates of one user, alternating between the two nodes, the first four
    refused with 503. The first successful deliveries must follow the events' `occurredAt`. The test is named so
    that it runs last: test 9 leaves retries that can pause the realm's circuit, so it waits up to 90 s for the
    first attempt.
  - Docs: TDD-004 §1, §4.2, §4.3 and §4.4; stack rule 6.

## Checks

- Extension `ci-local.sh`: Keycloak 26.0.5 and 26.8.4 pass; core 248 tests, SQS 44, Pub/Sub 37; SpotBugs clean;
  osv clean. New unit tests:
  - the claim query (oldest first, the hold condition);
  - the race filter (rows behind an earlier one outside the claim are dropped, other users and rows without a user
    are kept, a tie in the same millisecond is kept, no query when no row has a user);
  - SQS FIFO chunking, and a refused entry holding the user's next event.
- The audit's reproduction (first update refused, second sent): 0.1.0 delivered Second before First twice out of
  two. The fix delivered First, then Second, three times out of three.
- `make events-e2e` test 9b fails on the 0.1.0 jars twice out of two, and passes on the fix.
- With the fix, `make events-e2e` passes 10/10 on the stand (26.8.4) and 10/10 on a fresh database with Keycloak
  26.0.5 (project `evd068`, stopped and its volumes left).
- `make events-flow` passes all five paths (SQS on the FIFO queue).
- `make events-fitness` passes 5/5. One user's 200 updates are delivered in 4.2 s, against 4.0–4.6 s before.
- Claim cost, PostgreSQL 17, 100 000 pending rows (`EXPLAIN ANALYZE`, rolled back):
  - 0.1.0 query: 0.09 ms;
  - new query without the creation-time index: 48 ms;
  - with it: 0.37 ms.
- On the stand both indexes exist, and `evd-outbox-2` and `-3` are applied over a 0.1.0 schema.

## Five-role review

- **Prototyper.** Two other ways were dropped:
  - holding order only for ordered targets: the webhook is sequential too, and an order that depends on the
    target is harder to explain;
  - a sequence column: it needs a migration of existing rows, and the creation time is already there.
- **Builder.**
  - The hold runs in SQL, so a stuck user's rows do not fill the batch. The second query covers the skip-locked
    race. A dead row releases the user.
  - Tied rows (same millisecond) are kept together rather than held against each other, so nothing deadlocks.
  - Equal-millisecond and clock-skew limits are documented.
- **Sweeper.** One store method and one SQS helper were added. The SQS group id now comes from one place, used
  for the attribute and for the chunking. Nothing else changed.
- **Grower.** The README states the guarantee and its cost in plain words. Deferred: a gauge of users held behind
  a failing event, so that an operator can see one stuck user.
- **Maintainer.**
  - The two indexes are created at startup by Liquibase, on a table bounded to 100 000 pending rows per realm,
    so creation is short. Each insert maintains two more indexes.
  - The claim stays sub-millisecond with the indexes.
  - Behaviour change for operators: a failing event now delays that user's later events, up to `max-attempts`.
    This is in the CHANGELOG.
