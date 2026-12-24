# EPIC-001. Bootstrapping the identifier attribute must not lock users out

| | |
|---|---|
| Status | In progress — TASK-001…009 done (client 0.2.0, bundle 0.2.0 released; stand on 0.2); next TASK-010 (epic review and close) |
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
| [TASK-006](../tasks/TASK-006-release-client-0-2-0.md) Release client 0.2.0 | client | Todo | 005 |
| [TASK-007](../tasks/TASK-007-bundle-delegates-requirement.md) Bundle maps `required` and drops its own sync | bundle | Todo | 006 |
| [TASK-008](../tasks/TASK-008-release-bundle-0-2-0.md) Release bundle 0.2.0 | bundle | Todo | 007 |
| [TASK-009](../tasks/TASK-009-stand-on-0-2-and-no-lockout-check.md) Stand on 0.2 with a no-lock-out check | cluster | Todo | 008 |
| [TASK-010](../tasks/TASK-010-epic-review-and-close.md) 5-role review and close the epic | cluster | Todo | 009 |

## Review result

Filled by TASK-010.
