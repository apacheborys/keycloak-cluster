# TASK-061. Client 0.8.0: webhook verifier, envelope parser, stored-event mapper, event feed

| | |
|---|---|
| Status | Done 2026-12-27 — keycloak-event-delivery #5, keycloak-php-client #56, stand #62 merged by the owner; client 0.8.0 released |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) §4.8 (amended), [ADR 0015](../../architecture/adr/0015-catch-up-through-keycloak-stored-events.md), rollout step 5 |
| Repos | `keycloak-php-client`, `keycloak-event-delivery`, `keycloak-cluster` |
| Size | L |

## Scope

- **Mapping vectors** (`keycloak-event-delivery/docs/mapping-vectors.json`): 33 stored Keycloak events as the
  Admin API returns them, with the envelope each must give, or none (10). Shapes were captured on a throwaway
  26.8.4; ids, addresses and values replaced with documentation values. The expected envelopes are computed
  outside Java and PHP (Python, from the table of TDD-004 §4.6). The listener's `MappingVectorsTest` reads them on
  both Keycloak lanes.
- **Client** (`keycloak-php-client`, namespaces `Webhook` and `Event`):
  - `WebhookSignatureVerifier`: `t=`/`v1=` header, HMAC-SHA256 over the raw body, `hash_equals`, a 300 s window
    both ways, several secrets for rotation, reason codes. Checked against the shared signature vectors.
  - `EnvelopeParser` and one read-only class per envelope type; `UnknownKeycloakEvent` for new types; typed
    exceptions for an unknown version or a broken envelope; a 64 KiB and depth bound before decoding.
  - `StoredEventMapper`: the listener's table, with only ids, type names and field names kept; the 16 KiB rule.
  - `KeycloakEventFeed`, `EventFeedCursor`, `EventFeedPage`, `EventFeedUnsupportedException`, and
    `EventStoreHttpClientInterface` from `KeycloakHttpClientFactory::createEventStoreHttpClient()`.
  - `docs/keycloak-events.md`: both paths, the realm settings and the client's rights; README and CHANGELOG.
  - The verifier, parser, mapper, feed, cursor and query DTO joined the mutation gate.
- **Stand:** `make events-vectors-check` compares the client's copies of both vector files with the extension's.

## Checks done

- Client local CI, PHP 8.4, 8.5 and 8.6: 917 tests, PHPStan max, rector, code style; line coverage 88.5 %
  (floor 85 %); MSI 97 % over the gated files (floor 95 %). The two surviving mutants of the new code are
  equivalent (casts).
- Extension local CI, Keycloak 26.0.5 and 26.8.4: 242 tests, 33 of them the mapping vectors.
- `make events-vectors-check`: the copies match.
- By hand, against throwaway Keycloak containers (`start-dev`), a service-account client holding only
  `view-events`:
  - **26.8.4:** the first read gave the 10 mapped events of the probe realm (user and admin, in time order; logins
    and client events left out; `UPDATE_PROFILE` with `["email","firstName"]`). A second read gave nothing. After
    three more admin changes, the next read gave exactly those three; the overlap re-read the two events before
    them and skipped them.
  - **26.8.4 without the `kc-admin-api` default scope:** 401, as TASK-027 found; documented.
  - **26.0.5:** `EventFeedUnsupportedException` (Keycloak answers 400 to a millisecond `dateFrom`).
  - The API facts the feed relies on were checked on 26.8.4: `dateFrom` in milliseconds is inclusive; `first` and
    `max` page in ascending order; `type` and `resourceTypes` filter.

## Moved

- **An automated catch-up check against a real Keycloak** goes to TASK-063: the stand flow runs the bundle's
  `keycloak:events:catch-up` with the consumer stopped and checks each change arrives once (ADR 0015 compliance).
  The client's own e2e suite provisions realms without event storage, so it is not extended here.
- **Release 0.8.0** after the owner approves.

## Review (five roles)

- **Prototyper.** No shortcuts left in the library. The real-Keycloak check was by hand; TASK-063 automates it.
- **Builder.** Found in review and fixed:
  - an answer that failed mapping put the whole stored-event body, with personal data, into the exception context;
    the event store now keeps only method, URI and status;
  - a store that ignores `first` would have looped forever; a repeated first page now gives "unsupported".
- **Sweeper.** Mutation testing removed a redundant `array_values` and a separate id set; nothing else to cut.
- **Grower.** One page of docs with working code for both paths and the exact realm settings; the bundle (TASK-062)
  wires them without new logic.
- **Maintainer.** Additive API only (minor release). Residual risk: if late commits shift a whole page during one
  read, the paging guard reports "unsupported"; the next run passes. The cursor's id list is bounded by the events
  of one overlap.
