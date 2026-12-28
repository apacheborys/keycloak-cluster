# TDD-004. Event delivery: outbox, dispatcher, transports, realm settings, PHP receivers

| | |
|---|---|
| Status | Accepted 2026-12-26 by the owner, with the proposals in §9 |
| Epic | [EPIC-008](../../backlog/epics/EPIC-008-keycloak-event-webhooks.md) (milestone M6) |
| Decisions | [0012](../adr/0012-keycloak-webhooks-through-a-transactional-outbox.md) (outbox, dispatcher), [0013](../adr/0013-outbox-row-in-its-own-transaction-after-commit.md) (row after commit, own transaction), [0014](../adr/0014-pluggable-delivery-transports-and-realm-settings.md) (transports, realm settings), [0006](../adr/0006-prove-keycloak-semantics-with-e2e.md) (e2e) |
| Evidence | [TASK-055](../../backlog/tasks/TASK-055-outbox-spike.md) (outbox, timer, JPA), [TASK-056](../../backlog/tasks/TASK-056-transports-and-realm-settings-spike.md) (SQS, Pub/Sub, admin tab) |
| Repos | `keycloak-event-delivery` (new, Java; renamed from `keycloak-event-webhook` on 2026-12-26), `keycloak-php-client`, `symfony-keycloak-bundle`, `keycloak-cluster` |
| Author / date | Claude, 2026-12-26 |

## 1. Problem

Services that keep a local copy of their users learn about changes made in Keycloak only if they ask. A user who
changes their email, is disabled by an admin, or is deleted stays stale in every service until someone reconciles
by hand.

Keycloak can tell listeners about every change, but a listener runs on the request thread. A listener that calls a
slow service slows down every login. The owner's hard rule is that delivery must never slow down or break
Keycloak.

## 2. Goals and non-goals

Goals:
- Every user change a service cares about reaches it at least once, with a stable event id, within seconds when
  the target is healthy.
- A slow, dead or misconfigured target, or a broken outbox table, never slows down or fails a Keycloak request.
- Targets are pluggable: HTTP webhook (core), AWS SQS and GCP Pub/Sub (optional jars), more later.
- One set of settings per realm, in Realm settings → *Event delivery*, also usable over the Admin REST API.
- PHP receivers: a signature verifier and typed events in the client; a webhook route, deduplication and Symfony
  events in the bundle; a reconcile command that closes any gap.

Non-goals:
- Exactly-once delivery. Consumers deduplicate by event id.
- Global ordering. Order is kept per user where the target supports it (SQS FIFO group, Pub/Sub ordering key).
  Amended 2026-12-28 (post-M6 audit B1): in 0.1.0 that held only within one send. A retried event was overtaken
  by the user's next one, and two nodes could send a user's events at once. TASK-068 fixes it in the dispatcher
  (§4.3, order per user) and in the FIFO chunking of `aws-sqs` (§4.4), released in 0.2.0.
- Login, logout and token events. They are high-volume and of no use for keeping user copies.
- Full representations or field values in payloads. Ids and changed field names only (ADR 0012).
- Laravel and Yii3 receivers (EPIC-009).

## 3. Current state

- The repository `apacheborys/keycloak-event-delivery` exists with policies only (MIT, security, templates, code
  owners, rulesets).
- Facts from the spikes, on Keycloak 26.0.5 and 26.8.4:
  - **Transactions.** Every event tested reaches `onEvent` inside an active transaction:
    - admin CRUD on users and password resets;
    - login, login error, refresh and logout;
    - brute-force lockout.
    Failed admin operations fire no event.
  - **Listener flags.** Admin events reach listeners even when `adminEventsEnabled` is off.
  - **Timer.** `ClusterAwareScheduledTaskRunner` only prevents concurrent runs, so rows need a lease.
  - **JPA.** An entity with its own Liquibase changelog needs `keycloak-model-jpa` at compile time only.
  - **Insert cost.** An insert in the same transaction costs 30–90 µs, but its failure fails the request. In its own
    transaction after commit it costs 2–3 ms and never fails the request (ADR 0013).
  - **Cloud jars.** The shaded SQS jar (5.1 MB) and Pub/Sub jar (6.5 MB) load together without conflicts and
    deliver to ElasticMQ and the Pub/Sub emulator.
  - **Admin tab.** A `UiTabProvider` gives one validated component per realm. The console shows the tab only with
    the experimental `declarative-ui` feature.
  - **Internal SPIs.** `eventsListener`, `jpa-entity-provider` and `ui-tab` are flagged internal.

## 4. Target design

### 4.1 Repository and modules

One Maven multi-module repository, Java 17, groupId `io.github.apacheborys`, package
`io.github.apacheborys.keycloak.events`:

| Module | Artifact | Contains | Third-party code |
|---|---|---|---|
| `core` | `keycloak-event-delivery-<v>.jar` | listener, outbox entity and changelog, dispatcher, transport SPI, `http` transport, realm settings tab, operator policy | none |
| `transport-aws-sqs` | `keycloak-event-delivery-aws-sqs-<v>.jar` | SQS transport | AWS SDK v2 `sqs` + `url-connection-client`, shaded under `…events.shaded` |
| `transport-gcp-pubsub` | `keycloak-event-delivery-gcp-pubsub-<v>.jar` | Pub/Sub transport (REST) | `google-auth-library-oauth2-http`, shaded; its libraries at the versions Google built it with, not the older ones Keycloak's BOM pins (TASK-065) |

