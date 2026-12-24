# EPIC-002. The identifier attribute must be tamper-proof

| | |
|---|---|
| Status | Done 2026-12-24 — fix in client 0.1.1 and `main` (0.2.0 next), bundle 0.1.2; advisories published |
| Roadmap | Step 1 (ran first, under embargo until 2026-12-24) |
| Decision | [ADR 0007](../../architecture/adr/0007-identifier-attribute-admin-editable-only.md) |
| Design | TDD-001 §4.2 extended: the create payload and `reconcileAttribute()` also handle `permissions.edit` (details in TASK-011) |
| Repos | keycloak-php-client → symfony-keycloak-bundle → keycloak-cluster |

## Goal

No Keycloak user can make the application identify them as another local user.

## Acceptance criteria

1. After upgrade + bootstrap, `permissions.edit` of the identifier attribute does not contain `user`
   in new and existing realms.
2. A user's Account API update of the attribute does not change the stored value (client e2e).
3. On the stand, the SEC-001 reproduction no longer yields a token with someone else's local id.
4. Patch releases for `^0.1` consumers exist (client 0.1.1, bundle 0.1.2) and the fix is in 0.2.0.
5. GitHub security advisories published after the releases; embargo lifted.

## Tasks

| Task | Repo | Status | Depends on |
|------|------|--------|------------|
| [TASK-011](../tasks/TASK-011-admin-only-edit-and-reconcile-permissions.md) Admin-only edit + reconcile permissions | client (+ bundle check) | Done | ADR 0007 accepted |
| [TASK-012](../tasks/TASK-012-security-patch-releases.md) Security patch releases 0.1.1 / 0.1.2 | client, bundle | Done | 011 |
| [TASK-013](../tasks/TASK-013-advisory-and-de-embargo.md) Advisories and lifting the embargo | all | Done | 012 |

Ordering with EPIC-001: TASK-011 merges into `main` before TASK-006 (client 0.2.0) is released.

## Disclosure

- Advisories: [client GHSA-9w52-vfcx-64q8](https://github.com/apacheborys/keycloak-php-client/security/advisories/GHSA-9w52-vfcx-64q8),
  [bundle GHSA-f9cc-wgh4-rmfq](https://github.com/apacheborys/symfony-keycloak-bundle/security/advisories/GHSA-f9cc-wgh4-rmfq).
- Upgrade: client `^0.1.1` / bundle `^0.1.2`, then run bootstrap once — it removes `user` from
  `permissions.edit` of the existing attribute.
- Deferred: ADR 0007 option C (authenticator cross-checks `sub` with the persisted Keycloak id)
  as defense in depth, to be decided in a later epic.
