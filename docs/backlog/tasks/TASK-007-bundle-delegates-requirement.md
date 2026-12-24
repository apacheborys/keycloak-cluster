# TASK-007. Bundle maps `required` and drops its own sync

| | |
|---|---|
| Status | In review — symfony-keycloak-bundle#14 |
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

## Result (2026-12-24)

- Kept as one PR, bundle#14. Adapting to client 0.2 needed only the namespace move: the bundle never
  used the renamed interface directly. So the planned split was not necessary.
- `required` maps onto `AttributeRequirement` as in TDD-001 §4.3, covered by a 4-case data provider.
  The bootstrapper makes exactly one client call. Its own sync was removed:
  `synchronizeRequiredConfiguration()`, `requiredRulesAreEqual()`, `findAttribute()`, and the
  `KeycloakHttpClientInterface` constructor argument and its wiring.
  `grep updateUserProfileAttribute src/Service/KeycloakBootstrapper.php` returns nothing.
- `getRequired()` was replaced by `getRequirement()`.
- `docs/configuration.md` gained the mapping table and a warning about a required identifier
  attribute. Its example no longer sets `required: true` on `id`.
- Local CI is green on 8.4, 8.5 and 8.6: 92 tests, plus the consumer install.
- `scripts/ci-local.sh`: a new tag was not in the Composer cache, so Composer called the GitHub API
  anonymously and got 403 (rate limit). Without a token it will not fall back to cloning. Fix: in the
  throwaway copy, VCS repositories are marked `"no-api": true`, so Composer uses git over https.
  This needs no credentials.

## Review (5 roles)

- Builder: `required: false` now reaches Keycloak through the client's `optional()`. That is the
  path proven by the TASK-005 e2e test. Before, the bundle sent a `null` rule, which the client's
  merge kept, so `false` never removed anything on client 0.2.
- Builder/Maintainer: two BC breaks for code that builds these classes by hand: the
  `KeycloakBootstrapper` constructor and `getRequired()`. They go into the bundle 0.2.0 CHANGELOG
  (TASK-008).
- Grower: the behavior change for bootstrap users without `required` (a new attribute is now
  optional) and the `required: false` repair go first in the TASK-008 upgrade notes.
- Sweeper: about 90 lines of duplicate reconciliation are gone. `KeycloakHttpClientInterface`
  stays, because other bundle services use it.
- Maintainer: the bundle against a real Keycloak is checked in TASK-009 (stand on 0.2, FF-4). No
  bundle e2e exists.
- Prototyper: n/a.
