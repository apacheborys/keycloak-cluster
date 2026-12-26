# TASK-066. Check: Keycloak's stored-events Admin API as a catch-up path

| | |
|---|---|
| Status | Done 2026-12-26 — findings below; the design goes to ADR 0015 (Proposed) |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Repos | none (throwaway scripts, not kept) |
| Size | XS |

## Why

The owner wants an offline consumer to catch up on every missed event, and assumed that Keycloak's own Admin API
can return stored user and admin events.

## Setup

- Stock Keycloak 26.0.5 and 26.8.4 on Postgres 17, in dev mode, on a loopback port, with test passwords.
- A script that:
  - creates a realm, users and role mappings;
  - resets a password and deletes a user;
  - logs in, and makes a profile change through the account API;
  - triggers a brute-force lockout;
  - then queries `/admin/realms/{realm}/events` and `/admin-events` with every filter, as an admin and as a
    service account holding only `view-events`.
- `javap` on `EventBuilder` and `JpaEventStoreProvider` of both versions, to see where event ids come from.

## Findings

1. **The API exists on both versions.**
   - The endpoints are `GET /admin/realms/{realm}/events` and `/admin-events`.
   - Filters include user event type, admin operation and resource types, resource path and dates, with
     `first`/`max` paging.
   - The stored events include every type we map: `REGISTER`, `UPDATE_PROFILE`, admin `CREATE`/`UPDATE`/`DELETE`
     on users, role mappings, `reset-password`, and `USER_DISABLED_BY_TEMPORARY_LOCKOUT`.
2. **Nothing is stored by default.**
   - `eventsEnabled` and `adminEventsEnabled` are off, and changes made while they are off are never stored.
   - The expiration is unset, so stored events are kept forever.
   - When storage is on, all event types are stored by default: 91 on 26.0.5, 102 on 26.8.4.
3. **The versions differ where a cursor needs them to:**

   | | 26.0.5 | 26.8.4 |
   |---|---|---|
   | `id` in the response | no | yes |
   | `dateFrom` | `yyyy-MM-dd` only (epoch → 400) | `yyyy-MM-dd` or epoch ms |
   | `direction=asc` | ignored (newest first) | works |

4. **The ids match.**
   - `EventBuilder.send` sets a random UUID on the event before it calls the store and the listeners, on both
     versions.
   - The JPA store keeps that id (it generates one only if it is missing).
   - So the id our listener sees is the stored id. On 26.0.5 the API just does not return it. The same for admin
     events is to be confirmed when the listener is built (TASK-058).
5. **Permissions.**
   - `view-events` alone reads both endpoints; it does not grant `/users`.
   - On 26.8.4 a token without the `kc-admin-api` client scope gets 401 ("Expected audience not available"), the
     same rule the stand's bootstrap already handles.
6. **Personal data in stored events.**
   - User events carry the IP address and username.
   - `UPDATE_PROFILE` carries `previous_*` and `updated_*` values.
   - Admin events have no representation while "include representation" is off.

## Review (five roles)

- **Prototyper:** the owner's assumption holds, with limits, and these are now measured.
- **Builder:** matching ids allow one dedupe key for push and pull. The cursor (`time`, `id`, ascending) works only
  on the newer API.
- **Sweeper:** no own feed or journal is needed if the official API is used. That avoids a second store and
  another internal SPI.
- **Grower:** a consumer can catch up after an outage of any length within the expiration, without a full user
  scan.
- **Maintainer:**
  - `view-events` exposes IP addresses and changed values to the consumer. This is recorded in ADR 0015, for the
    owner to accept;
  - storage needs an expiration and narrowed types, or Keycloak's tables grow;
  - the throwaway stand is stopped, with its volumes left for the owner.
- **Review of ADR 0015, fixed in the draft:**
  - a fixed 5-second overlap would miss events from slow transactions. It is now 60 s and configurable, the set of
    seen ids is bounded, and reconcile covers what remains;
  - the event expiration is also the realm's audit retention, so the extension never changes it;
  - catch-up can replay events past the dedupe TTL, so handlers must be idempotent.
- **Repository rename:** GitHub redirects the old name until a repository with that name is created again in
  the account. The stand's living docs use the new name; history entries keep the old one.
