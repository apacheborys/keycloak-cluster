# TASK-065. `gcp-pubsub` transport and the emulator in the flow

| | |
|---|---|
| Status | Done 2026-12-27 — keycloak-event-delivery #7 and stand #66 merged; released in 0.1.0 |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) §4.1, §4.4 and §4.10 (amended), [ADR 0014](../../architecture/adr/0014-pluggable-delivery-transports-and-realm-settings.md), rollout step 9 |
| Repos | `keycloak-event-delivery`, `keycloak-cluster` |
| Size | M |

## Scope

- **Extension, module `transport-gcp-pubsub`** (jar `keycloak-event-delivery-gcp-pubsub-<v>.jar`, 7.1 MB,
  reproducible):
  - `PubSubTransport`: REST `topics.publish` over `java.net.http`, up to 100 messages per call; data is the
    envelope, attributes `eventId`, `type`, `realm`, `occurredAt`; with `gcp-pubsub.ordering` the user id (or the
    realm id) as ordering key, and after a failed call the rest of the batch waits. 2xx → delivered; 403, 404 →
    dead; 429, 5xx, 401, timeouts, not reached, no token, any other status → retry. Connect 2 s, call 5 s, the
    token lookup counted in the deadline; redirects not followed; reasons carry no body.
  - `PubSubTokens`: Application Default Credentials scoped to Pub/Sub, looked up and refreshed on one daemon
    thread, bounded by the send's deadline. Tokens go only over https: an emulator or other endpoint over http
    gets none, so the server's token cannot leak to a plain-http host.
  - `PubSubTopic` checks `projects/<project>/topics/<topic>` character by character (project id rules; Google's
    topic rule without `%`, so the name stays one path) and the operator's `allowed-projects`; `PubSubPolicy`
    reads `allowed-projects` and `endpoint-override` (`http(s)://host[:port]` only).
  - The shaded libraries take the versions `google-auth-library` 1.61.0 was built with (Guava 33.8,
    google-http-client 2.2.1, Gson 2.14, …). The root pom imports Keycloak's BOM, which pinned older ones (Guava
    33.2.1); osv-scanner finds no known vulnerability in the 16 shaded packages.
  - Core: `MessageAttributes`, shared by the SQS and Pub/Sub transports (it moved out of `SqsTransport`).
  - README: the transport, its results, credentials, the `roles/pubsub.publisher` binding on one topic, the
    operator options. CHANGELOG.
- **Stand:**
  - the events overlay adds the Pub/Sub emulator (`google-cloud-cli:596.0.2-emulators`, loopback port 8085) and
    the `gcp-pubsub` endpoint override; `make events-extension` copies the third jar;
  - apps: `PubSubEventConsumer` pulls the subscription over REST (emulator only, no credentials), hands each body
    to the bundle's handler, acknowledges after handling, and checks the `eventId` attribute and the ordering key.
    `keycloak:events:consume-pubsub` is the worker. `QueueEventConsumer` is the one interface of both consumers,
    and `keycloak:events:flow` has one queue path for `--via=sqs` and `--via=pubsub`;
  - `bootstrap-events.py --transport gcp-pubsub` creates the topic and an ordered subscription in the emulator,
    then points the demo realm at the topic with ordering on; `make events-flow` runs the Pub/Sub path.

## Checks done

- Extension: `./scripts/ci-local.sh` — Keycloak 26.0.5 and 26.8.4 OK (core 244 tests, SQS 42, Pub/Sub 37;
  SpotBugs 0; JaCoCo floors met); osv-scanner on the three jars: no known vulnerability. Two clean builds of the
  Pub/Sub jar: the same SHA-256.
- `make events-flow`: webhook, catch-up, reconcile, SQS and Pub/Sub OK; over Pub/Sub 6 events, the `eventId`
  attribute and the ordering key matched.
- On the stand, by hand:
  - emulator stopped → `PENDING`, `connection refused`;
  - emulator paused → `PENDING`, `timeout`; after unpausing the event was delivered, and the consumer got it
    three times (the timed-out requests reached the emulator late): one dispatched, two dropped as duplicates by
    the bundle's handler — at-least-once, as documented;
  - a topic that does not exist → `DEAD`, `Pub/Sub HTTP 404`. Seen once by accident: after an emulator restart
    the topic was gone until the bootstrap ran, and a retry in between went dead. On real Pub/Sub topics do not
    vanish on their own; on the stand, run the bootstrap after restarting the emulator.
- `make events-e2e` with all three jars installed: 9/9. `make lint`: green.

## Review (five roles)

- **Prototyper.** The demo consumer talks REST to the emulator without credentials, on purpose; the docblock
  points to `google/cloud-pubsub` for real deployments. Nothing else is temporary.
- **Builder.**
  - Unit tests cover every status, chunking, ordering, the deadline before and after the token lookup, missing
    tokens, the request body, topic parsing, the policy and the factory's lifecycle.
  - Found and fixed on the way: Keycloak's BOM silently downgraded the libraries we shade; a null access token
    would have thrown a NullPointerException (SpotBugs); GCP's topic minimum is three characters.
- **Sweeper.** The attributes code is shared in the core instead of copied; the two demo consumers share one
  interface and one flow path instead of `viaSqs` and `viaPubSub`. Found in review: an `overridden` flag of the
  policy that only tests read; removed.
- **Grower.** One bootstrap switch per transport; the README gives a copyable `gcloud` binding. Found in review:
  Pub/Sub orders by key only within one region, so the README now says to pin a regional endpoint when Keycloak
  nodes span regions.
- **Maintainer.**
  - No credentials in realm settings; tokens never over http; a realm cannot reach another host than the
    operator's endpoint, and the topic stays one path.
  - Residual: the jar carries Guava and Google's HTTP client; the osv gate and a rebuild cover updates. The
    emulator's in-memory topics make a restart of the emulator a stand-only way to lose events (dead rows). The
    emulator image is about 1 GB, pulled once by `make events-up`; running.md says so.
- Also run: `make suite` and `make suite-sf8` green with the new app code.
