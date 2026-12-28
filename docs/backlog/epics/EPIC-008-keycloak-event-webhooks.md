# EPIC-008. Keycloak user changes reach the services as webhooks, without slowing Keycloak

| | |
|---|---|
| Status | In progress — M6 opened 2026-12-26; spike done ([TASK-055](../tasks/TASK-055-outbox-spike.md)); ADR 0013 accepted by the owner 2026-12-26; TDD-004 accepted; ADR 0015 accepted; [TASK-057](../tasks/TASK-057-event-delivery-skeleton.md) (skeleton) done; [TASK-058](../tasks/TASK-058-event-recording.md) (recording) done; [TASK-059](../tasks/TASK-059-event-dispatcher.md) (dispatcher) done; [TASK-060](../tasks/TASK-060-http-transport.md) (`http` transport, stand checks) done; [TASK-061](../tasks/TASK-061-client-event-feed.md) (client verifier, parser, feed) done, client 0.8.0; [TASK-062](../tasks/TASK-062-bundle-events.md) (bundle route, catch-up, reconcile) done, bundle 0.6.0; [TASK-063](../tasks/TASK-063-events-flow-and-fitness.md) (stand flow, fitness functions) done; [TASK-064](../tasks/TASK-064-aws-sqs-transport.md) (`aws-sqs` transport, ElasticMQ, TLS trust) done; [TASK-065](../tasks/TASK-065-gcp-pubsub-transport.md) (`gcp-pubsub` transport, emulator) done; keycloak-event-delivery 0.1.0 released 2026-12-27; [TASK-067](../tasks/TASK-067-stand-pins-event-delivery.md) (stand on the 0.1.0 jars) done; acceptance checked 2026-12-28 (below): all five criteria met; closing is the owner's call |
| Roadmap | Step 4 / milestone M6 |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) (Accepted) |
| Decision | [ADR 0012](../../architecture/adr/0012-keycloak-webhooks-through-a-transactional-outbox.md) (Accepted); [ADR 0013](../../architecture/adr/0013-outbox-row-in-its-own-transaction-after-commit.md) (Accepted: the row after commit, in its own transaction); [ADR 0014](../../architecture/adr/0014-pluggable-delivery-transports-and-realm-settings.md) (Accepted: transports and realm settings); [ADR 0015](../../architecture/adr/0015-catch-up-through-keycloak-stored-events.md) (Accepted: catch-up through Keycloak's stored events) |
| Repos | `keycloak-event-delivery` (Java; created 2026-12-26 as `keycloak-event-webhook`, renamed the same day), keycloak-php-client, symfony-keycloak-bundle, keycloak-cluster |

## Goal

Services keep their local user copies up to date from Keycloak events. A slow or dead service never slows down
Keycloak or a login.

## Scope

In:
- A spike to settle the three open questions of ADR 0012 (done: TASK-055).
- Extensible delivery (owner, 2026-12-26): a transport SPI with `http` in the core, and optional AWS SQS and GCP
  Pub/Sub jars. One set of settings per realm, in the admin console. Spike done (TASK-056); design in ADR 0014.
- Catch-up for consumers that were offline (owner, 2026-12-26): Keycloak's stored-events Admin API, checked in
  TASK-066; design in ADR 0015.
- A TDD.
- The Java extension, in a new repository: outbox entity and changelog, the listener, a cluster-aware dispatcher,
  retention, signing. It has the quality gates of EPIC-007 from the first commit.
- Client: a `WebhookSignatureVerifier` with a replay window, and typed event DTOs.
- Bundle: a webhook route, then verify, dedupe by event id, and dispatch Symfony events (or Messenger messages).
- Stand: bootstrap configures the listener for the demo realm. `keycloak:events:flow` changes a user in Keycloak
  and asserts the local copy changes. The fitness function runs with the endpoint down and with it slow: login
  latency stays at the baseline, and delivery resumes when the endpoint is back.

Out:
- Polling as the primary path. It may stay as a recovery option, decided in the TDD.
- Laravel and Yii3 receivers (EPIC-009, which builds on the client part).

## Acceptance criteria (draft)

1. With the endpoint down or answering after 30 s, login latency is within the no-listener baseline plus 10 %.
2. No event is lost across a Keycloak restart. Delivery is at-least-once, and duplicates carry the same event id.
3. On two Keycloak nodes, each event is sent by one node, apart from documented retry duplicates.
4. Payloads carry no credentials or representations.
5. The outbox table stays within its configured bound, and dropping rows logs an ERROR.

## Acceptance check (2026-12-28)

The stand ran keycloak-event-delivery 0.1.0, the released jars pinned by checksum (TASK-067), on Keycloak 26.8.4 with
two nodes.

| # | Criterion | Check | Result |
|---|---|---|---|
| 1 | Login latency with the endpoint down or answering after 30 s | `make events-fitness` test 1: 500 logins and 200 admin user updates per mode | Met for logins. Five runs: p50 23.1–23.8 ms in every mode, and every p95 within the baseline plus 10 % or 5 ms. Logins record no event, so delivery cannot slow them. |
| 2 | No event lost across a restart; duplicates keep the id | `make events-fitness` test 2: both nodes stopped and started with events pending | Met: every event delivered, ids unchanged, none dead. TASK-064/065 also saw retries after SQS or Pub/Sub was down or paused, each one delivered with its id. |
| 3 | One node sends each event | `make events-e2e` test 3: 30 events through two nodes; test 6: a node killed during a send | Met: each event received once, from two sender addresses. The kill test resent the event after 12.7 s, as the at-least-once rule allows. |
| 4 | No credentials or representations in payloads | `make events-fitness` test 4: every envelope received in the run; the mapping vectors | Met: 380–681 envelopes per run. None had an e-mail, a credential key or a value of the user's representation. |
| 5 | The table stays within its bound; dropping logs ERROR | `make events-fitness` test 5: 100 500 due rows in a paused realm | Met: the oldest 500 dropped, with an ERROR line (the test now checks the level). Another realm's event was delivered in 0.3–0.8 s. |

Scope check:
- Extension 0.1.0 released: `http` in the core; `aws-sqs` and `gcp-pubsub` as separate jars; settings per realm in
  the admin console.
- Client 0.8.0: verifier, parser, stored-event feed. Bundle 0.6.0: route, catch-up, reconcile.
- `make events-flow` passes webhook, catch-up, reconcile, SQS and Pub/Sub.

Findings of the check:
- **Admin changes cost about 1 ms more.** An admin user change with delivery on costs 0.1–1.2 ms more at p50
  (about 5 ms against 6 ms): the outbox row is written in its own transaction (ADR 0013). This is above 10 % of so
  short a request. The stand still passes, because it allows 5 ms of slack for laptop jitter. The criterion is about
  logins, and they are not affected. A production check compares with its own baseline, at its own request times.
- **The latency check was flaky.** It measured the modes one after another, so drift of the machine landed on
  whichever mode came last. Four extra runs failed in turn on different metrics, including login p95, though logins
  record nothing. The modes now take turns over four rounds, with their samples pooled, and each round starts with
  an empty outbox for the realm. After the change, five runs out of five pass, and the spread is smaller.
