# TDD-005. Bridge core, the bundle on it, and the Laravel bridge

| | |
|---|---|
| Status | Accepted 2026-12-28 by the owner, with the recommendations of §9 |
| Epic | [EPIC-009](../../backlog/epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Decision | [ADR 0016](../adr/0016-shared-bridge-core-for-framework-adapters.md) (accepted by the owner 2026-12-28, option A) |
| Evidence | [TASK-069](../../backlog/tasks/TASK-069-laravel-spike.md) (Laravel spike) |
| Repos | `keycloak-bridge-core`, `symfony-keycloak-bundle`, `laravel-keycloak-bridge` (and later `yii3-keycloak-bridge`), `keycloak-cluster` |
| Author / date | Claude, 2026-12-28 |

## 1. Problem

The Symfony bundle holds the code that turns the client into an integration:
- user-entity configuration and mapping;
- the user-profile bootstrap;
- JWT acceptance of API requests;
- Keycloak event handling, catch-up and reconcile.

About 1,400 lines of it are plain PHP, but they can only be reached by installing the bundle and 13 Symfony
packages. Two parts do not fit an Eloquent model:
- attribute values are read with `ReflectionProperty`;
- the configuration defaults live in the Symfony Config tree.

A Laravel (and later a Yii3) bridge needs all of it. ADR 0016 moves it into `keycloak-bridge-core`. This TDD says
what moves, how the bundle keeps working for existing apps, and what the Laravel bridge is.

## 2. Goals and non-goals

Goals:
- **The core.** It depends on the client and PSR interfaces only: no `symfony/*` and no `illuminate/*` package.
- **The bundle 0.7.0.**
  - Configuration, behaviour and HTTP responses do not change.
  - Its test suite and the stand's suites pass unchanged, apart from namespace imports.
  - Moved public classes keep working under their old names for the 0.7.x line.
- **The Laravel bridge.** A Laravel 13 app gets with one package what a Symfony app gets:
  - the `keycloak` guard, with the same failure reasons and status codes;
  - the identifier attribute and bootstrap;
  - password export from Laravel's hashes;
  - the events route, catch-up and reconcile;
  - signing-key refresh.
- **The stand.** A `laravel` service runs the same flows as the Symfony apps.

Non-goals:
- The Yii3 bridge. It gets its own section or TDD when its task starts, on the same core.
- Laravel Sanctum or Passport integration, session (browser) login, and Socialite. The guard is for bearer
  tokens of API requests, as the Symfony firewall is.
- The generic PSR-15 middleware (roadmap Step 5). §9 Q4.
- Packagist (deferred by the owner): installation from GitHub, as for the client and bundle.

## 3. Current state

The bundle 0.6.0, client 0.8.0. Bundle classes by framework dependency:

| Bundle class | Lines | Framework use |
|---|---:|---|
| `Model\UserEntityConfig`, `Model\UserEntityAttributeConfig` | 597 | none. Defaults come from the Config tree; values are read with `ReflectionProperty` |
| `Factory\UserEntityConfigFactory` | 41 | none |
| `Mapper\LocalEntityMapper`, `Mapper\CallsignedLocalUserMapper` | 524 | none |
| `Service\Internal\CallsignValuePrefixer` | 146 | none |
| `Service\KeycloakBootstrapper` | 131 | none |
| `Service\SigningKeyRefresher` | 61 | none |
| `Event\KeycloakEventHandler` | 78 | PSR-6 and PSR-14; **optional** `symfony/messenger` bus |
| `Event\{EventHandling, KeycloakUserMissing, KeycloakUserReconciled, CatchUpCursorStoreInterface, CacheCatchUpCursorStore, LocalUserIteratorInterface}` | 152 | none |
| `Security\KeycloakJwtAuthenticator` | 305 | Symfony Security. About 130 lines are logic without Symfony types: bearer header, issuer pre-check, token type, verification, identifier claim, roles |
| `Security\KeycloakJwtUser`, `Security\Exception\KeycloakJwtAuthenticationException` | 270 | Symfony Security; the reason codes and status codes are plain |
| `Command\EventsCatchUpCommand`, `Command\EventsReconcileCommand` | 281 | Symfony Console. The paging loops (about 90 lines) are plain |
| `Controller\KeycloakEventWebhookController` | 83 | HttpFoundation. The body bound, the signature check and the mapping to status codes are plain |
| `Password\PasswordHashExporter`, the commands, the cache warmer, the DI and the route loader | — | Symfony; they stay |

Nothing in the bundle runs a user migration: the roadmap's "migration runner" candidate does not exist. Password
export is per framework (TASK-069), so it is not in the core.

## 4. Target design

### 4.1 Packages

```
keycloak-php-client  ←  keycloak-bridge-core  ←  symfony-keycloak-bundle
                                             ←  laravel-keycloak-bridge
                                             ←  yii3-keycloak-bridge (later)
```

| Package | Namespace | Requires |
|---|---|---|
| `apacheborys/keycloak-bridge-core` | `Apacheborys\KeycloakBridgeCore\` | php ^8.4, client ^0.8, psr/cache ^3, psr/event-dispatcher ^1, psr/log ^3, ramsey/uuid ^4.7 \|\| ^5 |
| `apacheborys/symfony-keycloak-bundle` 0.7.0 | unchanged | + core ^0.1 |
| `apacheborys/laravel-keycloak-bridge` | `Apacheborys\LaravelKeycloakBridge\` | core ^0.1, `illuminate/{support,auth,http,console,contracts,cache,events,routing}` ^13, guzzlehttp/guzzle ^7, symfony/cache (§4.5.6) |

Versions start at 0.1.0. Each repository has the quality baseline of the client and bundle (EPIC-007): PHP-CS-Fixer,
PHPStan max, Rector, PHPUnit with a coverage floor, Infection, the dependency analyser, CI on PHP 8.4, 8.5 and 8.6,
run locally (`make test REPO=<name>`).

### 4.2 The core

| Core class | From | Change |
|---|---|---|
| `Config\UserEntityConfig` | `Model\UserEntityConfig` | Takes a `PropertyReaderInterface` (default `ReflectionPropertyReader`). New `UserEntityConfig::fromArray(string $className, array $config, ?PropertyReaderInterface $reader = null)` applies the defaults and checks the bundle's Config tree applies today. Missing keys take the same defaults |
| `Config\UserEntityAttributeConfig` | `Model\UserEntityAttributeConfig` | Reads values through the reader: no `ReflectionProperty` of its own |
| `Config\PropertyReaderInterface` | new | `assertReadable(string $className, string $property): void` (at configuration) and `read(object $user, string $property): mixed` |
| `Config\ReflectionPropertyReader` | new | Today's behaviour: declared properties, inherited private ones included; static ones refused |
| `Config\UserEntityConfigFactory` | `Factory\UserEntityConfigFactory` | none |
| `Mapper\LocalEntityMapper`, `Mapper\CallsignedLocalUserMapper` | `Mapper\…` | none |
| `Callsign\CallsignValuePrefixer` | `Service\Internal\CallsignValuePrefixer` | public API now: adapters build it |
| `Bootstrap\KeycloakBootstrapper` | `Service\KeycloakBootstrapper` | none |
| `SigningKeys\SigningKeyRefresher` | `Service\SigningKeyRefresher` | none |
| `Jwt\JwtRequestAuthenticator` | the logic of `KeycloakJwtAuthenticator` | `authenticate(?string $authorizationHeader): AcceptedToken`. It throws `JwtAuthenticationFailure` |
| `Jwt\AcceptedToken` | new | identifier (callsign stripped), `sub`, roles as the token carries them, the raw token, the parsed `JsonWebToken` |
| `Jwt\JwtAuthenticationFailure`, `Jwt\FailureReason` | the reasons of `KeycloakJwtAuthenticationException` | an enum with the 10 reason codes the bundle emits (its deprecated `signature_validation_failed` is not carried over). `statusCode(bool $exposeInfrastructureFailure): int` gives the same 401, 403, 429, 502 or 503 |
| `Events\KeycloakEventHandler` | `Event\KeycloakEventHandler` | dispatches through an `EventSinkInterface` |
| `Events\EventSinkInterface`, `Events\Psr14EventSink` | new | `dispatch(object $event): void`. The bundle adds a `MessengerEventSink` |
| `Events\WebhookRequestHandler` | the logic of `KeycloakEventWebhookController` | `handle(?string $contentLength, Closure $readBody, ?string $signature, ?string $eventId): WebhookOutcome`. The body is read through the closure, so a declared length over the bound is refused before reading, as today. It returns a status code and a JSON-ready body, the same as today's |
| `Events\EventsCatchUp`, `Events\EventsReconciler` | the loops of the two commands | They return a result: counts, the cursor and messages. Commands print it |
| `Events\{EventHandling, KeycloakUserMissing, KeycloakUserReconciled, CatchUpCursorStoreInterface, CacheCatchUpCursorStore, LocalUserIteratorInterface}` | `Event\…` | none |

Rules:
- **Logs.** Failures are logged through PSR-3 with the same messages and context as today: `jwt_fingerprint` and
  the reason, never the token or a secret.
- **No framework types**, enforced by the dependency analyser and a fitness test (§6).

### 4.3 The bundle 0.7.0

The bundle keeps the Symfony parts:
- the Config tree;
- the DI wiring and the compiler passes;
- `KeycloakJwtAuthenticator`, which wraps the core's authenticator and turns a failure into its exception;
- `KeycloakJwtUser` and the exception;
- the commands, which call the core's services and print;
- the controller (`WebhookOutcome` to `JsonResponse`) and the route loader;
- `PasswordHashExporter`, the cache warmer and `MessengerEventSink`.

The Config tree builds the core's configs with `UserEntityConfig::fromArray()`, so the defaults are kept in one
place. The tree still validates at container build, for its error messages.

**Upgrade path for existing apps:**
- **Old class names.** Each moved class keeps its old name through `class_alias`, in a file in the bundle's
  `autoload.files`. The aliases are removed in 0.8.0. Apps that only configure the bundle change nothing. Apps
  that use the classes in code keep working: custom mappers, listeners on `KeycloakUserReconciled`, type hints.
  - *As built (TASK-071):* the aliases are declared when the autoloader loads, because `instanceof`, `catch` and
    parameter types never autoload, so a lazy alias would break an old type check silently.
  - *As built (TASK-071):* PHPStan resolves the old names but reports no deprecation, because an alias carries no
    `@deprecated` tag. The notice is the CHANGELOG's table of old and new names, and the removal in 0.8.0.
- **Changed constructors.** Two moved classes take different constructor arguments, named in the CHANGELOG:
  - `KeycloakEventHandler`: an event sink in place of the dispatcher and the bus;
  - `UserEntityAttributeConfig`: a property reader.

  Both are built by the container; an app that builds one itself changes that call.
- **Unchanged:** configuration keys, service ids, command names, the route, HTTP responses and log messages.

### 4.4 Eloquent and other models: the property reader

- **`ReflectionPropertyReader`** (core default): today's behaviour. Doctrine entities and plain objects keep
  mapping their properties.
- **`EloquentAttributeReader`** (Laravel bridge):
  - `assertReadable()` accepts any name on a `Model` subclass, because attributes are not declared;
  - `read()` calls `$model->getAttribute($property)`, so casts and accessors apply;
  - a name that is neither an attribute, an accessor nor a relation throws the same "not found" message, at the
    first read. Bootstrap reads no values, so a typo shows at the first export or sync: the bridge's
    `keycloak:check` command (§4.5.4) reads every configured property of one model to find it early.
- **The `id` property** stays reserved for `KeycloakUserInterface::getId()` (ADR 0003), with either reader.

### 4.5 The Laravel bridge

#### 4.5.1 Configuration

`php artisan vendor:publish --tag=keycloak-config` writes `config/keycloak.php`. It uses the bundle's keys in
snake case, read from `env()` only in that file:

```php
return [
    'base_url' => env('KEYCLOAK_BASE_URL'),
    'client_realm' => env('KEYCLOAK_CLIENT_REALM'),
    'client_id' => env('KEYCLOAK_CLIENT_ID'),
    'client_secret' => env('KEYCLOAK_CLIENT_SECRET'),
    'callsign' => env('KEYCLOAK_CALLSIGN', 'laravel'),
    'cache_store' => env('KEYCLOAK_CACHE_STORE'),          // null: the default store
    'realm_list_ttl' => 3600,
    'signing_keys' => [/* ttl, refresh_interval, stale_grace, … as the bundle */],
    'security' => [
        'allowed_issuers' => [env('KEYCLOAK_TOKEN_ISSUER')],
        'allowed_audiences' => [env('KEYCLOAK_AUDIENCE')],
        'expose_infrastructure_failure_status' => true,
        'user' => 'token',                                 // or 'provider' (§4.5.2)
    ],
    'user_entities' => [
        App\Models\User::class => [
            'realm' => env('KEYCLOAK_USER_REALM'),
            'attributes_map' => [['property' => 'id', 'required' => false]],
            'role' => ['allow_creation' => false, 'prefix' => '', 'suffix' => ''],
        ],
    ],
    'events' => [
        'enabled' => false,
        'path' => '/keycloak/events',
        'secrets' => [env('KEYCLOAK_EVENTS_SECRET')],
        'catch_up' => [/* as the bundle */],
        'reconcile' => [/* as the bundle */],
    ],
];
```

- **Errors.** The ServiceProvider builds the core objects lazily, as singletons. A wrong configuration fails at
  the first use with the core's message. `keycloak:check` fails early, for deployments.
- **`config:cache`** works, because nothing reads `env()` at run time. This also avoids the `artisan serve`
  surprise from TASK-069.

#### 4.5.2 The `keycloak` guard

- **Registration.** `Auth::extend('keycloak', …)` gives a request guard (`Illuminate\Contracts\Auth\Guard`).
  `user()` runs the core authenticator on the `Authorization` header once per request, and remembers the result
  or the failure.
- **The user it returns**, set by `security.user`:
  - `token` (default, as the bundle): a `KeycloakTokenUser`. It implements `Authenticatable`, and carries the
    identifier, the roles (trimmed and deduplicated, as `KeycloakJwtUser`) and the raw token. No database read.
  - `provider`: the guard's user provider loads the local user by the identifier, through
    `retrieveById($identifier)`. The identifier is the local id (ADR 0003). A token whose user is not there fails
    with the new reason `local_user_not_found` (401).
- **Responses.** The package's middleware alias `keycloak` (`Route::middleware('keycloak')`) does what
  `auth:keycloak` does. When it fails, it throws `KeycloakAuthenticationException` (extends
  `AuthenticationException`), rendered by the package as `{"message": "Authentication failed.", "reason": …}` with
  the core's status code: the bundle's responses. Plain `auth:keycloak` also works, with Laravel's own 401.
- **Users without the identifier.** A token without it fails with `identifier_claim_missing`, as in the bundle.
  This covers the realm admin, service accounts and users created before the migration. ADR 0003 keeps them
  logging in to Keycloak; only API access through this guard needs the identifier.

#### 4.5.3 Models

- **The model** implements the client's `KeycloakUserInterface`.
- **The trait `InteractsWithKeycloak`** gives the usual getters:
  - `getId()` is the key;
  - `getKeycloakId()` is `keycloak_id`;
  - username and e-mail come from `email`;
  - first and last name come from `name` (split once), or from `first_name` and `last_name` when present;
  - `isEmailVerified()` is `email_verified_at !== null`;
  - roles are empty, created-at is `created_at`, enabled is true.

  Each method can be overridden.
- **A publishable migration** adds a nullable, unique `keycloak_id` column to the users table.

#### 4.5.4 Artisan commands

| Command | Does |
|---|---|
| `keycloak:bootstrap` | The core bootstrapper for each configured model, as the bundle's `keycloak:bootstrap` |
| `keycloak:check` | Builds every config, reads each mapped property of the first row of each model, and checks the client credentials. Exit 1 on any failure |
| `keycloak:signing-keys:refresh` | The core refresher; for the scheduler, as the bundle's command |
| `keycloak:users:export {--model=} {--chunk=100} {--dry-run}` | Users without `keycloak_id` are created in Keycloak with their hash, through `PasswordDto::fromPhpHash()` (bcrypt, argon2i, argon2id). Any other hash is refused for that user and reported. `keycloak_id` is saved after each user, so a rerun continues where it stopped |
| `keycloak:events:catch-up`, `keycloak:events:reconcile` | The core services, with the bundle's options |

#### 4.5.5 Events

- **The route.** When `events.enabled` is true, the provider registers `POST {events.path}` with no session, CSRF
  or auth middleware. It runs the core `WebhookRequestHandler` and returns its status and body.
- **Dispatch.** A `LaravelEventSink` dispatches each typed event (`UserCreated`, `UserUpdated`, …) through
  Laravel's event dispatcher, which is not PSR-14. Listeners are ordinary Laravel listeners, and can be queued.
- **Deduplication and the catch-up cursor** use the cache store, through the PSR-6 adapter (§4.5.6).

#### 4.5.6 Cache

- **The gap.** The client takes a PSR-6 pool for signing keys and the realm list; Laravel's stores are PSR-16.
- **The bridge** wraps the configured store in `Symfony\Component\Cache\Adapter\Psr16Adapter`. This is
  `symfony/cache` alone, a component and not the framework, as in TASK-069.
- **The store must be shared between workers** (redis, memcached, database). The `array` store loses keys between
  requests, and `keycloak:check` warns about it.

### 4.6 Stand

- **The app.** A `laravel` service runs a Laravel 13 app in `./laravel`, built from the stand's PHP image (with
  `pdo_pgsql`), on Postgres database `laravel`.
  - The bridge comes from a `path` repository during development, and from the GitHub tag once released.
  - It reaches Keycloak through the localhost proxy, as the Symfony apps do, so the issuer matches.
  - It is served by `php -S` on port 8009 (`LARAVEL_PORT`).
- **The flows** are Artisan commands, the same as the Symfony app's:
  - JWT: a good token, then missing, malformed, wrong issuer, wrong audience, ID token, forged signature,
    identifier claim missing, each with its reason;
  - the identifier attribute: optional, and kept after bootstrap;
  - bootstrap;
  - password export of bcrypt and argon2id hashes, then the first login in Keycloak;
  - events: webhook, catch-up, reconcile, with the events overlay.
- **Targets.** `make demo-laravel` (up, bootstrap, migrate, suite) and `make suite-laravel`. They join `make demo`
  once stable.

### 4.7 Build, CI and release

- **CI.** Each new repository gets a `ci.yml` like the bundle's, with pinned actions and `contents: read`, and a
  lane in `scripts/ci-local.sh`. The first `ci.yml` arrives with the first code, so the baseline commit started no
  workflow.
- **Dependencies.** Until Packagist, the core and the Laravel bridge reach their dependencies through `vcs`
  repositories in `composer.json`, as the bundle does for the client.
- **Release order:** core 0.1.0, then bundle 0.7.0 on it, then the Laravel bridge 0.1.0. Each release needs the
  owner's approval.

## 5. Test plan (test pyramid)

- **Core, unit.** Tests move with their classes from the bundle, with the same names and assertions. New:
  - `fromArray()` defaults and errors, the same as the Config tree's;
  - the reader contract;
  - the JWT authenticator, for every reason;
  - `WebhookRequestHandler` statuses (413, 401, 400, 500, 200).

  Infection on the moved code keeps the bundle's thresholds.
- **Bundle.** The suite passes with only import changes. A test checks every alias resolves.
- **Laravel bridge, Testbench.**
  - the guard: every failure reason and status, both `security.user` modes, and `config:cache`;
  - the Eloquent reader: attributes, casts, accessors, a missing name;
  - export: bcrypt, argon2id, a refused hash, a rerun after a stop;
  - the events route, through the core handler and a fake dispatcher.

  The Keycloak calls are faked with the client's PSR-18 test doubles.
- **Stand.** The `laravel` flows of §4.6 against both Keycloak nodes; the Symfony suites stay green on the
  bundle 0.7.0.

## 6. Fitness functions

1. **The core requires no framework.** A test fails when its `composer.json` requires a `symfony/*`,
   `illuminate/*`, `yiisoft/*` or `laravel/*` package, or when `composer-dependency-analyser` sees one used.
2. **One copy of the logic.** A test in the stand fails when a bridge repository contains its own copy of a core
   class: a name in the core's `src/`, outside an adapter. It is checked with `grep` over the siblings.
3. **The same answers from both apps.** The JWT flow asserts the same status and reason on the Symfony and the
   Laravel app for each token of §4.6.

## 7. Rollout

1. **TASK-070.** The core repository: the moved classes and tests, the property reader, `fromArray()`, the JWT
   authenticator, the webhook handler, the catch-up and reconcile services, CI. Release 0.1.0.
2. **TASK-071.** The bundle on the core: aliases, thin wrappers, the CHANGELOG with the upgrade notes, the stand's
   suites (`make demo`, `demo-sf8`, `events-flow`). Release 0.7.0.
3. **TASK-072.** The Laravel bridge: the provider, config, guard, models, commands, events, Testbench. Release
   0.1.0.
4. **TASK-073.** The stand's `laravel` service and suite.
5. **Then Yii3**, with its own design note on the same core.

## 8. Risks

| Risk | Mitigation |
|---|---|
| A behaviour change hides in the move, for example a default that differs between `fromArray()` and the Config tree | Moved tests keep their assertions; one test compares `fromArray()` with the tree's output for each default; the stand suites run on 0.7.0 before release |
| Apps that build bundle classes by hand break | Aliases; the two constructor changes are named in the CHANGELOG |
| An Eloquent attribute typo shows only at the first export | `keycloak:check`; the error names the class and the property |
| A cache that is not shared (`array`, `file` on several hosts) breaks signing-key reuse and deduplication | `keycloak:check` warns; the README says which stores fit |
| Laravel's release pace (a major a year) | Lanes for each supported major; one major supported at the start (§9 Q2) |

## 9. Decisions (the owner, 2026-12-28: the recommendations below)

1. **PSR-16 in the client.** For now the Laravel bridge uses `symfony/cache`'s `Psr16Adapter` (§4.5.6). Should a
   later client minor accept a PSR-16 cache directly, so the bridge can drop that dependency? **Decided:** yes,
   after the Laravel bridge 0.1.0, as a separate task (roadmap hardening backlog).
2. **Laravel versions.** **Decided:** Laravel 13 only. Laravel 12 receives security fixes only, until about
   February 2027. Laravel 14 gets a lane when it is released.
3. **The default guard user.** **Decided:** `token`, as in the bundle. The alternative is `provider`, which is
   closer to how Laravel apps usually work.
4. **The generic PSR-15 middleware.** With `JwtRequestAuthenticator` and `WebhookRequestHandler` in the core, it
   is a small package (psr/http-server-middleware). **Decided:** after the Laravel bridge, in its own package, and
   only on demand.

## 10. Review (five roles, 2026-12-28)

- **Prototyper.** Every design choice that TASK-069 did not test is marked:
  - the Eloquent reader and `fromArray()` are new;
  - the guard modes follow the bundle's behaviour, not the spike's e-mail fallback.

  The spike's other shortcuts are not carried over.
- **Builder.**
  - Typed reasons and statuses in one enum serve both frameworks.
  - Commands become printers of the core's results, which makes them testable without a console.
  - The tests move with the code.
- **Sweeper.**
  - The commands' loops, the controller's checks and the authenticator's logic exist once.
  - Nothing is added to the core that a second framework does not need: password export stays per framework, and
    the "migration runner" is dropped because it does not exist.
- **Grower.**
  - A Laravel user gets one `composer require`, one published config, the `keycloak` middleware, the trait and
    the export command that continues after a stop.
  - `keycloak:check` finds configuration mistakes before production.
- **Maintainer.**
  - The aliases and the CHANGELOG make 0.7.0 an upgrade without code changes for apps that only configure the
    bundle.
  - The fitness functions stop the core from gaining a framework dependency, and stop copies from appearing.
  - No token or secret is logged.
