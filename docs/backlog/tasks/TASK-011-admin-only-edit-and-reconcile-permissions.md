# TASK-011. Admin-only edit and permission reconciliation

| | |
|---|---|
| Status | Done 2026-12-24 — keycloak-php-client#30 merged |
| Epic | [EPIC-002](../epics/EPIC-002-identifier-attribute-must-be-tamper-proof.md) |
| Repo | keycloak-php-client (fix), symfony-keycloak-bundle (verify only) |
| Depends on | ADR 0007 accepted |
| Implements | ADR 0007 |
| Size | M |

## What

- `buildIdentifierAttribute()`: `permissions.edit = [admin]`, `view = [admin, user]`.
- Ensure on an existing attribute: if `permissions.edit` contains `user`, remove it, keep the
  rest; at most one write (if EPIC-001 TASK-004 has landed, inside `reconcileAttribute()`;
  otherwise a minimal standalone path that TASK-004 later absorbs).
- Debug log names the changed field only.
- Branch from `main` in a **private fork or local branch**; do not push a public branch whose
  name or commits describe the issue. Neutral commit message, e.g. "Restrict identifier attribute edit permission".

## Acceptance criteria

- Unit: create payload; reconcile removes `user`; keeps `custom-role`; no write when already safe.
- E2E (disposable realm): user updates own attribute via `POST /realms/{realm}/account` → stored
  value unchanged.
- Stand: SEC-001 reproduction yields `external_user_id` of the attacker, not the victim; plus a
  check through `/api/protected/me` with two real local users.
- Bundle: tests green against the patched client via a path repository (no bundle code change expected).

## Notes

Cherry-pick the same commit onto the `0.1` maintenance branch for TASK-012.

## Result (2026-12-24)

Branch `fix/attribute-edit-permission` in keycloak-php-client, merged as PR #30.

- `AttributeDto::withPermissions()`; `reconcileAttribute()` (former `reconcileValidators()`) applies
  declared validators and the safe edit permission in **one** write; create uses `edit: [admin]`.
- Safe edit = without `user`, with `admin` guaranteed (review finding, ADR 0007 clarified).
- Unit: 482 tests green (+7 new: create payload, remove `user` keeping `custom-role`, single write
  with validators, admin guarantee, no write when safe, `withPermissions` ×3); fixtures of existing
  attributes now carry realistic permissions. phpstan, phpcs, rector green.
- E2E `IdentifierAttributePermissionsE2ETest` (3 tests): reproduces the rewrite on a user-editable
  attribute (204, value changed), then ensure → `edit: [admin]`, rewrite refused (400), stored value
  and claim unchanged. Fails on unpatched code (verified), green with the fix; full e2e 40/40.
- Stand, through the real bundle authenticator: before — `/api/protected/me` answered
  `user_identifier: victim-local-id` for the attacker; after a one-off ensure with the patched client
  on `master` — 400 on the rewrite, `attacker-local-id`. **The stand's master realm is now patched.**
- Bundle 0.1.1 tests (88) green against the 0.1.0 backport (`TASK-012-backport-0.1.0.patch`,
  339 client tests green on top of tag 0.1.0).

## Review (5 roles)

- Builder: reconcile could leave `edit: []` → fixed (admin guaranteed), test added.
- Sweeper: e2e helpers `profileScopeId()` / `identifierMappers()` duplicate `UserLifecycleE2ETest` →
  deferred to EPIC-001 TASK-005 (move to `E2ETestCase` when adding the next e2e class).
- Grower: upgrade only takes effect after bootstrap runs once → must be the first line of the
  release notes and the advisory (TASK-012/013).
- Maintainer: the e2e docblock and test names describe the attack → push the main-branch commit no
  earlier than the patch releases, ideally together with the advisory (TASK-012/013). Branch name
  is neutral; nothing pushed.
- Prototyper: the stand verification used a throwaway script (scratchpad); after the embargo it
  becomes a stand flow command (TASK-013).
