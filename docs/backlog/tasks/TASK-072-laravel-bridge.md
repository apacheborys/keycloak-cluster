# TASK-072. The Laravel bridge (laravel-keycloak-bridge 0.1.0)

| | |
|---|---|
| Status | Done 2026-12-29 — laravel-keycloak-bridge #1 merged, 0.1.0 released (GitHub tag; not on Packagist) |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Design | [TDD-005](../../architecture/tdd/TDD-005-bridge-core-and-laravel.md) §4.5, §5, §6 |
| Repos | `laravel-keycloak-bridge`, `keycloak-cluster` |
| Size | L |

## Goal

A Laravel 13 application gets what the Symfony bundle gives, through the core:
- JWT authentication of API requests, with the same answers;
- users mapped to Keycloak by their identifier, and the user-profile bootstrap;
- password export;
- Keycloak events.

## Done

- **Provider and config.** `KeycloakServiceProvider` is discovered by Laravel. Every service is a lazy singleton,
  and env() is read only in `config/keycloak.php`, so `config:cache` works. `BridgeConfig` reads the file and
  its errors name the key (`keycloak.security.allowed_audiences must list at least one value.`).
- **The `keycloak` guard and middleware** (§4.5.2):
  - `security.user = token` returns a `KeycloakTokenUser`;
  - `security.user = provider` loads the local user by the identifier, and refuses a token without one with the
    new reason `local_user_not_found` (401);
  - refusals render the bundle's JSON answers with the core's statuses;
  - the guard re-reads each request: it is refreshed on every new `request` instance, so Octane workers do not
    keep a user between requests.
- **Eloquent** (§4.5.3):
  - `EloquentAttributeReader` reads through `getAttribute()`, so casts, accessors and relations apply. A name the
    model does not know fails, instead of reading null;
  - the `InteractsWithKeycloak` trait;
  - a migration for a nullable, unique `keycloak_id`.
- **Commands** (§4.5.4): `keycloak:bootstrap`, `keycloak:check`, `keycloak:signing-keys:refresh`,
  `keycloak:users:export`, `keycloak:events:catch-up`, `keycloak:events:reconcile`. The output matches the bundle's.
  - `keycloak:users:export` reads the hash with `getAuthPassword()` and the client's `PasswordDto::fromPhpHash()`
    recognises bcrypt and argon2. So the roadmap's "Laravel hasher → algorithm id" needs no Laravel code.
  - It saves `keycloak_id` after each user, so a rerun continues where the last run stopped.
- **Events** (§4.5.5): the signed `POST {events.path}` route, the catch-up and the reconciliation dispatch through
  Laravel's dispatcher. The local users missing in Keycloak are found by `keycloak_id`.
- **Changed from TDD-005:** `events.enabled` requires a secret. The core's webhook handler refuses an empty secret
  list when it is built; without the check, every delivery would have failed with a 500.
- **Docs:** README (quickstart, guard, export, events, commands, cache) and CHANGELOG `[Unreleased]`.

## Checks

- **Local CI** (`./scripts/ci-local.sh ../laravel-keycloak-bridge`) green on PHP 8.4, 8.5 and 8.6. It runs CS,
  PHPStan at level max, Rector, the dependency checks, 110 Testbench tests, line coverage 97.65% (floor 90) and
  covered MSI 96% (floor 94).
- **Keycloak is faked behind the PSR-18 client** (`tests/Support/FakeKeycloak.php`): discovery, signing keys, tokens
  and the admin API. The client has no PSR-18 test doubles for consumers, so the bridge has its own. Its tokens
  are signed with a real RSA key, so the client verifies them for real.
- **The guard**, every reason and status:
  - the token reasons through the fake Keycloak;
  - the `keycloak_*` reasons through a throwing acceptance service;
  - both `security.user` modes, and the hidden infrastructure status.
- **Export:** bcrypt and argon2id, a refused hash, a rerun after a failure, a dry run, a renamed password column.
- **Installed as a dependency**, without dev packages: only the `illuminate/*` splits, no `laravel/framework`. All
  21 classes load.
- **One copy of the logic** (TDD-005 §6.2): no core class name is declared in the bridge's `src/`. Checked by hand
  with grep; the stand test comes with TASK-073.

## Findings during the work

- **The client fails closed.** keycloak-php-client 0.8 returns `false` when it cannot get the signing keys. The
  answer is then `401 token_validation_failed`, not 503. The `keycloak_*` statuses come only from an acceptance
  service that throws. The bundle's security doc already says so; the README now says it too.
- **The dependency analyser and `laravel/framework`.** In the dev install `laravel/framework` replaces the
  `illuminate/*` splits, so the analyser saw it as a shadow dependency and the splits as unused. Both are ignored in
  `composer-dependency-analyser.php`, with the reason. The install-as-dependency check above covers the splits.
- **Dependencies corrected by the analyser:** `ramsey/uuid` and `symfony/http-foundation` added,
  `psr/simple-cache` removed, `psr/http-message` moved to dev.

## Five-role review (product-lifecycle-5-roles, 2026-12-29)

| Role | Finding | Outcome |
|---|---|---|
| Prototyper | Nothing of the TASK-069 spike left: no TODO, no env() outside the config file, no debug calls | — |
| Builder | Export pages with `chunkById` on `keycloak_id IS NULL`, which stays correct while the run fills the column; the migration's `down` drops the index, then the column | — |
| Grower | The README route returned `$request->user()`: in `token` mode it serialises to `{}`, so a first-time user would think authentication failed | Fixed: the example returns the identifier |
| Sweeper | `'http_errors' => false` in the Guzzle client is redundant: Guzzle's `sendRequest()` sets it | Removed |
| Sweeper | The events route reads the raw config, not `BridgeConfig`, which looks like duplication | Kept, with a comment: `boot()` runs for every artisan command, and an unconfigured app must still run them |
| Maintainer | The Guzzle timeouts are not under test: the tests always bind the fake client | Deferred (roadmap): low risk, the values come straight from the config |
| Maintainer | The webhook route has no rate limit | Same as the bundle: the core refuses unsigned requests before reading the body, and checks the size |

## Next

- Done: the owner merged #1 and 0.1.0 was released on 2026-12-29.
- [TASK-073](TASK-073-stand-laravel.md), the stand's Laravel app, found that 0.1.0 does not install in a new
  Laravel 13 app, which locks Guzzle 8. The fix is in laravel-keycloak-bridge #2, planned as 0.1.1.