The cloud jars depend on `core` with `provided` scope. An operator copies `core` plus the transports they use into
`providers/`.

### 4.2 Recording (request thread)

`DeliveryEventListener.onEvent(Event)` and `onEvent(AdminEvent, boolean)`:

1. **Read the realm's settings.** Event types outside the mapping table return first, before anything is read.
   The settings are then read from the realm's settings component, which Keycloak's realm cache already holds
   and invalidates across the cluster, so the extension keeps no cache of its own (TASK-058). If delivery is
   off or the event type is not selected, return.
2. **Map the event** to an envelope (§4.6). Unmapped types return.
3. **Enlist an after-completion transaction.** Its `commitImpl` runs only if the change committed. It opens its own
   transaction with `KeycloakModelUtils.runJobInTransaction` and inserts the row with native SQL (no JPA entity is
   mapped). Without an active request transaction the row is written at once, still in its own transaction.
   - The outbox transaction sets a statement and lock timeout. The default is 200 ms, as the SPI option
     `outbox-timeout-ms`. On Postgres this is `SET LOCAL lock_timeout` and `statement_timeout`; on other databases
     the JPA query timeout hint. The mechanism per database is listed in the module README.
   - The database type is read at the first write and kept once known (changed in TASK-060). On Keycloak 26.0 a
     fresh database is not ready at `postInit`, so reading it there left the Postgres timeouts off until a
     restart.
   - Any exception is caught, logged at ERROR with the event id and type (never the payload), and counted. The
     request carries on.
4. **No network I/O, no locks held.** The listener holds no lock beyond the insert.

**Outbox table `EVD_OUTBOX`** (Liquibase changelog `META-INF/event-delivery-changelog.xml`):

| Column | Type | Notes |
|---|---|---|
| `ID` | varchar(36) PK | Keycloak's event id (ADR 0015), also the idempotency key and the envelope `id`. A new UUID only if Keycloak gave none (checked in TASK-058) |
| `REALM_ID` | varchar(36) | no foreign key: deleting a realm must never fail because of us |
| `USER_ID` | varchar(36) null | the ordering key |
| `TYPE` | varchar(64) | envelope type, e.g. `user.updated` |
| `PAYLOAD` | text | the envelope JSON, at most 16 KiB; larger envelopes drop `changes` |
| `STATUS` | varchar(16) | `PENDING` or `DEAD` |
| `ATTEMPTS` | int | |
| `NEXT_ATTEMPT_AT` | bigint | epoch millis |
| `LEASE_OWNER`, `LEASE_UNTIL` | varchar(64), bigint | §4.3 |
| `LAST_ERROR` | varchar(255) | short reason, never a response body |
| `CREATED_AT` | bigint | |

Index on (`STATUS`, `NEXT_ATTEMPT_AT`). TASK-068 adds (`REALM_ID`, `USER_ID`, `CREATED_AT`) and (`STATUS`,
`CREATED_AT`) in new changeSets `evd-outbox-2` and `evd-outbox-3`, for the order check and the oldest-first claim:
with 100 000 pending rows the claim takes 0.4 ms, 48 ms without the second. Only the primary key constrains a row,
so an insert cannot fail on our own data.

### 4.3 Dispatcher (background)

- **Tick.** A `TimerProvider` task every `interval-ms` (default 2 s) on every node (changed in TASK-059: no
  `ClusterAwareScheduledTaskRunner`). The tick only hands a batch to the dispatcher's own thread and returns, so
  Keycloak's shared timer thread never waits. A node runs one batch at a time; nodes share the work, and the lease
  keeps a row to one owner.
- **Claim.** A short transaction selects up to `batch-size` (default 50) rows:
  - `STATUS = PENDING`, `NEXT_ATTEMPT_AT <= now`, and no live lease;
  - only realms with delivery on, an installed transport and a closed circuit on this node: the realms that have
    due rows are listed first, then filtered by their settings components, so rows of other realms are never
    sent;
  - locked with `PESSIMISTIC_WRITE` and lock timeout -2, which Hibernate writes as `SKIP LOCKED` (JPQL through
    the `OutboxEntity` mapping, added in TASK-059);
  - oldest first (`CREATED_AT`, then `ID`; TASK-068);
  - **order per user** (TASK-068): a user's row is not claimed while an earlier `PENDING` row of that user is in
    backoff or leased. After the select, rows behind an earlier pending row of their user that is not in the claim
    are dropped from it: another node may have locked that row a moment ago, and `SKIP LOCKED` hid it. A `DEAD` row
    holds nothing. Rows without a user and rows of one user in the same millisecond have no order. The cost: a
    failing event holds its user's later events until it is delivered or dead; other users are not held;
  - then `LEASE_OWNER` = node and `LEASE_UNTIL` = now + `lease` (default 60 s) are set, and the transaction
    commits.
  - Two nodes never claim the same row. A node that dies leaves leases that expire, and the rows are claimed
    again.
