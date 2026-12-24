# TASK-001. Approve ADR 0002–0006

| | |
|---|---|
| Status | Done (2026-12-24, all ADRs accepted as written) |
| Epic | EPIC-001 |
| Repo | keycloak-cluster |
| Depends on | — |
| Implements | ADR 0001 (approval rule) |
| Size | S |

## What

The project owner reviews ADR 0002 (retroactive), 0003, 0004, 0005, 0006 and TDD-001 and sets each ADR to
`Accepted` (or requests changes). These ADRs change a published library contract and span
several repos, so the implementer does not self-approve them (ADR 0001, FoSA ch. 19).

## Acceptance criteria

- Each ADR has status `Accepted` and "Approved by / date" filled, or open comments recorded in it.
- `docs/architecture/README.md` index shows the new statuses.
- TDD-001 status changes to "Approved".

## Tests

None (decision gate).

## Notes

If an ADR changes, update TDD-001 and the affected tasks before TASK-002 starts.
