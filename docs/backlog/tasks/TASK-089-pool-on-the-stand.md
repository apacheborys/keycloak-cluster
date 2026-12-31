# TASK-089. Stand: a client per app, every app a destination, the pool commands

| | |
|---|---|
| Status | Done 2026-12-31 (stand PR, with TASK-090) |
| Epic | [EPIC-012](../epics/EPIC-012-shared-user-pool-on-the-stand.md) |
| Design | [TDD-009](../../architecture/tdd/TDD-009-shared-user-pool.md) §4.3–4.4 |
| Repos | keycloak-cluster |
| Size | M |

## What

1. A Keycloak client per app (`backend-symfony`, `backend-symfony8`, `backend-laravel`, `backend-yii3`), with the
   same service-account roles as `backend`. Each app's compose environment names its own client, so Keycloak
   records which app made each change (`auth_client_id` of the admin event).
2. Every app a destination of the realm `demo`. The four apps receive every change.
3. `keycloak:pool create|update|delete <name>` in each app, with the name matching `^pool-[a-z0-9-]{1,32}$`.
4. `make pool` sets it all up; `make pool-check` checks it.

## Done when

- A user created by one app, changed by another and deleted by a third reaches the local copy of all four apps,
  and Keycloak names the app that made each change (`make pool-check`).
- The apps' suites, the JWT policy checks and the events suites still pass with the apps' own clients.

## As built (2026-12-31)

- Clients:
  - `scripts/bootstrap-app-clients.sh` runs `bootstrap-keycloak.sh` once per app, and `make bootstrap` runs it.
  - Compose defaults `KEYCLOAK_<APP>_CLIENT_ID` and `_SECRET` to the local demo values in `.env.example`, so a
    stand whose `.env` predates this task still works.
  - `backend` stays: the mapper flows, the client e2e and the Python checks use it.
- Destinations:
  - `scripts/bootstrap-destinations.py` adds three page destinations: symfony8, laravel and yii3.
  - The Symfony app keeps the realm's tab, the destination `default`. The events suites switch the tab between
    http, SQS and Pub/Sub, and the tests of 0.2 rely on it. So there are four destinations: the tab plus three page
    destinations.
  - All four use the stand's one webhook secret, as the four apps already did.
- `make pool` is a target of its own rather than part of `make events-up`. Most runs of the stand start only the
  Symfony app, and a destination to a stopped app would retry and die, logging an ERROR each time.
- `scripts/test-events-flow.py` checks one path of delivery at a time. It turns the page destinations off while
  it runs, and back on afterwards if they were on.
- `keycloak:pool` uses each app's Keycloak HTTP client, the one its bridge is built on, as the apps' events flows
  do. It does not use the bridge's `createUser` with a local user: the playground has no local users to keep, and
  the apps' copies come from the events. The author is still the app's own client.
- Names (asked by the owner on 2026-12-31): `first.last`, then up to 3 digits (`^[a-z]{2,20}\.[a-z]{2,20}[0-9]{0,3}$`),
  not `pool-*`. The user gets the e-mail `first.last@example.com` and the names First and Last; an update gives
  another last name from a fixed list. Update and delete touch a user only if its e-mail is the one the pool
  gives, so the stand's other users stay safe.
- The stand's Keycloak runs with the feature `declarative-ui` (`KC_FEATURES`), so the page *Event destinations*
  shows in the admin console.
- The schema of 0.3 needed two stand tests to change:
  - `test-events.py` finds a row by `event_id`;
  - `test-events-fitness.py` inserts `event_id` and `destination_id`.
- Checks on 2026-12-31, on the stand with 0.3.0:
  - `make pool-check`: create by Laravel, update by Yii3, delete by Symfony 8. Every copy followed in 0.3–1.8 s,
    and the admin events named `backend-laravel`, `backend-yii3` and `backend-symfony8`.
  - All passed:
    - `make suite`, `suite-sf8`, `suite-laravel` and `suite-yii3`;
    - `jwt-policy` and `legacy-hash`;
    - `events-e2e`;
    - `test-events-flow.py` for symfony, laravel and yii3;
    - `console-check`, `console-test` and `lint`.
