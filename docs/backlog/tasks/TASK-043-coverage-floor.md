# TASK-043. PHP libraries: a line-coverage floor that only goes up

| | |
|---|---|
| Status | Done 2026-12-25 — keycloak-php-client#44 and symfony-keycloak-bundle#28 merged |
| Epic | EPIC-007, item 4 |
| Repos | keycloak-php-client, symfony-keycloak-bundle, keycloak-cluster (`scripts/ci-local.sh`) |
| Size | S |

## What

- **Measured first** (unit suite, 2026-12-25): client 85.85 % of lines (4459/5194), bundle 85.52 % (1217/1423).
  The floor is **85 %** in both. It only goes up: raise it when coverage rises, never lower it to pass.
- **`phpunit.xml(.dist)`** gets `<source>` = `src`. Without it PHPUnit had nothing to measure.
- **`scripts/check-coverage.php`** is the same file in both libraries. It reads the Clover report and fails below the
  floor. It exits 2 when the report has no line data, so a run without a coverage driver cannot pass by accident.
  PHPStan, Rector, PHP CS Fixer and phpcs check `scripts/` too.
- **`composer test:coverage`** runs PHPUnit with pcov, then the check.
- **CI:** `coverage: pcov`, and a "Line coverage floor (once)" step on one lane: client PHP 8.4; bundle PHP 8.4 with
  Symfony 8.2.
- **`scripts/ci-local.sh`:** the images get pcov, and the tag suffix `-2` forces a rebuild. The coverage step runs on
  every lane that has pcov (8.4 and 8.5). The PHP 8.6 image has no `pecl` yet, so the step reports that it is
  skipped instead of failing.
- **Branch coverage** (`--path-coverage`) is not measured: with Xdebug it ran out of memory on both suites, and pcov
  measures lines only. Item 5, mutation testing, is the stronger signal for the code that matters.

## Where coverage is lowest (unit suite)

| Repo | File | Lines covered | Note |
|---|---|---|---|
| client | `Service/KeycloakUserManagementService.php` | 66.6 % (111 missed) | |
| client | `Http/Internal/RoleManagementHttpClient.php` | 29.2 % | Covered by the e2e on the stand, not by unit tests |
| client | `Http/Internal/UserProfileManagementHttpClient.php` | 54.9 % | Same |
| client | `Entity/KeycloakUser.php` | 63.5 % | |
| client | `Service/Internal/KeycloakUserLookup.php` | 60.4 % | |
| client | `Service/Internal/LocalUserMapperResolver.php` | 22.9 % | |
| bundle | `Model/UserEntityAttributeConfig.php` | 54.9 % (73 missed) | |
| bundle | `Mapper/CallsignedLocalUserMapper.php` | 38.7 % | |

These are the first candidates for the tests that raise the floor (EPIC-007 item 9, Sweeper pass), and for the
mutation-testing scope (item 5).

## Found on the way (bundle tests)

The bundle's test kernels compiled their container into a shared temporary directory that survived between runs.
A second run loaded the compiled container and skipped the bundle's extension and compiler passes. Two effects:
- coverage read 71.9 % instead of 85.5 %;
- the tests of that code depended on what had run before.

Each PHPUnit process now uses its own cache directory, and removes it when the process ends.

## Checks

- `make test REPO=keycloak-php-client` is green on PHP 8.4, 8.5 and 8.6. The coverage step reads 85.87 % on 8.4 and
  8.5, and reports that it is skipped on 8.6.
- `make test REPO=symfony-keycloak-bundle` is green on 6 lanes. Coverage reads 85.52 % on Symfony 7.4 and 8.2, run
  after run.
- `make e2e` with the changed client: 47/47.
- `check-coverage.php` was tried on three cases: above the floor (exit 0), below it (exit 1), and no report (exit 2).

## Review (five roles, 2026-12-25)

| Role | Finding | Outcome |
|---|---|---|
| Prototyper | 85 % is the measured starting point, not a goal | It rises with the tests of item 9 |
| Builder | The check cannot pass by accident: without line data it exits 2 | ✓ |
| Sweeper | The shared compiled-container cache made the bundle's tests depend on earlier runs | Fixed: a cache per process |
| Grower | Nothing user-visible | — |
| Maintainer | The per-process cache directories would have piled up in the temporary directory | Removed when the process ends; checked empty after a run |
