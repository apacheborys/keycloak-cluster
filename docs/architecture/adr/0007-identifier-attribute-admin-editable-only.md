# 0007. The identifier attribute is editable only by administrators

## Status

Accepted

## Context

The identifier attribute is the trust anchor that links a Keycloak identity to a local user:
the bundle authenticator resolves the local user from the `external_user_id` claim. The client
creates the attribute with `permissions.edit: [admin, user]`, so users can rewrite it through the
Account API and obtain tokens that impersonate other local users (SEC-001, reproduced on the
stand; advisories GHSA-9w52-vfcx-64q8, GHSA-f9cc-wgh4-rmfq). ADR 0002 says undeclared fields belong to the realm; but permissions of a trust anchor
cannot be left to chance, and every realm bootstrapped so far already carries the unsafe value.

## Alternatives

| Option | For | Against |
|--------|-----|---------|
| A. Document "set edit: admin yourself" | No code change | Every existing install stays exploitable; secure-by-default violated |
| B. **Create with edit: [admin]; always reconcile `edit` to exclude `user`** | Fixes new and existing realms on the next bootstrap | Overrides a realm-owned field (exception to ADR 0002) |
| C. Authenticator cross-checks `sub` with the persisted Keycloak id | Defense in depth | Does not help apps without persisted `keycloakId` (local-id fallback, docs/use-cases/07); not a fix on its own |

Bottom line: B fixes the cause for everyone; C is worth a separate decision later as defense in depth.

## Decision

We will create the identifier attribute with `permissions.edit: [admin]` and
`permissions.view: [admin, user]` (the value is already in the user's own token, so viewing
discloses nothing new). On every ensure we will reconcile `permissions.edit` so that it never
contains `user` and always contains `admin` (the application writes the attribute through the
admin API, which Keycloak refuses when `admin` may not edit it), keeping any other values the
realm added. This is a deliberate, documented
exception to ADR 0002: the library declares the permissions of the attribute it trusts.

## Consequences

- New and existing realms are fixed by upgrading and running bootstrap once.
- Self-registration and Account Console can no longer set the attribute; the application sets
  it through the admin API (already the case in all flows).
- Realm administrators who intentionally let users edit it will see that undone; documented.
- C (cross-check `sub`) is recorded as a decision to take in a later epic.

## Compliance

- Atomic, triggered: client unit tests — create payload `edit == [admin]`; reconcile removes
  `user` from `edit` and keeps other entries; no write when already safe.
- Holistic, triggered: client e2e — a user's Account API update of the attribute is rejected or
  ignored (stored value unchanged).
- Holistic, triggered: stand — impersonation attempt through `/api/protected/me` resolves the
  attacker's own local user or fails, never the victim.

## Notes

- Author: Claude
- Created: 2026-12-24
- Approved by / date: Borys, 2026-12-24
- Related: ADR 0002 (exception), 0003, 0005; SEC-001; EPIC-002; TASK-011…013
- Last modified: 2026-12-24 — clarified during TASK-011 review (Builder): `admin` is guaranteed in
  `edit`, otherwise removing `user` could leave the attribute uneditable for the application.
  Same intent as approved; flagged to the owner.
