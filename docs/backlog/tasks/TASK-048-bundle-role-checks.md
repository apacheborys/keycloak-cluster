# TASK-048. Bundle: one place for role checks; client ^0.5.2

| | |
|---|---|
| Status | Done 2026-12-26 — symfony-keycloak-bundle#31 merged |
| Epic | EPIC-007, item 9 (sweeper pass) |
| Repos | symfony-keycloak-bundle (decision recorded for keycloak-php-client) |
| Size | S |

## What

- The bundle requires `apacheborys/keycloak-php-client` ^0.5.2 (was ^0.5). Users of the bundle thereby get the
  `acr` "0" fix (TASK-044).
- `KeycloakJwtAuthenticator::extractRoles()` only joins the realm roles and the client roles:
  - the client's `JwtPayload::fromArray` has asserted since 0.5.1 that both role claims are lists of strings, so the
    bundle's `is_string` filters could never fire;
  - its own trim, deduplication and `ROLE_USER` fallback repeated `KeycloakJwtUser`, which stays the one place
    that does them;
  - about 25 lines are removed.

## Decision: the client's debug logs before exceptions stay

TASK-044 listed the 10 debug logs that `KeycloakUserManagementService` writes just before a `LogicException`
(mapper mismatches, ambiguous lookups) as possible noise. On review they are not duplicates. They carry the realms
and the identifiers, masked through `LocalUserIdentifier::logValue`, that the exception messages leave out.
Removing them would lose that diagnosis. Moving the context into the messages would expose identifiers wherever
exceptions are shown. They stay, and no code changes.

## Checks

- Bundle `composer check` is green (223 tests).
- `scripts/ci-local.sh` is green on 6 lanes, coverage and mutation floors included.

## Review (five roles)

- **Builder:** one path for roles: the client checks them, `KeycloakJwtUser` normalises them. No findings.
- **Sweeper:** a second copy of the normalisation rules is gone. No findings.
- **Grower:** bundle users get the `acr` fix through the minimum version. No findings.
- **Maintainer:**
  - ^0.5.2 is a patch release in the same 0.5 line;
  - the debug logs stay, for the reasons above;
  - no findings.
- **Deferred:** none.
