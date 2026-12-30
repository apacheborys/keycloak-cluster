# TASK-078. yii3-keycloak-bridge 0.1.0

| | |
|---|---|
| Status | Done: yii3-keycloak-bridge #1 merged, 0.1.0 released 2026-12-30 (GitHub tag only), on keycloak-psr15-middleware 0.1.2 |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Design | [TDD-006](../../architecture/tdd/TDD-006-psr15-middleware-psr16-and-yii3.md) §4.4, §4.6 (accepted 2026-12-29, amended 2026-12-29) |
| Repos | `yii3-keycloak-bridge`; `keycloak-psr15-middleware` (#2, core `^0.1 \|\| ^0.2`); this stand (docs, `scripts/ci-local.sh`) |
| Size | M |

## Goal

A Yii3 app gets what the Symfony and Laravel apps have: Keycloak tokens on API routes, the user-profile bootstrap,
the password export, the events webhook, the catch-up and the reconcile. It has the same keys, answers and
commands, and builds the services with the core's `BridgeServices`.

## Done

- **Step 1, the `yiisoft/config` plugin** (before the code, as TDD-006 §4.4.1 asked).
  - In a fresh `yiisoft/app-api` app, a vendor package's `params`, `di` and `routes` groups are merged.
  - The app's params override the package's recursively.
  - A probe route from the package answered a POST.
- **Configuration.**
  - `Settings::fromParams()` reads `apacheborys/yii3-keycloak-bridge` with the core's `BridgeConfig` and
    `ConfigReader`. It adds the two Yii-only keys: `security.user` (`token` or `repository`) and `cache`, the
    container id of the PSR-16 cache.
  - An error names the key. It is raised when a service is first built, so a broken configuration does not stop
    the app's console.
- **Services.** `ServicesFactory` builds one `BridgeServices` from the container:
  - the PSR-16 cache, or a PSR-6 pool;
  - the PSR-14 dispatcher;
  - the logger, or none;
  - the PSR-18 client and PSR-17 factories, or Guzzle with the configured timeouts.

  The client's interfaces, the reconciler and the catch-up are DI entries.
- **Authentication.**
  - The middleware of keycloak-psr15-middleware is built with the identity attribute of `yiisoft/auth`'s
    `Authentication` middleware.
  - `token` mode gives a `KeycloakIdentity`.
  - `repository` mode calls the app's `IdentityRepositoryInterface`. No user gives `401 local_user_not_found`.
  - `KeycloakAuthenticationMethod` is the authenticator for `Composite`. Its refusal is Yii's 401 with
    `WWW-Authenticate: Bearer`.
- **Events.** With `events.enabled`, the `routes` group adds `POST {events.path}` to the PSR-15 webhook handler.
- **Commands.** `keycloak:check`, `keycloak:bootstrap`, `keycloak:signing-keys:refresh`, `keycloak:users:export`,
  `keycloak:events:catch-up` and `keycloak:events:reconcile` have the Laravel commands' options, lines and exit
  codes. They are registered through the `yiisoft/yii-console.commands` params.
- **`ExportableUserSourceInterface`** (TDD-006 §4.4.5). The README shows a `yiisoft/db` class that implements it
  and the core's `LocalUserIteratorInterface`.
- **Tooling** of the PSR-15 middleware:
  - CS, PHPStan max, Rector, the dependency analyser;
  - a consumer install with `yiisoft/router-fastroute`;
  - a coverage floor of 97%;
  - Infection at a 100% floor, which the suite reaches.

  `ci.yml` runs on manual dispatch only.
- **The stand.** `scripts/ci-local.sh` reads the PHP versions from the `php:` matrix of a library's `ci.yml`.
  `PHP_VERSIONS` still overrides them. The other libraries list 8.4, 8.5 and 8.6, so they are unchanged.

### As built, compared with TDD-006 §4.4

- **`AuthenticatorWithChallengeInterface`, not `AuthenticationMethodInterface`.** `yiisoft/auth` 3.3.0
  deprecated the old interface. The bridge requires `^3.3.1`, whose `Authentication` constructor takes the new
  one.
- **The route is a `routes` group** with `new Yiisoft\Router\Route\Post(...)`, not a route provider. `Route::post()`
  is deprecated in `yiisoft/router` 4.1, which the bridge requires.
- **No `di-console` and `events` groups.** The commands are in the console params, which `yiisoft/yii-console`
  reads. The listeners are the app's: the bridge only dispatches.
- **PHP 8.4 and 8.5 only.** `yiisoft/router` 4.1 does not allow 8.6 yet. The other packages keep 8.6.
- **`keycloak:events:catch-up`** with catch-up disabled says which key to set, before any other check.
- **`keycloak:check`** reads the mapped properties of the first pending user of each class from the export
  source. It skips a class, with a reason, when there is no source or no pending user.
- **`CatchUpCursorStoreInterface` is a DI entry** (the cache store), as the Laravel bridge binds it. TASK-079
  found it missing: the stand's `keycloak:events:status` reads the cursor.
- **`cache`** names the container entry, `Psr\SimpleCache\CacheInterface` by default. An app with several caches
  then picks one without rebinding the interface.

## Checks

- **Tests** run on `yiisoft/di` with the package's own `params.php`, `di.php` and `routes.php`, and a fake
  Keycloak that signs real RS256 tokens:
  - authentication: both identity modes, every refusal, exposed and hidden statuses, the `Composite` method;
  - the plugin files and the route on and off;
  - every command, its options and failures;
  - the factory's choices: the container's client, factories and logger, or Guzzle.
- **Fitness test.** No `symfony/*` package except `symfony/console`, and no other framework. No copy of a core
  or middleware class.
- **Local CI** (`make test REPO=yii3-keycloak-bridge`) passed on PHP 8.4 and 8.5:
  - 57 tests;
  - line coverage 98.88%;
  - covered MSI 100%.

  It first ran with keycloak-psr15-middleware taken from its PR branch as 0.1.1, because the released 0.1.0
  requires the core `^0.1`. After the 0.1.1 release it ran again on a fresh clone of the pushed branch, with the
  same results.
- **Not run here: a real Keycloak.** TASK-079 runs it on the stand's `yii3` app, with the outage check.

## Five-role review (product-lifecycle-5-roles, 2026-12-30)

- **Prototyper.** No run against a real Keycloak yet: TASK-079.
- **Builder.** The deprecated `yiisoft/auth` and `yiisoft/router` APIs were replaced. Infection found untested
  command lines and exit codes; the tests now cover them.
- **Sweeper.** The option parser is one loop. A `@var` that Rector found unused was removed.
- **Grower.** The README shows the wiring, the params, and a `yiisoft/db` export source that also serves the
  reconcile.
- **Maintainer.**
  - When `markExported()` fails after Keycloak created the user, the rerun gets a conflict, as in the Laravel
    bridge. The README says so. Deferred in the roadmap: linking an existing Keycloak user, with EPIC-006.
  - No token or secret is logged or printed.
  - Guzzle has the configured timeouts.

## Next

1. ~~The owner merges keycloak-psr15-middleware #2 and approves its 0.1.1 release.~~ Done 2026-12-30.
2. ~~The bridge's CI runs against the release.~~ Green, 2026-12-30, and again with the cursor-store change (58
   tests).
3. TASK-079 found that the middleware's no-token answer differs from the other apps' (keycloak-psr15-middleware #3).
   0.1.2 is released, and the bridge requires `^0.1.2`; its local CI passed (59 tests, line coverage 98.88%,
   covered MSI 100%). ~~The owner reviews yii3-keycloak-bridge #1 and approves 0.1.0.~~ Merged and released
   2026-12-30.
4. TASK-079: the stand's `yii3` app, in review.
