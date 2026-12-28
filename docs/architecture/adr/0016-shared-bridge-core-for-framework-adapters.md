# 0016. A shared bridge core for the framework adapters

## Status

Accepted by the owner on 2026-12-28, option A (proposed the same day, after the TASK-069 spike). The design is
[TDD-005](../tdd/TDD-005-bridge-core-and-laravel.md).

## Context

- EPIC-009 brings Laravel and Yii3 to what the Symfony bundle gives:
  - JWT authentication;
  - users mapped to Keycloak with their identifier;
  - the user-profile bootstrap;
  - password export;
  - since EPIC-008, Keycloak events.
- The roadmap said to extract a core only for the code that a second framework really needs, and to decide after
  a Laravel spike.
- The spike (TASK-069) ran a Laravel 13 app on the client against the stand:
  - all four flows worked;
  - about 1,400 lines of the bundle are plain PHP. They are the entity and attribute config,
    `LocalEntityMapper`, `CallsignedLocalUserMapper`, `KeycloakBootstrapper`, the callsign prefixer and the
    config factory. Laravel ran the mapper, the config and the bootstrapper as they are, but getting them meant
    installing the bundle and 13 Symfony packages;
  - the spike did not run the Keycloak event handler (78 lines). It is plain PHP apart from an optional
    Messenger bus;
  - the JWT guard re-did about 35 lines of the bundle's acceptance logic: issuer pre-check, token type,
    verification, identifier claim, roles;
  - two blockers for Eloquent:
    - attribute values are read with `ReflectionProperty`, so only `id` maps;
    - the config defaults live in the bundle's Symfony Config tree, so a config built in code fails;
  - password export is a few framework-specific lines (`PasswordDto::fromPhpHash()`), so there is nothing to
    share.

## Decision

1. **A new package, `apacheborys/keycloak-bridge-core`**, PHP 8.4, with no framework dependency (PSR interfaces
   only). It holds:
   - the user-entity config, with its defaults and validation in the classes;
   - a **property reader** strategy: declared properties through reflection (Doctrine, plain objects), and
     `getAttribute()` or array access (Eloquent). Adapters may supply their own;
   - `LocalEntityMapper`, `CallsignedLocalUserMapper` and the callsign prefixer;
   - `KeycloakBootstrapper`;
   - a **JWT request authenticator** that takes the raw `Authorization` header and returns an accepted identity
     (identifier, `sub`, roles, token) or a typed failure. Each adapter wraps it in its framework's types;
   - the Keycloak event handler (deduplication, PSR-14 dispatch). The bundle keeps the Messenger option.
2. **The Symfony bundle depends on the core** from its next minor version (0.7.0):
   - its Config tree fills the core's config;
   - its authenticator and commands wrap the core;
   - the moved classes keep their old names as deprecated aliases for one minor version, and the CHANGELOG
     names them. The bundle's public configuration does not change.
3. **`apacheborys/laravel-keycloak-bridge`** depends on the core and the client only:
   - a ServiceProvider and `config/keycloak.php`;
   - a `keycloak` guard;
   - Artisan bootstrap and signing-key refresh;
   - password export from Laravel's hashing driver;
   - the events route;
   - Testbench tests.

   Laravel's PSR-16 cache reaches the client's PSR-6 slot through an adapter. Whether the client should accept
   PSR-16 directly is decided in the Laravel TDD.
4. **`apacheborys/yii3-keycloak-bridge`** follows on the same core.
5. Each new repository gets the policies, licence and quality baseline of the others (EPIC-007), and local CI
   lanes. The owner approved them on 2026-12-28. They were created that day, with a baseline commit
   and the same settings as `keycloak-event-delivery`.

## Options considered

| Option | For | Against |
|---|---|---|
| A. The core above | One copy of the mapping, bootstrap and JWT acceptance logic. Laravel gets them without Symfony | A new package, a bundle release that moves classes, and a deprecation period |
| B. Laravel depends on the Symfony bundle | No new package | 13 Symfony packages including `framework-bundle` in a Laravel app. The Eloquent blockers stay. It ties Laravel releases to the bundle |
| C. Laravel package on the client alone, copying what it needs | Fast first release | About 1,500 lines twice (with the event handler), the JWT acceptance rules among them. Every fix is made twice, and the copies drift. The roadmap's "no code duplicated" criterion fails |

## Consequences

- The bundle's internals move, but its configuration and behaviour do not. Symfony apps update the bundle and get
  the core as a dependency.
- The core is released before or with the Laravel package. Packagist stays deferred: install from GitHub, as
  today.
- The Eloquent property reader and in-class defaults are new code, so they come with tests in the core.
- Next steps after acceptance:
  - TDD-005: the core's API, the bundle's migration, the Laravel package;
  - tasks: core, bundle on core, Laravel package, the stand's `laravel` service with the flow suite; then Yii3.
