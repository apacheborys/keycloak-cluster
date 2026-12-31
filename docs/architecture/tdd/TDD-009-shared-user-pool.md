# TDD-009. One pool of users, many apps: destinations per realm, a client per app, and the playground

| | |
|---|---|
| Status | Accepted 2026-12-31 by the owner, with the recommendations of §9 |
| Epic | [EPIC-012](../../backlog/epics/EPIC-012-shared-user-pool-on-the-stand.md) (milestone M10) |
| Decision | [ADR 0018](../adr/0018-several-event-destinations-per-realm.md) (Accepted: an outbox row per destination) |
| Builds on | [TDD-004](TDD-004-event-delivery-extension.md) (the extension), [TDD-008](TDD-008-stand-console.md) (the console) |
| Repos | `keycloak-event-delivery` (0.3.0), `keycloak-cluster` |
| Author / date | Claude, 2026-12-31 |

## 1. Problem

The owner, 2026-12-31: the stand must show the pool of users that all apps share. One app creates a user and every
other app is told; another app changes the same user, again with notifications; the same for a deletion. Today the
realm pushes to one app, all apps write to Keycloak as the same client, and the console can only watch.

## 2. Goals and non-goals

Goals:
1. A realm delivers every event to several destinations, each on its own (ADR 0018).
2. Upgrading from 0.2 keeps a realm's delivery working without being set up again.
3. On the stand, each change names the app that made it.
4. From the console, anyone makes a change through any app and watches it reach all of them.

Non-goals: filters per destination; delivering events recorded before a destination was added (its app catches up,
TDD-007); bulk migration (EPIC-006).

## 3. Current state (spike TASK-087, 2026-12-31)

- Settings: one `UiTabProvider` component per realm, `Event delivery`; a second one is refused on validation.
- Outbox `EVD_OUTBOX`: `ID` (the event id, primary key), realm, user, type, payload, status, attempts, next attempt,
  lease, last error, created. Order, bound and circuit breaker per realm.
- A list of `UiPageProvider` components per realm works on 26.0.5 and 26.8.4, with validation, masked secrets and an
  admin console page.
- Admin events record their client; the four stand apps share `backend`.

## 4. Target design

### 4.1 The extension: destinations

- A new provider `Event destinations` (`UiPageProvider`): each component is one destination, with the settings, in
  this order: `name` (shown first in the list; unique in the realm), `enabled`, `transport`, and the chosen
  transport's settings as in 0.2 (`http.url`, `http.secret`, `aws-sqs.*`, `gcp-pubsub.*`). Validation as in 0.2, plus
  a unique name.
- **The settings of 0.2** (§9 Q1, as the owner chose): the extension reads the realm's old `Event delivery`
  component as one more destination, named `default`, and never writes to it. The tab stays, so the operator can
  still change it, and the page says that it can be moved. Nothing changes in a realm at start-up, on any node.
  The tab is removed in a later version, announced in the CHANGELOG.
- A destination is identified by its component id. Deleting it stops its delivery: the factory's `preRemove` deletes
  its rows, and the dispatcher drops any row whose destination no longer exists.

### 4.2 The extension: outbox rows per destination