- **Send.** Sending happens outside any transaction, on the dispatcher's own bounded pool (default 4 threads),
  grouped by realm, through that realm's transport (§4.4). The timer thread never waits on the network.
  - **Time budget.** A batch must finish inside its lease, or another node would claim and send the same rows.
    No realm's send starts later than two `send-timeout-ms` (default 10 s) before the lease ends; those rows are
    released, with no attempt counted. A send still running when the lease ends is left alone: its rows are not
    settled, and another node sends them after the lease expires (at least once). The rule "stop after 5 retry
    results in a batch" is dropped (TASK-059): sends run per realm in parallel, and the circuit breaker already
    pauses a failing realm.
- **Settle.** A short transaction per batch applies the results, only to rows whose `LEASE_OWNER` is still this
  node. A row whose lease expired and was claimed again is left to its new owner:
  - delivered: delete the row;
  - retry: `ATTEMPTS + 1`, `NEXT_ATTEMPT_AT` = now + backoff, clear the lease. The backoff is full jitter over
    `min(2^attempts × 1 s, 15 min)`, or the transport's hint such as `Retry-After`;
  - dead, or `ATTEMPTS` reaches `max-attempts` (default 20, about 3 days): `STATUS = DEAD`, with an ERROR log.
- **Circuit breaker per realm.**
  - After 5 consecutive retry results the realm's circuit opens: its rows are not claimed for 60 s, then one batch
    probes.
  - State is per node; on a cluster each node probes on its own, which is acceptable.
- **Housekeeping**, a job every minute on the dispatcher's thread (changed from 10 minutes in TASK-059, so the
  depth gauge stays fresh):
  - delete `DEAD` rows older than `retention-days` (default 7);
  - delete rows whose realm no longer exists;
  - bound the table: when a realm has more than `max-rows-per-realm` rows (default 100 000), delete its oldest
    `PENDING` rows down to the bound, log ERROR with the count, and count them. Reconcile (§4.9) repairs what was
    dropped.
- **Disabled realm.** When a realm's delivery is off, recording stops. Rows already queued are not claimed (see
  Claim); they age out by retention, or go out once delivery is on again.
- **Metrics.** Counters for recorded, record failures, delivered, retried, dead and dropped, and a gauge for the
  outbox depth, all tagged by realm. They go to Micrometer's global registry, which Keycloak exposes on its
  management port when `metrics-enabled` is on.
  - Checked in TASK-057 on 26.0.5 and 26.8.4.
  - Micrometer holds a gauge's object by a weak reference, so the dispatcher keeps a strong reference to the
    depth it reports. Without it the gauge reads `NaN`.
- **Changed settings.** Rows are delivered with the settings in force at send time. The admin tab says so.

### 4.4 Transport SPI

```java
public interface DeliveryTransport extends Provider {
    /** Sends a batch to one realm's target by the deadline; never throws for a target failure. */
    List<DeliveryResult> send(RealmDeliverySettings settings, List<OutboxMessage> batch, Instant deadline);
}

public interface DeliveryTransportFactory extends ProviderFactory<DeliveryTransport> {
    /** Fields this transport adds to the realm settings tab, prefixed with its id. */
    List<ProviderConfigProperty> realmSettings();
    /** Rejects settings outside the operator policy; runs on save and again before each send. */
    void validate(RealmDeliverySettings settings, OperatorPolicy policy) throws InvalidSettingsException;
}

public sealed interface DeliveryResult permits Delivered, Retry, Dead {}
```

`EventDeliveryTransportSpi` registers the SPI as `event-delivery-transport`. Each transport must apply connect and
request timeouts, and return by the deadline (added in TASK-060). The dispatcher sets the deadline one
`send-timeout-ms` after the send starts, and at least one `send-timeout-ms` before the lease ends. A message not
sent by then gets a retry.

**DNS rebinding.** The `http` transport checks the resolved address against the policy (§4.7) and connects to that
same address, keeping the `Host` header and TLS server name. `java.net.http` cannot connect to a chosen address,
so TASK-060 uses a small HTTP/1.1 client over a socket. It resolves the host at send time and connects to an
address that passes the policy. The URL's host is the `Host` header, the TLS server name and the name the
certificate is checked against.

| Transport | Sends | Delivered | Retry | Dead |
|---|---|---|---|---|
| `http` (core) | one POST per message, in order, JSON envelope; headers `X-Keycloak-Event-Id`, `X-Keycloak-Signature: t=<ts>,v1=<hex HMAC-SHA256(secret, ts + "." + body)>`; connect 2 s, request 5 s; redirects not followed; after a retry, the rest of the batch is not sent and is retried | 2xx | timeout, connection or TLS error, 408, 429, 5xx (`Retry-After` honoured); settings or address refused by policy at send time (changed in TASK-060, as for every transport since TASK-059) | any other status, 3xx included |
| `aws-sqs` | `SendMessageBatch` (10 per call); body = envelope; attributes `eventId`, `type`, `realm`, `occurredAt`; FIFO queue (`.fifo`): `MessageGroupId` = user id (or realm), `MessageDeduplicationId` = event id. SDK retries off; connect 2 s, read 5 s, the call bounded by the deadline; on a FIFO queue, after a call with a retry the rest of the batch is retried unsent (TASK-064); a FIFO call carries at most one event per group, so a refused entry cannot swap two of a user's events (TASK-068) | entry succeeded | throttling, 5xx, timeout, SQS not reached, `senderFault=false` entries, any other error (TASK-064: an unknown 4xx is retried, not dropped) | 403, `AccessDenied`, `NonExistentQueue` / `QueueDoesNotExist` (the JSON protocol's name), `senderFault=true` entries |
| `gcp-pubsub` | REST `topics.publish` (100 per call); data = envelope; same attributes; `orderingKey` = user id when `gcp-pubsub.ordering` is on; token from Application Default Credentials, cached until expiry, sent only over https (TASK-065: the emulator over http gets none); connect 2 s, call 5 s, the token lookup within the deadline; redirects not followed; with ordering, after a failed call the rest of the batch is retried unsent | 2xx (a call succeeds or fails as a whole) | 429, 5xx, `UNAVAILABLE`, timeout; (TASK-065) 401, no token, any other status | 403, 404 |

