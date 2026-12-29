# TASK-074. The Symfony app's commands in the Laravel app, and webhook checks

| | |
|---|---|
| Status | In review: on the branch of TASK-073 (keycloak-cluster #77), waiting for #77 |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Design | [TDD-005](../../architecture/tdd/TDD-005-bridge-core-and-laravel.md) §4.6, §6.3; [TDD-004](../../architecture/tdd/TDD-004-keycloak-events.md) §4.9 |
| Repos | `keycloak-cluster` |
| Size | M |

## Goal

The owner asked for this on 2026-12-29. The Laravel app gets the Symfony app's stand commands, and each one
does the same operations with the same results. The webhook feature gets more than one command to show it works.

## Done

- **The commands in the Laravel app** (`laravel/app/Console/Commands`). They have the Symfony app's names and
  options, and they print the same tables and lines. Each runs on the core and the bridge rather than the bundle:
  - `keycloak:functional-suite`, `keycloak:create-user-with-plain-password` and
    `keycloak:create-user-with-hashed-password`;
  - `keycloak:role-management:flow`, `keycloak:jwt-authorization:flow`, `keycloak:custom-mapper:flow` and
    `keycloak:local-id-fallback:flow`;
  - `keycloak:authenticator-failure:flow`: it checks the guard's rendered refusal
    (`KeycloakAuthenticationException::fromFailure()->render()`);
  - `keycloak:identifier-attribute:check`, `keycloak:jwt-policy:demo` and `keycloak:signing-keys:load-run`;
  - `keycloak:password-export:flow`: it uses Laravel's stored hashes (the default bcrypt driver, argon2i,
    argon2id, and bcrypt with fewer rounds) where the Symfony app uses its hashers;
  - `keycloak:events:flow`, `keycloak:events:consume-sqs` and `keycloak:events:consume-pubsub`. The local copies
    of users have the Symfony schema (`keycloak_user_copies`, `keycloak_received_events`), written through
    Laravel's database connection.
- **Ported with them:**
  - the in-memory `LocalUser` and `FixtureUser`, and the custom `FixtureUserMapper`, in `config/keycloak.php`;
  - the fixture users table (Eloquent `KeycloakFlowFixtureUser`);
  - input validation on Laravel's validator, with the Symfony messages (`App\Keycloak\Validation`);
  - the JWT debug routes `POST /api/keycloak/verify` and `GET /api/keycloak/me`;
  - `config/stand.php` for the stand's own settings (the mapper realm and client, SQS and Pub/Sub).
- **The guard runs in token mode,** as the Symfony bundle's `KeycloakJwtUser`. The identifier is the identifier
  claim without the callsign, which is the local id for an exported user. This replaces TASK-073's provider
  mode, which cannot load the flows' in-memory users.
- **Composer scripts** in `laravel/composer.json` are the Symfony app's: `keycloak:advanced-suite` and the
  per-flow scripts.
- **Two new events commands,** in the Symfony, Symfony 8 and Laravel apps:
  - `keycloak:events:webhook-check` sends deliveries to the app's own webhook route, signed as the transport signs
    them. It checks each answer and what the app recorded, so it needs no Keycloak. There are 11 scenarios:
    - a signed event is dispatched;
    - the same delivery again, and a retry signed again, are duplicates and are recorded once;
    - a changed body, a wrong secret, an expired or future timestamp, and no signature get 401 with their
      reasons;
    - a body that is no envelope gets 400;
    - a body over 64 KiB gets 413;
    - an unknown event type is dispatched.
    - The check removes what it recorded.
  - `keycloak:events:status` shows:
    - the local copies;
    - the events received by type;
    - repeated dispatches, which should be 0;
    - where the catch-up stands.
- **`scripts/test-app-parity.py`** runs ten commands in both apps. Both must pass. Seven must print the same
  output once ids, names, times and the callsign are masked; the framework names in step labels are masked too.
  The output of `jwt-policy:demo` and `password-export:flow` differs by design: the printed configuration, and
  each framework's own hashes.
- **Test and Make changes:**
  - `scripts/test-events-flow.py --app laravel` runs the events paths on the Laravel app: webhook, catch-up,
    reconcile, SQS and Pub/Sub.
  - `make suite-laravel` adds the Laravel advanced suite and the parity script.
  - `make events-flow-laravel` and `make events-flow` add `webhook-check` and `status`.
  - `test-laravel.py`:
    - loses its own events test and the `stand:events` helper, which `test-events-flow.py --app laravel`
      replaces;
    - exports only `App\Models\User`.

## Checks

- `make suite-laravel` passes:
  - the Laravel advanced suite;
  - `test-laravel.py`, 3 tests;
  - the parity script, 10 of 10.
- `make events-flow-laravel`: `webhook-check` passes its 11 scenarios. Webhook, catch-up, reconcile, SQS and
  Pub/Sub pass.
- Outside the suites, `keycloak:create-user-with-plain-password` and a short
  `keycloak:signing-keys:load-run --workers=2 --duration=5` pass in the Laravel app. The load run's workers start
  through `artisan`.
- The Symfony checks stay green:
  - `make suite`, `make suite-sf8` and `make events-flow`, including `webhook-check` in both Symfony apps;
  - `check-app-drift.sh`.
- `make lint` is green.

## Findings during the work

- **`keycloak:users:export` without `--model` fails on a mapped class that is not an Eloquent model.** The stand
  maps the in-memory `LocalUser` and `FixtureUser` beside `App\Models\User`. The export counts them as failed
  and exits 1, although `keycloak:check` accepts them. The stand passes `--model`. Proposed for the bridge: skip
  such classes with a note. Deferred to a bridge patch, in the roadmap review log.
- **The guard in provider mode needs a provider on every guard,** so one app cannot have both a provider route
  and a token route. The stand needs token mode only. This is recorded, not changed.

## Five-role review (product-lifecycle-5-roles, 2026-12-29)

- **Prototyper.** No shortcuts are left for later. Each command is a real port onto the core and the bridge, and
  none of them wraps the Symfony app. The parity script masks only ids, names, times, the callsign and the
  framework names, and it says which outputs differ by design.
- **Builder.** Fixed:
  - `make demo-laravel` did not run the Symfony migrations, which the parity script needs: the fresh clone failed.
  - The load run's workers started `bin/console` in the Laravel app.
  - The webhook check's requests had no timeout; they now have 10 s in both apps.
- **Sweeper.**
  - `WebhookContractCheck` loses its hand-written UUID helper (ramsey/uuid is in all three apps) and a
    temporary variable.
  - Comments that named the bundle where the core does the work are corrected.
  - The removed `stand:events` helper, the event listener and the provider-mode route go with it.
- **Grower.**
  - `keycloak:events:status` gives an operator one view of what the events did. It now warns when an event reached
    the listener more than once.
  - `webhook-check` checks the route without Keycloak, so it is the first command to run after wiring the
    webhook.
- **Maintainer.**
  - The webhook check signs with the configured secret but never prints it.
  - It removes the rows it wrote, and it uses a random user id, so it touches no real copy.
  - All SQL is bound.
  - TASK-073's events migration was rewritten in place. That is safe only because #77 is not merged: an existing
    stand needs `php artisan migrate:fresh` for the `laravel` database (stand data only).
  - Deferred: the bridge's `keycloak:users:export` and non-Eloquent classes (above).
