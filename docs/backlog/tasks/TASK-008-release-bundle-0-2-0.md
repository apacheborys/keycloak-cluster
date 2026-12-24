# TASK-008. Release bundle 0.2.0

| | |
|---|---|
| Status | In review — symfony-keycloak-bundle#15; tag and release wait for the owner's go |
| Epic | EPIC-001 |
| Repo | symfony-keycloak-bundle |
| Depends on | TASK-007 |
| Implements | ADR 0005 |
| Size | S |

## What

- Create `CHANGELOG.md` starting with 0.2.0: requires client `^0.2`; identifier attribute no
  longer required by default; `required` semantics unchanged; "Upgrading from 0.1"
  (`required: false` heals a locked realm on the next bootstrap; set `required` explicitly to
  keep the old behavior). Note that `KeycloakBootstrapper`'s constructor lost the
  `KeycloakHttpClientInterface` argument (only relevant for manual wiring), if TASK-007 removed it.
- README: link to the architecture index.
- Merge, tag `0.2.0`, GitHub release.

## Acceptance criteria

- CHANGELOG names the BC breaks (`KeycloakBootstrapper` constructor, `getRequired()` → `getRequirement()`),
  the new default (an attribute created without `required` is optional, `required: false` repairs a realm),
  and that every bootstrapped attribute is admin-editable only (since 0.1.2).

- `composer check` green with client 0.2.0 from the tag (not a path repo).
- Tag and release exist; notes match the CHANGELOG.

## Notes

Tag and release are outward-facing: done only after the owner confirms.

## Result (2026-12-24)

- bundle#15: `CHANGELOG.md` with entries for 0.2.0, 0.1.3 and 0.1.2 (advisory link), and a README link.
  All acceptance criteria for the CHANGELOG are met.
- Local CI is green on 8.4, 8.5 and 8.6, with client 0.2.0 resolved from its tag: 91 tests.

## Review (5 roles, via the skill)

- Builder: every CHANGELOG claim was checked against the code: the constructor, `getRequirement()`, and
  the config tree defaults. No stale "client default required" text is left in the README or docs.
- Grower: users with the implicit identifier mapping had no `property: 'id'` entry to put
  `required: false` on. The upgrade step now shows `- { property: 'id', required: false }`.
- Maintainer: that step relies on an explicit `id` mapping keeping the names `external-user-id` /
  `external_user_id`. Coverage for this was lost when the TASK-007 review removed a test, and it is
  restored now. The bundle has not yet been checked against a real Keycloak; that is TASK-009, by
  plan after this release. The risk is low: the client path is proven by e2e, and the bundle only
  maps config onto the DTO.
- Sweeper: the mapping list in the CHANGELOG repeats the docs table on purpose, for the release notes.
- Prototyper: n/a.
