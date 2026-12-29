# TASK-075. Spike: Yii3 on keycloak-bridge-core

| | |
|---|---|
| Status | Done 2026-12-29 (keycloak-cluster #79 merged by the owner). The owner agreed with the recommendations: `keycloak-psr15-middleware` created, client PSR-16 before the Yii3 bridge, design in [TDD-006](../../architecture/tdd/TDD-006-psr15-middleware-psr16-and-yii3.md) (accepted 2026-12-29) |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7), TDD-005 §7 step 5 |
| Repos | none (throwaway code, not kept) |
| Size | S |

## Question

Does a Yii3 app get what the Symfony bundle and the Laravel bridge give from keycloak-bridge-core 0.1.0 as it is?
The capabilities are JWT authentication of API requests, users mapped to Keycloak, the user-profile bootstrap,
password export with the first login in Keycloak, and the webhook with PSR-14 events. Which Yii3 pieces fit, and
what must the Yii3 bridge add?

## Setup

- **The app.** A throwaway `yiisoft/app-api` app, PHP 8.4 in the stand's `keycloak-cluster-symfony` image. It ran
  on the stand network with the localhost proxy and the Laravel app's Keycloak settings, under the callsign
  `yii3`.
- **Packages.** Core 0.1.0 and client 0.8.0 from GitHub. Also `yiisoft/auth` 3.3, `yiisoft/security` 1.2 and
  `symfony/cache`; Guzzle and `yiisoft/event-dispatcher` come with the template.
- **Code, about 320 lines, written by hand.** It holds what a bridge would wire:
  - DI definitions in `config/common/di/keycloak.php`;
  - a plain entity `SpikeUser`, with no ORM;
  - a `yiisoft/auth` authentication method and a plain PSR-15 middleware, on two routes;
  - a webhook action;
  - a PSR-14 listener;
  - one console command: bootstrap, export and delete.
- **Keycloak.** The stand's `demo` realm. The spike user was deleted afterwards. The bootstrap rerun on `demo` is
  idempotent and changed nothing.

## Answers

1. **The core works unchanged.** Nothing in it had to change or be worked around.
   - `JwtRequestAuthenticator`: a valid token gives the local id `e5e4bce5` and the roles. A forged token gives
     `token_validation_failed`, and no token gives `token_not_provided`. These are the reasons the Symfony app
     gives.
   - `UserEntityConfig::fromArray()` and `ReflectionPropertyReader` map a plain PHP entity. That is the usual
     Yii3 shape, whichever ORM sits behind it.
   - `KeycloakBootstrapper` runs as it is.
   - `WebhookRequestHandler` answers dispatched, then duplicate for the same delivery, then 401
     `signature_mismatch` for a changed body. `Psr14EventSink` on Yii's dispatcher reaches a listener registered
     for the base class `KeycloakEvent`, because Yii's provider also matches parent classes.
2. **Password export works, and is trivial.** `yiisoft/security`'s `PasswordHasher` is `password_hash()`, bcrypt
   cost 13. `PasswordDto::fromPhpHash()` reads the hash as it is, `createUser()` creates the user, and the first
   password-grant login answers 200.
3. **`yiisoft/auth`'s `Authentication` middleware loses the failure.** This is the main design finding.
   - An authentication method returns an identity or `null`, and the failure handler gets only the request.
   - A forged token and a missing token both get Yii's plain-text 401, with no `reason`.
   - A Keycloak outage cannot become 503, although `FailureReason::statusCode()` gives one.
   - A plain PSR-15 middleware on the core keeps the reason: it answered `token_validation_failed` and
     `token_not_provided`. It also puts the identity in the request attribute that `yiisoft/auth` uses, so Yii
     code that reads the identity still works.
   - The spike's middleware took two shortcuts:
     - it picked the status by the reason's prefix, where the real one uses `FailureReason::statusCode()`;
     - its body was `{"error": …}`, where the other apps answer `{"message": "Authentication failed.", "reason":
       …}`.
   - The spike did not test a Keycloak outage.
   - The middleware needs only PSR interfaces: `psr/http-server-middleware` and `psr/http-factory`. That makes it
     the "generic PSR-15 middleware for Mezzio/Slim" in the roadmap.
4. **Yii3 has no standard user store.** Yii3 apps use Cycle ORM, `yiisoft/active-record` or plain `yiisoft/db`.
   - A `keycloak:users:export` command cannot read users by itself, as the Laravel bridge does through Eloquent.
   - The app would provide the users to export. The core's `LocalUserIteratorInterface` already plays that role
     for the reconcile.
5. **The cache is PSR-16 in Yii3** (`yiisoft/cache`), but the client takes PSR-6. The spike used
   `symfony/cache` directly; a bridge would wrap the app's PSR-16 cache. Laravel had the same finding
   (TASK-069). This supports the deferred item "client PSR-16 support".
6. **The rest fits Yii's mechanisms.**
   - The console is `symfony/console`, so the commands are plain Symfony commands.
   - The config would be `config/params.php` and `config/di.php`, delivered by `yiisoft/config`'s plugin.
   - The webhook route is one `Route::post()`.
   - The spike wired the DI by hand and did not try the config plugin itself.

## Five-role review (product-lifecycle-5-roles, 2026-12-29)

- **Prototyper.** Shortcuts taken, each to be rebuilt in the bridge:
  - DI wired by hand, with the `yiisoft/config` plugin not tried;
  - the status picked by reason prefix and a body of its own, both described above;
  - a file cache in place of the app's PSR-16 cache;
  - no outage test.
  - The question is answered without them: nothing in the core had to change.
- **Builder.** The design note must cover:
  - the shared answer shape;
  - the `Composite` use of the `yiisoft/auth` method, which keeps Yii's own 401 when other methods are tried
    first;
  - the export interface.
- **Sweeper.** The code is thrown away and nothing of it is kept. The docs change only what the spike touched:
  this task, the epic and the roadmap, plus TASK-073 and TASK-074 marked done.
- **Grower.** A Yii3 app gets the same journey as the other two: install, bootstrap, export, first login, then
  events. The only extra step is the users interface, which an app writes once.
- **Maintainer.**
  - The env file with the stand's client secret was deleted after the run.
  - The spike user was deleted from `demo`.
  - The bootstrap rerun is idempotent.
  - The spike container was removed.

## Questions for the owner

- **The PSR-15 middleware now has its demand.** The owner decided in TDD-005 §9 Q4 to build it after the Laravel
  bridge, in its own package, only on demand. Yii3 is that demand: the Yii3 bridge depends on the package, and
  Mezzio and Slim can use it directly.
  - Recommended: create `apacheborys/keycloak-psr15-middleware`, public, with the policies and licence of the
    other repositories.
  - It would hold the JWT middleware, which answers as the other apps do and sets the identity attribute, and a
    PSR-15 webhook handler on `WebhookRequestHandler`.
  - The owner approves creating the repository.
- **PSR-16 in the client is due.** TDD-005 §9 Q1 decided it after Laravel bridge 0.1.0. The Yii3 bridge needs it
  too, so it goes before the Yii3 bridge (client 0.9.0).
- **How does export get the users?** The recommendation is an interface the app implements, and a command in the
  bridge that exports them. This goes in the design note.

## Next

1. The Yii3 design note (TDD-006, Proposed). It covers:
   - the PSR-15 package;
   - client PSR-16;
   - the Yii3 bridge: DI and params through `yiisoft/config`, the middleware with a `yiisoft/auth` method for
     `Composite`, the commands with app-provided users, and events.
2. The owner decides TDD-006 before code starts.
