# TASK-079. The stand's `yii3` app

| | |
|---|---|
| Status | In review: keycloak-cluster #85, on yii3-keycloak-bridge 0.1.0 and keycloak-psr15-middleware 0.1.2 (both released 2026-12-30) |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Design | [TDD-006](../../architecture/tdd/TDD-006-psr15-middleware-psr16-and-yii3.md) §4.5, §5 (accepted 2026-12-29) |
| Repos | this stand; `keycloak-psr15-middleware` (#3); `yii3-keycloak-bridge` (#1) |
| Size | M |

## Goal

The stand runs a Yii3 app on the Yii3 bridge. It has the Symfony and Laravel apps' commands and checks, and
gives the same results. The Keycloak outage answer, which the spike did not test, is checked against a real
Keycloak.

## Done

- **The app** `./yii3`, from the `yiisoft/app-api` 1.4 template without its Codeception, Psalm and Docker files.
  - Compose service `yii3` (profile `yii3`, port `YII3_PORT`, default 8010): the Laravel app's image and
    entrypoint, its own database `yii3` and callsign `yii3`.
  - `yiisoft/db-pgsql` for the database. `yiisoft/cache-file` is the shared PSR-16 cache of the web and console
    processes. `yiisoft/log-target-file` writes to `runtime/logs/app.log`, as the Symfony app writes to
    `var/log`.
  - `stand:schema` creates the tables of the Laravel migrations; `make up-yii3` runs it.
  - The bridge's params come from the Laravel app's `config/keycloak.php` values.
- **The commands** of the Laravel app (TASK-074), with the same names, options and output. A script did the
  mechanical part:
  - Laravel commands became `symfony/console` commands;
  - `#[Config]` values became DI constructor parameters, generated into `config/common/di/stand.php`.

  Eight files were ported by hand:
  - Laravel's HTTP client became Guzzle;
  - `ConnectionInterface` and the fixture model became `yiisoft/db`;
  - the validator became plain checks with `yiisoft/validator`'s `Email`, keeping the same messages;
  - `password-export:flow` uses `yiisoft/security`'s `PasswordHasher` (bcrypt, argon2i, argon2id, bcrypt at a
    lower cost).

  The guard's rendered refusal became the middleware's answer: `App\Keycloak\MiddlewareAnswer` sends the token
  through `KeycloakAuthenticationMiddleware`.
- **Routes:**
  - `GET /api/protected/me` behind the middleware;
  - `POST /api/keycloak/verify` and `GET /api/keycloak/me`;
  - the bridge's `POST /keycloak/events`.
- **Users to export.** `App\User\User` and `App\User\UserSource` implement `ExportableUserSourceInterface` on
  `yiisoft/db`. They are the bridge README's example, run for real.
- **Checks.**
  - `make demo-yii3`, `make up-yii3`, `make suite-yii3` and `make events-flow-yii3`.
  - `scripts/test-yii3.py`, from `test-laravel.py`:
    - the bootstrap keeps the identifier optional;
    - bcrypt and argon2id users are exported and log in with their old passwords;
    - eight refused tokens get the same status and reason as in the Symfony app, and in the Laravel app when it
      runs;
    - the outage check (below).
  - `scripts/test-app-parity.py --apps symfony,laravel,yii3` compares the apps.
  - `scripts/test-events-flow.py --app yii3`.
  - `scripts/check-one-copy.sh [laravel] [yii3]` also reads the Yii3 bridge and the middleware.
  - The event delivery extension allows the host `yii3`.

### As built, compared with TDD-006 §4.5 and §5

- **The outage answer is not 503.** §5 expected 503 `keycloak_unavailable` with both nodes stopped. What happens:
  - a token signed with a cached key is still accepted;
  - a token whose key is not cached gets 401 `token_validation_failed`, because the client fails closed when it
    cannot fetch a key.

  The three apps answer alike, and the check asserts this behaviour. A 503 comes only from a Keycloak call that
  the request itself needs, which a cached key avoids.
