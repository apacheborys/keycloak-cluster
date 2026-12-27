# TASK-064. `aws-sqs` transport, ElasticMQ in the flow, and the TLS trust check

| | |
|---|---|
| Status | Done 2026-12-27 — keycloak-event-delivery #6 and stand #65 merged |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) §4.4, §4.10 and §4.11 (amended), [ADR 0014](../../architecture/adr/0014-pluggable-delivery-transports-and-realm-settings.md), rollout step 8 |
| Repos | `keycloak-event-delivery`, `keycloak-cluster` |
| Size | L |

## Scope

- **Extension, module `transport-aws-sqs`** (jar `keycloak-event-delivery-aws-sqs-<v>.jar`, 5.5 MB):
  - `SqsTransport`: `SendMessageBatch`, ten per call, entry ids `m0`–`m9`; the body is the envelope; attributes
    `eventId`, `type`, `realm`, `occurredAt`; on a `.fifo` queue the user id (or the realm id) as message group
    and the event id as deduplication id. After a call with a retry, a FIFO queue's remaining chunks wait.
    Reasons carry the status and error code, never the body.
  - Results: entry succeeded → delivered; `senderFault` → dead, other failed entries → retry; throttling and 5xx
    → retry; 403, `AccessDenied`, `NonExistentQueue` / `QueueDoesNotExist` → dead; an unknown error → retry
    (not dropped); SQS not reached or the call timed out → retry; the deadline passed → the rest retried unsent.
  - `SqsClients`: one client per region, URL-connection HTTP client (2 s connect, 5 s read), SDK retries off, the
    AWS default credentials chain only. The call's `apiCallTimeout` is what is left of the send's deadline.
  - `SqsQueue` checks the realm fields: a region shaped like `eu-west-1` (no regex: SpotBugs flagged ReDoS), an
    AWS SQS URL over https with a 12-digit account and a queue name, the region matching the URL, the operator's
    `allowed-accounts` and `allowed-regions`; with `endpoint-override`, the URL must use the override's scheme,
    host and port. `SqsPolicy` reads the operator options.
  - The AWS SDK (`sqs` + `url-connection-client`; the Apache and Netty clients excluded) is shaded under
    `io.github.apacheborys.keycloak.events.shaded`; nothing else is left outside the extension's package. The jar
    is reproducible (two clean builds, same SHA-256).
  - README: the transport, its results, credentials, a least-privilege IAM policy (`sqs:SendMessage` on one
    queue, plus KMS for an encrypted queue), the operator options. CHANGELOG.
- **Local CI:** `scripts/ci-local.sh` scans the jars a Maven project builds with `osv-scanner` (the embedded
  `pom.properties`), as TDD-004 §4.11 asks for shaded libraries. Keycloak's artifacts are `provided`, not shipped,
  and not scanned.
- **Stand:**
  - the events overlay adds ElasticMQ (`elasticmq/elasticmq.conf`: `keycloak-events.fifo` and
    `keycloak-events`), the `aws-sqs` endpoint override, and placeholder AWS credentials; `make events-extension`
    also copies the SQS jar;
  - apps (`symfony/`, `symfony8/`): `async-aws/sqs`; `SqsEventConsumer` hands each message body to the bundle's
    `KeycloakEventHandler` and deletes the message after it is handled; it also reports when the `eventId`
    attribute is not the envelope id, or the FIFO message group not the user id. `keycloak:events:consume-sqs`
    runs it as a worker; `keycloak:events:flow --via=sqs` runs the flow through the queue;
  - `bootstrap-events.py --transport aws-sqs`; values from the shell now override `.env`, as in compose;
  - `make events-flow` runs the SQS path after webhook, catch-up and reconcile, and switches back to http;
  - TLS trust (moved from TASK-060 through TASK-063): `scripts/events-tls.sh` writes a stand CA and two receiver
    certificates into `events-tls/` (not committed); Keycloak trusts the CA with `KC_TRUSTSTORE_PATHS`; the
    receiver serves `/hook` on 8443 (CA-signed) and 8444 (self-signed). `make events-e2e` test 9.

## Checks done

- Extension: `./scripts/ci-local.sh` — Keycloak 26.0.5 and 26.8.4 OK (core 242 tests, SQS module 42 tests,
  SpotBugs 0, JaCoCo floors met), osv-scanner: 28 shaded packages, no known vulnerability.
- `make events-flow`: webhook, catch-up, reconcile and SQS OK. Over SQS each change reached the copy in
  0.2–0.7 s; the `eventId` attribute and the message group matched.
- On the stand, by hand: a queue that does not exist → `DEAD`, `SQS 400 QueueDoesNotExist`; ElasticMQ stopped →
  the row stays `PENDING` (`SQS not reached: SdkClientException`), and after ElasticMQ starts it is delivered
  once.
- `make events-e2e`: 9/9. Test 9: the CA-signed receiver got the event; the self-signed one got no request, and
  the row was retried with `TLS failed: SSLHandshakeException`. So Keycloak's `truststore-paths` reaches the JVM
  default trust store that both transports use (TASK-060's open question).
- `make lint`: green.

## Review (five roles)

- **Prototyper.** ElasticMQ and the stand CA are stand-only, named as such. The demo consumer is a plain loop,
  not a Messenger transport: enough to show the handler serves SQS bodies.
- **Builder.**
  - Unit tests cover every result mapping, chunking, FIFO order, the deadline, the attributes, settings
    parsing and the factory's client lifecycle; a test found an out-of-range crash on the host
    `sqs.amazonaws.com`, now fixed.
  - The error codes were checked against ElasticMQ, which speaks the JSON protocol: it returns
    `QueueDoesNotExist`, not the query protocol's `AWS.SimpleQueueService.NonExistentQueue`; both are dead.
  - The flow's wait loop polls SQS within its deadline (a first draft could loop forever; fixed before running).
  - Found in review and fixed: an SQS answer for an entry id that was not sent made the whole call fail, so
    entries already delivered would have been sent again; it is now ignored and that message retried. And
    `--via=sqs` passed with the realm still on http (the webhook filled the copy); it now fails unless events
    came from the queue (checked both ways).
- **Sweeper.** The SQS module adds no shared code to the core. The bootstrap gained one option, not a second
  script. The consumer's contract check lives in the consumer, not in a separate tool.
- **Grower.** One command switches the demo realm to SQS; the worker prints a line per poll; the README gives a
  copyable IAM policy.
- **Maintainer.**
  - No credentials in realm settings; the stand's placeholder keys are named so. A realm cannot point the
    transport outside AWS unless the operator sets an endpoint.
  - The SDK's own retries are off, so a dead SQS costs one bounded call per batch, never Keycloak's request
    threads (the dispatcher sends outside any transaction).
  - Residual: AWS SDK updates now arrive with this jar; the osv gate catches known issues at the next CI run,
    and a release needs a rebuild. Recorded for the 0.1.0 release notes. The gate needs osv.dev reachable.
- Also run: `make suite` and `make suite-sf8` green with the new app code.
