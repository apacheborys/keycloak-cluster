# TASK-051. Libraries: dead code, public API boundary, stale docs

| | |
|---|---|
| Status | Done 2026-12-26 — keycloak-php-client#50, symfony-keycloak-bundle#32, keycloak-cluster#49 merged |
| Epic | EPIC-007, item 9 (sweeper pass, last part) |
| Repos | keycloak-php-client, symfony-keycloak-bundle |
| Size | S |

## How

- I listed the public classes and methods of both libraries that are referenced by none of the client, its tests,
  the bundle or the stand apps.
- Most of them are public by design and stay:
  - getters of response DTOs (the OpenID configuration, user and token data);
  - the PSR-6 methods of `InMemoryCachePool`;
  - the named constructors of value objects (`KeycloakRequiredAction`, `KeycloakCredentialType`).

## Changed

- **Client:**
  - The 12 classes in `Http\Internal` and `Service\Internal` were not marked `@internal`, and no document said
    they are not public API. They are now marked, and `docs/architecture.md` has a "Public API" section saying so.
  - `KeycloakHttpCore::decodeJson()` had no caller and built an error context with made-up values. It is removed;
    the CHANGELOG lists it under Changed.
  - The `NormalizesValidatorConfig` trait is marked `@internal`.
  - `docs/testing-and-quality.md` lists today's commands. It still named `composer phpcs`, which is gone.
- **Bundle:**
  - `KeycloakJwtAuthenticationException::signatureValidationFailed()` and `REASON_SIGNATURE_VALIDATION_FAILED` are
    deprecated. The bundle no longer emits them, because a bad signature is reported as `token_validation_failed`.
    They are removed in 0.6.
  - `docs/quick-start.md` asked for client ^0.4. It now says ^0.5.2.

## Checks

`scripts/ci-local.sh`: the client is green on PHP 8.4, 8.5 and 8.6, and the bundle on 6 lanes.

## Review (five roles)

- **Builder:** one dead method is removed; the public-by-design surface is kept. No findings.
- **Sweeper:** dead code and stale commands are gone. No findings.
- **Grower:** the bundle quick-start no longer leads to a version conflict. No findings.
- **Maintainer:**
  - Found and fixed: the Internal namespaces carried no `@internal` and no document stated the boundary, so
    removing `decodeJson()` would formally have broken compatibility. Both are now marked and documented.
  - The bundle deprecates and does not remove.
- **Deferred:**
  - remove the deprecated bundle members in 0.6;
  - the wider "parsing stricter than OIDC" decision (roadmap).
