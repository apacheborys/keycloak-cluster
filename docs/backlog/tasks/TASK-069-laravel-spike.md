# TASK-069. Spike: Laravel directly on the client

| | |
|---|---|
| Status | Done 2026-12-28 — findings below; the design is ADR 0016 (Proposed) |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md), first step of M7 |
| Repos | none (throwaway code, not kept) |
| Size | S |

## Question

What does a Laravel app need to get what the Symfony bundle gives: JWT authentication of API requests, users
mapped to Keycloak, the user-profile bootstrap, and password export with the first login in Keycloak? Which parts
of the bundle can it use as they are, and what would a shared core hold?

## Setup

- **The app.** A throwaway Laravel 13.49 app (`laravel/laravel`). PHP 8.4 in the stand's `keycloak-cluster-symfony`
  image, on the stand network, SQLite.
- **Packages.** Client 0.8.0 from GitHub. The bundle 0.6.0 is installed too, only to test reuse of its classes:
  it pulls in 13 Symfony packages, among them `framework-bundle`.
- **Code, about 215 lines:**
  - the Eloquent `User` implements `KeycloakUserInterface`;
  - `Auth::viaRequest('keycloak', …)` is the guard;
  - three Artisan commands (reuse, export, bootstrap);
  - a `keycloak_id` column.
- **Keycloak.** The stand's demo realm and `backend` client, with the legacy-hash extension. The bootstrap ran in
  a throwaway realm `spike-laravel` with its own service-account client. The realm and the five spike users in
  `demo` were deleted afterwards.

## Answers

1. **JWT guard: works; the logic is the bundle's, rewritten.**
   - Bearer token, then the issuer allowlist, `typ` "Bearer", `verifyJwt`, then the local user by `sub` (falling
     back to e-mail): `/api/me` answers with the local user. No token or a forged signature gives 401.
   - About 35 lines repeat what `KeycloakJwtAuthenticator` does without Symfony types: header parsing, issuer
     pre-check, token type, verification, identifier claim (callsign stripped), roles. Only the `Request` in and
     the `Passport` out are Symfony.
   - Laravel's cache is PSR-16. The client takes PSR-6 for its signing keys, so the spike wraps it in
     `symfony/cache`'s `Psr16Adapter`.
2. **Password export: works, and is trivial.**
   - Laravel hashes with `password_hash()`: bcrypt by default, argon2id with `HASH_DRIVER=argon2id`.
   - `PasswordDto::fromPhpHash($user->getAuthPassword())` and `createUser()`: the user then logs in to Keycloak
     with the original password, through the password grant, for both algorithms.
   - The bundle's `PasswordHashExporter` is about Symfony's hasher configuration and stays in the bundle.
3. **Mapping: the bundle's `LocalEntityMapper` and `UserEntityConfig` work for an Eloquent model, with two
   limits.**
   - Without `attributes_map`, or with `property: id`, the model maps (`external-user-id` = `laravel.42`). The
     profile comes from the model's `KeycloakUserInterface` getters.
   - **Any other property fails:** `Configured attribute property "email" was not found on "App\Models\User"`.
     `UserEntityAttributeConfig` reads values with `ReflectionProperty`, and Eloquent attributes are not declared
     properties.
   - **Defaults live in the bundle's Symfony Config tree.** A `UserEntityConfig` built in code without
     `create_if_missing` and its siblings fails with `Undefined array key "create_if_missing"`.
4. **Bootstrap: the bundle's `KeycloakBootstrapper` works as it is.** In the throwaway realm it added
   `external-user-id` to the user profile, from the Laravel model's config.
5. **Stand notes for a `laravel` service:**
   - the token's issuer must match the client's `base_url`. Inside a container that needs the stand apps'
     localhost proxy (`localhost:8080` to `nginx:80`), or `verifyJwt` is false;
   - `php artisan serve` passes only its own variables to the server process, so a service configured by
     environment must run `php -S` (or cached config).

## What it means

- About 1,400 lines of the bundle are plain PHP that a second framework needs as they are:
  - entity config and attribute config;
  - `LocalEntityMapper` and `CallsignedLocalUserMapper`;
  - the bootstrapper;
  - the callsign prefixer;
  - the config factory.

  The Keycloak event handler (78 lines) is plain PHP apart from an optional Messenger bus. The spike did not
  run it.

  Reaching them today means installing the Symfony bundle and its framework.
- Two changes are needed before they serve Eloquent:
  - a property reader that also handles `getAttribute()` and array access;
  - defaults and validation in the config classes themselves.
- The JWT acceptance steps are worth one framework-free class: they are security logic, and a second copy would
  drift.
- Password export per framework is a few lines, so no shared code is needed.

Proposed in [ADR 0016](../../architecture/adr/0016-shared-bridge-core-for-framework-adapters.md).

## Five-role review

- **Prototyper.** The spike answered its questions with real Keycloak calls. Shortcuts that are not kept:
  - `env()` read in the provider;
  - the e-mail fallback in the guard (the bundle uses the identifier claim);
  - an edited default migration;
  - the bundle installed only for its classes.
- **Builder.** What a package needs: config through `config/keycloak.php`; the identifier claim, not e-mail; a
  PSR-6 adapter, or PSR-16 support in the client; Testbench tests.
- **Sweeper.** Nothing kept. The throwaway app stays in the session scratchpad.
- **Grower.** A Laravel user gets the four flows with one package and a guard name. Password export needs no
  Symfony.
- **Maintainer.** Moving shared code into a core changes the bundle's dependencies, and its namespaces unless
  aliased. ADR 0016 has to say how existing Symfony apps upgrade.
