# Backlog

Delivery tracking for the roadmap. One epic per roadmap step that is being worked on
(flashlight rule: later steps get their epic when work starts).

## Layout

- `epics/EPIC-NNN-<slug>.md` — goal, scope, acceptance criteria, task table, review result.
- `tasks/TASK-NNN-<slug>.md` — one deliverable, usually one PR in one repo.

## Statuses

`Todo` → `In progress` → `In review` → `Done`; `Blocked (<reason>)`; `Dropped (<reason>)`.
Update the status line in the task file and in the epic's task table together.

## Task template

```markdown
# TASK-NNN. <Imperative title>

| | |
|---|---|
| Status | Todo |
| Epic | EPIC-NNN |
| Repo | <repo> |
| Depends on | TASK-… |
| Implements | ADR …, TDD-… §… |
| Size | S (≤ 2h) / M (≤ 1 day) / L (> 1 day: split it) |

## What
## Acceptance criteria
## Tests
## Notes
```

## Definition of Done (every task)

- Acceptance criteria met; tests from the TDD test plan written and green.
- In the touched repo: `composer check` green (`cs:check` = PHP CS Fixer + PHP_CodeSniffer, `phpstan`, `rector --dry-run`,
  `phpunit`); line coverage not below the floor (`composer test:coverage`); mutation score not below the floor
  (`composer test:mutation`); dependencies clean (`composer deps:check`). In the stand: `make lint`
  (run in the PHP image, see `CLAUDE.md`). In the Java extension: `./mvnw verify` (tests plus the gates: Spotless, SpotBugs, JaCoCo floor, enforcer) on the oldest and latest
  supported Keycloak (`make test REPO=standalone-keycloak-password-hashprovider-extension`).
- Docs touched by the change updated (flashlight rule); no other docs rewritten.
- PR description links the task, ADRs and TDD section; ends with the attribution line.
- Status updated here and in the epic.

## Definition of Done (every epic)

- All tasks Done or Dropped with a reason.
- Referenced ADRs Accepted; TDD status set to Implemented.
- 5-role review run; findings fixed or recorded as deferred in the epic and the roadmap review log.
- Roadmap checkboxes for the step ticked.