### 4.5 Realm settings (admin console and Admin REST API)

- **One component per realm.** Its provider type is `org.keycloak.services.ui.extend.UiTabProvider` and its
  provider id is `Event delivery`, because the console shows the id as the tab title; in Realm settings,
  `?tab=event-delivery`. A second component in a realm is refused on save.
- **Fields:**
  - `enabled`;
  - `transport`: a list of the transports installed on the server;
  - `events`: a multi-select of envelope types (§4.6);
  - each transport's own fields, prefixed with its id:
    - `http.url` and `http.secret` (a password field; a vault reference such as `${vault.events-secret}` is
      resolved with `session.vault()`);
    - `aws-sqs.queueUrl` and `aws-sqs.region`;
    - `gcp-pubsub.topic` (`projects/<p>/topics/<t>`) and `gcp-pubsub.ordering`. SQS ordering follows from the
      queue type (FIFO), and HTTP has none.
  - The tab is built at `postInit` from the installed transport factories, so a new transport jar adds its fields
    without touching the core.
- **Validation on save** (`validateConfiguration`): required fields for the chosen transport, the formats, and the
  operator policy (§4.7).
- **Visibility.** The tab appears when the operator enables `declarative-ui`. Without it, the same component is
  managed over the Admin REST API (`/admin/realms/{realm}/components`), realm import, or Terraform. The README
  shows both.
- **No cache of its own** (changed in TASK-058). The component lives in Keycloak's realm cache, which is
  invalidated across the cluster on every change, so a read per mapped event is a lookup in memory.
- **Listener registration.** On 26.8 the listener is global (`isGlobal`), so it runs for every realm. 26.0 has no
  global listeners and calls only the listeners a realm names, so enabling delivery there adds `event-delivery`
  to the realm's event listeners (TASK-058).
- **Operator policy.** Each transport declares its policy options in `getConfigMetadata()`, as Keycloak SPIs do.
  Their values, from `spi-event-delivery-transport-<id>-*`, are read at start and passed to `validate`.
- **Validation messages.** Keycloak formats a validation message with `MessageFormat`, so a transport's message
  is passed as a parameter, and braces or quotes in it are shown as written.
- **Secret on export** (checked in TASK-057 on 26.0.5 and 26.8.4):
  - the Admin API and partial export mask the secret;
  - a full `kc.sh export` writes it in clear.
  The README therefore tells operators to store a vault reference (`${vault.<key>}`), so an export holds only the
  reference.

### 4.6 Envelope v1

```json
{
  "specversion": "1",
  "id": "3b0c…",
  "type": "user.updated",
  "source": "keycloak",
  "realm": "demo",
  "occurredAt": "2026-12-26T10:00:00.123Z",
  "userId": "8f1e…",
  "changes": ["email", "firstName"],
  "origin": { "kind": "user", "keycloakType": "UPDATE_PROFILE" }
}
```

