# TASK-026. Bundle `keycloak:bootstrap` for all user entities

| | |
|---|---|
| Status | Done 2026-12-25 — bundle PR #18, release 0.4.0; stand PR #23 |
| Epic | EPIC-004 |
| Repo | symfony-keycloak-bundle, keycloak-cluster |
| Depends on | TASK-025 |
| Implements | EPIC-004 AC5 |
| Size | S |

## What

- Bundle: `bin/console keycloak:bootstrap [--entity=Class ...]`. For every configured user entity, in config
  order: the identifier attribute (created if missing) with its JWT claim mapper, then each other
  `attributes_map` entry that needs syncing. The identifier is ensured once (the demo command ensured it twice).
- An unknown `--entity` fails before any call. A failing entity is reported and the others still run; the exit
  code is then non-zero. No configured entity is a failure.
- `KeycloakBootstrapper::bootstrap(string $userEntityClass)` and `userEntityClasses()` for applications that
  bootstrap from code.
- Stand: `KeycloakBootstrapCommand` removed; the composer script `keycloak:bootstrap` now runs the bundle's command.
- Stand: `make suite` clears `cache.app` first (see the roadmap log: shared `symfony/var` across compose projects).

Name: `keycloak:bootstrap`, not the roadmap's `keycloak-bridge:bootstrap`, to match `keycloak:signing-keys:refresh`.

## Tests

- Bundle PR #18. Unit: `BootstrapCommandTest` (all entities in order, `--entity` (deduplicated), unknown entity, failure continues and
  exits non-zero, no entity); `KeycloakBootstrapperTest::testBootstrapCreatesTheIdentifierOnceThenSyncsTheOtherAttributes`.
- Bundle integration: the command is registered in a booted kernel.
- Stand, with the bundle branch copied into `vendor`: `make demo` green, `make e2e` 46/46; on empty volumes
  (`COMPOSE_PROJECT_NAME=kc-t026`) the suite is green (13 OK).

## Result

Bundle 0.4.0 released (minor: a same-named application command would be shadowed). The stand requires `^0.4`;
with the released package `make demo` is green and `make e2e` 46/46.
