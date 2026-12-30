# TDD-006. The PSR-15 middleware, PSR-16 in the client, and the Yii3 bridge

| | |
|---|---|
| Status | Accepted 2026-12-29 by the owner, with the recommendations of §9; amended 2026-12-29 by the owner's decision §9 Q6 (§4.6); amended 2026-12-30 by the owner (§5, the measured outage answer, post-M7 audit C6) |
| Epic | [EPIC-009](../../backlog/epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Decision | [ADR 0016](../adr/0016-shared-bridge-core-for-framework-adapters.md) (Accepted, option A); [TDD-005](TDD-005-bridge-core-and-laravel.md) §9 Q1 and Q4 |
| Evidence | [TASK-075](../../backlog/tasks/TASK-075-yii3-spike.md) (Yii3 spike) |
| Repos | `keycloak-php-client`, `keycloak-psr15-middleware` (created 2026-12-29 with the owner's approval), `yii3-keycloak-bridge`, `keycloak-cluster` |
| Author / date | Claude, 2026-12-29 |

## 1. Problem

The Yii3 spike (TASK-075) showed that keycloak-bridge-core 0.1.0 works in Yii3 unchanged. Three things are
missing for a Yii3 app to get what the Symfony and Laravel apps get:

- **The failure answer.** `yiisoft/auth`'s `Authentication` middleware asks a method for an identity or `null`.
  Its failure handler sees only the request. A forged token and a missing token both get a plain-text 401 with no
  reason, and a Keycloak outage cannot become 503.
- **The cache.** Yii3's cache is PSR-16. The client and the core take PSR-6.
- **The users to export.** Yii3 has no standard user store: apps use Cycle ORM, `yiisoft/active-record` or
  `yiisoft/db`. A bridge command cannot find the users by itself.

The owner decided in TDD-005 §9 that the PSR-15 middleware gets its own package on demand (Q4), and that the client
accepts PSR-16 after the Laravel bridge 0.1.0 (Q1). The Yii3 bridge is that demand, and Laravel 0.1.0 is out.

## 2. Goals and non-goals

Goals:
- **Client 0.9.0** accepts a PSR-16 cache wherever it takes a PSR-6 pool today. The core and both bridges can use
  the same adapter.
- **`keycloak-psr15-middleware` 0.1.0** works in any PSR-15 stack (Yii3, Mezzio, Slim):
  - a JWT middleware that answers refusals as the Symfony bundle and the Laravel bridge do;
  - a PSR-15 handler for the signed events webhook.
- **`yii3-keycloak-bridge` 0.1.0.** A Yii3 app gets with one package:
  - DI and params through `yiisoft/config`;
  - the middleware, and a `yiisoft/auth` method for `Composite`;
  - the commands: bootstrap, check, signing-keys refresh, users export, events catch-up and reconcile;
  - the webhook route and PSR-14 events.
- **The stand.** A `yii3` app runs the same commands as the Symfony and Laravel apps, with the same results.

Non-goals:
- A user store for Yii3, or an adapter per ORM. The app implements one interface (§4.3.5).
- Session (browser) login through `yiisoft/user`. The middleware is for bearer tokens of API requests, as the
  Symfony firewall and the Laravel guard are.
- Mezzio and Slim packages. They use `keycloak-psr15-middleware` directly; the README shows the wiring.
- Changes to the core's existing classes. None are needed (TASK-075). The core 0.2.0 only adds the shared
  configuration and assembly of §4.6 (amendment, §9 Q6).
- Packagist (deferred by the owner): installation from GitHub tags.

## 3. Current state

- **The client 0.8.0** takes `?CacheItemPoolInterface` in `KeycloakHttpClientFactory::create()` and the two other
  factory methods. Inside, it uses `getItem()`, `save()`, `deleteItem()`, `isHit()`, `get()`, `set()` and
  `expiresAfter()`, never tags or deferred saves. Its keys are up to about 90 characters.
- **The core 0.1.0** takes PSR-6 in `KeycloakEventHandler` (deduplication) and `CacheCatchUpCursorStore`, with keys
  `keycloak_bridge.event.<sha256>` and `keycloak_bridge.catch_up.<sha256>` (86 and 89 characters).
- **The Laravel bridge 0.1.1** wraps Laravel's PSR-16 store in `symfony/cache`'s `Psr16Adapter` (`KeycloakCache`).
- **The answer shape** of both apps: `{"message": "Authentication failed.", "reason": "<code>"}` with
  `FailureReason::statusCode($expose)`, and the webhook's `WebhookOutcome` as JSON.

## 4. Target design

### 4.1 Packages

```
keycloak-php-client 0.9  ←  keycloak-bridge-core 0.2  ←  keycloak-psr15-middleware 0.1  ←  yii3-keycloak-bridge 0.1
```

| Package | Namespace | Requires |
|---|---|---|
| `apacheborys/keycloak-php-client` 0.9.0 | unchanged | + `psr/simple-cache ^3` |
| `apacheborys/keycloak-psr15-middleware` | `Apacheborys\KeycloakPsr15\` | php ^8.4, core ^0.1, `psr/http-server-middleware ^1`, `psr/http-server-handler ^1`, `psr/http-factory ^1`, `psr/http-message ^1 \|\| ^2` |
| `apacheborys/keycloak-bridge-core` 0.2.0 | unchanged | client ^0.9 (was `^0.8 \|\| ^0.9`), + `psr/http-client ^1`, `psr/http-factory ^1`, `psr/simple-cache ^3` (§4.6) |
| `apacheborys/yii3-keycloak-bridge` | `Apacheborys\Yii3KeycloakBridge\` | core ^0.2, middleware ^0.1, client ^0.9, `yiisoft/auth`, `yiisoft/config`, `yiisoft/router`, `yiisoft/yii-console`, `psr/simple-cache ^3`, `symfony/console`, `guzzlehttp/guzzle ^7 \|\| ^8` |

The Yii packages' constraints are the ones the `yiisoft/app-api` template locks when TASK-078 starts (the spike used
`yiisoft/auth` 3.3). Each repository has the quality baseline of EPIC-007 and a lane in `scripts/ci-local.sh`,
with `ci.yml` added with the first code.

### 4.2 Client 0.9.0: PSR-16

- **`Cache\SimpleCachePool`** (public, new) implements `CacheItemPoolInterface` over a PSR-16
  `CacheInterface`.
  - `getItem()` reads with `get($key, $miss)`, using a unique miss object, so a cached `null` or `false` stays a hit.
  - `save()` writes with `set($key, $value, $ttl)`, where the TTL comes from `expiresAfter()` or
    `expiresAt()`. An expiry in the past deletes the key.
  - `saveDeferred()` writes at once and `commit()` returns true. PSR-6 allows this, and the client and the core
    never defer.
  - **Keys.** PSR-16 guarantees only 64 characters and reserves `{}()/\@:`. A key that is longer or holds a
    reserved character is stored as `kc.` + `xxh128` of the key, 35 characters. Other keys pass through unchanged,
    so they stay readable in the store.
- **The factory** takes `CacheItemPoolInterface|CacheInterface|null $cache`. A PSR-16 cache is wrapped in
  `SimpleCachePool`. An object that implements both is used as PSR-6. This widens a parameter type, so existing
  calls do not change.
- **Why in the client:** the client owns its cache use (ADR 0008), and the core's two PSR-6 users can take the
  same pool. No adapter package is added, and no bridge needs `symfony/cache`.
- **Version.** A new feature on 0.x: 0.9.0, with an upgrade note. The core's `^0.8` does not pull it, so the core
  gets a patch release that widens its constraint to `^0.8 || ^0.9` (§9 Q2).

### 4.3 keycloak-psr15-middleware

#### 4.3.1 `KeycloakAuthenticationMiddleware`

```php
new KeycloakAuthenticationMiddleware(
    authenticator: $jwtRequestAuthenticator,          // core
    responseFactory: $psr17,
    streamFactory: $psr17,
    exposeInfrastructureFailureStatus: true,          // the bundle's default
);
```

- **Accepted.** It reads the `Authorization` header, calls `JwtRequestAuthenticator::authenticate()`, and passes
  the request on with the attribute `AcceptedToken::class` set to the `AcceptedToken`.
- **Refused.** It does not call the next handler. It answers `FailureReason::statusCode($expose)` with
  `Content-Type: application/json` and `{"message": "Authentication failed.", "reason": "<code>"}`. These are the
  bundle's and the Laravel bridge's answers. The middleware logs nothing itself: the core's authenticator
  already logs the reason and the token's fingerprint, never the token.
- **Optional identity.** `withIdentity(string $attribute, Closure(AcceptedToken, ServerRequestInterface): ?object
  $resolve)` returns a copy that also sets `$attribute` to the resolved object. `null` from the resolver refuses
  the request with `local_user_not_found` (401), the reason the Laravel bridge uses in provider mode. The Yii3
  bridge uses this to set `yiisoft/auth`'s identity attribute (§4.4.2).
  - That reason is not in the core's `FailureReason`: the Laravel bridge has it as its own constant. The
    middleware gets one too, so the string is in two adapters (§9 Q5).
- **Optional paths.** None. Routing decides where the middleware runs, as in Mezzio and Slim.
- *As built (TASK-077):* the constructor also takes the resolver (`resolveIdentity:`, attribute `identity` by
  default), and the check that the attribute and resolver come together is gone. It guarded no case the simpler
  form leaves open.

#### 4.3.2 `KeycloakWebhookHandler`

A `RequestHandlerInterface` on the core's `WebhookRequestHandler`:
- it passes `Content-Length`, `X-Keycloak-Signature` and the event id header;
- the body is read through the closure, from the PSR-7 stream, at most 64 KiB + 1 bytes, so a chunked body with
  no declared length cannot exhaust memory;
- it answers the outcome's status and body as JSON.

#### 4.3.3 What it does not hold

No DI, no config and no routes: a framework bridge or the app wires them. The README shows Mezzio and Slim wiring
in a dozen lines each.

### 4.4 The Yii3 bridge

#### 4.4.1 Configuration

The package's `composer.json` declares `extra.config-plugin`: `params`, `di`, `di-console` and `events`, so
`yiisoft/config` merges them into the app. The app's `config/common/params.php` overrides:

```php
'apacheborys/yii3-keycloak-bridge' => [
    'base_url' => $_ENV['KEYCLOAK_BASE_URL'] ?? '',
    'client_realm' => …, 'client_id' => …, 'client_secret' => …,
    'callsign' => 'yii3',
    'realm_list_ttl' => 3600,
    'signing_keys' => [/* as the bundle */],
    'security' => [
        'allowed_issuers' => [], 'allowed_audiences' => [],
        'expose_infrastructure_failure_status' => true,
        'user' => 'token',                                 // or 'repository' (§4.4.2)
    ],
    'user_entities' => [App\User\User::class => [/* the bundle's keys, through UserEntityConfig::fromArray() */]],
    'events' => ['enabled' => false, 'path' => '/keycloak/events', 'secrets' => [], 'catch_up' => […], 'reconcile' => […]],
],
```

- Keys and defaults are the Laravel bridge's, so the same `UserEntityConfig::fromArray()` checks apply.
- **Not proven yet.** The spike wired DI by hand. TASK-078 first proves that the plugin merges a vendor package's
  `params`, `di` and `di-console` into a fresh `yiisoft/app-api` app, before the rest is built on it.
- The cache is the app's PSR-16 `Psr\SimpleCache\CacheInterface` from the container, wrapped in the client's
  `SimpleCachePool`. `keycloak:check` warns when it is an in-memory cache.
- HTTP uses Guzzle with `http.connect_timeout` 5 s and `http.timeout` 10 s, the Laravel bridge's defaults. The
  PSR-17 factories are the container's when it has them.

#### 4.4.2 Authentication

- **Middleware.** The DI definition of `KeycloakAuthenticationMiddleware` from §4.3.1, set up for Yii:
  - `security.user = token` (default): the identity is a `KeycloakIdentity` (implements `IdentityInterface`; `getId()`
    is the local identifier; it carries the roles and the `AcceptedToken`);
  - `security.user = repository`: the app's `IdentityRepositoryInterface::findIdentity($identifier)` loads the user;
    no user means `local_user_not_found`;
  - in both modes the identity goes into the attribute `yiisoft/auth`'s `Authentication` uses, so code written for
    `yiisoft/auth` reads it unchanged.
- **`KeycloakAuthenticationMethod`** implements `yiisoft/auth`'s `AuthenticationMethodInterface`, for apps that
  combine it with other methods in `Composite`. It gives the same identity, but the failure is Yii's own 401
  without a reason. The README says so and recommends the middleware for API routes.
- Routes use `->middleware(KeycloakAuthenticationMiddleware::class)`.

#### 4.4.3 Events

- **The route.** When `events.enabled` is true, the bridge's route provider adds `POST {events.path}` to the
  `KeycloakWebhookHandler`. It has no CSRF middleware, because the signature authenticates it.
- **Dispatch.** `Psr14EventSink` on Yii's PSR-14 dispatcher. Listeners go in the app's `config/common/events.php`.
  The spike showed that a listener on `KeycloakEvent` receives all of them.
- **Deduplication and the cursor** use the wrapped PSR-16 cache.

#### 4.4.4 Commands

Plain `symfony/console` commands, registered through `di-console` and the `yiisoft/yii-console` command map:

| Command | Does |
|---|---|
| `keycloak:bootstrap` | the core bootstrapper, as in the other apps |
| `keycloak:check` | builds every config, reads each mapped property of one user from §4.4.5, checks the client credentials, warns on an in-memory cache |
| `keycloak:signing-keys:refresh` | the core refresher |
| `keycloak:users:export {--class=} {--dry-run}` | §4.4.5 |
| `keycloak:events:catch-up`, `keycloak:events:reconcile` | the core services, with the options and output of the other apps |

#### 4.4.5 The users to export

```php
interface ExportableUserSourceInterface
{
    /** @return iterable<KeycloakUserInterface> users of $className that have no Keycloak id yet */
    public function pending(string $className): iterable;

    public function passwordHash(KeycloakUserInterface $user): ?string;

    public function markExported(KeycloakUserInterface $user, string $keycloakId): void;
}
```

- The app implements it once, on its ORM, and binds it in DI. The bridge has no ORM dependency.
- The command reads `pending()`, builds `PasswordDto::fromPhpHash()`, calls `createUser()` and then
  `markExported()` after each user, so a rerun continues where it stopped. Output and exit codes are the
  Laravel command's: `OK`, `REFUSED` (not bcrypt or argon2), `FAILED`, then the totals; exit 1 on any refusal or
  failure.
- The reconcile uses the core's `LocalUserIteratorInterface`, which the app also implements. The two are separate
  because they ask different things: users to create, and ids of users that exist.
- A `yiisoft/db` reference implementation is shown in the README, not shipped (§9 Q4). The example is one class
  that implements both interfaces, so the app writes one class, not two.

### 4.5 Stand

- **The app.** A `yii3` service (compose profile `yii3`) runs a `yiisoft/app-api` app in `./yii3`, from the stand's
  PHP image, on Postgres database `yii3` through `yiisoft/db-pgsql`. It reaches Keycloak through the localhost
  proxy and has the callsign `yii3`. Port `YII3_PORT`, default 8010.
- **The commands.** The Symfony app's stand commands, ported as in TASK-074, with the same results:
  identifier-attribute check, functional suite, role management, JWT authorization, authenticator failure, custom
  mapper, local-id fallback, password export, JWT policy demo, events webhook check and status.
- **Checks.** `scripts/test-app-parity.py` gains `--apps symfony,laravel,yii3`. `make demo-yii3`,
  `make suite-yii3` and `make events-flow-yii3`, like the Laravel targets. The one-copy check covers the new
  repositories.

### 4.6 Core 0.2.0: the shared configuration and assembly (amendment, §9 Q6)

TASK-078 found that about 470 lines of the Laravel bridge 0.1 hold no Laravel code, and that the Yii3 bridge needs
the same lines: `Config\BridgeConfig` and `ConfigReader` (the checked `keycloak` array, about 270 lines) and the
construction of the client and the core services in `KeycloakServiceProvider` (about 200). A second copy would
pass the one-copy check, which looks for core classes, but would drift. They move to the core.

- **`Config\BridgeConfig`** (from the Laravel bridge, the common keys only):
  - `fromArray(array $config, string $prefix = 'keycloak')`: the keys and defaults of §4.4.1 and the Laravel
    bridge, with errors that name the full key under `$prefix` (`apacheborys/yii3-keycloak-bridge.base_url …`);
  - `clientConfig()` and `catchUpClientConfig()` build the client's `KeycloakClientConfig`; the second throws a
    `LogicException` naming `<prefix>.events.catch_up.enabled` when the catch-up is off;
  - keys one framework has, such as Laravel's `cache_store` and each bridge's `security.user` modes, stay in the
    bridge. It reads them with the same reader.
- **`Config\ConfigReader`** is public (it was internal in the Laravel bridge), with `oneOf($key, $allowed,
  $default)` for a mode such as `security.user`.
- **`Assembly\BridgeServices`.** One object, built from the config and the app's PSR objects. Each method builds
  its service on first call and returns the same one afterwards, so a framework container exposes them as lazy
  shared entries.
  - It takes:
    - the `BridgeConfig`;
    - a PSR-18 client, PSR-17 request and stream factories;
    - a PSR-6 pool or a PSR-16 cache (wrapped once in the client's `SimpleCachePool`);
    - an `EventSinkInterface` and a PSR-3 logger;
    - two optional closures: one that gives the app's custom mapper by class name (the container), and one that
      gives the `PropertyReaderInterface` for a user class (Laravel's Eloquent reader).
  - It returns:
    - `keycloakHttpClient()`, `keycloakService()`;
    - `userEntities()`, `callsignPrefixer()`;
    - `jwtRequestAuthenticator()`, `bootstrapper()`, `signingKeyRefresher()`;
    - `eventHandler()`, `webhookRequestHandler()`;
    - `reconciler(LocalUserIteratorInterface)`, `catchUp(?CatchUpCursorStoreInterface)`: the app's iterator, and the
      cache cursor store unless the app gives its own.
  - The HTTP client and its timeouts stay in the bridge: Guzzle is the bridges' choice, not the core's.
- **What the bridges keep.** The framework's container wiring, guards or middleware, commands, routes and the
  user store. The Laravel bridge moves to the core's classes in 0.2.0, with `SimpleCachePool` (§9 Q2).
- **Version.** New public classes, and the client constraint narrows to `^0.9`, so a minor: 0.2.0. The Laravel
  bridge 0.1 keeps `^0.1` and is not affected.
- **Tests.** `BridgeConfig` takes the Laravel bridge's config tests, with the framework keys removed and a test of
  the prefix. `BridgeServices` is tested with a fake Keycloak (PSR-18) and in-memory caches: each service is built
  once, a custom mapper comes from the closure, a mapper that is not a mapper is refused, the catch-up refuses
  when it is off, a PSR-16 cache is wrapped. The core's Infection floor (94) holds.

## 5. Test plan (test pyramid)

- **Client.** `SimpleCachePool` against a PSR-16 array cache: hit, miss, cached `null` and `false`, TTL from both
  expiry setters, past expiry, long and reserved keys hashed, short keys unchanged, deferred commit. The factory
  with PSR-6, PSR-16 and an object that is both. Infection at the client's thresholds.
- **PSR-15 package.** With `nyholm/psr7` in dev: every `FailureReason` with both values of `expose`, so the
  status, body and content type are checked; the attribute on success; `withIdentity()` with an object and with
  `null`; the webhook handler with each outcome and with a chunked body over the bound. No framework.
- **Yii3 bridge.** With `yiisoft/test-support` and a built container:
  - the config plugin merges the params and DI;
  - both `security.user` modes;
  - the method in `Composite`;
  - export with a fake `ExportableUserSourceInterface`: bcrypt, argon2id, a refused hash, a rerun after a stop;
  - the webhook route through the container.

  Keycloak calls are faked with the client's PSR-18 test doubles.
- **Stand.** The `yii3` commands of §4.5 against both Keycloak nodes, including a Keycloak outage (stop both
  nodes). Parity across the three apps.

  Amended 2026-12-30 (owner, post-M7 audit C6). This plan expected 503 `keycloak_unavailable`. TASK-079 measured
  something else, in all three apps:
  - a token signed with a cached key is still accepted;
  - a token whose key is not cached gets 401 `token_validation_failed` within the HTTP timeouts, because the client
    fails closed when it cannot fetch a key.

  503 stays for a Keycloak call that the request itself needs and that fails. The stand checks the measured answer
  (`scripts/test-yii3.py`, test 4).

## 6. Fitness functions

1. **The PSR-15 package requires no framework.** The core's test extends to it: no `symfony/*`, `illuminate/*`,
   `yiisoft/*`, `laravel/*`, `mezzio/*` or `slim/*` in `require`, and none seen by the dependency analyser.
2. **One copy.** The stand's one-copy check (TDD-005 §6.2) covers the middleware and the Yii3 bridge: no copy of a
   core or middleware class in a bridge.
3. **The same answers from all three apps.** The parity script requires the same normalised output from Symfony,
   Laravel and Yii3 for the commands that compare (TASK-074's list).
4. **No `symfony/cache` in the Yii3 bridge.** Checked by the dependency analyser; PSR-16 goes through the client.

## 7. Rollout

1. **TASK-076.** Client 0.9.0: `SimpleCachePool`, the factory's union type, the upgrade note. Then the core 0.1.1
   with `^0.8 || ^0.9` (§9 Q2). Releases need the owner's approval.
2. **TASK-077.** `keycloak-psr15-middleware` 0.1.0: the middleware, the webhook handler, CI, a README with
   Mezzio and Slim wiring.
3. **TASK-080.** Core 0.2.0: `BridgeConfig`, `ConfigReader` and `BridgeServices` (§4.6). The release needs the
   owner's approval.
4. **TASK-078.** `yii3-keycloak-bridge` 0.1.0 on core 0.2: config plugin, DI, authentication, events, commands, tests.
5. **TASK-079.** The stand's `yii3` app and its commands, the three-app parity, the outage check.
6. **Then** the M7 close: EPIC-009 acceptance, and the whole-codebase five-role audit before M8.

## 8. Risks

| Risk | Mitigation |
|---|---|
| A PSR-16 store that does not keep `null`, `false` or long keys changes the signing-key cache | The miss object and the key hashing; the tests cover each; the stand runs the Yii3 app on the stand's real cache |
| Hashed keys are not readable in the store | Only keys over 64 characters or with reserved characters are hashed; the README names the rule |
| `yiisoft/*` packages move fast before a stable Yii3 line | The template's locked versions are pinned in the bridge's constraints; a lane per supported line, as for Laravel |
| Apps put the method in `Composite` and lose the reason | The README recommends the middleware for API routes and says what the method loses |
| Laravel 0.2.0 moves from `symfony/cache`'s `Psr16Adapter` to `SimpleCachePool`, so the stored keys change: the signing keys and the realm list are fetched again once; the deduplication window starts empty, so a redelivered event can be dispatched twice; the catch-up cursor is not found, so the next catch-up starts as a first run | The upgrade note says so and asks for `keycloak:events:catch-up` right after the deploy; listeners are already required to be idempotent (ADR 0015). The Yii3 bridge starts on `SimpleCachePool`, so it is not affected |
| The export interface is implemented wrongly, for example `markExported()` not saved | `keycloak:check` and the export's rerun: a user created twice fails with Keycloak's conflict and is reported `FAILED` |

## 9. Decisions (the owner, 2026-12-29: the recommendations below)

1. **PSR-16 in the client as an adapter class.** Recommended: `SimpleCachePool` in the client, and the factory
   takes either cache (§4.2). The alternative is a PSR-16 code path inside the signing-key cache, which doubles
   the code ADR 0008 hardened.
2. **Releases that follow client 0.9.0.**
   - Recommended: core 0.1.1 widens to `^0.8 || ^0.9`, so the Yii3 bridge gets 0.9 and the other apps can stay
     on 0.8.
   - The Laravel bridge moves to `SimpleCachePool` and drops `symfony/cache` in 0.2.0. The owner's open 0.1.2
     patch (`keycloak:users:export` without `--model` skips classes that are not Eloquent models) can go into the
     same release.
3. **The Yii3 bridge's default user mode.** Recommended: `token`, as the bundle and the Laravel bridge.
4. **A `yiisoft/db` implementation of `ExportableUserSourceInterface`.** Recommended: a README example, and the
   stand app's implementation, but no shipped class until an app asks for one. Cycle and ActiveRecord apps write
   their own in about 30 lines.
5. **`local_user_not_found` in the core.** Recommended: leave the core 0.1 as it is, and add the case to
   `FailureReason` with a fixed 401 in the core's next minor, when something else needs one. Until then the reason
   string is a constant in the Laravel bridge and in the middleware, checked by the parity script.

6. **Shared configuration and assembly in the core** (the owner, 2026-12-29, after TASK-078's first step). The
   options were to move the Laravel bridge's framework-free configuration and assembly into the core 0.2.0 (A),
   or to copy them into the Yii3 bridge (B). The owner chose A: §4.6.

## 10. Review (five roles, 2026-12-29)

- **Prototyper.** What the spike did not prove is marked, and proved first in its task:
  - the `yiisoft/config` plugin, at the start of TASK-078 (§4.4.1);
  - the Keycloak outage answer, in TASK-079 (§5);
  - `SimpleCachePool`, which is new (§4.2).

  The spike's shortcuts are not carried over: the prefix-based status, the `{"error": …}` body and the file cache.
- **Builder.**
  - The answer shape and the status codes come from the core, so all three apps answer the same.
  - The webhook body is read with a bound, so a chunked body with no length cannot exhaust memory.
  - Found and fixed in this note:
    - `local_user_not_found` is not a core reason; this is now named, with a recommendation (§9 Q5);
    - the deferred-save behaviour was simplified.
- **Sweeper.**
  - No new code in the core.
  - One cache adapter in the client replaces `symfony/cache` in both bridges.
  - The middleware has no DI, config or routes of its own.
  - Kept on purpose: the `Composite` method. It is about 20 lines, and it is the only way to mix Keycloak with
    Yii's other methods. Its limitation is written down.
- **Grower.**
  - A Yii3 app installs one package, overrides params, and writes one users class for export and reconcile.
  - Mezzio and Slim apps get the middleware with a dozen lines of wiring.
  - `keycloak:check` finds configuration mistakes before production.
- **Maintainer.**
  - Found and added to §8: the Laravel bridge's move to `SimpleCachePool` changes the stored keys. The upgrade
    note covers it, together with a catch-up after the deploy.
  - Key hashing keeps PSR-16 stores within their guarantees. No token or secret is logged: the core logs the
    fingerprint only.
  - The new repository `keycloak-psr15-middleware` has the same baseline and settings as `yii3-keycloak-bridge`:
    - the MIT licence, the security policy with private reporting, the code of conduct, contributing, the
      templates and the code owners;
    - secret scanning with push protection, and vulnerability alerts;
    - no wiki, and branches deleted on merge.

    Its security scope drops password export, which this package does not do. No workflow ran, because there is
    no `ci.yml` yet.
