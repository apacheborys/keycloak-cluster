# TASK-090. Console: the author of each change, delivery per destination, the playground

| | |
|---|---|
| Status | Done 2026-12-31 (stand PR, with TASK-089) |
| Epic | [EPIC-012](../epics/EPIC-012-shared-user-pool-on-the-stand.md) |
| Design | [TDD-009](../../architecture/tdd/TDD-009-shared-user-pool.md) §4.5, [TDD-008](../../architecture/tdd/TDD-008-stand-console.md) §4.4 |
| Repos | keycloak-cluster |
| Size | M |

## What

1. **Author.** Each admin change shows the app whose client made it, or the client itself (`admin-cli` is "an
   admin"). The author's own receipt is marked "its own change".
2. **Delivery per destination.**
   - A table of the realm's destinations: name, transport, target, waiting and dead rows.
   - The outbox column of an event lists each destination whose row is still there.
   - The diagram draws a delivery line to every app a destination reaches.
3. **Playground.** Pick an app, an action and a name. The name is filled in with `pool-` and a random suffix, and
   update and delete offer the pool users the events show. The console runs `keycloak:pool` in that app.

## Done when

- `make console-check`, with `make pool`, runs the playground through the console: a create by Laravel, an update
  by Yii3 and a delete by Symfony 8. Each is received and copied by all four apps, names its author, and marks only
  the author's receipt as its own.
- A name that is not a pool name is refused.

## As built (2026-12-31)

- Grants (`console/grants.sql`):
  - new columns `admin_event_entity.auth_client_id`, `evd_outbox.event_id` and `destination_id`, and
    `client (id, client_id)`;
  - the view `stand_console.delivery` lists every destination, the tab as `default`, still without `http.secret`.
    It is dropped and created again, since its columns changed.
- `CONSOLE_CLIENTS` (compose) maps each app's client to the app.
- Commands:
  - the playground's commands are `pool-create`, `pool-update` and `pool-delete` in the fixed list, at
    `POST /commands/<app>/<command>/<name>`;
  - the server builds the argument list itself and checks the name against `^[a-z]{2,20}\.[a-z]{2,20}[0-9]{0,3}$`
    (`fullmatch`, so a trailing newline is refused too). The Host, Origin and token checks of TDD-008 §4.4 apply;
  - the event flow now runs in any app that an enabled http destination reaches, not only in the tab's.
- The page shows each app's receipt time as the console saw it. The console reads the apps once a second, so the
  receipts of one change often show the same time. It is not each app's own time.
- Checks on 2026-12-31:
  - `make console-test`: 38 tests, with new ones for the name check, the playground run, the per-destination outbox
    state and the author;
  - `make console-check`: all steps passed, the playground included;
  - `make lint` passed;
  - the page was seen in the browser: the By column, the destinations table, a playground create from the
    Symfony app reaching all four apps, and the run's output.
