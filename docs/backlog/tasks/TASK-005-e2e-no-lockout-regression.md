# TASK-005. E2E regression: no lock-out, upgrade path heals

| | |
|---|---|
| Status | Done 2026-12-24 — client branch `feat/identifier-requirement` |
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

## Result (2026-12-24)

`tests/E2E/IdentifierAttributeLockoutE2ETest.php`, 5 tests green (full e2e 45/45, local CI on
PHP 8.4/8.5/8.6 green).

- Deviation: case 1 was not committed before TASK-002 (TASK-002…004 landed first). Red was proven
  instead by running it against the pre-TASK-003 service (hardcoded `required [admin, user]`):
  it fails on "the application can still sync the user".
- Finding: with `edit: [admin]` (0.1.1) Keycloak no longer blocks the login, but rejects admin
  updates of users without a value. The cases therefore check login **and** an admin update
  (TDD-001 §8.1). Case 3 runs for `required [admin]`, "always" (`{}`) and `optional`: Keycloak's
  stored form compares equal, no second write.

## Review (5 roles)

- Builder: e2e state across dependent tests (`$firstName`, write counter) is static by necessity of
  `#[Depends]`; cleanup removes the user and the attribute.
- Sweeper: the counting PSR-18 decorator calls back into the test class; acceptable for one test,
  move to `Tests\Support\Http` if a second test needs it.
- Grower: release notes must name the new symptom ("user sync fails with
  error-user-attribute-required") — added to TASK-006 via TDD-001 §8.1.
- Maintainer: the "always required" data set leaves the realm strict until the next data set; order
  is fixed by the provider and the last one heals.