| Envelope type | From user events | From admin events (resource `USER` unless noted) |
|---|---|---|
| `user.created` | `REGISTER` | `CREATE` |
| `user.updated` | `UPDATE_PROFILE` (`changes` from the event's detail keys) | `UPDATE` (no `changes`: the admin event has no previous state) |
| `user.email_changed` | `UPDATE_EMAIL` | — |
| `user.email_verified` | `VERIFY_EMAIL` | — |
| `user.password_changed` | `UPDATE_PASSWORD`, `UPDATE_CREDENTIAL` (password) | `ACTION` on `reset-password` |
| `user.deleted` | `DELETE_ACCOUNT` | `DELETE` |
| `user.roles_changed` | — | `CREATE`/`DELETE` on `REALM_ROLE_MAPPING`, `CLIENT_ROLE_MAPPING` |
| `user.groups_changed` | — | `CREATE`/`DELETE` on `GROUP_MEMBERSHIP` |
| `user.locked` | `USER_DISABLED_BY_TEMPORARY_LOCKOUT`, `USER_DISABLED_BY_PERMANENT_LOCKOUT` | — |

- `origin.keycloakType` carries Keycloak's own name, for debugging.
- For admin events the user id comes from the resource path (`users/{id}`, `users/{id}/role-mappings/…`,
  `users/{id}/groups/{group}`).
- `changes` holds field names only. `UPDATE_PROFILE` details carry values such as `updated_email`: the mapper keeps
  the field name and never copies the value.
- No values are sent, only names: no emails, no names, no previous values. A consumer that needs the current
  values reads the Admin API.
- The schema is published in the repository (`docs/envelope-v1.json`) and versioned by `specversion`.

### 4.7 Operator policy (server-wide, not editable in the UI)

SPI options, set at start (CLI or `KC_SPI_…` environment variables). A transport's options belong to its provider
of the `event-delivery-transport` SPI, so `http.allowed-hosts` below is
`KC_SPI_EVENT_DELIVERY_TRANSPORT_HTTP_ALLOWED_HOSTS`; this spelling works on 26.0.5 and 26.8.4 (checked in
TASK-060):

| Option | Default | Effect |
|---|---|---|
| `http.allowed-hosts` | empty | When set, the webhook host must match one entry (exact or `*.suffix`) |
| `http.allow-private-addresses` | `false` | Loopback, private, link-local and metadata addresses are refused. The address is resolved and checked again at send time, against DNS rebinding |
| `http.require-https` | `true` | `http://` refused (the stand sets `false` for its own receiver) |
| `aws-sqs.allowed-accounts`, `aws-sqs.allowed-regions` | empty (any) | Account id and region taken from the queue URL |
| `aws-sqs.endpoint-override` | none | For ElasticMQ or LocalStack in tests; never settable per realm |
| `gcp-pubsub.allowed-projects` | empty (any) | Project from the topic name |
| `gcp-pubsub.endpoint-override` | none | For the emulator in tests |
| dispatcher: `interval`, `batch-size`, `threads`, `lease`, `max-attempts`, `retention-days`, `max-rows-per-realm`, `outbox-timeout-ms` | as in §4.2–4.3 | |

Cloud credentials come only from the default chains: AWS environment, web identity or instance profile; GCP ADC.

### 4.8 Client (`keycloak-php-client`, minor release 0.8.0)

Amended in TASK-061 (2026-12-27): namespaces, the verifier's clock and secrets, and the feed's shape.

- `Webhook\WebhookSignatureVerifier::verify(string $body, ?string $signatureHeader, string|list<string> $secrets)`:
  - the clock (PSR-20) and the replay window (300 s by default, both ways) are constructor arguments;
  - it parses `t=` and any number of `v1=` entries, ignores unknown keys, and compares with `hash_equals`;
  - several secrets are accepted, for rotation (§4.9);
  - it throws `WebhookSignatureException` with a reason code: `malformed`, `expired`, `from_the_future`,
    `mismatch`.
- `Event\EnvelopeParser::parse(string $json): KeycloakEvent` (and `fromArray()`) returns typed, read-only events,
  one class per envelope type, with the common fields on `KeycloakEvent`.
  - An unknown `type` gives `UnknownKeycloakEvent`, never an exception, so new types do not break old consumers;
    unknown fields are ignored for the same reason.
  - An unknown `specversion` gives `UnsupportedEnvelopeVersionException`, a broken envelope
    `MalformedEnvelopeException`; both extend `EnvelopeException` (the bundle answers 400).
  - The namespace is `Event`, not `Webhook`: the same parser serves SQS and Pub/Sub consumers and the feed.
- `Event\StoredEventMapper` maps Keycloak's stored events (Admin API JSON) to envelope arrays with the table of
  §4.6. It drops `changes` over 16 KiB, as the listener does. The shared mapping vectors
  (`keycloak-event-delivery/docs/mapping-vectors.json`, raw events captured on 26.8.4) keep it and the Java
  listener in step; the client keeps copies, and the stand's `make events-vectors-check` compares them.
- `Event\KeycloakEventFeed::read(string $realm, EventFeedCursor $cursor, int $limit = 500): EventFeedPage`
  (ADR 0015):
  - it reads `/events` and `/admin-events` with `direction=asc`, a millisecond `dateFrom` and `first`/`max`
    paging, filtered to the mapped user event types and resource types;
  - each read starts `overlap` (60 s) before the cursor; ids already read are skipped. The cursor
    (`EventFeedCursor`) holds the newest time and the ids read inside the overlap, and is stored with
    `toArray()`/`fromArray()`;
  - each kind is paged until `limit` new events are read. When a kind stops at its limit, events of the other kind
    after the last time it read wait for the next read, so the merged order holds; `hasMore()` says to read again;
  - a 400 on the query, an event without `id`, or events not oldest first give `EventFeedUnsupportedException`
    (Keycloak 26.0.5 answers 400 to a millisecond `dateFrom`).
  - It reads through `EventStoreHttpClientInterface`, from `KeycloakHttpClientFactory::createEventStoreHttpClient()`.
    The client needs `view-events`, and on 26.8 the `kc-admin-api` default scope.
- Pure PHP, no new dependencies. The verifier, parser, mapper, feed and cursor are in the mutation gate.

### 4.9 Bundle (`symfony-keycloak-bundle`, minor release)

- **Webhook route.** `keycloak_bridge.events.webhook` with a configurable path (default `/keycloak/events`).
  - It verifies the signature and parses the envelope. Secrets come from env vars. A list of secrets (current,
    previous) is accepted, so the secret can be rotated without a window in which every event gets 401 and goes
    dead.
  - It deduplicates by realm and event id in a cache pool, then dispatches the client's event object
    (`UserCreated`, …) to the event dispatcher, or to the Messenger bus named in `messenger_bus` (changed in
    TASK-062: no `KeycloakUser*` wrappers, the client's classes are the contract). The id is stored only after
    dispatch, so a failed event is dispatched again on the next try.
    The TTL defaults to 4 days, longer than the dispatcher's retry horizon (about 3 days). Handlers must still be
    idempotent: the cache can be cleared.
  - It answers 2xx once dispatched. A duplicate gets 2xx without dispatching. A bad signature gets 401; a
    malformed body, 400; a body over 64 KiB, 413. A handler that throws gives 500, so Keycloak retries.
  - Config (TASK-062): `keycloak_bridge.events` with `enabled`, `path`, `secrets`, `tolerance`, `dedupe_pool`,
    `dedupe_ttl`, `messenger_bus`, `catch_up` and `reconcile`. The route is imported with
    `type: keycloak_bridge_events` and exists only when secrets are set.
- **`KeycloakEventHandler` service** for SQS and Pub/Sub consumers that the application runs itself. It takes the
  body and runs the same parse, dedupe and dispatch.
- **`keycloak:events:catch-up` command** ([ADR 0015](../adr/0015-catch-up-through-keycloak-stored-events.md)).
  - It reads Keycloak's stored events through the client's `KeycloakEventFeed`: ascending from a cursor (`time`,
    `id`), re-reading a 60 s overlap and dropping ids already seen.
  - It stores the cursor through a `CatchUpCursorStoreInterface` (a cache pool by default) and runs the same
    dedupe and dispatch as the webhook route. It is safe to run on a schedule.
  - It reads with its own client, holding only `view-events` (and `kc-admin-api` on 26.8), configured under
    `catch_up`. Without a stored cursor it asks for `--since` or `--from-start` instead of guessing (TASK-062):
    a lost cursor means a store that was emptied, and the operator must also run the reconcile.
  - On a Keycloak without the newer events API it stops with an "unsupported" error that points to the reconcile.
- **`keycloak:events:reconcile` command.** ADR 0013 makes it part of the contract.
  - It pages through Keycloak users through the client and dispatches `KeycloakUserReconciled` for each, with
    `--since` limited to users created after a date where possible.
  - Through an optional `LocalUserIteratorInterface`, it reports local users missing in Keycloak
    (`KeycloakUserMissing`). Each id the walk did not see is asked for by id first, and reported only on a 404, so
    a user created during the walk is not reported (TASK-062).
  - It is idempotent and safe to run on a schedule.
- No local entity is written by the bundle. The application's handlers do that, through its mapper.

### 4.10 Stand

- **Extension jars.** `make events-extension` downloads them, pinned with checksums like the legacy-hash jar
  (release 0.1.0 since TASK-067, 0.2.0 since TASK-068); `make events-extension-local` builds them from `EVENTS_SRC` for unreleased
  changes.
- **Events overlay** (changed in TASK-060 from a compose profile, because the Keycloak nodes need extra options).
  `docker-compose.events.yml`, layered by `make events-up`, adds:
  - the stand receiver `events-receiver`, which checks signatures and answers as the checks tell it;
  - the `http` operator policy that lets Keycloak reach the receiver (`allowed-hosts=events-receiver`, private
    addresses and plain http allowed);
  - a short lease and send timeout, so the node-kill check takes seconds.
  - (TASK-064) ElasticMQ with the queues `keycloak-events.fifo` and `keycloak-events`, the `aws-sqs`
    endpoint override pointed at it, and placeholder AWS credentials in the environment;
  - (TASK-064) a stand CA in Keycloak's `truststore-paths`, and the receiver also on TLS: 8443 signed by that CA,
    8444 self-signed. `scripts/events-tls.sh` writes the certificates into `events-tls/` (not committed).
  - (TASK-065) the Pub/Sub emulator, with the `gcp-pubsub` endpoint override pointed at it over http. It keeps
    topics in memory; the bootstrap creates the topic and an ordered subscription.
  `declarative-ui` comes with the event flow.
- **`make events-e2e`** (TASK-060) runs `scripts/test-events.py` in its own realm on both nodes. It checks:
  - the policy on save;
  - signed delivery and one sender per event;
  - retry, then delivery; dead after 410;
  - a node killed mid-send;
  - the broken and locked outbox table;
  - (TASK-064) `truststore-paths` reaches the transport: the CA-signed receiver gets the event, the self-signed
    one gets no request and the row is retried with `TLS failed: SSLHandshakeException`.
- **Bootstrap** (`make events-bootstrap`, TASK-063, separate from `make bootstrap` because it needs the
  extension). For the demo realm: event storage for 7 days (user and admin events, with representations), the
  catch-up's reader client with only `view-events` (and `kc-admin-api`), and the component: `http` to the Symfony
  app's webhook route. The operator policy of the overlay allows the hosts `symfony` and `symfony8`.
- **`keycloak:events:flow`** (TASK-063). It changes a user in Keycloak (profile, email, role, password, delete) and
  asserts that the Symfony app's local copy follows and that each event arrived once. `--via=webhook` waits for
  each change; with delivery off, `--via=catch-up` runs `keycloak:events:catch-up` (and again, to show nothing
  arrives twice) and `--via=reconcile` runs `keycloak:events:reconcile` with a `LocalUserIterator`. The app's
  listener reads the user from Keycloak on every event, so repeats and reordering do no harm. `make events-flow`
  runs all three, then (TASK-064) `--via=sqs`: the bootstrap switches the realm to `aws-sqs`
  (`--transport aws-sqs`), and the flow reads the FIFO queue through the bundle's `KeycloakEventHandler`, checking
  that the `eventId` attribute is the envelope id and the message group the user id. The app's
  `keycloak:events:consume-sqs` is the same reader as a worker. Then (TASK-065) `--via=pubsub` with
  `--transport gcp-pubsub`: the flow pulls the subscription and checks the `eventId` attribute and the ordering
  key; `keycloak:events:consume-pubsub` is the worker. Both run through one `QueueEventConsumer` path.
- **Fitness runs** (§6) in `make events-fitness` (TASK-063), against the stand receiver, whose answers they set.

### 4.11 Build, CI and release

- **Gates.** The same as the legacy-hash extension, from the first commit: Spotless, SpotBugs with FindSecBugs,
  JaCoCo (floor set at the first green build, only goes up), enforcer, a reproducible build, and
  `osv-scanner` for the shaded libraries: `scripts/ci-local.sh` scans the built jars (their embedded
  `pom.properties`), and a known vulnerability fails the run (TASK-064). Keycloak's own artifacts are `provided`
  and not scanned: the operator picks the Keycloak version.
- **Matrix.** `./mvnw verify` runs on Keycloak 26.0.5 and 26.8.4, all modules. `scripts/ci-local.sh` already runs
  Maven projects and handles multi-module builds.
- **Integration tests** that need Keycloak run on the stand (`make events-e2e`), not inside Maven. Local CI has no
  Docker-in-Docker.
- **Release 0.1.0.** Three jars, each with a `.sha256`, on the GitHub Release, after the owner approves. The tag
  ruleset applies.

## 5. Test plan (test pyramid)

| Level | What | Where |
|---|---|---|
| Unit (Java) | envelope mapping per Keycloak type; no values in payloads; 16 KiB bound; settings parsing and validation; operator policy (hosts, private addresses, DNS rebinding check, accounts, projects); backoff and jitter bounds; circuit breaker; result mapping per transport (HTTP codes, SQS entry faults, Pub/Sub codes); HMAC signature vectors shared with PHP | extension, `./mvnw verify`, 26.0.5 and 26.8.4 |
| Unit (Java) | the listener never does I/O: a transport double that fails the test if called on the request path | extension |
| Unit (PHP) | signature verifier: valid, expired, future, tampered, wrong secret, malformed header; vectors shared with Java; parser per type, unknown type, unknown version | client, mutation gate |
| Unit (PHP) | route: 2xx, duplicate, 401, 400; Messenger switch; handler for SQS/Pub/Sub bodies; reconcile paging | bundle, both Symfony lanes |
| Integration (stand) | broken outbox table: login and admin create succeed and an ERROR is logged; a rolled-back admin change records nothing; locked table: login within timeout plus baseline; two nodes: no event sent twice outside documented retries; node killed during a send: rows sent after the lease expires | `make events-e2e`, both Keycloak versions |
| Integration (stand) | each transport delivers to its target (Symfony route, ElasticMQ, Pub/Sub emulator); policy rejects a private address on save and at send | `make events-e2e` |
| e2e | `keycloak:events:flow` on all three transports | stand |

Red first: the shared signature vectors and the "broken table does not fail login" test are written before the
code that makes them pass.

## 6. Fitness functions

From EPIC-008's acceptance criteria and the ADRs' compliance sections:

1. **Latency.** Login latency, at p50 and p95 over 500 password-grant logins, with the target down and with the
   target answering after 30 s, stays within the no-listener baseline plus 10 % (`make events-fitness`).
2. **Restart.** No event is lost across a Keycloak restart; at-least-once with stable ids.
3. **One sender.** On two nodes each event is sent by one node, apart from retries after an expired lease.
4. **No secrets in payloads.** A payload check over every envelope produced in the flow: no `@`, no credential
   keys, no values from the user's representation.
5. **Bounded table.** With the target down, the table stays within `max-rows-per-realm`, and dropping logs ERROR.
6. **Broken outbox.** With the outbox table broken or locked, logins succeed (ADR 0013).

Automated in TASK-063: 1, 2, 4 and 5 in `make events-fitness`; 3 and 6 in `make events-e2e`. Notes:
- Logins record no event (no mapped type), so 1 also measures admin user updates, which do.
- 1 allows the stand a fixed slack (5 ms by default) on top of the 10 %: a few milliseconds of laptop jitter exceed
  10 % of a 20 ms request. The three modes take turns over `FITNESS_ROUNDS` rounds (4) with their samples pooled,
  so drift during the run falls on every mode alike (EPIC-008 acceptance check, 2026-12-28).
- 5 inserts the rows directly, due, in a paused realm, so the dispatcher lists them on every tick (TASK-059), and
  checks that another realm's event is still delivered within seconds.

## 7. Rollout

Tasks, in order. Each is a PR with local CI and a five-role review; releases wait for the owner.

1. **TASK-057.** Repository skeleton: multi-module build, gates, CI file with SHA-pinned actions, an empty SPI and
   module READMEs. Check the secret-export behaviour (§4.5) and Micrometer on both versions (§4.3).
2. **TASK-058.** Core recording: settings component and tab, envelope mapping, listener, after-commit insert with
   timeout, Liquibase table. README: install, uninstall (the table stays until dropped by hand), and settings
   over the REST API. The stand part moved to TASK-060: delivery needs an installed transport.
3. **TASK-059.** Dispatcher: claim with lease and `SKIP LOCKED`, settle, backoff, circuit breaker, retention, bound.
   Two-node checks by hand; the automated two-node test joins `make events-e2e` with TASK-060.
4. **TASK-060.** `http` transport and operator policy. Shared signature vectors. Stand: the events overlay, the
   stand receiver, and `make events-e2e` with the two-node, node-kill, broken-table and locked-table checks (moved
   from TASK-058 and TASK-059). The demo realm's bootstrap moved to TASK-063.
5. **TASK-061.** Client 0.8.0: verifier, parser, the stored-event mapper with the shared vectors, and
   `KeycloakEventFeed` (ADR 0015). Release after the owner approves.
6. **TASK-062.** Bundle: route, handler, dedupe, events, catch-up, reconcile. Release after the owner approves.
7. **TASK-063.** Stand: `keycloak:events:flow` over HTTP, and the fitness functions.
8. **TASK-064.** `aws-sqs` transport, ElasticMQ in the flow, and a least-privilege IAM policy in the README
   (`sqs:SendMessage` on one queue).
9. **TASK-065.** `gcp-pubsub` transport, the emulator in the flow, and the IAM role in the README
   (`roles/pubsub.publisher` on one topic).
10. **Release 0.1.0** of the three jars after the owner approves. The stand then pins them, and EPIC-008 is checked
    against its criteria.

HTTP delivery (steps 1–7) is useful on its own. The cloud transports follow without changes to the core.

## 8. Risks

| Risk | Mitigation |
|---|---|
| Keycloak changes an internal SPI (`eventsListener`, `jpa-entity-provider`, `ui-tab`) | Build and test on the oldest and latest supported version; the settings are an ordinary component, so the tab can change without losing data |
| `declarative-ui` changes or is removed | The settings stay manageable over the Admin REST API; only the tab would need work |
| `SKIP LOCKED` behaves differently on MySQL, MariaDB, MSSQL or Oracle | The JPA lock-timeout hint is portable; the README states the tested databases (Postgres on the stand) and the rest as untested |
| The after-commit insert adds 2–3 ms to every recorded event | Only selected event types are recorded (no login events); fitness function 1 measures the real cost |
| A realm admin aims events at an internal or foreign target | Operator policy (§4.7), checked on save and at send |
| Shaded SDKs fall behind on security fixes | `dependency-check` in local CI; the jars are refreshed at the audit after each milestone |
| An event lost between the two commits (node crash) | Reconcile (§4.9), documented as part of the contract |
| A slow target makes a batch outlive its lease, and another node sends the same rows | Time budget per batch, and settle only rows this node still owns (§4.3) |
| Secret rotation sends every event dead (401) | The bundle accepts the current and previous secrets (§4.9) |

## 9. Open questions

Decided by the owner on 2026-12-26, as proposed:

1. **Login events.** None are delivered (non-goal). Should `user.locked` stay, as the only security-flavoured
   event? Proposal: yes.
2. **Artifact names.** `keycloak-event-delivery-*.jar` in the repository `keycloak-event-webhook`. Rename the
   repository to `keycloak-event-delivery`, now that it is no longer only webhooks? GitHub keeps redirects.
   Proposal: rename now, before anything links to it.
3. **Defaults** to confirm: `max-attempts` 20 (about 3 days), `retention-days` 7, `max-rows-per-realm` 100 000,
   `outbox-timeout-ms` 200.

Deferred (backlog, after 0.1.0): an Admin REST endpoint to list and requeue dead rows; a "send test event" button.
The declarative tab cannot host either.

## 10. Review (five roles, 2026-12-26)

- **Prototyper:** the risky parts were proven in TASK-055 and TASK-056. HTTP delivery (rollout 1–7) is a usable
  slice on its own.
- **Builder:** fixed in this draft:
  - the dispatcher could send a realm's rows after delivery was switched off. The claim now skips them;
  - a batch could outlive its lease (50 messages × 7 s > 60 s), so another node would send the same rows. Added
    the time budget, and settle now checks ownership;
  - the user id source for admin events and the rule on `UPDATE_PROFILE` detail values are now stated.
- **Sweeper:** `ordering` moved from a realm-wide field to `gcp-pubsub.ordering`, the only transport where it is a
  choice.
- **Grower:**
  - added metrics, tagged by realm, and the IAM policies in the READMEs;
  - the dead-letter requeue and a test button are deferred.
- **Maintainer:**
  - the dedupe TTL was shorter than the retry horizon, so it now lasts longer;
  - secret rotation would have sent events dead, so the bundle now accepts two secrets;
  - DNS rebinding needs the checked address to be the one connected to;
  - dropped rows are repaired by reconcile;
  - uninstall is documented.
