# TASK-006. Release client 0.2.0

| | |
|---|---|
| Status | Todo |
| Epic | EPIC-001 |
| Repo | keycloak-php-client |
| Depends on | TASK-005 |
| Implements | ADR 0005, ADR 0006 (pre-release e2e) |
| Size | S |

## What

- Create `CHANGELOG.md` (Keep a Changelog format) starting with 0.2.0: Changed (identifier
  attribute optional unless declared), Added (`AttributeRequirement`, `AttributeDto::withRequired`),
  "Upgrading from 0.1" (keep required → declare it; locked realm → declare `optional` and run
  ensure once; `kcadm` snippet for realms where the app cannot run).
- README: link to `keycloak-cluster/docs/architecture/README.md` for decisions.
- Merge PR, tag `0.2.0`, GitHub release with the CHANGELOG section.

## Acceptance criteria

- Full `composer check` green; e2e run against the stand green, output in the PR.
- Tag `0.2.0` exists on `main`; release notes match the CHANGELOG.

## Tests

Pre-release e2e (ADR 0006 manual compliance).

## Notes

Tag and release are outward-facing: done only after the owner confirms.