- **Wait for a key during an outage.** The first request that needs a key waits for the HTTP timeouts:
  - the Yii3 app about 7 s (the bridge's 5 s connect timeout);
  - the Laravel app about 10 s;
  - the Symfony app 60 s, because its HTTP client has no timeout. The post-M7 audit (C2) gave it timeouts, and the
    check now bounds all three apps at 15 s.

  The check bounds the Yii3 app's wait at 15 s, which is the first test of the bridge's Guzzle timeouts.
- **The one-copy check takes the apps as arguments,** so `make suite-laravel` does not need the Yii3 app
  installed, and the reverse.

### Found and fixed in the libraries

1. **The middleware's answer to a request without a token** (keycloak-psr15-middleware #3, released as 0.1.2).
   - Before: `{"message": "Authentication failed.", "reason": "token_not_provided"}`.
   - The Symfony bundle and the Laravel guard answer `{"message": "Authentication required."}`.
   - The parity check found the difference.
2. **The bridge did not bind `CatchUpCursorStoreInterface`** (yii3-keycloak-bridge #1). The stand's
   `keycloak:events:status` reads the cursor, as the Laravel bridge lets it. The bridge now binds the cache store,
   and an app can rebind it.

## Checks

- `make suite-yii3` (2026-12-30) passed:
  - the one-copy check (29 core declarations, none in the bridges);
  - the advanced suite, 11 commands;
  - `test-yii3.py`, 4 tests;
  - the parity check.
- The three-app parity check passed: 10 of 10 commands, 8 with the same output.
- `make events-flow-yii3` passed on all five paths: webhook, catch-up, reconcile, SQS, Pub/Sub. It was followed by
  the webhook contract check and `keycloak:events:status`.
- `make lint` passed.
- The app is on the releases: the bridge `^0.1` (0.1.0) and, through it, the middleware 0.1.2.
- `make demo-yii3` on a fresh `git clone` of this branch (4b7a504), with empty volumes (`COMPOSE_PROJECT_NAME=kc-t79`),
  passed on 2026-12-30: the one-copy check, the advanced suite, `test-yii3.py` (4 tests) and the parity check.

## Five-role review (product-lifecycle-5-roles, 2026-12-30)

- **Prototyper.** The real-Keycloak runs that TASK-077 and TASK-078 left open are done. Two expectations were wrong:
  the outage answer (§5) and the middleware's no-token answer. The temporary dependencies are listed in Next.
- **Builder.** The parity check found a library bug and a missing DI entry; both are fixed in their libraries with
  tests. Every port runs the same commands as the other apps, and the parity check compares their output.
- **Sweeper.**
  - The template's test and analysis tooling is removed.
  - Imports the Laravel port carried without using them are removed. The Laravel app still has them; that cleanup
    is deferred to its next change.
  - The DI constructor parameters are generated once, not written by hand.
- **Grower.** The bridge README's `yiisoft/db` export source runs for real. `make demo-yii3` gives a Yii3 user the
  same tour as the other apps.
- **Maintainer.**
  - No secret is printed. Logs go to a file.
  - During an outage, the Symfony app's first request that needs a key waits 60 s, because its HTTP client has no
    timeout. Deferred: a timeout for the Symfony apps' HTTP client, as the bridges have.
  - The outage check bounds the Yii3 app's wait.

## Next

1. ~~The owner merges keycloak-psr15-middleware #3 and approves 0.1.2.~~ Done 2026-12-30.
2. ~~The bridge requires `^0.1.2` and runs local CI~~ (59 tests, green). ~~The owner merges yii3-keycloak-bridge #1
   and approves 0.1.0.~~ Done 2026-12-30.
3. ~~`yii3/composer.json` moves to `^0.1` of the bridge, with a new lock. `make demo-yii3` is run on a fresh clone
   with empty volumes.~~ Done 2026-12-30; out of draft.
4. The owner reviews and merges keycloak-cluster #85. Then the roadmap's stand item is ticked.
