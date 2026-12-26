# TASK-056. Spike: SQS and Pub/Sub transports, realm settings in the admin console

| | |
|---|---|
| Status | Done 2026-12-26 — findings below; the design went to ADR 0014, accepted by the owner |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Repos | none (throwaway code, not kept) |
| Size | S |

## Why

On 2026-12-26 the owner asked for an extensible extension that can also deliver to AWS SQS and GCP Pub/Sub, with
one set of settings per realm in the Keycloak admin console. Before choosing a design, three things needed
checking: whether cloud libraries load inside Keycloak (Quarkus) without classpath conflicts, what they weigh,
and whether the admin console can show our settings.

## Setup

- **Jars.** Three throwaway jars, built against Keycloak 26.0.5 and 26.8.4:
  - **SQS:** AWS SDK v2 `sqs` with the URL-connection HTTP client (Netty and Apache clients excluded), shaded with
    `software.amazon` relocated;
  - **Pub/Sub:** REST publish over `java.net.http`, plus `google-auth-library-oauth2-http`, shaded with
    `com.google` and its transitive libraries relocated;
  - **Settings tab:** a `UiTabProvider` named "Event delivery" in Realm settings, with enabled, transport,
    webhook URL and secret, SQS queue URL, Pub/Sub topic and an event filter, plus validation on save.
- **Throwaway stand.** Keycloak in dev mode, ElasticMQ (SQS-compatible) and the official Pub/Sub emulator, on
  loopback ports with test passwords.

## Findings

1. **Both cloud jars load together, with no conflicts, on 26.0.5 and 26.8.4.**
   - SQS created its queue and sent every event. Sends took 5–6 ms after the first, which took 23 ms. ElasticMQ
     returned the messages.
   - Pub/Sub created its topic and published every event, getting message ids back: 10–12 ms after the first,
     which took 62 ms.
   - `google-auth-library` loaded and ran; there were no credentials on the stand, as expected.
2. **Size:** SQS 5.1 MB, Pub/Sub 6.5 MB. The official gRPC Pub/Sub client would add gRPC and Netty, so REST is
   used.
3. **Settings per realm work.**
   - Keycloak registers the tab with its fields.
   - A save through the Admin REST API stores one component per realm, and the secret comes back masked
     (`**********`).
   - Validation runs: a `http://` webhook URL is rejected with 400.
4. **The console shows the tab only with the experimental feature `declarative-ui`.**
   - Found in the console's own source (`RoutableTabs.tsx`).
   - With `KC_FEATURES=declarative-ui` the tab appears in Realm settings next to "User registration", with the
     stored values (screenshot taken on the throwaway stand).
   - Without the feature, the settings still save and load over the Admin REST API.
5. **The SPIs used are internal.** Keycloak flags `ui-tab`, like `eventsListener` and `jpa-entity-provider`, as an
   internal SPI. That is the main upgrade risk, and the oldest/latest CI matrix catches it.

## Review (five roles)

- **Prototyper:** the questions are answered with numbers on both versions. The code was thrown away.
- **Builder:** the transport sends only; retries, lease and dead letter stay in one dispatcher for all transports.
  Recorded in ADR 0014.
- **Sweeper:** the core keeps no third-party code. Each cloud SDK sits in its own optional jar.
- **Grower:** operators get one form per realm. Teams on AWS or GCP get native queues instead of running an HTTP
  receiver.
- **Maintainer:**
  - found and added to ADR 0014: a realm admin could aim the webhook at an internal address (SSRF) or at someone
    else's queue. The operator's server-wide allowlist bounds this;
  - cloud credentials stay out of realm settings (default chains), and the secret is masked or kept in the vault;
  - the spike stand is stopped, with its volumes left for the owner.
- **Deferred to the TDD:**
  - realm export of the secret field;
  - FIFO and ordering behaviour under retries;
  - what happens to rows already in the outbox when a realm switches transport or is disabled;
  - the IAM policies to document.
