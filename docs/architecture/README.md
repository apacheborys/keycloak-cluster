# Architecture documentation

Single system of record for decisions and designs that span the bridge repositories
(`keycloak-php-client`, `symfony-keycloak-bundle`, the Java extension and this stand).
Library repositories link here instead of copying decisions (FoSA ch. 19, "Email-Driven
Architecture" anti-pattern: one place per decision).

## Layout

| Path | What | Granularity |
|------|------|-------------|
| `adr/` | Architecture Decision Records | one decision per file, numbered, never deleted |
| `tdd/` | Technical Design Docs | one per epic that changes code; the "how" behind ADRs |
| `glossary.md` | Ubiquitous language | only terms used by the documents we touch |
| `../backlog/` | Epics and tasks | delivery tracking, linked to ADRs/TDDs |
| `../roadmap.md` | Order of work | links every step to its epic |

## Rules

- **Flashlight rule.** We describe and document only what the current work touches.
  No speculative ADRs or designs for later roadmap steps; they get their documents when
  work on them starts. Existing implicit decisions are written down retroactively only
  when we change or depend on them.
- **ADR format** (FoSA ch. 19): Title, Status, Context, Decision, Consequences, plus
  Compliance and Notes. Add Alternatives when more than one option was seriously considered;
  compare options as a MECE list and keep the trade-off table to the bottom line
  (Hard Parts ch. 15). Decisions are stated in active voice: "We will …". The *why* matters
  more than the *how*; the how goes to the TDD.
- **ADR status**: `Proposed` → `Accepted` → (`Superseded by NNNN`). `RFC, deadline <date>`
  when comments are wanted. Proposed ADRs are approved by the project owner (Borys); an ADR
  that changes a published library contract, has security impact or touches several repos is
  never self-approved by the implementer.
- **Compliance** names the fitness function that keeps the decision true (Building
  Evolutionary Architectures ch. 2): its scope (atomic/holistic), cadence (triggered/continual)
  and where it runs. "Manual" is allowed but must say who checks and when.
- **Versioning** of libraries follows semantic versioning (Mastering API Architecture ch. 1).
  On `0.x`, a behavior change bumps the minor version; Composer's `^0.y` does not pull a new
  minor, so upgrading stays an active decision of the consumer and ships with an upgrade note.
- **Testing** follows the test pyramid; behavior that depends on Keycloak semantics is proven
  against a real Keycloak, because stubs are point-in-time snapshots that drift
  (Mastering API Architecture ch. 2, integration-testing guideline).
- Every epic ends with the 5-role review (`product-lifecycle-5-roles`); findings go to the
  epic and to the roadmap review log.

## Index

### ADRs

| # | Title | Status |
|---|-------|--------|
| [0001](adr/0001-record-architecture-decisions.md) | Record architecture decisions, flashlight rule | Accepted |
| [0002](adr/0002-realm-owns-undeclared-user-profile-configuration.md) | Realm owns user-profile configuration the application does not declare | Accepted (retroactive) |
| [0003](adr/0003-identifier-attribute-optional-unless-declared.md) | Identifier attribute is optional unless the application declares otherwise | Accepted |
| [0004](adr/0004-client-owns-user-profile-attribute-reconciliation.md) | The client library is the single owner of attribute reconciliation | Accepted |
| [0005](adr/0005-release-identifier-requirement-change-as-0-2-0.md) | Release the change as 0.2.0 with an explicit upgrade path | Accepted |
| [0006](adr/0006-prove-keycloak-semantics-with-e2e.md) | Prove Keycloak-dependent behavior with e2e tests against a real Keycloak | Accepted |
| [0007](adr/0007-identifier-attribute-admin-editable-only.md) | The identifier attribute is editable only by administrators | Accepted |
| [0008](adr/0008-signing-keys-cached-as-a-set-with-bounded-refresh.md) | Signing keys are cached as a set, with a short TTL and bounded refresh | Accepted (Addenda 1–2) |
| [0009](adr/0009-demo-realm-and-least-privilege-service-account.md) | Demo users live in a `demo` realm; the bridge's service account has least privilege | Accepted |
| [0010](adr/0010-symfony-8-app-on-the-stand.md) | The stand proves each supported Symfony line with its own app | Accepted |
| [0011](adr/0011-verify-only-legacy-hash-providers.md) | Legacy passwords are verified by own verify-only providers with canonical ids | Accepted (Addendum 1) |
| [0012](adr/0012-keycloak-webhooks-through-a-transactional-outbox.md) | Keycloak sends webhooks through a transactional outbox, never from the request thread | Accepted |
| [0013](adr/0013-outbox-row-in-its-own-transaction-after-commit.md) | The outbox row is written after the change commits, in its own transaction (amends 0012 rule 1) | Accepted |
| [0014](adr/0014-pluggable-delivery-transports-and-realm-settings.md) | Pluggable delivery transports (HTTP, AWS SQS, GCP Pub/Sub), configured per realm in the admin console | Accepted |
| [0015](adr/0015-catch-up-through-keycloak-stored-events.md) | Consumers catch up through Keycloak's stored events (Admin API), with one id for push and pull | Accepted |
| [0016](adr/0016-shared-bridge-core-for-framework-adapters.md) | A shared bridge core (`keycloak-bridge-core`) for the Symfony, Laravel and Yii3 adapters | Accepted |
| [0017](adr/0017-stand-console-of-our-own.md) | A stand console of our own, on the stand's own data | Accepted |
| [0018](adr/0018-several-event-destinations-per-realm.md) | Several event destinations per realm, each with its own outbox rows | Proposed |

### Technical design docs

| # | Title | Epic | Status |
|---|-------|------|--------|
| [TDD-001](tdd/TDD-001-optional-identifier-attribute.md) | Optional identifier attribute and single reconciliation path | [EPIC-001](../backlog/epics/EPIC-001-identifier-attribute-must-not-lock-out-users.md) | Implemented |
| [TDD-002](tdd/TDD-002-signing-key-cache.md) | Signing-key cache: one set per realm, bounded refresh, stale on error | [EPIC-003](../backlog/epics/EPIC-003-signing-key-cache-hardening.md) | Accepted |
| [TDD-003](tdd/TDD-003-legacy-hash-provider.md) | Legacy hash provider: verify-only providers, client and bundle export | [EPIC-005](../backlog/epics/EPIC-005-legacy-password-hash-provider.md) | Implemented |
| [TDD-004](tdd/TDD-004-event-delivery-extension.md) | Event delivery: outbox, dispatcher, transports, realm settings, PHP receivers | [EPIC-008](../backlog/epics/EPIC-008-keycloak-event-webhooks.md) | Accepted |
| [TDD-005](tdd/TDD-005-bridge-core-and-laravel.md) | Bridge core, the bundle on it, and the Laravel bridge | [EPIC-009](../backlog/epics/EPIC-009-laravel-and-yii3-bridges.md) | Accepted |
| [TDD-006](tdd/TDD-006-psr15-middleware-psr16-and-yii3.md) | The PSR-15 middleware, PSR-16 in the client, and the Yii3 bridge | [EPIC-009](../backlog/epics/EPIC-009-laravel-and-yii3-bridges.md) | Accepted |
| [TDD-007](tdd/TDD-007-catch-up-on-a-schedule.md) | Catch-up on a schedule, in the background | [EPIC-010](../backlog/epics/EPIC-010-catch-up-on-a-schedule.md) | Accepted |
| [TDD-008](tdd/TDD-008-stand-console.md) | The stand console: the stand's processes live, and its commands, in a browser | [EPIC-011](../backlog/epics/EPIC-011-stand-console.md) | Accepted |
| [TDD-009](tdd/TDD-009-shared-user-pool.md) | One pool of users, many apps: destinations per realm, a client per app, and the playground | [EPIC-012](../backlog/epics/EPIC-012-shared-user-pool-on-the-stand.md) | Proposed |

## Sources

- FoSA — Richards, Ford, *Fundamentals of Software Architecture*, ch. 19 "Architecture Decisions".
- Hard Parts — Ford et al., *Software Architecture: The Hard Parts*, ch. 15 "Build Your Own Trade-Off Analysis".
- BEA — Ford et al., *Building Evolutionary Architectures* (2nd ed.), ch. 2 "Fitness Functions".
- MAA — Gough, Bryant, Auburn, *Mastering API Architecture*, ch. 1 (versioning), ch. 2 (testing).
- LDDD — Khononov, *Learning Domain-Driven Design*, ch. 2 "Discovering Domain Knowledge" (ubiquitous language).
