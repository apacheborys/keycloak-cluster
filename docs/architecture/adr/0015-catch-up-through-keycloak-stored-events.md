# 0015. Consumers catch up through Keycloak's stored events

## Status

Proposed

## Context

- The owner wants consumers that were offline to catch up on every event they missed (2026-12-26). The owner
  assumed that Keycloak's own Admin API can return stored user and admin events. TASK-066 checked this on 26.0.5 and
  26.8.4.
- So far, the design (ADR 0012, ADR 0013, TDD-004) gives two ways to close a gap:
  - the outbox keeps retrying for about 3 days, and then marks the row dead;
  - a full reconcile walks every user. It cannot say what happened, only what is true now, and it sees deleted
    users only if the application lists its own users.
- What Keycloak offers (TASK-066):
  - **Endpoints.** `GET /admin/realms/{realm}/events` (user events) and `/admin-events` (admin events), with
    filters and `first`/`max` paging. The role `view-events` is enough; on 26.8 the client also needs the
    `kc-admin-api` client scope.
  - **Storage.** It is off by default (`eventsEnabled`, `adminEventsEnabled`), and nothing is stored while it is
    off. It is kept forever unless an expiration is set.
  - **Event ids.** `EventBuilder` gives every event its UUID before it is stored and before listeners see it, on
    both versions. So the id our listener sees is the id that Keycloak stores.
  - **26.8.4 has what a cursor needs:**
    - an `id` in the response;
    - `dateFrom` as epoch milliseconds;
    - `direction=asc`.
  - **26.0.5 has none of these:**
    - no `id` in the response;
    - `dateFrom` takes a day only;
    - results come newest first.
  - **Personal data.** Stored events carry personal data: IP addresses, usernames, and in `UPDATE_PROFILE` the
    previous and new values (for example the email). Admin events carry no representation unless "include
    representation" is on.

## Alternatives

| Option | For | Against |
|---|---|---|
| A. Only the full reconcile (today) | Nothing new | Says what is, not what happened. Deletes are missed without the app's own user list. It walks every user |
| B. **Keycloak's stored events through its Admin API** | Official and documented. Written by Keycloak, so it does not depend on our extension working. Same ids as our push | Storage must be on, with an expiration. The consumer reads personal data it does not need. Usable cursor only on newer Keycloak |
| C. Our own feed: delivered rows kept in a journal, served by a custom REST endpoint | Our envelope, no personal data, works on 26.0 | Duplicates Keycloak's store. Shares the after-commit gap of ADR 0013. Needs another internal SPI (realm REST resource). A cursor by commit order is hard: rows commit out of sequence |

## Decision (proposed)

1. **Catch-up reads Keycloak's stored events** (option B). The full reconcile stays as the last resort, for when
   storage was off or the events expired.
2. **One id for push and pull.** The envelope id is Keycloak's event id. This amends TDD-004 §4.2, which generated
   its own. The bundle's dedupe then drops an event that arrives both ways.
3. **One mapping, two implementations.**
   - The PHP client maps stored events to envelope v1 with the same table as the Java listener (TDD-004 §4.6), and
     keeps only ids and field names.
   - Shared test vectors keep the two in step: raw Keycloak event JSON in, envelope out.
4. **Client and bundle.**
   - The client gets a `KeycloakEventFeed`. It pages ascending from a cursor (`time`, `id`).
     - Each run re-reads an overlap before the cursor (60 s by default, configurable). This catches events that
       committed late, because a request's transaction may commit after newer events.
     - It drops ids it has already seen. Only the ids inside the overlap are kept, so the set stays small.
     - A transaction that lasts longer than the overlap can still be missed. The full reconcile covers that.
   - The bundle gets `keycloak:events:catch-up`. It stores the cursor through an interface (a cache pool by
     default), runs the same parse, dedupe and dispatch as the webhook route, and is safe to run on a schedule.
5. **Supported versions.**
   - The feed needs the newer API: an `id`, millisecond `dateFrom`, and ascending order. TASK-066 found these in
     26.8.4 and not in 26.0.5. The first version that has them is found when the feed is built.
   - On older Keycloak the feed stops with a clear "unsupported" error, and the docs point to the full reconcile.
   - So event-level catch-up does not cover 26.0. The push path does.
6. **What the operator sets in each realm** (documented, and checked by the extension, which warns in its log):
   - user and admin event storage on;
   - the stored user event types narrowed to the mapped ones, so login events do not fill the table;
   - an expiration for both event kinds, longer than the longest consumer outage to cover. Seven days is
     suggested. This setting is also the realm's audit retention, so the extension never sets it; the operator
     chooses it;
   - "include representation" off.
7. **The consumer's credentials.**
   - A dedicated service-account client holds only `view-events`, plus `kc-admin-api` on 26.8.
   - The docs say plainly that this role lets the client read IP addresses and changed values of every user in
     the realm. The mapper drops them at once, and nothing is logged or stored beyond the envelope.

## Consequences

- A consumer that was down for longer than the retry horizon still gets every event, as long as the stored
  events have not expired. Within the retry horizon, push already delivers it, and pull only confirms.
- Event storage adds rows to Keycloak's own tables. Narrowing the event types and setting an expiration bounds
  them.
- The consumer service holds a role that exposes personal data. This is the price of using the official API. The
  owner accepts it with this ADR, or picks option C.
- The mapping lives in Java and PHP, kept in step by the shared vectors.
- On Keycloak 26.0 there is no event-level catch-up, only the full reconcile.
- Catch-up can replay events older than the bundle's dedupe TTL (4 days). Handlers must be idempotent, as TDD-004
  already requires.

## Compliance

- **Shared vectors:** the same raw events give the same envelope in Java and PHP, on every build of both.
- **Stand:** with the consumer stopped, a set of changes is made; catch-up then dispatches each of them exactly
  once. Events already received by push are deduplicated.
- **Stand:** a feed against a Keycloak without the newer API fails with the "unsupported" error.
- **Unit (PHP):** no field other than ids and names leaves the mapper (no IP address, no username, no values).

## Notes

- Author: Claude (for the owner)
- Created: 2026-12-26
- Approved by / date: pending
- Related: ADR 0012, ADR 0013 (reconcile), TDD-004 (§4.2, §4.6, §4.9), TASK-066.
- For the owner: option B as proposed (the official API, its personal data exposure, newer Keycloak only), or
  option C (our own feed).
