# TDD-008. The stand console: the stand's processes live, and its commands, in a browser

| | |
|---|---|
| Status | Accepted 2026-12-30 by the owner, with the recommendations of §9 |
| Epic | [EPIC-011](../../backlog/epics/EPIC-011-stand-console.md) (milestone M9) |
| Decision | [ADR 0017](../adr/0017-stand-console-of-our-own.md) (Accepted: a console of our own, on the stand's own data) |
| Builds on | [TDD-004](TDD-004-event-delivery-extension.md) (the outbox and the apps' received events), [TDD-007](TDD-007-catch-up-on-a-schedule.md) (the status command) |
| Repos | `keycloak-cluster` only |
| Author / date | Claude, 2026-12-30 |

## 1. Problem

The stand proves every flow, but only as text: OK lines from the checks, and one app's local copies at a time.
Nobody can watch a change in Keycloak travel to the four apps, see that a repeat was dropped, or see what waits in
the outbox. Each command needs a terminal and the right `docker compose exec` line.

## 2. Goals and non-goals

Goals:
1. One page in a browser, live: the stand's services and their state, and each Keycloak change about a user, with
   its path to every app's copy and the time it took.
2. From the same page, the stand's existing commands from a fixed list, with their output.
3. No change to the libraries or to the apps' code.

Non-goals:
- A product or a release: it is the stand's tool.
- Logs, metrics or traces in general (ADR 0017, options B and C).
- Commands that recreate the stand (`make demo`, `make events-up`): they would stop the console itself. They stay
  in the terminal.
- Access from another machine, or for more than one person.

## 3. Current state (spike TASK-083, 2026-12-30)

| Source | Where | What it says |
|---|---|---|
| `admin_event_entity`, `event_entity` | database `keycloak` | a change in Keycloak: admin events (id, time, operation, resource type and path), and user events (a user's own change, logins) |
| `evd_outbox` | database `keycloak` | per row: id, type, status, attempts, next attempt, last error. A delivered row is deleted, so only late and dead rows stay |
| `keycloak_received_events` | each app's database (`symfony`, `symfony8`, `laravel`, `yii3`) | event id, type, user, `received_count` (above 1: a repeat that was dropped) |
| `keycloak_user_copies` | each app's database | the copy: `source` (the event type or `reconcile` that wrote it last), `deleted`, `updated_at` |
| Docker Engine API | `/var/run/docker.sock` | the containers, their state and health |

The admin event id is the apps' `event_id`, so one key joins the chain.

## 4. Target design

### 4.1 The service

- `console/` in this repository: a Python 3.13 service, image `python:3.13-alpine` like `events-receiver`.
- One dependency, `psycopg[binary]`, pinned with hashes (`pip install --require-hashes`). The HTTP server,
  Server-Sent Events and the Docker client (HTTP over the Unix socket) use the standard library.
- Compose service `stand-console`, profile `console`, port `127.0.0.1:8095`. `make console` starts it, and
  `make console-check` runs its check (§5).
- No build step for the page: one HTML file, plain JavaScript and SVG, served by the service.

### 4.2 Reading

A poller reads every second, with a read-only role:
- the admin events about users (resource types `USER`, `REALM_ROLE_MAPPING`, `GROUP_MEMBERSHIP`) of the demo realm,
  newer than the last one read. It never reads `representation`: that column can hold user data;
- the user events of the demo realm (a user changing their own profile or password, and logins), newer than the
  last one read: id, type, user, time. keycloak-event-delivery sends the user's own changes too, so their chain
  starts here. It never reads `details_json`;
- the outbox: counts by status, and the non-delivered rows (id, type, status, attempts, last error). Never
  `payload`;
- for each app that runs: the received events and the copies newer than the last read.

It joins them by event id into one record per event: Keycloak's time, the outbox state while the row exists, and
for each app the receipt (with the count) and the copy write (with its source and time). The state stays in memory,
the last 500 events. A restart starts empty and reads the last 15 minutes again.

Docker: every 2 seconds, the stand's containers (label `com.docker.compose.project`): name, state, health.

The read-only role, `stand_console`, gets `SELECT` on these tables only. `make console` applies it with an
idempotent SQL script as the database owner before it starts the service. The `postgres-init` scripts are not
enough: they run only on an empty volume, and the tables are created later, by Keycloak and by the apps'
migrations. Its password is a stand value in `.env` and `.env.example`, as the other database passwords are.

### 4.3 Showing

`GET /` serves the page. `GET /events` is a Server-Sent Events stream: a snapshot first, then each change.
- **Diagram:** the two Keycloak nodes, nginx, the outbox, the three transports (webhook, SQS, Pub/Sub), the four
  apps and their copies. Each service shows its container state. An event lights the path it took.
- **Timeline:** one row per event: time, type, user, then for each app a cell: received (×N for repeats), copy
  written (by which source), the delay since Keycloak. A late or dead outbox row shows in red with its error.
- **Search:** by user id or username: that user's events and their current copy in each app.

### 4.4 Commands

`POST /commands/{id}` starts one command from a fixed list in the code; the page shows its output as it comes
(also over SSE). The list (first version):

| Id | Runs, in each app's container |
|---|---|
| `flow-webhook` | the app's `keycloak:events:flow --via=webhook`: changes a user in Keycloak and waits for the copy |
| `catch-up` | `keycloak:events:catch-up` |
| `reconcile` | `keycloak:events:reconcile` |
| `status` | `keycloak:events:status` |
| `copies` | `keycloak:events:copies` |

- The app is a path parameter checked against the four names. Nothing else comes from the request.
- One command per app at a time; a second gets 409.
- The command runs through the Docker API (`exec` in the app's container), as `docker compose exec` does. Output
  is capped at 1 MiB, and the run at 5 minutes.

The other `--via` paths switch push delivery off and on (`scripts/test-events-flow.py`) and stay with the
checks.

### 4.5 Security

The Docker socket is root on the host, so:
- the port is bound to `127.0.0.1`, and the service is opt-in (profile `console`);
- requests whose `Host` is not `localhost:8095` or `127.0.0.1:8095` get 421, against DNS rebinding;
- `POST` needs the same-origin `Origin` header and a token the page receives at load (per start of the service),
  so another site in the same browser cannot start a command;
- commands come only from the list in §4.4;
- the page shows no secret: no payload, no representation, no credential, no environment.

Without commands the service would need only read access to Docker. That is §9 Q1.

## 5. Test plan (test pyramid)

- Unit (`unittest`, as the stand's scripts): the join of the sources into events, the command list and its checks,
  the `Host`, `Origin` and token checks.
- Stand check, `make console-check` (`scripts/test-console.py`): starts the console, runs `flow-webhook` for the
  Symfony app through its API, and reads the SSE stream until the flow's events show a receipt and a copy write in
  every running app. It also checks a forbidden `Host`, a missing token, and an unknown command id.
- `make lint` covers `console/` (ruff).

## 6. Fitness functions

- `make console-check` fails when a table or column the console reads changes, so the console cannot drift from
  the stand silently.
- The command list stays in one place in the code, and the check proves that an id outside it is refused.

## 7. Rollout

| Task | What |
|---|---|
| TASK-084 | The service, reading and showing (§4.1–4.3), the role, `make console`, the check without commands |
| TASK-085 | Commands (§4.4) with the security of §4.5, and their part of the check |

Later, on demand (not in M9): logins, and for EPIC-006 the users whose password still uses an imported hash; the
scheduled runs' status per app.

## 8. Risks

| Risk | Mitigation |
|---|---|
| The console reads tables owned by Keycloak and by the extension; an upgrade renames them | §6: the check fails; the console is the stand's tool, so it changes with the stand |
| The Docker socket gives root on the host | §4.5; §9 Q1 offers a first version without commands |
| Polling every second loads the database | One indexed query per table per second, on a local stand |
| A delivered outbox row is gone before a poll | By design: the outbox shows what is late. The chain still shows the event from Keycloak to the copy |

## 9. Decisions (the owner, 2026-12-30: the recommendations below)

1. Commands in the first version (TASK-085 with TASK-084), or read-only first? Recommended: both in M9, as the owner
   asked, with §4.5.
2. Port 8095. Recommended: yes (8090 is `events-receiver`, 8085 Pub/Sub).
3. Which apps: all four, each shown when its container runs. Recommended: yes.

## 10. Review (five roles, 2026-12-30)

- **Prototyper.** The spike read the tables directly. The design keeps that: no instrumentation, no change to the
  apps.
- **Builder.** One dependency; the join is pure code with unit tests; the check proves the chain end to end.
- **Sweeper.** No framework for the page or the server: the standard library and one HTML file. No log pipeline.
- **Grower.** The page answers what a person watching a migration asks: did my change arrive in every app, by
  which path, how fast, and what is stuck. The later view of imported hashes serves EPIC-006.
- **Maintainer.** Read-only role, no secrets on the page, localhost only, a fixed command list, and checks against
  cross-site requests. The check fails when the stand's tables change. Found here: a user's own change is a user
  event, not an admin event, so the poller reads both, and skips `details_json` as it skips `representation`.

## 11. As built (TASK-084 and TASK-085, 2026-12-30)

Where the build differs from §4, or adds to it:
1. **The push target.** The realm pushes to one app (`make events-up` points it at the Symfony app). The console reads
   the realm's delivery settings (transport, target, enabled) through a view, `stand_console.delivery`, that the
   grants script creates. The view leaves out `http.secret`, which sits in the same table. The diagram marks the
   target, and the event flow runs only in that app: the server refuses it elsewhere with 409, because the flow
   would wait for a copy that push never writes there.
2. **Never read, enforced.** The role has `SELECT` only on the columns the console reads, so `representation`,
   `details_json`, `payload` and `component_config` are refused by PostgreSQL itself. `make console-check` proves it.
3. **Commands.** `POST /commands/{app}/{command}`. The page receives the token in a `<meta>` tag of `GET /` (the
   page's policy allows no inline script). The server checks `Host`, then `Origin`, then the token.
4. **The time limit is on silence.** Docker's API cannot stop an `exec`, so after 5 minutes without output the
   console stops reading and says that the command may still run in its container. Output is cut at 1 MiB; the
   last 64 KiB of each app's last run are kept for a page opened later.
5. **What the data cannot say:**
   - the time of receipt is when the console saw it (one poll, about a second);
   - a copy keeps only its last write, with whole seconds, so two writes inside one poll show as one. A write is
     put on the user's newest received event of the same type; a reconcile write shows as a copy change only;
   - a delivered outbox row is deleted at once, so the outbox shows only what waits or is dead;
   - which transport carried an event is not stored, so the diagram does not split delivery by transport.
6. **Search on the server.** The first poll reads every copy, so that the search finds older users. The Symfony app
   alone keeps about 1,900. The page asks `GET /users?q=` and gets the newest matches first, instead of receiving
   every copy in its snapshot.
7. **Tests.** 32 unit tests (`make console-test`). `make console-check` checks the refusals of the role, `Host`,
   `Origin`, token, unknown and misplaced commands, then runs the status command and the event flow through the
   console and waits for the whole chain on its stream. It is green on the stand with all four apps running.

