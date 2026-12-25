# 0009. Demo users live in a `demo` realm; the bridge's service account has least privilege

## Status

Accepted (2026-12-25)

## Context

The stand puts everything into `master`:
- the bridge's confidential client;
- the users the flows create;
- the issuer the application trusts.

Bootstrap also grants the client's service account the realm role `admin`. In `master` that role administers
every realm on the server.

The stand is what adopters copy, and today it shows them two anti-patterns:
- application users in the administration realm;
- an application credential with server-wide admin rights.

A leaked client secret would give full control over Keycloak. And the flows never show which permissions the
bridge actually needs, so adopters cannot write a least-privilege setup either.

The bridge uses the admin API of one realm (client 0.3.0):
- users, and their realm roles;
- realm roles;
- the user profile (`/users/profile`);
- client scopes with their protocol mappers, and the realm's default and optional client scopes;
- the realm representation (`GET /admin/realms/{realm}`);
- the realm list (`GET /admin/realms`, which returns only the realms the caller may view).

## Alternatives

| Option | For | Against |
|--------|-----|---------|
| A. Keep `master` and `admin` | Nothing to change | Shows both anti-patterns; a leaked secret owns the server |
| B. `demo` realm; client and users there; the service account gets roles of the `demo` realm's `realm-management` client | Credential scoped to one realm; issuer and users separate from `master`; the role list documents what the bridge needs | Bootstrap must create the realm; settings and docs change |
| C. Client stays in `master`, users in `demo`; the service account gets `demo-realm` management roles in `master` | Users out of `master` | The application credential still lives in the admin realm; cross-realm roles are harder to read and copy |

## Decision

We will use option B:
- Bootstrap creates the realm `demo` if it is missing; the client, the users and the trusted issuer move
  there (`KEYCLOAK_BRIDGE_CLIENT_REALM`, `_USER_REALM`, `_MAPPER_REALM`, `_TOKEN_ISSUER`).
- The service account gets only roles of `demo`'s `realm-management` client. The minimal set, found by
  TASK-025, is shown below. Each `manage-*` role also grants the matching view and query rights, so
  `view-users`, `query-users`, `view-realm` and `query-clients` are not needed.

  | Role | Needed for | Evidence (TASK-025) |
  |---|---|---|
  | `manage-users` | users and their roles | without it, creating a user returns 403 |
  | `manage-clients` | client scopes and protocol mappers (the identifier claim) | without it, bootstrap fails on client scope `profile` |
  | `manage-realm` | user profile, realm roles, default client scopes | on a fresh realm, bootstrap fails with an authorization error |
- `admin` is no longer granted. On a stand bootstrapped before this ADR, the old client's service account in
  `master` loses `admin`, and bootstrap prints that it did. The old client is not deleted: it may hold an
  operator's settings, and removing it is the operator's call.
- `master` keeps only the bootstrap administrator. The client e2e keeps its own administrator setup.

Business value: the stand becomes a setup adopters can copy into production. A leaked application secret
then affects one realm, within the listed permissions, not the whole server.

## Consequences

- Positive:
  - smaller blast radius;
  - the docs gain a "permissions the bridge needs" list;
  - `master` stays clean.
- Negative:
  - existing local stands must run bootstrap again;
  - the `.env` realm and issuer values change (`.env.example` and the docs are updated). Users created in
    `master` by earlier runs stay there; they are test data.
- `manage-realm` is still broad: the user profile and the realm's default client scopes cannot be changed
  without it. It is listed with that reason.
- Follow-up: the bundle's bootstrap command (TASK-026) runs with the same service account.

## Compliance

- Holistic, triggered: `make demo` (advanced suite) and `make e2e` run with the reduced service account.
- Atomic, triggered: bootstrap fails if the service account holds `admin` or `realm-admin` after it ran.

## Notes

- Author: Claude (for the owner)
- Created: 2026-12-25
- Approved by / date: owner, 2026-12-25
- Related: roadmap step 2, EPIC-004, TASK-025, TASK-026, ADR 0007 (the identifier stays admin-editable only)
- Last modified: 2026-12-25 (minimal role set recorded)
