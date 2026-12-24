# TASK-007. Bundle maps `required` and drops its own sync

| | |
|---|---|
| Status | Todo |
| Epic | EPIC-001 |
| Repo | symfony-keycloak-bundle |
| Depends on | TASK-006 |
| Implements | ADR 0004; TDD-001 §4.3 |
| Size | M |

## What

- `composer.json`: `apacheborys/keycloak-php-client: ^0.2`.
- `UserEntityAttributeConfig::buildEnsureAttributeDto()`: map `required` per TDD-001 §4.3
  (null → undeclared, false → optional, true → required always, array → required with rule).
- `KeycloakBootstrapper`: delete `synchronizeRequiredConfiguration()`, `requiredRulesAreEqual()`,
  `findAttribute()`; remove the `KeycloakHttpClientInterface` constructor dependency and its
  service wiring if unused afterwards.
- `docs/configuration.md`: describe `required` with the four values and the new default.

## Acceptance criteria

- `grep -n "updateUserProfileAttribute" src/Service/KeycloakBootstrapper.php` returns nothing.
- Mapping table covered by unit tests (4 cases).
- Container boot test green.

## Notes

Found 2026-12-24: client `main` already contains changes incompatible with bundle 0.1.1 (user-profile
DTOs moved from `DTO\Response\Realm\UserProfile` to `DTO\Realm\UserProfile`,
`RealmSettingsManagementHttpClientInterface` replaced). Bumping to client `^0.2` therefore also
means adapting the bundle to those moves — likely size L; split into "adapt to client main" and
"delegate requirement" when starting.

## Tests

Update `tests/Unit/Service/KeycloakBootstrapperTest.php` and
`tests/Unit/Model/UserEntityConfigTest.php`; drop tests of the removed sync and replace them
with DTO-mapping assertions.