- Changeset `evd-outbox-4` (released ones are never edited):
  - adds `DESTINATION_ID VARCHAR(36)` (the component id; the 0.2 tab's id for `default`) and `EVENT_ID VARCHAR(36)`;
  - fills both for existing rows (`EVENT_ID = ID`, `DESTINATION_ID` = the realm's tab component), so rows waiting at
    the upgrade are still delivered. A row whose realm has no tab any more keeps `DESTINATION_ID` empty; the
    dispatcher marks such a row dead with "no destination". (0.2 leaves the rows of a realm without settings waiting,
    for the settings to come back; an empty destination can never come back, so waiting would keep it forever);
  - replaces the indexes with ones that lead with the destination.
- Recording writes one row per enabled destination, in one insert transaction after the change commits (ADR 0013);
  a row's `ID` becomes a new UUID. The payload is the same in each row; the envelope id stays the event id.
- The N inserts share one transaction and its short timeout. If it fails, no destination gets the event and the
  failure is logged and counted, as in 0.2; the apps' catch-up (TDD-007) closes the gap.
- What a transport receives as the message id stays the event id (`EVENT_ID`): the http transport sends it with the
  request, and aws-sqs uses it as the deduplication id. Within one destination's batch the event ids are unique,
  so the dispatcher keys the transport's answers by them, as in 0.2.
- The dispatcher: due rows, per-user order, backoff, the dead state, the pending bound and the circuit breaker become
  per (realm, destination). A destination reads its settings at send time, as in 0.2.
- Metrics and log lines add a `destination` tag (its name, never its settings).

### 4.3 The stand: a client per app, four destinations

- `scripts/bootstrap-keycloak.sh` runs once per app with `backend-symfony`, `backend-symfony8`, `backend-laravel`
  and `backend-yii3`, each with the same service-account roles as `backend` (ADR 0009). Each app's compose
  environment names its own client; the secrets go to `.env` (local demo values, in `.env.example`). Token audience
  is a separate setting (`KEYCLOAK_BRIDGE_AUDIENCE`) and does not change.
- `make events-up` creates four http destinations in the realm `demo`, one per app's webhook route, each with its
  own secret.

### 4.4 The stand: the pool commands

Each app gets one command, `keycloak:pool`, through its own bridge (the real path an app takes):
- `create <name>`: creates a local user and calls the bridge's `createUser`, with a demo password;
- `update <name>`: changes the first name through `updateUser`;
- `delete <name>`: deletes through `deleteUser` and removes the local user.

`<name>` must match `^pool-[a-z0-9-]{1,32}$`, so the commands touch only users made for the playground.

### 4.5 The console

- **Author:** reads `auth_client_id` of each admin event (a new column grant) and shows the app whose client it is;
  any other client shows as itself (`admin-cli` is "an admin").
- **Delivery per destination:** reads the destinations through the view `stand_console.delivery`, extended to every
  destination (still without secrets). The diagram draws one delivery line per destination; the outbox counts per
  destination.
- **Playground panel:** an app, an action and a name. The name is filled in with `pool-` and a random suffix, so a
  first try needs no typing; update and delete offer the playground users that exist. The server builds the argument list itself, checks the name
  against the same pattern, and runs `keycloak:pool` as a fixed command (TDD-008 §4.4, the same `Host`, `Origin`
  and token checks). The timeline then shows the change with its author and each app's receipt and copy;
  the author's own receipt is marked as its own change.
- `make console-check` adds: a create through Laravel, an update through Yii3, a delete through Symfony 8, each
  received by all four apps and written to each copy.

## 5. Test plan (test pyramid)

- Extension, unit: one row per enabled destination; none for a disabled one; per-destination order, bound and
  breaker; the `default` destination from a 0.2 tab; validation of a duplicate name.
- Extension, integration (Testcontainers, 26.0 and 26.8): four destinations, one returning 500: the other three
  deliver at once, the failing one retries and dies on its own; an upgrade from a 0.2 database with waiting rows
  delivers them.
- Stand: `make events-flow` (all transports) unchanged; `make console-check` as in §4.5; the four apps' suites.

## 6. Fitness functions

- A destination down never delays another (integration test, §5).
- A 0.2 realm delivers after the upgrade without setup (integration test, §5).
- No secret of a destination in a metric, a log line, the console or the view (unit test and `console-check`).

## 7. Rollout

1. Extension 0.3.0: local CI on 26.0.5 and 26.8.4, release with checksums; the stand pins it.
2. Stand: clients per app, four destinations, the pool commands; then the console.
3. The way back to 0.2: stop Keycloak, wait until `EVD_OUTBOX` has no waiting rows (or accept losing them; apps
   catch up), put back the 0.2 jar. The added columns stay and 0.2 ignores them, except that 0.2 would read a
   random row id as the event id: so the outbox must be empty first. The CHANGELOG says so.

## 8. Risks

- Recording cost × N destinations: bounded by the insert timeout; a migration (EPIC-006) runs at a controlled pace.
- Each app also receives its own changes: no-op writes; the console shows them as such.
- `UiPageProvider` depends on the `declarative-ui` feature in the admin console, as the 0.2 tab does; the Admin REST
  API works without it.

## 9. Decisions (the owner, 2026-12-31: the recommendations below)

- **Q1. The settings of 0.2.** (a) read the old tab as the destination `default`, write nothing (recommended:
  nothing changes at start-up, and it can be undone); (b) move the tab's settings into a destination once, at
  start-up (cleaner afterwards, but a write to every realm on boot, on every node); (c) ask operators to set up
  destinations again (simplest code, breaks every 0.2 realm on upgrade).
- **Q2. The playground's command, `keycloak:pool`**, in each stand app only; not in the libraries
  (recommended: it is a demo, and the libraries already have `createUser`, `updateUser` and `deleteUser`).
- **Q3. Order:** extension first (release 0.3.0), then the stand and the console in one PR (recommended).

## 10. As built

- §5, extension integration tests: not written as Testcontainers tests. The upgrade from 0.2 and the
  four-destination case, with one target down, were run on the stand (PostgreSQL, 26.8.4); TASK-088 records the
  results. TASK-089 makes the four-destination case a stand script. The changeSet is untested on databases other
  than PostgreSQL.
- §4.1: destination names are unique by exact comparison. A case-insensitive check would need case mapping of
  input, which SpotBugs refuses.
- §4.3:
  - There are four destinations: the realm's tab for the Symfony app (`default`, switched between transports by
    the events suites) and three page destinations. TDD-009 planned four page destinations.
  - They share the stand's one webhook secret, not one secret each.
  - `make pool` creates them, not `make events-up`.
  - TASK-089 gives the reasons.
- §4.4: `keycloak:pool` calls each app's Keycloak HTTP client, not the bridge's `createUser` with a local user. The
  playground keeps no local users, and the apps' copies come from the events.
- §4.4, §4.5: names are `first.last` (up to 3 digits may follow), not `pool-*`, at the owner's request. The
  e-mail `first.last@example.com`, which the pool gives, marks the pool's users: update and delete touch no other.

