# TASK-005. E2E regression: no lock-out, upgrade path heals

| | |
|---|---|
| Status | Todo |
| Epic | EPIC-001 |
| Repo | keycloak-php-client |
| Depends on | TASK-001 for case 1 (written first, red on 0.1.0); TASK-004 for cases 2–3 |
| Implements | ADR 0003, 0005, 0006; TDD-001 §5, FF-3 |
| Size | M |

## What

New `tests/E2E/IdentifierAttributeLockoutE2ETest.php` in the disposable-realm suite:

1. **No lock-out**: create a user with a password (no identifier attribute), run
   `ensureUserIdentifierAttribute()` with defaults, obtain a password-grant token → success.
2. **Upgrade path heals**: put a 0.1-style rule (`required: [admin, user]`) on the attribute
   directly, assert the password grant fails with `invalid_grant`, run ensure with
   `AttributeRequirement::optional()`, assert the grant succeeds.
3. **Idempotent against real Keycloak**: a second ensure with the same declaration performs no
   write (guards the normalization risk in TDD-001 §8).

## Acceptance criteria

- Added by the TASK-004 review: on a real Keycloak, ensure with `optional()` removes an existing
  `required` rule (the explicit-requirement update of TDD-001 §4.2 amendment), and a user who
  lacked the value can log in afterwards.

- Tests skip (not fail) without `KEYCLOAK_E2E_*`, like the rest of the suite.
- Green against the stand: `docker compose exec -T -e KEYCLOAK_E2E_BASE_URL=http://localhost:8080 -e KEYCLOAK_E2E_ADMIN_USERNAME=admin -e KEYCLOAK_E2E_ADMIN_PASSWORD=admin -e KEYCLOAK_E2E_REPORT=/tmp/e2e.json -w /app/keycloak-php-client symfony vendor/bin/phpunit --testsuite e2e`.
- Case 1 is committed first and fails on the 0.1.0 code (proves it reproduces the bug), before
  TASK-002 starts; it turns green with TASK-003.

## Tests

This task is the test. Check whether the stand's E2E support (`E2EStand`, `KeycloakTestStand`)
already offers user creation with a password and a token request; extend support classes only
if missing.
