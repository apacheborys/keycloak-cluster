# EPIC-008. Keycloak user changes reach the services as webhooks, without slowing Keycloak

| | |
|---|---|
| Status | In progress — M6 opened 2026-12-26; spike done ([TASK-055](../tasks/TASK-055-outbox-spike.md)); ADR 0013 accepted by the owner 2026-12-26; TDD-004 accepted; ADR 0015 accepted; [TASK-057](../tasks/TASK-057-event-delivery-skeleton.md) (skeleton) done; [TASK-058](../tasks/TASK-058-event-recording.md) (recording) done; [TASK-059](../tasks/TASK-059-event-dispatcher.md) (dispatcher) done; [TASK-060](../tasks/TASK-060-http-transport.md) (`http` transport, stand checks) done; [TASK-061](../tasks/TASK-061-client-event-feed.md) (client verifier, parser, feed) done, client 0.8.0; [TASK-062](../tasks/TASK-062-bundle-events.md) (bundle route, catch-up, reconcile) done, bundle 0.6.0; [TASK-063](../tasks/TASK-063-events-flow-and-fitness.md) (stand flow, fitness functions) done; [TASK-064](../tasks/TASK-064-aws-sqs-transport.md) (`aws-sqs` transport, ElasticMQ, TLS trust) done; [TASK-065](../tasks/TASK-065-gcp-pubsub-transport.md) (`gcp-pubsub` transport, emulator) done; keycloak-event-delivery 0.1.0 released 2026-12-27; [TASK-067](../tasks/TASK-067-stand-pins-event-delivery.md) (stand on the 0.1.0 jars) in review |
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
