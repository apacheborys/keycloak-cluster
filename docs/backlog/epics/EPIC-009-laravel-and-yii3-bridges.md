# EPIC-009. Laravel and Yii3 bridges

| | |
|---|---|
| Status | Done — closed by the owner 2026-12-30 (milestone M7); criteria checked in the post-M7 audit and, for criterion 3, after TASK-081 (roadmap review log, 2026-12-30). The owner opened M7 on 2026-12-28; spike [TASK-069](../tasks/TASK-069-laravel-spike.md) done; [ADR 0016](../../architecture/adr/0016-shared-bridge-core-for-framework-adapters.md) accepted 2026-12-28; [TDD-005](../../architecture/tdd/TDD-005-bridge-core-and-laravel.md) accepted 2026-12-28; [TASK-070](../tasks/TASK-070-bridge-core.md) core 0.1.0 released; [TASK-071](../tasks/TASK-071-bundle-on-core.md) bundle 0.7.0 released, the stand on it; [TASK-072](../tasks/TASK-072-laravel-bridge.md) Laravel bridge 0.1.0 released; [TASK-073](../tasks/TASK-073-stand-laravel.md) the stand's Laravel app done (keycloak-cluster #77, bridge 0.1.1); [TASK-074](../tasks/TASK-074-laravel-commands.md) the Symfony app's commands in the Laravel app and webhook checks done (#78); [TASK-075](../tasks/TASK-075-yii3-spike.md) Yii3 spike done (core unchanged; PSR-15 middleware needed; #79); `keycloak-psr15-middleware` created 2026-12-29; [TDD-006](../../architecture/tdd/TDD-006-psr15-middleware-psr16-and-yii3.md) accepted 2026-12-29; [TASK-076](../tasks/TASK-076-client-psr16.md) client 0.9.0 (PSR-16) and core 0.1.1 released; [TASK-077](../tasks/TASK-077-psr15-middleware.md) PSR-15 middleware 0.1.0 released; TDD-006 amended (§4.6); [TASK-080](../tasks/TASK-080-core-shared-assembly.md) core 0.2.0 released; [TASK-078](../tasks/TASK-078-yii3-bridge.md) Yii3 bridge 0.1.0 released, on PSR-15 middleware 0.1.2; [TASK-079](../tasks/TASK-079-stand-yii3.md) the stand's Yii3 app done (#85); post-M7 audit (#86); [TASK-081](../tasks/TASK-081-laravel-on-core-02.md) Laravel bridge 0.2.0 and bundle 0.7.1 released, the stand on one line of versions |
| Roadmap | Step 5 / milestone M7 |
| Decision | [ADR 0016](../../architecture/adr/0016-shared-bridge-core-for-framework-adapters.md) (Accepted, option A): `keycloak-bridge-core`, the bundle on it, `laravel-keycloak-bridge`, `yii3-keycloak-bridge` |
| Repos | `keycloak-bridge-core`, `laravel-keycloak-bridge`, `yii3-keycloak-bridge` (created 2026-12-28), `keycloak-psr15-middleware` (created 2026-12-29), `symfony-keycloak-bundle`, keycloak-cluster |

## Goal

A Laravel or Yii3 application gets what a Symfony application gets today: JWT authentication of API requests,
users mapped to Keycloak with their identifier, bootstrap of the user profile, and password export.

## Scope

In:
- **A spike: Laravel directly on the client** (guard, user provider, one Artisan command), before extracting anything.
  Extract a framework-agnostic core only for the code the second framework really needs. Candidates:
  - user-entity mapping configuration;
  - the bootstrapper;
  - JWT request authentication;
  - password export, from the framework's hasher configuration.
- **`laravel-keycloak-bridge`:**
  - a ServiceProvider and a publishable `config/keycloak.php`;
  - a `keycloak` auth guard;
  - Artisan commands: bootstrap, signing-keys refresh;
  - password export from Laravel's hashing config (bcrypt and argon2 map to `php-bcrypt` and `php-argon2`);
  - tests with Testbench.
- **`yii3-keycloak-bridge`:** DI configuration, a `yiisoft/auth` authentication method (PSR-15), console commands,
  PSR-14 events.
- **A generic PSR-15 middleware** for Mezzio and Slim, if the core makes it nearly free.
- **The stand:** a `laravel` service, and later `yii3`, that run the same flow suite.
- **EPIC-007's quality baseline** from the first commit, with local CI lanes in `ci-local.sh`.

Out:
- Nothing for webhooks any more: EPIC-008 closed on 2026-12-28, so each bridge adds the events route (ADR 0016).

## Acceptance criteria (draft)

1. A Laravel app on the stand passes the same flows as the Symfony apps: JWT, identifier, bootstrap, and login after
   password export.
2. The same holds for a Yii3 app.
3. No code is duplicated between the bridges for what the core covers. The Symfony bundle depends on the core only
   if the core exists.
