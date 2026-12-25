# TASK-032. Symfony 8 support; a Symfony 8 app on the stand

| | |
|---|---|
| Status | Done 2026-12-25 — bundle 0.4.2 released (PRs #22, #23); stand PR #27 merged |
| Epic | EPIC-004 |
| Repo | symfony-keycloak-bundle, keycloak-cluster |
| Depends on | TASK-029 (finding) |
| Implements | [ADR 0010](../../architecture/adr/0010-symfony-8-app-on-the-stand.md) |
| Size | M |

## What

Bundle:
- every `symfony/*` requirement `^7.4 || ^8.0`;
- `KeycloakJwtUser::eraseCredentials()` without `#[\Override]` (Symfony 8 removed it from `UserInterface`) and
  `#[\Deprecated]` (what Symfony 7.4 asks for);
- `KeycloakJwtAuthenticator::supports()` returns `bool`, `onAuthenticationFailure()` returns `Response` (the class
  is final; neither ever returned `null`);
- CI: PHP 8.4, 8.5, 8.6 × Symfony 7.4, 8.2; a pin step rewrites the `symfony/*` constraints;
- PHPStan 2 and Rector 2: PHPStan 1 cannot parse Symfony 8 (PHP 8.4 syntax), so every class looked unknown.

Stand:
- `symfony8/`: a copy of `symfony/` on Symfony 8.2 (`monolog-bundle` ^4, the bundle `^0.4.2`), plus what the
  Symfony 8 recipes add (`csrf_protection.yaml`, `routes/security.yaml`, `schema.json`). The flow code needed no
  change;
- compose service `symfony8` (profile `sf8`, port 8008 / `SYMFONY8_PORT`, database `symfony8`);
- `make demo-sf8` (= `up-sf8` + `suite-sf8`);
- `scripts/ci-local.sh` runs every Symfony line of a library's `ci.yml` matrix;
- both apps: the Doctrine options deprecated by DoctrineBundle 3.1/3.4 removed.

## Found on the way

| # | Symptom | Cause | Fix |
|---|---|---|---|
| 1 | Symfony 8 test run: fatal error on `KeycloakJwtUser::eraseCredentials()` | `#[\Override]`, but Symfony 8 removed the method from `UserInterface` | no `#[\Override]`; `#[\Deprecated]` for 7.4 |
| 2 | PHPStan on Symfony 8: 137 errors, "unknown class Command" | PHPStan 1 cannot parse PHP 8.4 syntax | PHPStan 2, Rector 2 |
| 3 | `symfony8` `composer update` fails | `monolog-bundle` 3.x stops at Symfony 7 | `^4.0` |
| 4 | port 8001 taken on the owner's machine | another local project | port 8008, configurable |
| 5 | Keycloak 500 after `up-sf8` | a new environment variable on `postgres` recreated it and cut Keycloak's DB connections | the variable is gone (the init script has a default); recreating Postgres needs a Keycloak restart |

## Checks

| What | Result |
|---|---|
| Bundle local CI, PHP 8.4/8.5/8.6 × Symfony 7.4/8.2 | 6/6 green |
| Client local CI with the changed `ci-local.sh` (no Symfony matrix) | green |
| `make up-sf8 suite-sf8` on the main stand, bundle branch installed via a path repository | advanced suite green, all flows |
| Container deprecations, both apps | none left from Doctrine (only the `intl` hint) |

| Bundle 0.4.2 release (release PR #23), local CI 6/6 | released 2026-12-25 |
| Fresh `git clone` of the stand branch, `COMPOSE_PROJECT_NAME=kc-sf8`: `make demo`, `make demo-sf8`, `make e2e` | green, green, 46/46 |

## Result

- Bundle 0.4.2 supports Symfony 7.4 and 8; both stand apps run on it (`symfony/` on `^0.4.2`, `symfony8/` locked on
  0.4.2).
- `make demo-sf8` runs the full advanced suite on Symfony 8.2 from a fresh clone.
