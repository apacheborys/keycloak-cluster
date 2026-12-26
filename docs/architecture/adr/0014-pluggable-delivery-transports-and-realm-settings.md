# 0014. Pluggable delivery transports, configured per realm in the admin console

## Status

Accepted

## Context

- The owner wants the event extension to be extensible: besides HTTP webhooks, it should deliver to AWS SQS and
  GCP Pub/Sub, and later to other targets.
- The owner also wants the settings in the Keycloak admin console, one set per realm (2026-12-26).
- ADR 0012 and ADR 0013 fix the recording side (an outbox row after commit, in its own transaction) and the
  dispatcher (lease, backoff, circuit breaker, dead letter). This ADR is about what the dispatcher sends to, and
  where its settings live.
- The spike in TASK-056 measured the options on Keycloak 26.0.5 and 26.8.4.

## Alternatives

| Question | Options | Chosen |
|---|---|---|
| How targets plug in | A. Hard-coded `switch` in one jar. B. **Our own SPI**, one provider per transport | B: Keycloak's provider mechanism, so a third party can add a transport jar |
| Cloud SDKs | A. Everything in one jar. B. **One optional jar per cloud transport, its library shaded and relocated**. C. Hand-written REST and signing (SigV4, OAuth) | B: the core stays free of third-party code. The spike loaded both jars side by side, with no conflicts, on both versions. C means owning cloud authentication code |
| Pub/Sub client | A. Official gRPC client (large, gRPC and Netty). B. **REST publish with `java.net.http`, plus `google-auth-library` for credentials** | B: a 6.5 MB jar, and no gRPC inside Keycloak |
| Where settings live | A. SPI options (server-wide, needs a restart). B. Realm attributes (no form, no validation). C. **One component per realm, shown as a realm-settings tab (`UiTabProvider`)** | C: per realm, validated on save, editable over the Admin REST API and realm import too |

## Decision

1. **Transport SPI.**
   - The extension defines an `event-delivery-transport` SPI.
   - A transport only sends a batch of messages and reports, per message, whether it was delivered, should be
     retried (optionally after a given time), or is dead.
   - The dispatcher keeps the lease, backoff, circuit breaker, dead letter and retention (ADR 0012), the same for
     every transport.
   - Every transport must apply connect and request timeouts.
2. **Message contract, the same for all transports.**
   - The body is the JSON payload of ADR 0012: event id, type, realm, `occurredAt`, user id, and changed field
     names. It never carries credentials or representations.
   - Attributes are `eventId`, `type`, `realm` and `occurredAt`.
   - The event id is the idempotency key: SQS FIFO `MessageDeduplicationId`, and an HTTP header.
   - The user id is the ordering key: SQS FIFO `MessageGroupId`, Pub/Sub `orderingKey`.
   - HTTP requests are signed with `X-Keycloak-Signature` (ADR 0012). SQS and Pub/Sub rely on IAM; the same HMAC
     signature can be added as an attribute when a consumer wants end-to-end integrity.
3. **Artifacts.**
   - `keycloak-event-webhook` is the core: outbox, dispatcher, SPI, the `http` transport and the realm settings
     tab. It has no third-party dependencies.
   - `…-transport-aws-sqs` carries the AWS SDK v2 `sqs` with the URL-connection HTTP client, shaded (about 5 MB).
   - `…-transport-gcp-pubsub` publishes over REST with `google-auth-library`, shaded (about 6.5 MB).
   - All three live in the one repository, have the same quality gates (EPIC-007), and are released together.
4. **One set of settings per realm.**
   - A component of the realm holds them, edited in Realm settings → *Event delivery*: enabled, transport, the
     transport's fields (webhook URL and secret, queue URL and region, topic), and the event filter.
   - One realm has one transport. Validation runs on save; for example, the webhook URL must be `https://`.
   - The tab appears only when the operator enables Keycloak's experimental `declarative-ui` feature. The settings
     do not depend on it: the same component is created and edited through the Admin REST API and realm import,
     with or without the feature.
5. **Secrets and credentials.**
   - The webhook secret is a password field: masked by the API and the console. The docs recommend a vault
     reference (`${vault.<key>}`).
   - Cloud credentials never go into realm settings. AWS uses its default credential chain (environment, web
     identity, instance profile). GCP uses Application Default Credentials (workload identity, metadata server,
     `GOOGLE_APPLICATION_CREDENTIALS`).
   - Realm settings hold only identifiers.
6. **The operator bounds what realm admins can configure.**
   - Server-wide SPI options, set at start and not in the UI, limit where events may go:
     - allowed webhook hosts;
     - allowed AWS account ids and regions;
     - allowed GCP projects.
   - Without such a limit, any realm admin could point Keycloak at an internal address (SSRF) or at someone
     else's queue.

## Consequences

- A new target is a new jar implementing the SPI. Core, dispatcher and settings stay unchanged.
- Three artifacts per release, and the CI matrix grows: each transport is tested against an emulator (ElasticMQ
  for SQS, the official Pub/Sub emulator) on the oldest and latest supported Keycloak.
- The extension depends on three SPIs that Keycloak flags as internal (`eventsListener`, `jpa-entity-provider`,
  `ui-tab`), and the tab on an experimental feature. The oldest/latest matrix catches breakage. The settings
  survive a change to the tab, because they are an ordinary component.
- The shaded SDKs must be kept current: they enter the audit after each milestone, and `mvn dependency-check` or
  `osv-scanner` goes into local CI.

## Compliance

- **Integration:** both cloud jars and the core load together in Keycloak 26.0 and 26.8, and deliver to their
  emulators.
- **Integration:** a webhook URL outside the operator's allowlist is rejected on save, and again at delivery.
- **Integration:** with `declarative-ui` off, the settings still work through the Admin REST API.
- **Unit:** every transport maps a timeout to "retry" and a permanent rejection (4xx, access denied) to "dead".

## Notes

- Author: Claude (for the owner)
- Created: 2026-12-26
- Approved by / date: Borys, 2026-12-26 (as proposed: one transport per realm; the tab needs `declarative-ui`)
- Related: ADR 0012, ADR 0013, EPIC-008, TASK-056 (spike).
- For the owner:
  - one transport per realm (as asked), or several destinations per realm later;
  - accepting that the tab needs the experimental `declarative-ui` feature.
