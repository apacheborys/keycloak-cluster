# TASK-008. Release bundle 0.2.0

| | |
|---|---|
| Status | Todo |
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
