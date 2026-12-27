# TASK-062. Bundle: Keycloak events route, catch-up and reconcile

| | |
|---|---|
| Status | Done 2026-12-27 — symfony-keycloak-bundle #38 and stand #63 merged by the owner; bundle 0.6.0 released |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) §4.9 (amended), [ADR 0012](../../architecture/adr/0012-keycloak-webhooks-through-a-transactional-outbox.md) (reconcile), [ADR 0015](../../architecture/adr/0015-catch-up-through-keycloak-stored-events.md), rollout step 6 |
| Repos | `symfony-keycloak-bundle`, `keycloak-cluster` |
| Size | M |

## Scope

- **`keycloak_bridge.events`** (off unless enabled), on client ^0.8:
  - `KeycloakEventWebhookController` behind the route loader `type: keycloak_bridge_events` (POST, default path
    `/keycloak/events`, only when `secrets` are set): 64 KiB bound, the client's `WebhookSignatureVerifier` with
    several secrets and the app clock, 401 `signature_<reason>`, 400, 413, 500; logs the reason or the exception
    class and the event id header, never the body.
  - `KeycloakEventHandler`: parse, dedupe by realm and event id in a cache pool (4 days), dispatch the client's
    event object to the PSR-14 dispatcher or a Messenger bus; the id is stored only after dispatch. Public for
    SQS and Pub/Sub consumers the application runs itself.
  - `keycloak:events:catch-up`: the client's `KeycloakEventFeed` with its own reader client (factory
    `createEventStoreHttpClient`), a cursor per realm in `CatchUpCursorStoreInterface` (cache pool by default),
    saved after each page; no stored cursor without `--since`/`--from-start`; "unsupported" points to the
    reconcile; `--max-pages`.
  - `keycloak:events:reconcile`: every user of the realm as `KeycloakUserReconciled`; with
    `LocalUserIteratorInterface`, `KeycloakUserMissing` after a 404 by id; `--since`.
- **Docs:** `docs/keycloak-events.md` (route import, firewall, listeners, Messenger routing, the reader client,
  the persistent cursor, both commands, every option); configuration page, README, CHANGELOG.
- **Mutation gate:** handler, cursor store, controller and both commands joined it.
- **TDD-004 §4.9 amended:** the client's classes are the events (no `KeycloakUser*` wrappers), the config shape,
  the starting point of the catch-up, the reconcile's check by id.

## Checks done

- Bundle tests: 261 (37 new: handler, cursor store, controller, route loader, both commands, and the container with
  events on, off, without secrets, without a cache pool, and catch-up without its client). The container test
  posts signed events through the kernel to a tagged listener: dispatched once, the repeat answers `duplicate`, a
  forged signature 401, `GET` 405.
- PHPStan max, rector, code style, dependency check; MSI 97 % over the new gated files (floor 92 %). The
  surviving mutant (an `(int)` cast on the length header) is equivalent.
- Bundle local CI: PHP 8.4, 8.5 and 8.6 on Symfony 7.4 and 8.2, green; line coverage 89.6 % (floor 85 %); MSI of
  the whole gate 94 % (floor 92 %).

## Moved

- **Catch-up and reconcile against a real Keycloak** go to TASK-063 with the stand flow (ADR 0015 compliance:
  the consumer stopped, then each change arrives once).
- **A warning when the cursor pool is `cache.app`** (cleared with the cache directory on deploy) goes to the
  hardening backlog; the docs ask for a persistent pool, and a lost cursor makes the command fail with advice
  instead of skipping events.
- **Release 0.6.0** after the owner approves.

## Review (five roles)

- **Prototyper.** No shortcuts in the library. The real-Keycloak run waits for TASK-063.
- **Builder.** Found in review and fixed: a declared `Content-Length` over 64 KiB is refused before the body is
  read; the reconcile kept every Keycloak id in memory even without a `LocalUserIterator`, now only with one;
  command options are validated (`--realm`, `--max-pages`) instead of cast.
- **Sweeper.** No `KeycloakUser*` wrapper events: the client's classes are dispatched as they are, so there is
  one set of event classes for every framework. `ext-ctype` avoided.
- **Grower.** One page with the route import, the firewall line, a listener, Messenger routing, the reader
  client and the schedule; errors that say what to run next (`--since`, reconcile).
- **Maintainer.** Additive and off by default (minor release). The body never reaches the log; the dedupe key is
  a hash, so event ids do not show in the pool. Residual risks: two deliveries of one event racing can both
  dispatch (handlers stay idempotent, as documented); with Messenger an id counts as handled once queued.
