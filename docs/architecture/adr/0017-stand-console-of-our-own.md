# 0017. A stand console of our own, on the stand's own data

## Status

Accepted by the owner on 2026-12-30, option A (proposed the same day, after the TASK-083 spike). The owner asked for the console and chose Python on 2026-12-30.
The design is [TDD-008](../tdd/TDD-008-stand-console.md) (Accepted).

## Context

- The owner wants to see the stand's processes live, in a browser, and to start the stand's existing commands from
  the same page (roadmap Step 8, [EPIC-011](../../backlog/epics/EPIC-011-stand-console.md)).
- What the stand shows today is text:
  - each check prints OK lines;
  - `keycloak:events:copies` prints one app's local copies;
  - the containers' logs say little. The Symfony dev server logs one HTTP line per request (`POST
    /keycloak/events 200`), Keycloak logs no delivery, and `events-receiver` logs nothing.
- The spike (TASK-083, 2026-12-30) ran `make events-flow` and read what the stand keeps. Its findings:
  - The domain flow is already in PostgreSQL, readable without changing any app:
    - `admin_event_entity` and `event_entity` (database `keycloak`): the change in Keycloak, with its time;
    - `evd_outbox` (database `keycloak`): what waits for delivery, retries, or is dead. A delivered row is deleted
      at once, so the outbox shows only what is late;
    - `keycloak_received_events` (each app's database): the event received, and how many times
      (`received_count`, so a repeat shows);
    - `keycloak_user_copies` (each app's database): the copy, with `source` (the path that last wrote it: the
      event type, or `reconcile`) and `updated_at`.
  - The id of the admin event in Keycloak is the `event_id` the apps store, so one key joins the chain from
    Keycloak to every app's copy, and the delay can be measured.
  - The four apps (Symfony, Symfony 8, Laravel, Yii3) keep the same three tables.
  - Keycloak 26.8 ships its OpenTelemetry feature (in its start-up log), so traces are a later option.
- What can be adopted:

| Option | What it gives | What it lacks |
|---|---|---|
| A. A small service of our own (Python) | the chain Keycloak → outbox → app → copy for each event, the stand's containers, and buttons for an allow-list of commands, on one page | it is code to keep: about a few hundred lines and one page |
| B. Dozzle, or Grafana with Loki | the containers' logs, live, in a browser; dashboards | the logs do not hold the chain (above); no buttons; 2–3 more services |
| C. OpenTelemetry with Jaeger | traces across services; Keycloak can export its own | each PHP app needs instrumenting, which the libraries should not carry; a tool for debugging requests, not for showing a migration; no buttons |
| D. Rundeck, Portainer or Node-RED | start commands from a web page | the picture is still to build; Rundeck and Portainer are large; Node-RED keeps its flows as JSON outside the repository's lint |

## Decision

**Option A.** A service `stand-console` on the stand, in Python, opt-in (compose profile `console`). It:
1. reads the tables above with a read-only database role, and the containers' state from Docker;
2. shows them on one page, live: a diagram of the stand, a timeline of events with their path through each app,
   and a search by user;
3. runs only commands from a fixed list (each app's `keycloak:events:*` and its demo flows), with no free input.

Options B and C stay possible next to it: nothing in A rules them out. C is the one to revisit if the stand ever
needs to show request timings inside Keycloak.

## Consequences

- No change to the libraries or to the apps' code. The console depends on the stand's table names. A check on
  the stand (TDD-008 §5) fails when one of them changes.
- The console needs the Docker socket to start commands, and that socket is root on the host. TDD-008 §4.5
  bounds it: localhost only, opt-in, a fixed list of commands, and checks against cross-site requests. Without
  buttons it would need only read access, and the owner may choose that for the first version (TDD-008 §9 Q1).
- One more Python component, with the stand's existing tools: `ruff` in `make lint`, Python 3.13 as the
  `events-receiver` image uses, and dependencies pinned with hashes.
- It is the stand's own tool, not a product: it is not released, and nothing outside the stand depends on it.
