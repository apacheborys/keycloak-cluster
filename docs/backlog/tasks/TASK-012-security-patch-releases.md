# TASK-012. Security patch releases 0.1.1 / 0.1.2

| | |
|---|---|
| Status | Done 2026-12-24 — client 0.1.1 (branch `0.1`, from tag 0.1.0), bundle 0.1.2 (requires client ^0.1.1; bundle#12 merged to main). Not on Packagist: consumers install from GitHub VCS |
| Epic | [EPIC-002](../epics/EPIC-002-identifier-attribute-must-be-tamper-proof.md) |
| Repo | keycloak-php-client, symfony-keycloak-bundle |
| Depends on | TASK-011 |
| Implements | ADR 0007; ADR 0005 (semver: security fix is a patch for `^0.1` users) |
| Size | S |

## What

- Client: branch `0.1` from tag `0.1.0`, cherry-pick TASK-011, tag `0.1.1`.
- Bundle: if it needs no change, release notes only; otherwise branch from `0.1.1`, tag `0.1.2`
  requiring client `^0.1.1`.
- Release notes: neutral until the advisory is public ("Security: restrict identifier attribute
  permissions; run bootstrap after upgrading"), full text added in TASK-013.

## Acceptance criteria

- `composer update` on a `^0.1` consumer installs the fix; bootstrap repairs an affected realm.

## Notes

Tags, releases and advisories are outward-facing: only after the owner confirms.
