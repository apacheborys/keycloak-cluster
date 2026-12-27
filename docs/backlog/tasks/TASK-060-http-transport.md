# TASK-060. Event delivery: `http` transport, operator policy, stand checks

| | |
|---|---|
| Status | Done 2026-12-27 — keycloak-event-delivery PR #4 and stand PR #61 merged by the owner |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) §4.4, §4.7, §4.10, rollout step 4 |
| Repos | `keycloak-event-delivery`, `keycloak-cluster` |
| Size | L |

## Scope

- **Transport SPI.** `send` takes the deadline by which the dispatcher needs the results. The deadline is one
  `send-timeout-ms` after the start, and at least one `send-timeout-ms` before the lease ends.
- **`http` transport** (core jar):
  - realm fields `http.url` and `http.secret`; the secret is a password field, or a vault reference resolved with
    `session.vault()`;
  - one POST per event, in order, with `X-Keycloak-Event-Id` and `X-Keycloak-Signature`
    (`t=<unix seconds>,v1=<hex HMAC-SHA256(secret, t + "." + body)>`);
  - the answers:
    - 2xx: delivered;
    - 408, 429, 5xx, a timeout, a refused connection or a TLS failure: retry, with `Retry-After` honoured;
    - any other status, redirects included: dead;
  - after a retry, the rest of the realm's batch is not sent: it gets the same retry;
  - timeouts: 2 s to connect, 5 s for the exchange, never past the deadline;
  - reasons carry the status or the kind of failure, never the response body.
- **Operator policy:** `allowed-hosts`, `allow-private-addresses` and `require-https`, checked on save and before
  each send:
  - the private ranges include loopback, link-local (cloud metadata), private, carrier-grade NAT, unique-local,
    documentation and reserved space, and IPv4 inside IPv6 (mapped, compatible, NAT64);
  - user info in a URL is refused, and the host must be ASCII.
- **DNS rebinding.** The host is resolved at send time, and the connection goes to an address that passes the
  policy. A small HTTP/1.1 client over a socket keeps the URL's host in `Host`, as the TLS server name, and for
  the certificate check. This avoids `java.net.http`, which cannot pin an address.
- **Shared signature vectors** in `docs/signature-vectors.json`, computed outside Java (Python `hmac`). The PHP
  verifier (TASK-061) uses the same file.
- **Stand:**
  - `make events-extension` builds the jar from `EVENTS_SRC` until 0.1.0 is pinned;
  - `docker-compose.events.yml` adds a stand receiver (`scripts/events-receiver.py`, which checks signatures),
    the operator policy for it, and a short lease;
  - `make events-e2e` runs `scripts/test-events.py` in its own realm `events-e2e`.

## Found and fixed on the stand

- **No PostgreSQL timeouts on a fresh 26.0.5 database.** Keycloak 26.0 updates the schema after this extension
  starts, so reading the database type at `postInit` failed, and the insert fell back to the JPA timeout. A locked
  table then held an admin request for 4.5 s.
  - Fix: the type is read at the first write, and kept once known (`DatabaseCheck`).
  - After the fix, the same check took 222 ms on a fresh database.
- **ERROR noise at a fresh start.** On a fresh 26.0.5 database, the dispatcher's first batches fail before the
  table exists.
  - Fix: batch failures during the first two minutes are logged as warnings.

## Checks done

- **`make events-e2e`** green on Keycloak 26.8.4 and 26.0.5, each on a fresh database (its own compose project),
  both nodes clustered. It checks:
  1. **Policy on save.** A host outside `allowed-hosts`, an `ftp://` URL and a short secret are each refused with
     400 and their reason.
  2. **Signed events.** Created, updated and deleted each arrive once, with a valid signature. The header id
     equals the envelope `id`.
  3. **Two nodes.** 30 users created alternately through both nodes. All 30 events arrived once, sent by both
     nodes (2 sender addresses).
  4. **503.** The event was retried with the same id, then delivered once the receiver recovered.
  5. **410.** The row went `DEAD` with `LAST_ERROR` `HTTP 410` and was not sent again.
  6. **Node killed mid-send.** The receiver held the request for 3 s; the sending node was killed. The other node
     sent the same id after the lease expired: 12.2–12.8 s later over the runs.
  7. **Broken table** (renamed). A login and an admin user create succeeded, and ERROR "was not recorded" was
     logged.
  8. **Locked table** (`ACCESS EXCLUSIVE` for 6 s). A login succeeded, and an admin create took 222–230 ms
     against a 17–25 ms baseline, with the ERROR logged.
- **Unit tests:** 209 on both lanes. They cover:
  - signature vectors and address ranges;
  - URL parsing and policy;
  - the client against local HTTP and HTTPS servers (a test certificate for `hooks.test`, a wrong name refused,
    an untrusted certificate refused, a slow target, a closed port, non-HTTP answers, an endless head, header
    injection);
  - status mapping, deadline, rebinding and vault resolution.
- **Local CI** (`scripts/ci-local.sh`) green on 26.0.5 and 26.8.4, twice after the last change. `make lint`
  green.

## Moved

- **Bootstrap of the demo realm's delivery** to the Symfony route moves to TASK-063, once the bundle has the
  route (TASK-062). Until then, `make events-e2e` uses its own realm and the stand receiver.
- **ElasticMQ and the Pub/Sub emulator** join the events overlay with TASK-064 and TASK-065.

## Review (five roles)

- **Prototyper.** The stand receiver is a stand-only stand-in; the Symfony route replaces it in TASK-063. The jar
  is built from source until 0.1.0 is pinned.
- **Builder.**
  - The two stand findings above are fixed, with tests.
  - Writes to the socket have no timeout of their own. A body of at most 16 KiB fits the socket buffer, and the
    lease bounds a stuck send. Recorded as a residual risk.
  - Not checked: whether Keycloak's `truststore-paths` reaches the JVM default trust store that the transport
    uses. To check in TASK-063, with a TLS receiver. Checked in TASK-064: it does (`make events-e2e`, test 9).
- **Sweeper.** A send resolved the host three times (the settings check, the URL parse, the address). The parse
  no longer resolves.
- **Grower.** Receivers get the event id as a header and test vectors for the signature. A "send test event"
  button stays in the backlog (TDD-004 §9).
- **Maintainer.**
  - SSRF defaults are strict, the address is pinned, redirects are not followed, header values are checked for
    line breaks, and no response body reaches logs or `LAST_ERROR`.
  - One connection per event, with no keep-alive: the fitness runs (TASK-063) measure it.
