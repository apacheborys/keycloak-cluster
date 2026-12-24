# TASK-015. Signing-key cache: set entry, TTL, refresh interval, stale grace

| | |
|---|---|
| Status | Todo |
| Epic | EPIC-003 |
| Repo | keycloak-php-client |
| Depends on | TASK-014 |
| Implements | ADR 0008 rules 1–3, 6; TDD-002 §4.1–4.3 |
| Size | L |

## What

- `SigningKeyCachePolicy` value object; `KeycloakClientConfig` carries it.
- Internal `SigningKeyCache` with the TDD-002 §4.3 algorithm; in-memory pool when none is given.
- `KeycloakHttpClientInterface`: remove `getJwk()`, add `findSigningKey()`, `getJwks(realm)`.
- Factory: optional logger and PSR-20 clock (`psr/clock`).

## Acceptance criteria

- AC1, AC2, AC4 of EPIC-003 proven by unit tests with a counting HTTP fake and a mutable clock.
- Tests written red first (they fail on 0.2.0 behavior).

## Tests

`tests/Http/Internal/SigningKeyCacheTest.php`, `tests/ValueObject/SigningKeyCachePolicyTest.php`.
