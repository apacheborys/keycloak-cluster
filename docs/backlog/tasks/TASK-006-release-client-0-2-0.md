# TASK-006. Release client 0.2.0

| | |
|---|---|
| Status | In review — keycloak-php-client#33 (CHANGELOG + README); tag and release wait for the owner's go |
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

- CHANGELOG "Upgrading from 0.1" names both symptoms of the 0.1 rule (TDD-001 §8.1): login
  blocked (≤ 0.1.0 permissions) and admin create/update failing with `error-user-attribute-required`.

- Full `composer check` green; e2e run against the stand green, output in the PR.
- Tag `0.2.0` exists on `main`; release notes match the CHANGELOG.

## Tests

Pre-release e2e (ADR 0006 manual compliance).

## Notes

Tag and release are outward-facing: done only after the owner confirms.

## Result (2026-12-24)

- `CHANGELOG.md` covers 0.2.0, 0.1.2 and 0.1.1. It lists all BC breaks since 0.1.0, which were found by
  diffing the public API: the DTO namespace move, the interface rename, the `AttributeDto` constructor
  and `getAnnotations()`, and duplicate validators. "Upgrading from 0.1" names both symptoms.
- The `kcadm` + `jq` recipe was verified on a throwaway realm on Keycloak 26.0.5. The realm was deleted.
- Local CI is green on 8.4, 8.5 and 8.6 (503 tests). e2e against the stand: 45/45.
  - The tests must run with `--network container:keycloak-cluster-keycloak-1-1` and
    `KEYCLOAK_E2E_BASE_URL=http://localhost:8080`. Over the compose network the issuer differs
    (4 failures).

## Review (5 roles)

- Builder: every CHANGELOG claim was checked against `git diff 0.1.0 main` or a real Keycloak. The release date
  must be corrected if the tag lands on another day.
- Sweeper: there is no separate UPGRADE file. One place for upgrade notes is enough.
- Grower: upgrading without declaring a requirement keeps a broken realm broken (ADR 0003: the realm owns
  undeclared fields). Step 3 of the upgrade notes says this first. The bundle's 0.2.0 notes (TASK-008)
  must repeat it for bootstrap users.
- Maintainer: the BC breaks are marked, and `^0.1` consumers are not affected. The e2e network quirk is recorded
  above and belongs in `docs/e2e-testing.md` of the client the next time that doc is touched.
- Prototyper: n/a.
