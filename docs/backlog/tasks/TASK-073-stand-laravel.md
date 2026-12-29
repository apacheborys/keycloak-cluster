# TASK-073. The stand's Laravel app

| | |
|---|---|
| Status | In review — keycloak-cluster PR; it needs laravel-keycloak-bridge #2 and a 0.1.1 release, both waiting for the owner |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Design | [TDD-005](../../architecture/tdd/TDD-005-bridge-core-and-laravel.md) §4.6, §6.2, §6.3 |
| Repos | `keycloak-cluster`, `laravel-keycloak-bridge` |
| Size | M |

## Goal

The stand runs a Laravel app on laravel-keycloak-bridge, next to the Symfony apps and against the same Keycloak
cluster. It shows the TDD-005 §4.6 flows, gives the same answers as the Symfony app, and checks that the logic
exists in one copy.

## Done

- **The app** (`./laravel`) is a Laravel 13 skeleton with the bridge installed from GitHub:
  - the published `config/keycloak.php`, with `App\Models\User` mapped by `id` and the identifier optional
    (ADR 0003);
  - the `keycloak` guard in `provider` mode, so the route answers with the local Eloquent id;
  - `GET /api/protected/me`, the Symfony apps' route;
  - API only: there are no web routes, so the app needs no sessions, cookies or `APP_KEY`;
  - a listener that records every Keycloak event in `keycloak_received_events`;
  - four `stand:*` Artisan helpers for the test.
- **The `laravel` compose service** (profile `laravel`):
  - it uses the Symfony apps' image and entrypoint, so the same localhost proxy keeps the token issuer;
  - port 8009 (`LARAVEL_PORT`);
  - its own database `laravel`, created by `postgres-init/02-symfony-db.sh`.
  - The events overlay also allows delivery to the host `laravel`.
- **Make targets:**
  - `make demo-laravel` runs up, wait, bootstrap, `up-laravel` and `suite-laravel`;
  - `make events-flow-laravel` runs the same suite with the events.
  - They are not part of `make demo` yet (TDD-005 §4.6: they join it once stable).
- **`scripts/test-laravel.py`:**
  - **Bootstrap.** `keycloak:bootstrap` twice; the `external-user-id` attribute stays optional.
  - **Moving users.** Users with bcrypt and argon2id hashes are exported by `keycloak:users:export`. Each logs in
    with its old password, and the route answers with its local id. A second export run is a no-op.
  - **Refused tokens, same answer as the Symfony app (§6.3).** Eight tokens: missing, malformed, a master
    admin-cli token, a foreign realm, a wrong audience, an ID token, a forged signature, and no identifier claim.
    The Symfony app gives the same status and reason for each.
  - **Events,** with `--events`:
    - the webhook delivers `user.updated`;
    - with delivery off, the catch-up reads the stored event once, also when run again;
    - the reconcile dispatches `KeycloakUserReconciled`.
    - Delivery then goes back to the Symfony app, also after a failure.
- **`scripts/check-one-copy.sh`** (§6.2): no bridge declares a class, interface, trait or enum that the core
  declares. It reads the installed copies of the bundle and the Laravel bridge. It is part of `suite-laravel`.

## Checks

- `make suite-laravel` and `scripts/test-laravel.py --events` pass on the running stand.
- After them the Symfony checks pass unchanged:
  - `make suite`;
  - `scripts/test-events-flow.py`: webhook, catch-up, reconcile, SQS and Pub/Sub.
- **Fresh clone:** `git clone` of the branch, then `COMPOSE_PROJECT_NAME=kc-t73 make demo-laravel` on empty volumes
  with the main stand stopped. It passes.
- `check-one-copy.sh` fails on a planted copy (a `JwtRequestAuthenticator` class in a bridge directory).
- `make lint` is green.

## Findings during the work

- **Bridge 0.1.0 does not install in a new Laravel 13 app.** The skeleton locks Guzzle 8.9 and guzzlehttp/psr7
  3.8, but 0.1.0 required `^7.9` and `^2.7`. laravel-keycloak-bridge #2 accepts both majors:
  - local CI is green on Guzzle 8 (the lock);
  - the 110 tests pass on Guzzle 7.19 and psr7 2.13.
  - Until 0.1.1 is released, the stand app requires the PR branch `dev-fix/guzzle-8`. After the release it moves
    to `^0.1.1`, before this PR is merged.
- **The client parses a token before it checks the issuer and the audience.** A token without the claims it
  requires is `malformed_token`:
  - a master admin-cli token has no `sub`, `acr`, `email_verified` or `preferred_username`;
  - an ID token has no `scope`;
  - a new realm's token has no `aud`.
  - To reach `unsupported_issuer` and the wrong audience, the test builds complete tokens: a temporary realm with
    an `account` audience mapper, and a client whose only audience is `other-api`.
  - Both apps answer the same, so this is a property of the shared client, not of a bridge.
- **Event types are the mapping's dotted names** (`user.updated`), not Keycloak's `UPDATE_PROFILE`-style names.

## Five-role review (product-lifecycle-5-roles, 2026-12-29)

| Role | Finding | Outcome |
|---|---|---|
| Prototyper | The app requires the bridge's PR branch | Kept until 0.1.1: switched to `^0.1.1` before the merge (above) |
| Builder | The `^7.9` lower bound of bridge #2 was not exercised: CI resolves Guzzle 8 | Ran the 110 tests on Guzzle 7.19 and psr7 2.13: pass |
| Builder | The test compared export output after an odd `replace("users ", "")` | Simplified to the command's own `": 2 exported,"` |
| Builder | On a new stand the Symfony app may still be installing `vendor/` when test 3 compares with it | The test waits for it (up to 300 s) |
| Sweeper | The skeleton's welcome view, Vite files, factory, seeder, `.env.example` (sqlite), mail, services and filesystems config | Removed; the route `/` gave a 500 without `APP_KEY`, so the web routes went too |
| Sweeper | The skeleton's cache and jobs migrations are unused (file cache, no queued jobs) | Kept: the app shows the bridge in the skeleton a user starts from |
| Grower | README: `make demo-laravel` and `make events-flow-laravel` next to `demo-sf8` | Done |
| Maintainer | Both apps share realm `demo` and the identifier mapper; the Laravel bootstrap updates it, and the events test redirects delivery | The Symfony suite and the events flow pass afterwards; delivery is restored in `finally` |
| Maintainer | Test data: temporary realm, client and users carry the `laravel-stand-` prefix | Removed before and after each run |

## Next

- The owner merges laravel-keycloak-bridge #2 and releases 0.1.1. The stand app then moves to `^0.1.1`.
- The owner merges this PR.
- `demo-laravel` joins `make demo` once it is stable (TDD-005 §4.6).
- Then the Yii3 bridge.
