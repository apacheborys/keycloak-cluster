# EPIC-012. One pool of users, many apps: every change reaches every app, and the stand shows it

| | |
|---|---|
| Status | Done — closed by the owner 2026-12-31 (milestone M10); criteria checked in the post-M10 audit (roadmap review log, 2026-12-31); TASK-088 to TASK-090 done (event-delivery #11, stand #95). Opened by the owner 2026-12-31; spike [TASK-087](../tasks/TASK-087-shared-pool-spike.md) done; [ADR 0018](../../architecture/adr/0018-several-event-destinations-per-realm.md) and [TDD-009](../../architecture/tdd/TDD-009-shared-user-pool.md) accepted 2026-12-31 |
| Roadmap | Step 9 / milestone M10 |
| Decision | [ADR 0018](../../architecture/adr/0018-several-event-destinations-per-realm.md) (Accepted) |
| Design | [TDD-009](../../architecture/tdd/TDD-009-shared-user-pool.md) (Accepted) |
| Repos | keycloak-event-delivery → keycloak-cluster |

## Goal

Several apps share one pool of users in Keycloak. When one app creates, changes or deletes a user, every other app
is told, each on its own, and the stand shows it: who made the change, and when each app received it and updated
its copy. From the stand console anyone can make such a change through any app and watch it spread.

Business value: this is how the toolkit is used in production: many services on one realm. Today the realm pushes
to one destination, so the stand cannot show it, and a second service would have to rely on its catch-up.

## Scope

In:
- **The extension:** several destinations per realm, each with its own transport, queue, retries and dead rows
  (ADR 0018); the settings of 0.2 carry over; release 0.3.0.
- **The stand:**
  - every app is a destination of the realm `demo`;
  - every app writes to Keycloak with a client of its own, so a change names its app;
  - each app has commands to create, change and delete a user of the pool.
- **The console:**
  - the author of each change;
  - one delivery per destination on the diagram and the timeline;
  - a playground: pick an app, create, change or delete a user through it, and watch the change reach the others.

Out:
- the bulk migration (EPIC-006, milestone M11);
- filters per destination (which event types an app wants): later, if asked;
- destinations in another realm.

## Acceptance criteria

1. A realm with four destinations delivers every event to each of them; one destination down does not delay the
   others, and its rows retry and die on their own.
2. A realm configured with 0.2 delivers as before after the upgrade to 0.3, without being set up again.
3. On the stand, a user created through one app is received by the three others and by itself, and each copy is
   written; the same for a change through a second app and a deletion through a third.
4. The console names the app that made each change, and shows each destination's delivery.
5. The playground's commands run only from the fixed list, with arguments checked on the server.

## Tasks

| Task | What | Status |
|---|---|---|
| [TASK-087](../tasks/TASK-087-shared-pool-spike.md) | Spike: several destinations per realm; who made a change | Done |
| [TASK-088](../tasks/TASK-088-event-destinations.md) | Extension: destinations, an outbox row per destination, the settings of 0.2 carried over; release 0.3.0 (TDD-009 §4.1–4.2) | Done 2026-12-31: event-delivery PR #11, release v0.3.0 |
| [TASK-089](../tasks/TASK-089-pool-on-the-stand.md) | Stand: four destinations, a client per app, the pool commands in each app (TDD-009 §4.3–4.4) | Done 2026-12-31 (stand PR with TASK-090) |
| [TASK-090](../tasks/TASK-090-console-pool.md) | Console: author, delivery per destination, the playground (TDD-009 §4.5) | Done 2026-12-31 (stand PR with TASK-089) |
