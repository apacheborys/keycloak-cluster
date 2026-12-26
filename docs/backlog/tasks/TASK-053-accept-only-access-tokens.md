# TASK-053. Accept only access tokens (`typ` "Bearer")

| | |
|---|---|
| Status | In review — keycloak-php-client#53, symfony-keycloak-bundle#35 |
| Source | Post-M5 audit, finding A1 (roadmap review log, 2026-12-26); taken before M6 by the owner |
| Repos | keycloak-php-client, symfony-keycloak-bundle |
| Size | S |

## Why

- Keycloak signs ID tokens with the same key and issuer as access tokens, and an ID token's audience is the
  client.
- An application whose allowed audiences include its own client id would accept an ID token as an access token.
- Checked on the stand (Keycloak 26.8.4) with a temporary user, deleted afterwards. The ID token carries
  `typ` "ID" and `aud` "backend", and has no `scope` claim. That missing `scope` was the only thing that made
  `JwtPayload` reject it.
- The backlog plans to relax that strictness, so the protection had to be explicit.

## What

- **Client:**
  - `KeycloakService::verifyJwt()`, the acceptance path, rejects every `typ` other than `Bearer` with the reason
    `token_type_not_allowed`. It does so before the audience check, with no network call. That covers `ID`,
    `Refresh`, `Logout` and the DPoP-bound type, whose proof the library does not check.
  - The low-level verifier, which is technical only, is unchanged.
  - The CHANGELOG has a Security entry and `docs/service-layer.md` states the rule. This is a behaviour change,
    so the release is 0.7.0.
- **Bundle:**
  - `KeycloakJwtAuthenticator` checks the same before it calls the acceptance service, and fails with
    `token_validation_failed`. This protects users on client 0.5.2 and 0.6.
  - The duplicate goes away when the bundle requires client 0.7 or newer (bundle 0.6).
  - `docs/security.md` lists the rule.

## Checks

- **Client:** 723 tests; MSI 96 %; ci-local green on 3 lanes; e2e against the stand 47/47.
- **Bundle:** 224 tests; MSI 93 %; ci-local green on 6 lanes.
- **Stand:** suite, suite-sf8 and jwt-policy green.

## Review (five roles)

- **Builder:**
  - the check sits in the policy layer, next to the issuer and audience checks;
  - the tests cover `ID`, `Refresh` and lowercase `bearer`, and the bundle test proves Keycloak is never asked.
- **Sweeper:** the bundle and client checks overlap on purpose until the bundle requires client 0.7.
- **Grower:** a firewall configured with its own client id as audience is now safe by default.
- **Maintainer:** DPoP-bound tokens are now rejected rather than accepted without a proof check, and the docs say
  so. No token that worked before stops working, except non-access tokens.
- **Deferred:** remove the bundle's copy in bundle 0.6.
