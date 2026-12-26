# TASK-050. Client: tokens without role claims or the `account` client

| | |
|---|---|
| Status | In review — keycloak-php-client#49 (behaviour change: the owner decides at merge) |
| Epic | EPIC-007, item 9 (TASK-040 finding) |
| Repos | keycloak-php-client |
| Size | S |

## Decision proposed

- `JwtPayload` stops requiring `resource_access.account`. A missing `realm_access` reads as no realm roles
  (`['roles' => []]`), and a missing `resource_access` as no client roles (`[]`).
- **Why:**
  - Keycloak leaves these claims out when a realm drops its default roles, and every such token failed to parse.
    `verifyJwt()` therefore returned false, and the bundle rejected every user of that realm.
  - Neither the client nor the bundle reads the `account` client.
- **What stays:**
  - present values are checked as before: roles are lists of strings, client ids non-blank strings;
  - the getter types do not change;
  - signature, issuer, audience and expiry checks are untouched.
- **Behaviour change:** such a token is accepted with no roles, and through the bundle that user gets `ROLE_USER`.
  A policy that rejects users without roles belongs in the application's access control, not in token parsing.

## Scope

Only the role claims. The roadmap item "client token parsing is stricter than OIDC" remains open for `acr`,
`email_verified`, `preferred_username` and a UUID `sub`. That decision touches the getter types.

## Checks

- `composer check` is green (720 tests); mutation 96 %.
- `scripts/ci-local.sh` is green on PHP 8.4, 8.5 and 8.6.
- Client e2e: 47/47.

## Review (five roles)

- **Builder:**
  - the claims are optional, and their values are still checked strictly;
  - types are unchanged;
  - no findings.
- **Sweeper:** an unused requirement is gone. No findings.
- **Grower:** realms without default roles can use the library. No findings.
- **Maintainer:**
  - accepting more tokens is a behaviour change, described in the CHANGELOG under Fixed;
  - nothing can be forged by leaving claims out;
  - the owner approves it at merge.
- **Deferred:** the wider parsing question (roadmap).
