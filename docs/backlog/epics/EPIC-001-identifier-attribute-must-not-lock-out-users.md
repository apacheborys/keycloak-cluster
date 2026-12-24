# EPIC-001. Bootstrapping the identifier attribute must not lock users out

| | |
|---|---|
| Status | Done 2026-12-24 — client 0.2.0, bundle 0.2.0, stand on 0.2 |
| Roadmap | Step 1 |
| Decisions | ADR [0002](../../architecture/adr/0002-realm-owns-undeclared-user-profile-configuration.md), [0003](../../architecture/adr/0003-identifier-attribute-optional-unless-declared.md), [0004](../../architecture/adr/0004-client-owns-user-profile-attribute-reconciliation.md), [0005](../../architecture/adr/0005-release-identifier-requirement-change-as-0-2-0.md), [0006](../../architecture/adr/0006-prove-keycloak-semantics-with-e2e.md) |
| Design | [TDD-001](../../architecture/tdd/TDD-001-optional-identifier-attribute.md) |
| Repos | keycloak-php-client → symfony-keycloak-bundle → keycloak-cluster |

## Goal

A team evaluating the bridge for a migration can bootstrap a realm that already has users
without anyone losing the ability to log in.

Business value: the first bootstrap is the first impression of the library; today it locks
out the realm admin and every pre-existing user, which ends the evaluation.

## Scope

In: requirement declaration in the client, single reconciliation path, bundle mapping,
regression e2e, releases 0.2.0, stand verification.

Out (flashlight rule): e2e in CI, dedicated realm and least privilege (roadmap step 2),
other user-profile fields.

## Acceptance criteria

1. On a fresh stand volume, `bootstrap-keycloak.sh` + `keycloak:bootstrap` leave the realm
   admin able to get a password-grant token (HTTP 200).
2. A user created before `ensureUserIdentifierAttribute()` can still log in afterwards (client e2e).
3. A realm locked by the 0.1 rule is unlocked by declaring the requirement `optional` and
   running bootstrap once (client e2e) — the documented upgrade path works.
4. A second ensure with an unchanged declaration performs no write.
5. Client 0.2.0 and bundle 0.2.0 are tagged with CHANGELOG and "Upgrading from 0.1";
   the stand runs on them with the advanced-suite green.

## Tasks

| Task | Repo | Status | Depends on |
|------|------|--------|------------|
| [TASK-001](../tasks/TASK-001-approve-adrs.md) Approve ADR 0002–0006 | cluster | Done | — |
| [TASK-002](../tasks/TASK-002-attribute-requirement-value-object.md) Add `AttributeRequirement` value object | client | Done | 001 |
| [TASK-003](../tasks/TASK-003-create-identifier-attribute-optional.md) Create identifier attribute from the declared requirement | client | Done | 002 |
| [TASK-004](../tasks/TASK-004-reconcile-requirement-single-pass.md) Reconcile requirement and validators in one pass | client | Done | 003 |
| [TASK-005](../tasks/TASK-005-e2e-no-lockout-regression.md) E2E regression: no lock-out, upgrade path heals | client | Done | 001 (case 1, red first), 004 |
| [TASK-006](../tasks/TASK-006-release-client-0-2-0.md) Release client 0.2.0 | client | Done | 005 |
| [TASK-007](../tasks/TASK-007-bundle-delegates-requirement.md) Bundle maps `required` and drops its own sync | bundle | Done | 006 |
| [TASK-008](../tasks/TASK-008-release-bundle-0-2-0.md) Release bundle 0.2.0 | bundle | Done | 007 |
| [TASK-009](../tasks/TASK-009-stand-on-0-2-and-no-lockout-check.md) Stand on 0.2 with a no-lock-out check | cluster | Done | 008 |
| [TASK-010](../tasks/TASK-010-epic-review-and-close.md) 5-role review and close the epic | cluster | Done | 009 |

## Review result

TASK-010, 2026-12-24. The 5-role review ran through the skill.

| Criterion | Evidence |
|---|---|
| AC1 | Fresh volume: `bootstrap-keycloak.sh` + suite green; realm admin password grant HTTP 200 (TASK-009) |
| AC2 | Client e2e `testCreatingTheAttributeLeavesAUserWithoutAValueUsable` (TASK-005) |
| AC3 | Client e2e `testDeclaringItOptionalHealsARealmThatAnOlderReleaseMadeRequired`; stand red→green on realms left by 0.1.0 and 0.1.1 (TASK-005, TASK-009) |
| AC4 | Client e2e `testASecondEnsureWritesNothing` ×3 and unit FF-2 (TASK-004/005) |
| AC5 | Client 0.2.0 and bundle 0.2.0 tagged with CHANGELOG and upgrade notes; stand `^0.2`, suite green (TASK-006/008/009) |

Findings:
- Builder: the 0.1 rule had a second symptom: admin-API create/update fails once only admins may
  edit. Discovered in TASK-005 (TDD-001 §8.1). Both symptoms are covered and documented.
- Builder: `optional()` could not remove a rule through the update merge. Fixed by an explicit
  requirement on the update DTO (TDD-001 §4.2 amendment).
- Sweeper: about 90 lines of duplicate reconciliation were removed from the bundle. 7 merged branches
  were deleted.
- Grower: the upgrade notes in both CHANGELOGs name the symptoms and the one-line repair
  (`required: false` / `optional()`), with a kcadm recipe for realms where the app cannot run.
- Maintainer (deferred to the control audit):
  - FF-1/FF-2 "triggered (CI)" and FF-3 "CI after step 2" assume GitHub Actions; today they run
    through `scripts/ci-local.sh` and by hand;
  - there is no support policy for the `0.1` branches;
  - the client e2e needs the Keycloak container network. This is recorded in TASK-006 and belongs in
    the client's `docs/e2e-testing.md`.
- Prototyper: no throwaway code is left. The red proof of the stand check is documented in TASK-009.

