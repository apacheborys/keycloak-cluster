# TASK-016. Key selection by kid, kty, use, alg; key from n/e

| | |
|---|---|
| Status | Done 2026-12-24 — same branch as TASK-015 |
| Epic | EPIC-003 |
| Repo | keycloak-php-client |
| Depends on | TASK-014 |
| Implements | ADR 0008 rule 5; TDD-002 §4.1, §4.4 |
| Size | M |

## What

- `JwkDto`: `use`/`alg` optional; `JwksDto::fromArray()` skips unusable keys;
  `JwksDto::findSigningKey(kid, alg)`.
- Verification: reject unsupported `alg` before lookup; public key from `n`/`e`.

## Acceptance criteria

- AC5: `enc` keys, `alg` mismatches and non-RSA keys are never used.
- A JWKS with an EC key still parses; a key without `x5c` verifies.

## Tests

`JwksDtoTest`, `JwkDtoTest`, `KeycloakJwtVerificationServiceTest`.
