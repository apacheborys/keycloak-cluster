# EPIC-011. The stand console: the stand's processes live, and its commands, in a browser

| | |
|---|---|
| Status | Done — closed by the owner 2026-12-31 (milestone M9); criteria checked in the post-M9 audit (roadmap review log, 2026-12-30). Opened by the owner 2026-12-30; spike [TASK-083](../tasks/TASK-083-stand-console-spike.md) done; [ADR 0017](../../architecture/adr/0017-stand-console-of-our-own.md) and [TDD-008](../../architecture/tdd/TDD-008-stand-console.md) accepted 2026-12-30; TASK-084 and TASK-085 done (#92); post-M9 audit (#93) |
| Roadmap | Step 8 / milestone M9 |
| Decision | [ADR 0017](../../architecture/adr/0017-stand-console-of-our-own.md) (Accepted) |
| Design | [TDD-008](../../architecture/tdd/TDD-008-stand-console.md) (Accepted) |
| Repos | keycloak-cluster |

## Goal

Anyone running the stand opens one page and sees, live, each change made in Keycloak travel to every app's local
copy: by which path, how fast, whether a repeat was dropped, and what waits in the outbox. From the same page they
start the stand's existing commands.

Business value: the stand shows what the libraries do, instead of printing OK lines. It is the demonstration of
the toolkit, and it makes the next migration work (EPIC-006) visible.

## Scope

In:
- the `stand-console` service (Python, opt-in), on the stand's own tables and Docker (ADR 0017);
- the diagram, the timeline of events across the four apps, the search by user (TDD-008 §4.3);
- a fixed list of commands with their output (TDD-008 §4.4), with the security of §4.5;
- `make console`, `make console-check`, lint.

Out:
- logs, metrics, traces in general (ADR 0017, options B and C);
- commands that recreate the stand;
- any change to the libraries or to the apps' code.

## Acceptance criteria (draft)

1. `make console` starts the console; the page shows the stand's services and their state.
2. A change made in Keycloak shows on the page within 3 seconds, and its receipt and copy write in every running
   app as they happen.
3. A repeated delivery shows as a repeat; a dead outbox row shows with its error.
4. The page starts each listed command and shows its output; anything else is refused (`make console-check`).
5. No secret on the page; the port answers only on localhost; another site cannot start a command.

## Tasks

| Task | What | Status |
|---|---|---|
| [TASK-083](../tasks/TASK-083-stand-console-spike.md) | Spike: what the stand keeps, and how to join it | Done |
| [TASK-084](../tasks/TASK-084-stand-console-view.md) | The service, reading and showing (TDD-008 §4.1–4.3) | Done |
| [TASK-085](../tasks/TASK-085-stand-console-commands.md) | Commands and their security (TDD-008 §4.4–4.5) | Done |
