# TASK-059. Event delivery: dispatcher

| | |
|---|---|
| Status | Done 2026-12-27 — keycloak-event-delivery PR #3, merged by the owner |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) §4.3, rollout step 3; [ADR 0012](../../architecture/adr/0012-keycloak-webhooks-through-a-transactional-outbox.md) |
| Repos | `keycloak-event-delivery` |
| Size | M |

## Scope

- **Tick and batch.** A `TimerProvider` task on every node hands a batch to the dispatcher's own thread; one
  batch at a time per node.
- **Claim.** List the realms that have due rows. Keep those with delivery on, an installed transport and a closed
  circuit. Claim up to `batch-size` rows with `PESSIMISTIC_WRITE` and lock timeout -2 (`SKIP LOCKED`) through a
  new `OutboxEntity` mapping, and lease them.
- **Send.** Outside any transaction, on a bounded pool, one call per realm. The settings are validated again first.
  A transport that throws gives retries, and a missing result gives a retry. No send starts later than two
  `send-timeout-ms` before the lease ends. A send still running when the lease ends is left to the lease.
- **Settle.** Only rows this node still leases are settled:
  - delivered: deleted;
  - retry: backoff with full jitter, 15 min cap, or the target's hint;
  - dead, or `max-attempts` reached: `DEAD` and an ERROR.
  Unsent rows are released with no attempt counted.
- **Circuit breaker** per realm per node: 5 retries in a row pause the realm for 60 s; the next batch probes.
- **Housekeeping** every minute: dead rows past `retention-days`, rows of deleted realms, and each realm's oldest
  pending rows beyond `max-rows-per-realm` (ERROR and the `dropped` counter). Then the depth gauge.
- **Options** on the `event-delivery` listener provider: `interval-ms`, `batch-size`, `threads`, `lease-ms`,
  `send-timeout-ms` (new), `max-attempts`, `retention-days`, `max-rows-per-realm`.
- **Metrics:** delivered, retried, dead and dropped counters, and `event_delivery_outbox_depth`, kept by a strong
  reference.
- **README:** delivery, options and metrics.

## Checks done

By hand, with a throwaway probe transport that logs each send. Its modes are ok, retry, dead, and slow (sleep).
The probe is not committed.

- **Two clustered nodes on 26.8.4** (production `start`, one PostgreSQL 17), interval 1 s, lease 12 s, send
  timeout 3 s:
  - **One sender.** 190 users were created alternately through both nodes. That gave 190 sends with 190 unique
    ids; kc1 sent 90 and kc2 100, and the outbox ended empty. The script tried 200 users: 10 names were shorter
    than Keycloak's 3-character minimum and were refused.
  - **Retry and dead.** Mode retry, max attempts 4:
    - the attempts rose with the backoff;
    - each node logged "paused for 60 s after 5 retries in a row";
    - after 4 attempts every row was `DEAD`, with ERROR "attempts exhausted".
  - **Node killed mid-send.** kc2 stopped, then a user created on kc1 in mode slow:5000. kc1 logged the send
    start and held the lease, with 11.2 s left; then kc1 was killed. kc2, started afterwards, sent the same id
    once the lease expired, and the outbox ended empty.
  - **Bound.** `max-rows-per-realm` 5, with 10 pending rows (due time pushed into the future in the database).
    The next housekeeping kept the 5 newest, logged the ERROR and counted `event_delivery_dropped_total{realm="ev"} 5`.
    `event_delivery_outbox_depth{realm="ev"}` read 5.
  - **Deleted realm.** A pending row of a realm id that does not exist was deleted, logged as "Deleted 1 events of
    deleted realm". In the first try the row was gone but that log line was not found; the repeat logged it.
  - **Retention.** A dead row created at epoch 1 was deleted, logged as "Deleted 1 dead events older than 7 days".
- **Two clustered nodes on 26.0.5:** 200 users through both nodes gave 200 sends with 200 unique ids, 100 per
  node, and the outbox ended empty.
- **Local CI** (`scripts/ci-local.sh`) green on 26.0.5 and 26.8.4.

## Moved

- **Automated two-node and kill tests in `make events-e2e`** move to TASK-060, with the stand profile and the first
  real transport.

## Review (five roles)

- **Prototyper.** The probe transport and the hand-run two-node stand are throwaway. The automated two-node and
  kill tests move to TASK-060.
- **Builder.** Claim, send and settle are separate units over a store, with 137 tests on both lanes:
  - settle touches only rows this node still leases;
  - a transport that throws, or gives no result, causes retries;
  - a send that outlives the lease is left to the lease.
  Noted in the README: settings that stop passing the transport's checks are retried, and go dead after
  `max-attempts`.
- **Sweeper.** The settle outcome was a string matched in a `switch`; it is now an enum.
- **Grower.** Counters, the depth gauge and the logs tell an operator what is happening. Viewing and replaying
  dead events is not offered; it is a backlog candidate, not part of M6.
- **Maintainer.**
  - `SKIP LOCKED` comes from Hibernate per database and is tested on PostgreSQL only; the README says so.
  - Each tick lists the realms with due rows, which reads every due row, including those of paused realms. The
    fitness runs (TASK-063) measure this at the 100 000-row bound.
  - `LAST_ERROR` takes the transport's reason, so TASK-060 must keep response bodies out of it.
