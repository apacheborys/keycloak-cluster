# 0005. Release the change as 0.2.0 with an explicit upgrade path

## Status

Accepted

## Context

ADR 0003 changes observable behavior (newly created identifier attributes are optional) and
ADR 0004 changes the DTO and the bundle internals. Consumers pin `^0.1`. Under semantic
versioning (MAA ch. 1) a change consumers must react to is a deliberate upgrade; on `0.x`
Composer's caret treats the minor as that boundary (`^0.1` never installs `0.2.0`).

Realms bootstrapped with 0.1.x already carry `required: [admin, user]` and lock users out.
ADR 0002 forbids silently changing an undeclared field, so the new version cannot heal them
on its own.

## Alternatives

| Option | For | Against |
|--------|-----|---------|
| A. Patch 0.1.1 | Everyone gets the fix automatically | Silent behavior change for `^0.1` users; violates semver intent |
| B. **Minor 0.2.0 + upgrade note** | Upgrade is an active choice; documented migration | Users must bump the constraint |
| C. 1.0.0 | Signals stability | API is still moving (roadmap steps 3–5); premature |

## Decision

We will release `keycloak-php-client` 0.2.0 and `symfony-keycloak-bundle` 0.2.0 (requiring
`^0.2` of the client), each with a new `CHANGELOG.md` and an "Upgrading from 0.1" section.
The upgrade path for already-affected realms is explicit: declare the requirement as
`optional` (client DTO / bundle `required: false`) and run bootstrap once; a `kcadm` snippet is
documented for realms where the application cannot run.

## Consequences

- No consumer is surprised; the fix is one constraint bump plus, for affected realms, one
  declared value.
- Two releases to coordinate (client first, then bundle, then stand).
- Starts a CHANGELOG in both libraries (none exists today).

## Compliance

- Manual at release (TASK-006, TASK-008): tag matches `composer.json` constraint chain
  client 0.2.0 ← bundle `^0.2` ← stand `^0.2`; CHANGELOG has the upgrade section.
- Holistic, triggered: client e2e "declared optional heals a locked realm" (TASK-005).

## Notes

- Author: Claude
- Created: 2026-12-24
- Approved by / date: Borys, 2026-12-24
- Related: ADR 0003, 0004; TASK-005, TASK-006, TASK-008, TASK-009
