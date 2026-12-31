# Roadmap: painless Symfony → Keycloak migration

Status: agreed 2026-12-24. This file is the source of truth for the revival work across
`keycloak-cluster`, `keycloak-php-client`, `symfony-keycloak-bundle` and the Java extension
(`standalone-keycloak-password-hashprovider-extension`, remote `keycloak-legacy-password-hash-provider-extension`).
Update the checkboxes and the review log as work lands.

## Working rules

- Architecture docs (ADRs, TDDs, glossary) live in `docs/architecture/`, delivery tracking in
  `docs/backlog/`. Flashlight rule: only the step being worked on gets them (ADR 0001).
- Practices come from the books in `~/Documents/books` as cited in `docs/architecture/README.md`.

- Every step ends with a **5-role review** (Prototyper, Builder, Sweeper, Grower, Maintainer —
  skill `product-lifecycle-5-roles`). Findings go into the review log at the bottom; a step is
  done only when its findings are fixed or consciously deferred here.
- One step = one or more PRs per repository, each green in CI, each with a CHANGELOG entry.
  Until GitHub Actions minutes are available again, "green in CI" means `scripts/ci-local.sh`
  (PHP 8.4/8.5/8.6), plus client e2e against the stand for behavior that depends on Keycloak.
- Library behavior changes bump the minor version (0.x) and ship an upgrade note.
- The stand (`keycloak-cluster`) must stay runnable from a fresh clone with one command.

## Baseline (2026-12-23)

Everything green after stand fixes: `advanced-suite` (8 flows incl. argon/bcrypt/md5 login),
JWT policy script test 15/15, client unit 475 + e2e 37/37, bundle 88, phpstan/phpcs/rector clean.
Stand fixes made (uncommitted at the time): Symfony CLI path in `symfony.Dockerfile`,
`CREATE DATABASE` in `postgres-init/02-symfony-db.sh`, `scripts/bootstrap-keycloak.sh`,
`keycloak:bootstrap` command, README.

## Order of work

| # | Step | Repos | Depends on |
|---|------|-------|------------|
| 1 | Identifier attribute must not be required | client, bundle, stand | — |
| H1 | Key cache hardening (owner: next milestone, 2026-12-24) — [EPIC-003](backlog/epics/EPIC-003-signing-key-cache-hardening.md) | client, bundle | 1 |
| 2 | Stand hardening, CI, Packagist, commit | stand, client, bundle | 1 |
| 3a | Rewrite the legacy password hash provider | extension, client, bundle | 2 |
| Q | Quality baseline across all repositories (M5) — [EPIC-007](backlog/epics/EPIC-007-project-review-hardening.md) (Done 2026-12-26) | all | 3a |
| 3b | Bulk user migration and a safe cut-over (M11, opened 2026-12-31) — [EPIC-006](backlog/epics/EPIC-006-bulk-migration-and-cutover.md); spike [TASK-086](backlog/tasks/TASK-086-bulk-import-spike.md) done; [ADR 0019](architecture/adr/0019-migration-identity-key-and-idempotency.md), [ADR 0020](architecture/adr/0020-keycloak-owns-the-password-from-export.md) and [TDD-010](architecture/tdd/TDD-010-bulk-migration-and-cutover.md) (Accepted) | core, bridges, client, hash extension, stand | 3a, 9 |
| 4 | Keycloak events → PHP sync (M6) — [EPIC-008](backlog/epics/EPIC-008-keycloak-event-webhooks.md), [ADR 0012](architecture/adr/0012-keycloak-webhooks-through-a-transactional-outbox.md) (ADR Accepted) | new extension, client, bundle, stand | Q |
| 5 | Other frameworks: Laravel, Yii3, PSR-15 (M7) — [EPIC-009](backlog/epics/EPIC-009-laravel-and-yii3-bridges.md) (Done: closed by the owner 2026-12-30) | new packages, stand | Q; webhooks after 4 |
| 6 | Optional outbox for the app's writes to Keycloak (owner, 2026-12-30: a later milestone, deferred) | client, core, bridges, stand | 5 |
| 7 | Catch-up on a schedule, in the background (M8) — [EPIC-010](backlog/epics/EPIC-010-catch-up-on-a-schedule.md) (Done: closed by the owner 2026-12-30), [TDD-007](architecture/tdd/TDD-007-catch-up-on-a-schedule.md) (Accepted) | core, bridges, stand | 4, 5 |
| 8 | The stand console: the stand's processes live, and its commands, in a browser (M9) — [EPIC-011](backlog/epics/EPIC-011-stand-console.md) (Done: closed by the owner 2026-12-31), [ADR 0017](architecture/adr/0017-stand-console-of-our-own.md) and [TDD-008](architecture/tdd/TDD-008-stand-console.md) (Accepted) | stand | 4, 7 |
| 9 | One pool of users, many apps: every change reaches every app, and the stand shows it (M10) — [EPIC-012](backlog/epics/EPIC-012-shared-user-pool-on-the-stand.md) (Done: closed by the owner 2026-12-31), [ADR 0018](architecture/adr/0018-several-event-destinations-per-realm.md) and [TDD-009](architecture/tdd/TDD-009-shared-user-pool.md) (Accepted) | event-delivery, stand | 4, 8 |

---

## Step 1 — identifier attribute must not be required

Tracked in [EPIC-001](backlog/epics/EPIC-001-identifier-attribute-must-not-lock-out-users.md);
design in [TDD-001](architecture/tdd/TDD-001-optional-identifier-attribute.md); decisions
ADR 0002–0006 ([index](architecture/README.md)). The checklist below is the summary; the epic
and its tasks are authoritative.
It ran after [EPIC-002](backlog/epics/EPIC-002-identifier-attribute-must-be-tamper-proof.md)
(identifier attribute editable only by administrators, ADR 0007), which shipped first.

**Problem.** `KeycloakUserIdentifierAttributeService::buildIdentifierAttribute()` hardcodes
`required: {roles: [admin, user]}` for `external-user-id`. Every existing user without the
attribute (realm admin, service accounts, all pre-migration users) gets VERIFY_PROFILE and the
password grant fails with "Account is not fully set up". `ensure*` never reconciles `required`
later, so the realm stays broken.

**Implementation.** Delivered 2026-12-24. The design changed from this first sketch: ADR 0003/0004
replaced `?AttributeRequiredDto $required` + `bool $reconcileRequired` with one declared
`AttributeRequirement`, and `optional()` / `required()` replace the separate reconcile flag.
- [x] Client: `EnsureUserIdentifierAttributeDto` takes `?AttributeRequirement $requirement` (default:
      undeclared, so a new attribute is optional) — TASK-002/003.
- [x] Client: create and reconcile use the declared requirement. Removal goes through `optional()`.
      `required` is reconciled in the same write as validators and permissions, with no write when
      unchanged — TASK-004.
- [x] Bundle: `required` config maps onto the requirement. No separate `reconcile_required` option:
      `required: false` is the explicit repair — TASK-007.
- [x] Tests — client unit (FF-1, FF-2): 503 tests.
- [x] Tests — client e2e (FF-3): `IdentifierAttributeLockoutE2ETest`, 45/45 — TASK-005.
- [x] Tests — bundle: mapping data provider and a single-call bootstrapper test — TASK-007.
- [x] Releases client 0.2.0 and bundle 0.2.0, with CHANGELOG and "Upgrading from 0.1" (including a kcadm
      recipe) — TASK-006/008.
- [x] Stand on `^0.2`. The identifier check runs in the suite, and a fresh-volume run is green
      (FF-4) — TASK-009.

**Done when** a fresh stand runs bootstrap + suite and `admin` can still log in.

## Step 2 — stand hardening, CI, Packagist, commit

Done as M3: [EPIC-004](backlog/epics/EPIC-004-stand-hardening-and-local-ci.md), closed by the owner 2026-12-25. Two items stay open below, both deferred with a reason.

- [x] `bootstrap-keycloak.sh`: set flow flags (`standardFlowEnabled`, etc.) only on create,
      never overwrite an existing client's flows; only secret/service-account are reconciled.
- [x] Move demo users out of `master` into a dedicated realm (`demo`) — TASK-025, ADR 0009; give the service
      account least-privilege `realm-management` roles (manage-users, view-users, query-users,
      manage-realm, view-realm, manage-clients, query-clients) instead of realm `admin`.
      Update `.env.example` (issuer/realms) and docs.
      Carry over: `keycloak:identifier-attribute:check` must work there too. It uses the realm from
      `KEYCLOAK_BRIDGE_USER_REALM` and `admin-cli`, and its service account needs view/manage of users
      and the user profile.
- [x] Bootstrap entity list: the bundle ships `keycloak-bridge:bootstrap` that iterates all
      configured `user_entities`; remove the demo's hardcoded `KeycloakBootstrapCommand`. TASK-026: named
      `keycloak:bootstrap`, like the bundle's `keycloak:signing-keys:refresh`.
- [x] Xdebug off by default (`XDEBUG_MODE=off` in compose, opt-in via env); drop the
      per-script `XDEBUG_MODE=off` prefixes.
- [x] Keycloak image: latest 26.x (check current release at implementation time); keep
      26.0.x in CI matrix as the oldest supported.
- [x] One command for a fresh clone: `make demo` (up → wait healthy → bootstrap → migrate →
      advanced-suite). `make test` for library suites inside the PHP image.
- [x] CI without Actions minutes (audit 2026-12-24): `make test` wraps `scripts/ci-local.sh`;
      `make e2e` runs the client e2e against the stand (`--network container:…`, base URL
      `localhost:8080`); `make demo` covers the stand suite and `scripts/test-jwt-policy-demo.py`.
- [x] Library workflows: `workflow_dispatch` only until minutes return (TASK-024; `pull_request` would still
      start a failing run on every PR). Was: switch `on: push` to `pull_request` + `workflow_dispatch`. Today every push
      and tag starts a run that fails for lack of minutes, which leaves a red mark on every PR.
- [ ] When minutes return: `stand.yml` (compose up, bootstrap, advanced-suite, JWT policy script)
      and a client e2e job against a Keycloak service container. TDD-001 FF-1…FF-3 assumed this.
- [ ] Packagist — **deferred by the owner (2026-12-25): publish when the libraries are reasonably complete**, not
      in step 2. Until then the stand keeps the `vcs` repositories. Was: (do first in this step) register `apacheborys/keycloak-php-client` and
      `apacheborys/symfony-keycloak-bundle` (owner action), then drop the `vcs` repositories
      from the stand's `composer.json`. Audit: anonymous installs from GitHub VCS hit the API
      limit (403) and need `no-api`, so every consumer pays for the missing Packagist entry.
- [x] README: quickstart first (≤ 15 lines), details moved to `docs/` (TASK-029).
- [x] Carry-overs from step 1 (audit 2026-12-24), TASK-030:
  - client: the duplicated e2e helpers `profileScopeId()` / `identifierMappers()` moved into `E2ETestCase`;
  - client: e2e network note (base URL = published issuer; join the Keycloak container's network) in
    `docs/e2e-testing.md`;
  - client CHANGELOG: the admin-only edit applies to every attribute ensured through the service;
  - stand: `JWT policy demo` 24/24 over 3 forced rebuilds, not reproduced; now a watch in the trigger list;
  - stand: Xdebug on PHP 8.6 rechecked 2026-12-25 (no stable release); now a trigger in the trigger list.
- [x] Branch + PR(s); merge after review.

## Step 3a — rewrite the legacy password hash provider

Done as M4: [EPIC-005](backlog/epics/EPIC-005-legacy-password-hash-provider.md), closed by the owner 2026-12-25.
[ADR 0011](architecture/adr/0011-verify-only-legacy-hash-providers.md) is Accepted (owner, 2026-12-25); the design is
[TDD-003](architecture/tdd/TDD-003-legacy-hash-provider.md). TDD-003 replaces the design below where they
differ. Corrections from the facts checked on 2026-12-25:
- Symfony's message-digest and PBKDF2 hashers still exist in Symfony 7.4 and 8, not only in Symfony ≤ 4.
- PBKDF2 runs on BouncyCastle's `PKCS5S2ParametersGenerator`, because JCA's `PBEKeySpec` rejects an empty salt.
- Keycloak 26.8 re-hashes a legacy credential at the first login even without a password policy.
- `secretData.salt` is base64, so the client must encode it.
- TYPO3's pre-hash is dropped (ADR 0011 rule 4, confirmed by the owner).

**Current state.** Fork of inventage (TYPO3 bcrypt pre-hash + Spring Security crypto +
shaded BouncyCastle). Issues: id `argon2` is shadowed by Keycloak's built-in provider
(order 300), so README's `argon2` never works; TYPO3 pre-hash doubles bcrypt cost on wrong
passwords; non-constant-time MD5 compare; no Symfony legacy hashers; no cost limits.

**Design.**
- New package `io.github.apacheborys.keycloak.legacyhash`, written from scratch, no
  third-party runtime dependencies: Keycloak SPI (`provided`) + BouncyCastle already shipped
  with Keycloak (`provided`; verify presence in the distribution, otherwise shade+relocate BC only).
- Verify-only providers (`encode*` throw a clear `UnsupportedOperationException`;
  `policyCheck` returns false). Keycloak re-hashes to the realm's policy algorithm after a
  successful legacy verify — covered by an e2e assertion.
- Canonical ids and formats:

  | id | Format | Source systems |
  |----|--------|----------------|
  | `php-argon2` | PHC `$argon2i$` / `$argon2id$` | PHP `password_hash`, Symfony native/sodium, Laravel argon |
  | `php-bcrypt` | `$2y$` / `$2a$` / `$2b$` | PHP `password_hash`, Symfony auto, Laravel, Yii |
  | `symfony-message-digest` | base64/hex digest of `pass{salt}`, N iterations | Symfony `MessageDigestPasswordHasher` (still in 7.4/8) |
  | `symfony-pbkdf2` | PBKDF2 (sha512 default, iterations, key length) + salt | Symfony `Pbkdf2PasswordHasher` |
  | `md5` | 32 hex, unsalted | legacy |

  Parameters that the hash string does not contain (algorithm, iterations, encoding, key
  length) travel in `credentialData` (`additionalParameters`), salt in `secretData.salt`.
- Backward compatibility: keep `argon`, `argon2i`, `argon2id`, `bcrypt`, `md5` as aliases so
  credentials already imported keep verifying. `argon2` stays impossible (built-in) —
  documented; client never emits it.
- Safety limits (SPI config, e.g. `--spi-password-hashing-php-argon2-max-memory-kib`):
  argon2 memory ≤ 256 MiB, t ≤ 10, p ≤ 4; bcrypt cost ≤ 15; pbkdf2/message-digest iterations
  ≤ 1e6. Over the limit → `false` + one WARN without hash material.
- Constant-time comparison (`MessageDigest.isEqual`) everywhere; null/blank/malformed → `false`.

**Implementation.**
- [x] Own PHC parser + verifiers (argon2 via BC `Argon2BytesGenerator`, bcrypt via BC
      `OpenBSDBCrypt.checkPassword`, PBKDF2 via JCA, message digest via JCA). TASK-035: PBKDF2 via BC (empty salt).
- [x] Test vectors generated by real PHP/Symfony (`tools/generate-vectors.php` in the PHP
      image) committed as JSON; JUnit runs them + negative/malformed/limit cases.
      TASK-034: generator `tools/vectors/generate.php` and 110 vectors committed; JUnit runs them since TASK-035.
- [x] Maven: Java 17, KC version matrix (26.0.x, latest 26.x) in CI; jar published to GitHub
      Releases with checksum; stand downloads a pinned version instead of a committed jar.
- [x] Client: `HashAlgorithm` new cases + `PasswordDto` salt/parameters; legacy cases kept. Client 0.5.0 (TASK-037).
- [x] Bundle: map the app's configured Symfony password hasher to a Keycloak algorithm id
      automatically (no manual algorithm choice for the common case).
- [x] Stand: functional suite covers all ids + aliases + "rehash after first login" check.
      TASK-036: `make legacy-hash` (58 cases through the admin API); TASK-039: PHP flows per id and the export flow.
- [x] Admin console shows each id's version, self-test and limits (owner request, ADR 0011 Addendum 1; TASK-036).
- [x] Docs: rewrite README of the extension; migration guide for old ids. Use case 01 (TASK-039).

## Step 3b — bulk user migration command

The stand proves one user at a time; real migrations need a batch tool.

M11, opened by the owner 2026-12-31: [ADR 0019](architecture/adr/0019-migration-identity-key-and-idempotency.md)
(identity key, idempotency), [ADR 0020](architecture/adr/0020-keycloak-owns-the-password-from-export.md)
(coexistence) and [TDD-010](architecture/tdd/TDD-010-bulk-migration-and-cutover.md) are Accepted (the owner, 2026-12-31).
The design replaces the list below with the tasks of EPIC-006. The list stays as the history of the scope.
[EPIC-006](backlog/epics/EPIC-006-bulk-migration-and-cutover.md) is deferred by the owner (2026-12-25): services
follow the rules by discipline for now, and the libraries add the safeguards step by step. The project review of 2026-12-25 added
the items below the original list.

- [x] Spike (Prototyper, throwaway), done 2026-12-31 (TASK-086): `POST /admin/realms/{realm}/partialImport` with
      credentials vs. per-user create — throughput, error reporting, how to read back ids.
- [ ] Bundle: `keycloak-bridge:migrate-users` over a `MigrationUserSource` interface
      (Doctrine default): batches, `--dry-run`, `--limit`, resume cursor, idempotent (skip /
      link users found by local-id attribute, username or email), write `keycloakId` back,
      roles + attributes, JSON/CSV report, conservative concurrency and backoff on 429/5xx.
- [ ] Users without a usable hash → created with `UPDATE_PASSWORD` required action.
- [x] Client: partial import endpoint + DTOs if the spike picks it. Not needed: the spike picked per-user create.
- [ ] Stand: `keycloak:migration:flow` — seed N local users with mixed hashes, migrate,
      log in as a sample of them, re-run to prove idempotency.
- [ ] Coexistence rule (review B1): a password changed in Symfony after export, including Symfony's own re-hash
      on login, must not leave Keycloak with the old hash. Either re-export on change or block local changes;
      record the decision first.
- [ ] Cut-over runbook (review G1, B2): pre-flight, export, coexistence, cut-over, decommission, rollback.
- [x] Spike also measures the cut-over login storm: one legacy verification plus one argon2 hash per first login.
      Done (TASK-086): argon2id at PHP's defaults overloads the stand; TDD-010 §4.7 caps it.
- [ ] Legacy-credential report by algorithm id (moved here from the hardening backlog).

## Step 4 — Keycloak events → PHP sync

M6, closed by the owner 2026-12-28: [EPIC-008](backlog/epics/EPIC-008-keycloak-event-webhooks.md). [ADR 0012](architecture/adr/0012-keycloak-webhooks-through-a-transactional-outbox.md)
(Accepted; rule 1 amended by ADR 0013, accepted 2026-12-26) replaces the "async bounded executor" below with a transactional outbox, at the owner's request
(2026-12-25): a dead endpoint must never slow down Keycloak. The plan below stays as history until the TDD is
written.

Goal: Symfony (and later other frameworks) can subscribe to Keycloak user changes and keep
local user copies up to date.

- [ ] Spike (2 days, throwaway): A) Java `EventListenerProvider` → HTTP webhook;
      B) PHP poller over `GET /admin/realms/{realm}/admin-events` and `/events`. Decide with numbers.
- Target design (expected outcome — both, push primary, pull as recovery):
  - [ ] Java module `event-webhook` in the extension repo (one jar for both features).
        Filtered user + admin events; send only **after transaction commit**; async bounded
        executor, timeouts, exponential retry; credentials stripped from admin representations;
        payload `{id, type, realm, occurredAt, userId, externalUserId, resourcePath, details}`;
        header `X-Keycloak-Signature: t=<ts>,v1=<HMAC-SHA256(secret, ts.body)>`; per-realm SPI config.
  - [ ] Client: framework-agnostic `WebhookSignatureVerifier` (replay window), event parser →
        typed DTOs (UserCreated/Updated/Deleted, PasswordChanged, RolesChanged, EmailVerified),
        `AdminEventsClient` + cursor store interface for polling.
  - [ ] Bundle: webhook route (configurable path) → verify → dedupe by event id (cache pool)
        → Symfony events and optional Messenger messages; opt-in `LocalUserSynchronizer`
        updating the local entity through the configured mapper; commands
        `keycloak-bridge:events:poll` and `keycloak-bridge:reconcile` (full diff).
  - [ ] Stand: bootstrap enables the listener in the demo realm; `keycloak:events:flow`
        changes a user in Keycloak and asserts the local row changes; webhook down → poll recovers.
- Delivery guarantee documented as at-least-once with idempotent handlers; reconcile closes gaps.

## Step 5 — other frameworks

M7, opened by the owner 2026-12-28: [EPIC-009](backlog/epics/EPIC-009-laravel-and-yii3-bridges.md). Spike done ([TASK-069](backlog/tasks/TASK-069-laravel-spike.md)); [ADR 0016](architecture/adr/0016-shared-bridge-core-for-framework-adapters.md) accepted (option A); design [TDD-005](architecture/tdd/TDD-005-bridge-core-and-laravel.md) accepted; rollout TASK-070 to TASK-073 (TDD-005 §7).

- [x] Spike Laravel directly on the client (guard + user provider + one Artisan command)
      before extracting anything. TASK-069, 2026-12-28: all four flows work; the core is proposed in ADR 0016.
- [x] Extract `apacheborys/keycloak-bridge-core` only for code the second adapter needs:
      user-entity mapping config, bootstrapper, JWT request authentication, webhook handling
      (TASK-070). The "migration runner" is dropped: the bundle has none, and password export stays
      per framework (TDD-005 §3). Symfony bundle 0.7.0 then depends on core (TASK-071).
      2026-12-28: core 0.1.0 released (keycloak-bridge-core #1); bundle 0.7.0 on the core released
      (symfony-keycloak-bundle #40, TASK-071), and the stand runs on it.
- [x] `apacheborys/laravel-keycloak-bridge` (TASK-072): ServiceProvider, publishable `config/keycloak.php`,
      `keycloak` auth guard, Artisan commands (bootstrap, check, users:export, events:catch-up/reconcile),
      webhook route → Laravel events, Laravel hasher → algorithm id. Tests with Testbench.
      2026-12-29: in review (laravel-keycloak-bridge #1,
      [TASK-072](backlog/tasks/TASK-072-laravel-bridge.md)); the client's `PasswordDto::fromPhpHash()` recognises
      the hash, so the bridge needs no hasher mapping. 2026-12-29: merged, 0.1.0 released (GitHub tag only).
      0.1.1 (laravel-keycloak-bridge #2, released 2026-12-29) accepts Guzzle 8, which a new Laravel 13 app locks.
- [x] `apacheborys/yii3-keycloak-bridge`: DI config, `yiisoft/auth` authentication method
      (PSR-15), console commands, PSR-14 events.
      2026-12-29: spike done ([TASK-075](backlog/tasks/TASK-075-yii3-spike.md)): the core works unchanged;
      `yiisoft/auth`'s middleware loses the failure reason and 503, so the bridge needs the PSR-15 middleware; the
      app provides the users to export. 2026-12-29: design
      [TDD-006](architecture/tdd/TDD-006-psr15-middleware-psr16-and-yii3.md) accepted by the owner with the §9
      recommendations; rollout TASK-076 to TASK-079. 2026-12-29: the owner amended it (§4.6, §9 Q6): the
      shared configuration and assembly go into the core 0.2.0 first
      ([TASK-080](backlog/tasks/TASK-080-core-shared-assembly.md), core 0.2.0 released 2026-12-30).
      2026-12-30: done ([TASK-078](backlog/tasks/TASK-078-yii3-bridge.md), yii3-keycloak-bridge #1); 0.1.0 released
      (GitHub tag only), on keycloak-psr15-middleware 0.1.2.
- [x] Generic PSR-15 middleware for Mezzio/Slim: in its own package, after the Laravel bridge, on demand
      (TDD-005 §9 Q4, owner 2026-12-28). 2026-12-29: the Yii3 bridge is the demand; the owner approved
      `apacheborys/keycloak-psr15-middleware` (public, baseline only); design TDD-006 §4.3, TASK-077.
      2026-12-29: done ([TASK-077](backlog/tasks/TASK-077-psr15-middleware.md), keycloak-psr15-middleware #1);
      0.1.0 released. 2026-12-30: 0.1.1 (core 0.2) and 0.1.2 (the no-token answer of the other apps,
      keycloak-psr15-middleware #3) released.
- [x] Stand: `laravel` (TASK-073, and later `yii3`) service with the same flow suite.
      2026-12-29: `laravel` done ([TASK-073](backlog/tasks/TASK-073-stand-laravel.md), #77): `make demo-laravel`,
      `make events-flow-laravel`, and the one-copy check; on bridge 0.1.1.
      2026-12-29: the Symfony app's commands in the Laravel app, with the same results, and the webhook checks
      `keycloak:events:webhook-check` and `keycloak:events:status` in all three apps: done
      ([TASK-074](backlog/tasks/TASK-074-laravel-commands.md), #78). `yii3` follows the Yii3 bridge.
      2026-12-30: `yii3` done ([TASK-079](backlog/tasks/TASK-079-stand-yii3.md), #85), on bridge 0.1.0.

## Step 6 — optional outbox for the app's writes to Keycloak (deferred)

The owner, 2026-12-30: in a later milestone, add an option. When it is on, the PHP app does not call Keycloak
directly for its writes; it sends them through a queue. Each team picks direct calls or the outbox. The design,
including how the writes stay transactional, waits for that milestone. Points to settle then (not decided):
- **What it covers:** user creation and password export, profile attributes, roles, deletion. The signing keys and
  token checks stay direct.
- **Atomicity:** a row in an outbox table, in the same database transaction as the app's own change. A queue that
  is not in that database (Redis, SQS, RabbitMQ) cannot join the transaction. A database-backed queue on the same
  connection (Messenger's Doctrine transport, Laravel's database queue) can.
- **Delivery:** a relay sends the rows at least once. Every write must then be safe to repeat:
  - create treats 409 as "look the user up";
  - update sends the whole state;
  - role changes and deletion are idempotent;
  - an exported hash must not overwrite a password the user has since changed in Keycloak.
- **Order and staleness:** the row names the operation and the user. The relay reads the current state when it
  sends, so no hash or personal data waits in the queue. It handles one user's rows in order, as
  keycloak-event-delivery 0.2 does.
- **Failures:** no distributed rollback. A write that Keycloak refuses for good (a duplicate email, a policy) is
  marked for an operator, with metrics and a retry command.
- **Consistency:** the app's state is ahead of Keycloak until the relay runs. A user created in the app cannot log
  in at once.
- **Echo:** Keycloak's events about these writes come back over event delivery. Listeners must recognise the app's
  own changes.

---

## Step 7 — catch-up on a schedule, in the background

M8, opened by the owner 2026-12-30 and closed by the owner 2026-12-30: [EPIC-010](backlog/epics/EPIC-010-catch-up-on-a-schedule.md),
[TDD-007](architecture/tdd/TDD-007-catch-up-on-a-schedule.md) (Accepted 2026-12-30, with the recommendations of §9), [TASK-082](backlog/tasks/TASK-082-catch-up-on-a-schedule.md).

Asked by the owner on 2026-12-30: a job runs in the background, for example every 10 minutes. It takes every event
since the previous run, and applies to the local copy, through the same handlers as the webhook, whatever push
missed.

What exists (ADR 0015, TDD-004 §4.9):
- `keycloak:events:catch-up` in all three bridges. It reads Keycloak's stored events from a saved cursor, with a
  60-second overlap for late commits. It hands them to the same parse, dedupe and dispatch as the webhook route.
  Events that push already delivered are dropped by the dedupe. The handlers read the user from Keycloak and are
  idempotent, so a replay changes nothing.
- The cursor is saved after each page, so a crash replays a page and loses nothing.
- Without a stored cursor the command fails instead of guessing. The first run takes `--since` or `--from-start`.
- `keycloak:events:reconcile` compares every user, as the last resort.

What is missing:
- [x] **Nothing runs it on a schedule.** Done in TASK-082: a recipe in each README, and a background runner in each
      stand app (profile `schedule`). The stand calls catch-up only from the event-flow checks. The docs say
      "for example every 5 minutes", without a recipe for each framework.
- [x] **No guard against overlapping runs.** Done in TASK-082: the core's `JobRunner` under each framework's lock. None of the bridges takes a lock. Two runs at once both dispatch. The
      dedupe checks and then writes, so a handler can run twice (harmless, as handlers are idempotent). The slower
      run can save an older cursor, and the next run re-reads those pages. On several hosts this happens every time.
- [x] **No health signal.** Done in TASK-082: the last run is recorded, and `keycloak:events:status` exits 1 when
      it is stale. Nothing records when catch-up last succeeded. If the scheduler dies, nobody notices.
      Once Keycloak's stored events expire (7 days suggested), only the full reconcile can recover.
      The same goes for a cursor lost with a cleared cache (`cache:clear` on deploy): every scheduled run then fails,
      as designed, and only an alert makes that visible.
- [x] **The safety net is not scheduled either.** Done in TASK-082: each recipe runs the reconcile daily. A transaction longer than the overlap, or an event that expired,
      needs the reconcile. A daily or weekly run is the usual answer.

Proposed (TASK-082; designed in TDD-007 rather than as a TDD-004 §4.9 amendment, because it spans the core and all three bridges, not only the bundle):
1. A lock around the run, taken from the framework: Symfony Lock, Laravel `Cache::lock` (with
   `withoutOverlapping()->onOneServer()` in the scheduler), and `yiisoft/mutex` in Yii3. The core takes an optional
   lock interface, so each bridge only adapts.
2. The last successful run is stored with the cursor and logged with its counts. `keycloak:events:check`, or an
   option of catch-up, exits non-zero when that run is older than a set limit, for monitoring.
3. A recipe for each framework in its README: the Symfony Scheduler or cron, Laravel's scheduler, cron for Yii3. The
   reconcile runs on a slower schedule.
4. On the stand each app runs catch-up in the background, every 10 minutes by default, and faster in the check. The
   check stops push delivery, changes users in Keycloak, waits for one scheduled run, and checks that each change
   reached the local copy exactly once. It also checks that a second, overlapping run does nothing.

## Step 8 — the stand console (M9)

M9, opened by the owner 2026-12-30 and closed by the owner 2026-12-31: [EPIC-011](backlog/epics/EPIC-011-stand-console.md),
[ADR 0017](architecture/adr/0017-stand-console-of-our-own.md) and [TDD-008](architecture/tdd/TDD-008-stand-console.md)
(Accepted 2026-12-30, with the recommendations of TDD-008 §9), spike [TASK-083](backlog/tasks/TASK-083-stand-console-spike.md) done.

Asked by the owner on 2026-12-30: a service on the stand that shows its processes live in a browser, and starts
existing commands from there. Off-the-shelf tools were weighed (ADR 0017); the owner chose Python.

- [x] The console reads the stand's own tables and Docker, and shows each Keycloak change on its way to every app's
      copy (TASK-084).
- [x] The console starts a fixed list of the stand's commands, safely (TASK-085).

Order: after M8, before EPIC-006 (owner, 2026-12-30), so that the migration work can be watched on the page.

## Step 9 — one pool of users, many apps (M10)

M10, opened and closed by the owner 2026-12-31: [EPIC-012](backlog/epics/EPIC-012-shared-user-pool-on-the-stand.md),
[ADR 0018](architecture/adr/0018-several-event-destinations-per-realm.md) and
[TDD-009](architecture/tdd/TDD-009-shared-user-pool.md) (Accepted 2026-12-31, with the recommendations of TDD-009 §9), spike
[TASK-087](backlog/tasks/TASK-087-shared-pool-spike.md) done.

Asked by the owner on 2026-12-31: the stand must show the pool of users all apps share. One app creates a user and
every other app is told; another app changes it, and a third deletes it, each with notifications.

- [x] The extension delivers a realm's events to several destinations, each on its own; 0.2 settings carry over;
      release 0.3.0 (TASK-088). Done 2026-12-31: PR #11 merged and v0.3.0 released, as the owner approved.
- [x] The stand: every app is a destination, writes with a client of its own, and has the pool commands (TASK-089).
- [x] The console: the author of each change, delivery per destination, the playground (TASK-090).

Order: before EPIC-006 (owner, 2026-12-31), which moves to M11.

## Review log

### 2026-12-31 — ADR 0019, ADR 0020 and TDD-010 accepted, with the owner's rule of boundaries

- The owner accepted the ADRs and TDD-010 with the recommendations of §9, and added a rule:
  - the app that makes a change writes it to Keycloak and keeps the Keycloak id for itself;
  - Keycloak tells every participant;
  - each participant keeps its own records, and fetches more from Keycloak itself if it needs it.
- The rule simplified the design:
  - every app drops its local hash on any `user.password_changed`, the app that made the change included;
  - the envelope needs no `clientId`, and the event-delivery 0.4 task is dropped;
  - tasks renumbered: TASK-091 to TASK-096.
- TDD-010 §4.0 records the rule; ADR 0020's decision, item 3, follows it.
- The owner asked to delete the stand's tombstones as well: 6,652 deleted copy rows went from the four apps' tables
  (`keycloak_user_copies WHERE deleted`).

### 2026-12-31 — M11 opened: bulk migration and a safe cut-over; ADR 0019, ADR 0020 and TDD-010 proposed

- The owner merged #97 (audit F3) and opened M11 with EPIC-006.
- At the owner's request, 27 old test users of the demo realm (`events-flow-…`, `upgrade-0-2-…`, an old `pool-…`
  and `multi-…`) were deleted through the admin API. The apps' copies follow through the events. The thousands of
  deleted copies kept by the apps' tables (tombstones) are left for the owner to decide.
- Proposed:
  - ADR 0019: a user is found by its Keycloak id, then by its local-id attribute; a 409 is a conflict, never a
    link; one run at a time.
  - ADR 0020: Keycloak owns the password from the export. The app forwards a change through an outbox and drops
    its hash on a change in Keycloak. A re-hash on login is not a change. (As proposed, this needed the envelope's
    `clientId` in event-delivery 0.4; see the next entry.)
  - TDD-010:
    - the core's `UserMigrator` and `keycloak:users:migrate` in the three frameworks;
    - `UPDATE_PASSWORD` for users without an exportable hash;
    - the legacy report and the pre-flight;
    - the argon2 cap in the hash extension;
    - `keycloak:migration:flow` on the stand.
  - Open questions: TDD-010 §9.
- Five-role review of the design:
  - Builder: a password changed while the migration creates that user fell between ADR 0019 and ADR 0020. Now the
    write-back is conditional on the exported hash; otherwise the user is deleted and retried (TDD-010 §4.1).
  - Sweeper: `--rate` dropped; one request at a time, or `--concurrency`.
  - Grower: a progress line, done of total, rate and time left, also in `JobStatus`.
  - Maintainer: forwarded passwords are encrypted with the app's key; the pre-flight checks `manage-users`.
- Found while writing the design: the event envelope does not name the client of a change (`Envelope` has id,
  type, time, realm, user, origin, Keycloak type). ADR 0020 needs it, so event-delivery 0.4 adds it.

### 2026-12-31 — Audit F3: realistic names in the stand's checks

- The owner approved the post-M10 audit (#96 merged) and F3.
- `App\Stand\Person` in the four apps (the Symfony copies identical, as `check-app-drift.sh` requires) gives
  `anna.kowalska4821` (Anna Kowalska, `…@example.com`). Four digits keep runs apart.
  - It is used by `keycloak:events:flow`, the functional suite and the role, JWT, mapper, local-id fallback and
    password-export flows.
  - A flow's change of first name gives another realistic first name. Its change of e-mail moves the address to
    `example.org`.
  - The functional suite still takes a base username, and first and last names, when they are given.
- `scripts/eventstand.py` has `person()` for the Python checks.
  - `test-laravel.py` and `test-yii3.py` make their users at `laravel.example.com` and `yii3.example.com`. The
    cleanup finds them by that domain.
  - Users of the old prefixes are no longer cleaned up by these checks.
- `test-app-parity.py` reads a person's name as `<person>`, as it reads ids as `<hex>`.
- Left as they were:
  - the events e2e, the fitness checks and `legacy-hash`, each in a realm of its own, which the console does not
    show;
  - the users `multi-…` and `upgrade-0-2-…` in the demo realm, left by the hand checks of TASK-088. No code makes
    them.
- Checks:
  - `make suite`, `suite-sf8`, `suite-laravel` and `suite-yii3` (with parity);
  - `test-events-flow.py` for symfony, laravel and yii3;
  - `pool-check`, `console-check`, `lint` and the drift check.
  - All green.
- Five-role review:
  - Builder: arrow functions cannot read `$this` in the flows' static closures, so the new first name is a local.
  - Sweeper: `Person` is repeated in the three apps, as the stand's other app classes are.
  - Maintainer: the cleanup now matches the domain exactly (`endswith`), not a substring.
  - Builder: a check's names end in four digits and the pool's in at most three, so `keycloak:pool` and the
    playground never reach a check's user.

### 2026-12-31 — Five-role audit of the whole codebase after M10

The owner merged #95 (TASK-088 to TASK-090 and the follow-up with realistic names), closed EPIC-012 and M10, and
asked for the audit the milestone rule requires.

What was covered:
- Read: what changed since the post-M9 audit: keycloak-event-delivery 0.3.0 (destinations, the outbox per
  destination, removed destinations, the tab of 0.2), and on the stand the per-app clients, the destinations
  script, `keycloak:pool` in the four apps, the console's author, destinations and playground, and the docs.
- Run:
  - `composer audit` in the four stand apps: none;
  - `pip-audit` on the console's pinned requirements: none;
  - Dependabot: no open alert on the seven PHP and stand repositories; the two Java extensions keep B2 and B3
    (event-delivery: micrometer-core and keycloak-parent; the hash provider: keycloak-parent), as before;
  - `check-one-copy.sh laravel yii3`: no copy in the bridges;
  - Keycloak 26.0.5 with `--features=declarative-ui` and the stand's jars, in a throwaway container: starts.

| # | Role | Finding | Action |
|---|------|---------|--------|
| F1 | Maintainer | `declarative-ui` was untested on Keycloak 26.0, the stand's other supported version (deferred by the follow-up of #95) | Closed: 26.0.5 starts with it and the extension; TASK-087 had shown the page there |
| F2 | Grower | The stand's manual (`docs/stand/running.md`) did not describe `make pool`, the per-app clients or where the destinations show in the admin console | Fixed here |
| F3 | Grower | The other stand checks still create technical names (`events-flow-…`, `upgrade-0-2-…`, `multi-…`), and the console shows them beside the pool's realistic ones | Done (approved by the owner 2026-12-31): see the next entry above, "Audit F3" |
| F4 | Maintainer | The 0.2 tab is to be removed "in a later version" (extension README), but no item tracks it | Added to the backlog below: remove the tab in 0.4 or later, once the stand's events suites switch transports on a page destination |
| F5 | Builder | No unit tests of `keycloak:pool` in the apps (deferred by TASK-089) | Unchanged: `make pool-check` and `make console-check` run all three actions in the four apps, and the refusals were checked by hand. Not library code |
| F6 | Maintainer | The four destinations share the stand's one webhook secret (deferred by TASK-089) | Unchanged: a stand choice, documented in TDD-009 §10; the extension stores a secret per destination |
| F7 | Maintainer | The outbox changeSet of 0.3 is tested on PostgreSQL only; whether the SQS client heals after its endpoint is recreated is unknown | Unchanged: documented in TDD-009 §10 and the extension's README |
| F8 | Grower | Post-M8 D1 (`lock_ttl` sentence in the bundle's and the core's docs) and E3 (`dependabot.yml`) are still open | Unchanged: on the backlog |

**EPIC-012 against its criteria:**
1. Four destinations, each delivered on its own; one down does not delay the others: met (TASK-088, on the stand).
2. A realm of 0.2 delivers after the upgrade without being set up again: met (TASK-088: three pending rows delivered).
3. Created by one app, changed by a second, deleted by a third, every copy written in all four: met (`make pool-check`).
4. The console names the author and shows each destination's delivery: met (`make console-check`, browser).
5. The playground runs only the fixed commands, with the name checked on the server: met (`make console-check`).

Next, as the owner ranked it: EPIC-006, bulk migration and a safe cut-over (M11).

### 2026-12-31 — TASK-089 and TASK-090: one pool, four apps, on the stand and in the console

- The owner approved: PR #11 merged and keycloak-event-delivery v0.3.0 released. The stand pins 0.3.0.
- TASK-089:
  - each app has a client of its own, and its writes carry it;
  - `make pool` makes every app a destination: three page destinations beside the tab, which serves the Symfony
    app;
  - `keycloak:pool` in each app; `make pool-check`.
- TASK-090:
  - the console shows the author of each change and its own receipt, and each destination's delivery and rows;
  - a playground runs `keycloak:pool` in an app, with the name checked on the server.
- Checks: listed in TASK-089 and TASK-090, all green.
- Five-role review:
  - Grower: after a create, the playground offers update, so a second click no longer tries the same create.
  - Maintainer: `console-check` now also checks that the console's role is refused client secrets. The console's
    grants need event-delivery 0.3, which the stand pins.
- Deferred to the post-M10 audit:
  - each destination with its own webhook secret (all share the stand's one now);
  - unit tests of `keycloak:pool` in the apps (the stand checks cover them).

### 2026-12-31 — PR #95 follow-up: realistic names, the destinations page in the admin console

- The owner asked where the extensions' settings show in Keycloak, and for realistic test names.
- The stand's Keycloak runs with `declarative-ui`, so realm → Configure → *Event destinations* shows the page of
  0.3; Realm settings → *Event delivery* shows the tab of 0.2. README says where to look.
- The playground's users are `first.last` (e-mail `first.last@example.com`); an update gives another last name.
  Update and delete touch only a user with the pool's e-mail.
- Checks: `console-test` (38), `lint`, `pool-check`, `console-check` with the playground, the command's refusals,
  and the admin console and the stand console in the browser. All green.
- Five-role review: no finding to fix. Deferred to the post-M10 audit:
  - `declarative-ui` not yet started on Keycloak 26.0 (the stand's other supported version);
  - the other checks still make technical names (`events-flow-…`, `upgrade-0-2-…`), which the console shows too.

### 2026-12-31 — TASK-088 built: several destinations per realm (event-delivery PR #11)

- The extension has a page *Event destinations*, and one outbox row per enabled destination. Delivery, order per
  user, retries, the bound and the circuit breaker work per destination. The 0.2 tab is read as `default`.
  changeSet `evd-outbox-4`.
- Checks: local CI on 26.0.5 and 26.8.4. On the stand: an upgrade from 0.2 with waiting rows; four destinations,
  one of them down; `events-flow`, `events-e2e`, `events-fitness` and `console-check` — details in TASK-088.
- Five-role review:
  - Builder: a transport that throws was retried and never logged. It now logs at WARN, found when SQS and
    Pub/Sub failed once on the stand after the Docker restart (cause unknown, fine after a node restart).
  - Sweeper: the unused `settingsOf` was removed.
  - Maintainer: the way back to 0.2 needs an empty outbox (CHANGELOG). The changeSet is tested on PostgreSQL only.
  - Grower: the page and the log name destinations. While a 0.2 tab and a page destination point at one target,
    events go there twice (README).
- Deferred:
  - the Testcontainers tests of TDD-009 §5 (TDD-009 §10; the stand script in TASK-089);
  - whether a cached SQS client heals after its endpoint is recreated (observed once, not reproduced).

### 2026-12-31 — M10 opened: one pool of users, many apps; spikes done, ADR 0018 and TDD-009 proposed

- The owner merged #93 and closed EPIC-011 and M9. Asked for the bulk migration next, then, on seeing the stand,
  for the pool of users that all apps share: one app creates a user, every other app is told; another changes it,
  a third deletes it. The owner put this first (M10) and moved EPIC-006 to M11.
- Spike for EPIC-006, TASK-086 (realm `spike-m10`, deleted):
  - one request per user, 4 at once: 274 users/s, an error and an id per user;
  - `partialImport` is faster (~400/s) but fails a whole batch on one bad user, and `OVERWRITE` changes ids;
  - 20 first logins at once with PHP's default argon2id overloaded the stand (the deferred argon2 cap is now in
    EPIC-006);
  - Keycloak cannot make an attribute unique; every imported user emits an admin event.
- The owner on the numbers: delays of seconds are normal in everyday work; a migration runs at a controlled pace and
  retries a failure such as a PostgreSQL problem. Recorded in EPIC-006.
- Spike for M10, TASK-087: a list of destination components (`UiPageProvider`) works on Keycloak 26.0.5 and 26.8.4,
  with validation, masked secrets and an admin console page; admin events record their client, and the four apps
  share `backend`.
- Incident: two throwaway Keycloaks started at once next to the stand exhausted the Docker VM's memory; the owner
  restarted Docker. The stand came back by itself. Such checks now run one Keycloak at a time with a capped heap.
- Proposed: ADR 0018 (an outbox row per destination) and TDD-009; EPIC-012 with TASK-088 to TASK-090.
- Five-role review:
  - **Prototyper.** The spike's numbers come from the stand, two nodes in one Docker VM: an order of size, not a
    capacity plan. The re-check of admin events on 26.0 stays in EPIC-006.
  - **Builder.** Found in review and fixed in TDD-009: a waiting row without a destination after the upgrade (now
    dead with a reason; 0.2 would let it wait forever), the rows of a deleted destination (`preRemove`), and a failed
    insert of N rows (logged and counted; the apps' catch-up closes the gap).
  - **Sweeper.** Option B was rejected for its joins; the pool commands stay in the stand apps, not the libraries.
  - **Grower.** The playground fills in a name, offers existing playground users, and marks an app's receipt of its
    own change.
  - **Maintainer.** Four clients with the same minimal roles as `backend` (ADR 0009); secrets per destination,
    masked by Keycloak and kept out of the console's view; the way back to 0.2 needs an empty outbox, and the
    CHANGELOG will say so.
- The owner accepted ADR 0018 and TDD-009 with the recommendations of TDD-009 §9 (2026-12-31).

### 2026-12-30 — Five-role audit of the whole codebase after M9

The owner merged #92 (TASK-084, TASK-085) and asked for the audit the milestone rule requires.

What was covered:
- Read: the stand console (`console/`: model, sources, poller, server, commands, Docker client, page), its grants
  script and check, and what changed elsewhere since the post-M8 audit (nothing outside the stand).
- Run:
  - `pip-audit` on the console's pinned requirements: none;
  - `composer audit` in the four stand apps: none;
  - Dependabot: no open alert on the seven PHP and stand repositories; the Java extensions keep B2 and B3;
  - `check-one-copy.sh`: no copy in the bridges;
  - after the fixes: `make console-test` (33 unit tests), `make console-check`, `make lint`.

| # | Role | Finding | Action |
|---|------|---------|--------|
| E1 | Builder, Maintainer | **One stuck browser tab froze the console.** When a page's queue was full, the hub dropped the page with a blocking `put`. The poller and the commands publish through the hub, so the whole console stopped. Reproduced with a queue of two | Fixed here: the page's queue is emptied and the end marker put without blocking. A unit test proves that `publish` returns and the page gets nothing more |
| E2 | Maintainer | `console-grants.sh` named the databases `symfony8`, `laravel` and `yii3` itself, while compose reads them from `.env` | Fixed here: the same variables and defaults as `docker-compose.yml` |
| E3 | Maintainer | No repository has a `dependabot.yml`: alerts come through the dependency graph (it reads `console/requirements.txt` too), but no version updates are opened | Unchanged: on the backlog with the setup-php pin |
| E4 | Prototyper | The console matches a copy write to an event by user and type; two writes inside one poll show as one | Unchanged: documented in TDD-008 §11 and on the page's purpose (to watch, not to record) |
| E5 | Maintainer | Docker's API cannot stop an `exec`: a command silent for 5 minutes is left running | Unchanged: documented; the page says so |
| E6 | Maintainer | The console runs as root in its container, to read the Docker socket | Unchanged: documented (TDD-008 §4.5); port on 127.0.0.1, opt-in, fixed commands |
| E7 | Grower | Post-M8 D1: the sentence about `lock_ttl` above the longest run is still missing from the bundle's and the core's docs | Unchanged: with their next PR |

**EPIC-011 against its criteria:**
1. `make console` starts it; the page shows the services and their state: met.
2. A change shows within 3 seconds, with its receipt and copy write in each app: met for the app that push delivery
   reaches (the realm pushes to one app; the others receive through their catch-up). The stand check sees the
   six changes of a flow arrive within about a second each.
3. Repeats show as `×N`; a dead outbox row shows with its error: met (137 dead rows from the failure tests show).
4. The listed commands run with their output; anything else is refused: met (`make console-check`).
5. No secret on the page, localhost only, no command from another site: met (column grants, view without the secret,
   `Host`, `Origin`, token).

The owner approved the audit and closed EPIC-011 and M9 (2026-12-31). Next, as the owner ranked it: EPIC-006, bulk migration and a
safe cut-over (M10).

### 2026-12-30 — TASK-084 and TASK-085 built: the stand console

- `console/`: Python 3.13, `psycopg` 3.3.11 pinned with hashes, the rest from the standard library; one HTML page with
  plain JavaScript and SVG. `make console`, `make console-test` (32 unit tests), `make console-check`; `make lint`
  covers it (ruff, hadolint, shellcheck for the grants script).
- On the stand with all four apps: the page shows the services, the push target, each change from Keycloak with its
  receipt and copy write, the outbox, the search, and the commands with their output. `make console-check` green.
- As built, and where it differs from the design: TDD-008 §11.
- Five-role review:
  - **Prototyper.** The copy write is matched to an event by user and type; two writes inside one poll show as one
    (TDD-008 §11, item 5). Good enough to watch; not a record.
  - **Builder.** Found while building: the realm pushes to one app, so the first check expected receipts where none
    come, and the flow in another app would only time out. The console now reads the push target, and the server
    refuses the flow elsewhere. Found in review: a hung query could stall the poller (now `statement_timeout`), and
    the connection string was built by hand (now `make_conninfo`).
  - **Sweeper.** One dependency, no framework, no build step for the page. The containers' ids stay on the server.
  - **Grower.** Found in review: an unreadable database left the page silent; the header now names it. The search
    lists the newest users first.
  - **Maintainer.** The grants are by column, and the check proves the refusals. The delivery secret is behind a
    view. `Host`, `Origin` and a per-start token guard the commands; the port is on 127.0.0.1. Docker cannot stop an
    `exec`, so a silent command is left running after 5 minutes, and the page says so.

### 2026-12-30 — M9 opened: the stand console; spike done, ADR 0017 and TDD-008 proposed

- The owner closed M8, ranked the next work (the console first, then EPIC-006) and opened M9 with Step 8, in
  Python.
- Spike [TASK-083](backlog/tasks/TASK-083-stand-console-spike.md): the logs hold little, but five tables hold the
  whole chain, and the admin event id is the apps' event id. No change to the apps is needed.
- [ADR 0017](architecture/adr/0017-stand-console-of-our-own.md) (Proposed): a console of our own rather than
  Dozzle, Grafana with Loki, Jaeger or Rundeck, because none of them shows the chain and only some run commands.
- [TDD-008](architecture/tdd/TDD-008-stand-console.md) (Proposed), with three questions in §9 and its five-role
  review in §10. Found in that review: the `postgres-init` scripts run only on an empty volume, so the read-only
  role gets its own idempotent script; the page must not read `representation`, `details_json` or `payload`, which
  can hold user data; a user's own change is a user event, so the poller reads user events too; the Docker socket is root, so the commands get `Host`, `Origin` and token checks.
- The owner accepted ADR 0017 (option A) and TDD-008 with the recommendations of §9, and merged #91.
  TASK-084 starts.

### 2026-12-30 — Five-role audit of the whole codebase after M8

The owner merged #89 (TASK-082) and asked for the audit the milestone rule requires. Before the merge the stand
passed in a fresh `git clone` (project `kc-t82`): `make demo` and `make catch-up-schedule` green. Its volumes are
left for the owner.

What was covered:
- Read: core 0.3 (`JobRunner`, `JobReport`, `CacheJobStatusStore`), the three lock adapters (Symfony
  `LockFactory`, Laravel `LockProvider`, `yiisoft/mutex`), the bridges' status commands and recipes,
  `docs/stack.md`, CLAUDE.md, and the post-M7 findings still open.
- Run:
  - `composer audit` in the four stand apps: none;
  - Dependabot: no open alert on the PHP repositories; the two Java extensions keep the alerts of B2 and B3;
  - `check-one-copy.sh`: 40 core declarations, no copy in the bridges;
  - no branch and no pull request left open in the seven PHP repositories, no branch alias and no
    `minimum-stability` change left in any `composer.json`.
- Guards that still hold: the client's exceptions carry no response body, so the last error that the status
  store keeps and `keycloak:events:status` prints holds no secret; the lock and status keys hash the realm.
- Post-M7: C5 (the outage paragraph in the middleware's and the Yii3 bridge's READMEs) and C6 (TDD-006 §5
  amended) are closed.

| # | Role | Finding | Action |
|---|------|---------|--------|
| D1 | Maintainer | **One `lock_ttl` serves both jobs.** A run longer than it, on a store whose locks expire (Redis, Laravel's cache stores, Symfony's expiring stores), loses its lock without notice, and the next run starts beside it. A reconcile of a large realm can outlast 900 s. Harmless, as handlers are idempotent, but it doubles the load. The Laravel README says to keep the TTL above the longest run; the bundle's and the core's docs do not | `docs/stack.md` rule 8 says it now. Backlog: the same sentence in the bundle's and the core's docs with their next PR; a TTL per job only if someone asks |
| D2 | Grower, Maintainer | `docs/stack.md` had no rule for running the jobs on a schedule: the shared lock, the TTL, a killed run, the alert | Fixed here: rule 8 |
| D3 | Maintainer | CLAUDE.md named three of the nine sibling repositories | Fixed here: all nine, with a pointer to `docs/stack.md` |
| D4 | Maintainer | Symfony 8 turns on `flock` by itself, which keeps runs apart on one host only. The bundle cannot see the store | Unchanged: documented in the bundle and now in rule 8; a warning stays deferred |
| D5 | Builder | If the status store fails after a job succeeded, the command exits 1 and no failure is recorded. The cursor lives in the same store, so the job itself usually fails first | Accepted as it is: the exit code still raises the alarm |
| D6 | Maintainer | The Java extensions' Dependabot alerts (B2, B3) are unchanged: the Keycloak 26.0.5 build baseline, not in the jars | Unchanged: dismissing them is the owner's call |
| D7 | Prototyper | No Mezzio or Slim app runs the PSR-15 middleware (post-M7 C8) | Unchanged: on demand |
| D8 | Grower | The health signal is the status command's exit code. There is no metric to scrape; each run logs its counts at INFO with the job and realm as context, which log-based metrics can use | Unchanged: on demand |
| D9 | Sweeper | Nothing temporary is left from M8: no branch aliases, no draft pull requests, no stale remote branches. The stand's `hold-lock` command is stand-only and says so | None |

**EPIC-010 against its criteria:**
1. Changes reach each app's copy through the scheduled run, each once: met (`make catch-up-schedule`, all three
   apps, and in the fresh clone for Symfony).
2. An overlapping run reports and exits 0: met.
3. The status command exits 0, then 1 once stale: met.
4. The lock, the status and the run logic live only in the core: met (`check-one-copy.sh`).

The owner approved the audit and closed EPIC-010 and M8 (2026-12-30). Next in the roadmap: Step 6, the outbox, is deferred by the
owner; the backlog holds C8, Dependabot B2/B3, the setup-php pin, ADR 0007 C and the EPIC-006 items.

### 2026-12-30 — TASK-082 released; the stand on the releases; the nginx flake found and fixed

- The owner approved the releases. Merged and tagged in order, each with a GitHub Release: keycloak-bridge-core
  0.3.0 (#4), keycloak-psr15-middleware 0.1.3 (#4), laravel-keycloak-bridge 0.3.0 (#4), yii3-keycloak-bridge 0.2.0
  (#2), symfony-keycloak-bundle 0.8.0 (#43). Before each release the package was switched from the temporary branch
  aliases to the released versions, and its local CI ran green on that commit (the Yii3 bridge on PHP 8.4 and 8.5,
  as its matrix says: yiisoft/router stops at 8.5).
- The stand runs the releases. Each app now requires directly the packages it uses: the client and the core, and in
  the Yii3 app the PSR-15 middleware. Before, only the bridge was listed and the rest came with it. The locks were
  regenerated: our packages, and patch updates of laravel/framework (13.50) and of symfony (8.2.3, 7.4.28).
- The `events-flow` flake of the previous entry, now proven: nginx 1.25 resolved the Keycloak nodes once, at start.
  `make events-up` recreates the nodes with new addresses, so nginx answered 502 ("no live upstreams") and the wait
  for port 8080 timed out. In the first regression on the releases this failed `events-flow`, `catch-up-schedule`
  and `demo-sf8`. Fix: nginx 1.28 (stable), Docker's resolver every 5 s, and `resolve` on the upstream servers.
  Checked by recreating both nodes without touching nginx: port 8080 kept answering.
- Regression on the releases, after the fix: `demo`, `events-flow`, `catch-up-schedule`, `demo-sf8`, `demo-laravel`,
  `events-flow-laravel`, `catch-up-schedule-laravel`, `demo-yii3`, `events-flow-yii3` and `catch-up-schedule-yii3`
  green (the first run on nginx 1.27; `events-flow` and `catch-up-schedule` again on 1.28).
- Step 7's four items ticked; TASK-082 done. EPIC-010's criteria are met; closing the epic and M8 waits for the
  owner and for the audit after M8.
- Five-role review:
  - **Prototyper.** Nothing temporary is left: no branch aliases in the packages or the stand.
  - **Builder.** The direct requires above; `composer validate` is clean for all four apps.
  - **Sweeper.** The release notes are the changelog sections; no other copy.
  - **Grower.** The READMEs give the new versions to install; the bundle's CHANGELOG says how to upgrade from 0.7.
  - **Maintainer.** nginx moved off 1.25 to the stable 1.28 line rather than to mainline 1.27. The images are pinned
    by tag, not by digest, as all the stand's images are.

### 2026-12-30 — TASK-082 built: catch-up on a schedule (draft PRs, releases wait for the owner)

- Draft PRs: keycloak-bridge-core#4 (0.3.0), laravel-keycloak-bridge#4 (0.3.0), yii3-keycloak-bridge#2 (0.2.0),
  keycloak-psr15-middleware#4 (0.1.3), symfony-keycloak-bundle#43 (0.8.0). Local CI green on PHP 8.4, 8.5 and 8.6
  (the bundle also on Symfony 7.4 and 8.2), with the temporary `dev-<branch> as <version>` aliases.
- The stand: the opt-in background runners (profile `schedule`) and `make catch-up-schedule` are green in all three
  apps. Each change arrives once without push, a run started while the lock is held is skipped, and
  `keycloak:events:status` gives OK, then STALE. Parity: 12 commands give the same results in the three apps.
  Regression: `make demo`, `demo-sf8`, `demo-laravel`, `demo-yii3`, `events-flow`, `events-flow-laravel` and
  `events-flow-yii3` green. On its first try `events-flow` failed on the webhook path ("created" within 30 s),
  right after `events-up` recreated Keycloak, and passed when run again. That is probably the known stale nginx
  upstream; not proven.
- As built, and where it differs from the design: TDD-007 §11.
- Five-role review:
  - **Prototyper.** The stand's `keycloak:events:hold-lock` stands in for two runs that would overlap by luck. The
    hold is recorded as a run ("held N"), so the status after it says OK without a catch-up. This is stand-only and
    stated in the command.
  - **Builder.** Found while testing:
    - the stand apps already had a `keycloak:events:status` (renamed `keycloak:events:copies`);
    - a race in the new flow path: the copy reads the user from Keycloak, so a delete during a run marked it early.
      The flow now waits for the events.
    - Laravel's cache lock outlives a killed run until `lock_ttl`. The stand uses 60 s, the check waits for the lock,
      and the Laravel README now says so.
  - **Sweeper.** The bundle drops the 0.7 layer: aliases, compiler pass, old-name sink, the dead reason code, and
    `symfony/event-dispatcher`. The run logic stays in the core; each bridge has one adapter and one command.
  - **Grower.** Each README has a recipe that can be copied, and the status command fits a health check. Laravel's
    scheduler starts a sub-minute job at the next full minute, so the first stand run can take up to 60 s.
  - **Maintainer.** Symfony 8 turns `lock.factory` on with the `flock` store, which works on one host only. The
    bundle cannot see the store, so it cannot warn. Its docs now say so and name shared stores (deferred: a warning,
    if Symfony ever exposes the store). The stand's aliases must go before merging: the releases first.

### 2026-12-30 — M7 closed; M8 opened with catch-up on a schedule

- The owner merged #87, closed EPIC-009 and M7, and opened M8 with Step 7.
- EPIC-009 against its criteria: 1 (Laravel) and 2 (Yii3) met, as in the post-M7 audit. Criterion 3 (no
  duplication) is met since TASK-081: the one-copy check reads both cores and finds no copy.
- The post-M7 audit (#86) stands as the audit after this milestone. TASK-081, its follow-up, had its own five-role
  review.
- [EPIC-010](backlog/epics/EPIC-010-catch-up-on-a-schedule.md) and [TASK-082](backlog/tasks/TASK-082-catch-up-on-a-schedule.md) are added. [TDD-007](architecture/tdd/TDD-007-catch-up-on-a-schedule.md) was Proposed, with four questions (§9); the owner accepted it with the recommendations the same day, and TASK-082 started.

### 2026-12-30 — TASK-081 released; catch-up on a schedule recorded

- The owner approved the releases:
  - laravel-keycloak-bridge 0.2.0 (#3);
  - symfony-keycloak-bundle 0.7.1 (#42).
- The stand moved from the PR branches to these releases, and `docs/stack.md` shows one line of versions.
- Fresh clone with empty volumes (`COMPOSE_PROJECT_NAME=kc-t81`): `make demo`, `make demo-laravel` and
  `make demo-yii3` are green. The one-copy check finds no other copy, and app parity is 10/10 for both pairs.
- Step 7 added at the owner's request: catch-up on a schedule, in the background. The command and its cursor exist.
  Missing: the schedule, a guard against overlapping runs, and a health signal. Proposed as TASK-082. The owner
  decides whether it goes before M7 is closed.

### 2026-12-30 — The owner's decisions on the post-M7 audit

- The owner merged #86 and accepted its recommendations:
  - C1/C9: TASK-081, laravel-keycloak-bridge 0.2 on core 0.2 and client 0.9, before M7 is closed;
  - C6: TDD-006 §5 is amended with the measured outage answer;
  - C4: the profile README is updated.
- Step 6 added: an optional outbox for the app's writes to Keycloak, for a later milestone (deferred).
- The profile README was updated (apacheborys/apacheborys #2, merged).
- [TASK-081](backlog/tasks/TASK-081-laravel-on-core-02.md) in review:
  - laravel-keycloak-bridge #3 (0.2.0 proposed), on core 0.2's `BridgeServices`, without the two copies;
  - symfony-keycloak-bundle #42 (0.7.1 proposed), which accepts core 0.2 and client 0.9;
  - all four stand apps on client 0.9.0 and core 0.2.0;
  - `check-one-copy.sh` lists no known copy;
  - passed: the full suite of every app, the three event flows, the outage check and `make lint`;
  - found on the stand and fixed: the 0.2 provider had dropped the `CallsignValuePrefixer` entry.

### 2026-12-30 — Five-role audit of the whole codebase after M7

The owner merged #85 (TASK-079) and asked for the audit the milestone rule requires.

What was covered:
- Read: the four new packages (core 0.2, the Laravel bridge, the PSR-15 middleware, the Yii3 bridge), the bundle's
  HTTP wiring, the stand's three apps, `docs/stack.md`, the packages' READMEs and the owner's profile README.
- Run:
  - `composer audit` in the four stand apps: none;
  - Dependabot: no open alert on the PHP repositories. The two Java extensions keep the alerts of B2 and B3 (post-M6
    audit);
  - after the fixes: `make suite`, `jwt-policy`, `suite-sf8`, `suite-laravel`, `events-flow`,
    `events-flow-laravel`, `test-yii3.py` and `make lint`, all green.

| # | Role | Finding | Action |
|---|------|---------|--------|
| C1 | Builder, Sweeper | **The one-copy check was blind to core 0.2.** It read the core from the Symfony app, which is core 0.1. laravel-keycloak-bridge 0.1.1 still declares `BridgeConfig` and `ConfigReader`, which moved into core 0.2 (TASK-080). Its service provider also repeats the assembly that `BridgeServices` now does, about 300 lines. EPIC-009 criterion 3 ("no code is duplicated between the bridges") holds only for core 0.1 | Fixed here: `check-one-copy.sh` reads every installed core. It prints the two Laravel copies as known copies, and any other copy fails the check. Proposed for the owner: TASK-081, laravel-keycloak-bridge 0.2 on core 0.2 (`BridgeConfig`, `BridgeServices`) and client 0.9. The known entries go with it |
| C2 | Maintainer | **The Symfony apps waited 60 s for a key during a Keycloak outage.** The bundle uses the app's PSR-18 client. The stand built a bare `Psr18Client` without timeouts, so it waited `default_socket_timeout` | Fixed here: both Symfony apps set `framework.http_client.default_options` (5 s idle, 10 s at most), and `keycloak.psr18_client` wraps `@http_client`. `test-yii3.py` now requires all three apps to refuse an uncached key within 15 s, and they do. `docs/stack.md` rule 7 tells operators to do the same. The bundle's quick start gets the same advice with its next PR |
| C3 | Grower | `docs/stack.md` was stale: client 0.8.0, core 0.1.0, and none of the Laravel bridge, the middleware or the Yii3 bridge | Fixed here. It now lists the eight packages and the two lines of versions. Rule 7 covers timeouts and the fail-closed outage |
| C4 | Grower | The owner's GitHub profile README still says that Yii3 and the PSR-15 middleware are "in progress" | Waits for the owner's approval: it is public content |
| C5 | Grower | The READMEs of the PSR-15 middleware and the Yii3 bridge list 503 `keycloak_unavailable`. Unlike the Laravel bridge's README, they do not say that an outage refuses an uncached key with 401 | Backlog: one paragraph in each, with their next PR |
| C6 | Prototyper | TDD-006 §5 expected 503 for an outage. The stand measured 401 `token_validation_failed` (TASK-079, as built) | Proposed for the owner: amend TDD-006 §5 to record the measured answer. Not self-approved |
| C7 | Sweeper | 50 unused imports in the stand apps: 48 in the Laravel app, left from its port, and one each in the two Symfony apps | Removed. The suites above pass |
| C8 | Prototyper | No Mezzio or Slim app runs the PSR-15 middleware. It is proven only inside the Yii3 bridge, and through its own tests | Unchanged: on demand, as TDD-005 §9 Q4 says |
| C9 | Maintainer | Two lines of versions. The bundle 0.7 and the Laravel bridge 0.1 are on client 0.8 and core 0.1. The Yii3 bridge is on client 0.9 and core 0.2 | Recorded in `docs/stack.md`. The bundle can accept core 0.2 cheaply, because it uses only core 0.1 API. Proposed with C1 |

The guards still hold:
- the webhook body is capped at 64 KiB;
- signatures are compared with `hash_equals`, and the signature header is capped;
- no secret is logged.

**EPIC-009 against its criteria:**
1. Laravel: met.
2. Yii3: met.
3. No duplication: met for the core 0.1 API, except the two Laravel copies of C1.

The owner decides whether to close M7 now with C1 deferred, or after TASK-081.

### 2026-12-29 — #79 merged; `keycloak-psr15-middleware` created; TDD-006 proposed

- The owner merged #79 and agreed with TASK-075's recommendations.
- `apacheborys/keycloak-psr15-middleware` was created, public, with the baseline and settings of
  `yii3-keycloak-bridge`. It has no code and no workflow yet.
- [TDD-006](architecture/tdd/TDD-006-psr15-middleware-psr16-and-yii3.md) (Proposed) covers:
  - client 0.9.0 with `SimpleCachePool` (PSR-6 over PSR-16);
  - the PSR-15 middleware and webhook handler;
  - the Yii3 bridge: `yiisoft/config` plugin, authentication, events, commands, and an export source the app
    implements;
  - the stand's `yii3` app with three-app parity and a Keycloak outage check.
- Five-role review in TDD-006 §10. Found: the Laravel bridge's later move to `SimpleCachePool` changes stored
  cache keys (now in §8, with an upgrade note); `local_user_not_found` is not a core reason (§9 Q5).
- The owner accepted TDD-006 with the five recommendations of §9 and merged #80. TASK-076 (client 0.9.0) starts.
- [TASK-076](backlog/tasks/TASK-076-client-psr16.md) is in review. The five-role review found that a failing
  PSR-16 store threw through the pool, where symfony/cache's adapter degrades. Fixed: a read is a miss, and the
  failure is logged without the store's message.
- The owner merged keycloak-php-client #58 and approved the releases: client 0.9.0, then core 0.1.1
  (`^0.8 || ^0.9`, tests pass on both; its README no longer says "no release yet").
- The owner asked to refresh the GitHub profile (`apacheborys/apacheborys`, PR #1, merged): it now lists the
  whole toolkit. The repositories keycloak-cluster, keycloak-php-client and symfony-keycloak-bundle got
  descriptions.
- Next: TASK-077, `keycloak-psr15-middleware` 0.1.0.
- [TASK-077](backlog/tasks/TASK-077-psr15-middleware.md) is in review (keycloak-psr15-middleware #1): the JWT
  middleware and the webhook handler, at a 100% mutation floor. Infection and the review removed a pair check
  and a constant (TDD-006 §4.3.1, as built). A run against a real Keycloak comes with TASK-078 and TASK-079.
- The owner merged it; 0.1.0 is released. Found at the release: the new repository lacked the `main` and `tags`
  rulesets and the Actions limits of the others. They were copied from `yii3-keycloak-bridge`.
- Next: TASK-078, the Yii3 bridge.
- TASK-078, step 1: the `yiisoft/config` plugin merges a vendor package's `params`, `di` and console commands
  into a fresh `yiisoft/app-api` app, and the app's params override them recursively. The template has no
  `yiisoft/auth`, `yiisoft/cache` or `yiisoft/security`.
- Found at that step: about 470 lines of the Laravel bridge (its config parser and its service assembly) have no
  Laravel code, and the Yii3 bridge needs them. The owner chose to move them into the core 0.2.0 (TDD-006 §4.6,
  §9 Q6). [TASK-080](backlog/tasks/TASK-080-core-shared-assembly.md) is in review (keycloak-bridge-core #3).
  Deferred: the core's Infection floor from 94 to 95.
- 2026-12-30: the owner merged it; keycloak-bridge-core 0.2.0 is released. Next: TASK-078 on the core `^0.2`.
- [TASK-078](backlog/tasks/TASK-078-yii3-bridge.md) is in review (yii3-keycloak-bridge, branch
  `feat/task-078-yii3-bridge`). It needs keycloak-psr15-middleware #2 (core `^0.1 || ^0.2`) released as 0.1.1.
  - Local CI passed on PHP 8.4 and 8.5: 57 tests, line coverage 98.88%, covered MSI 100%. It ran with the
    middleware taken from its PR branch.
  - `yiisoft/router` 4.1 does not allow PHP 8.6, so the bridge has no 8.6 lane. `scripts/ci-local.sh` now reads
    the PHP versions from a library's `ci.yml`.
  - Five-role review (2026-12-30):
    - Prototyper: no run against a real Keycloak yet. It comes with TASK-079.
    - Builder: the deprecated `yiisoft/auth` and `yiisoft/router` APIs were replaced (TASK-078, as built).
      Infection found untested command lines and exit codes; the tests now cover them.
    - Sweeper: the option parser's `array_unique`/`array_values` became one loop. The `@var` that Rector found
      unused was removed.
    - Grower: the README shows the wiring, the params, and a `yiisoft/db` export source that also serves the
      reconcile.
    - Maintainer: when `markExported()` fails after Keycloak created the user, the rerun gets a conflict. The
      Laravel bridge has the same limit. Now in the README. Deferred: making the export link an existing Keycloak
      user in both bridges, with the bulk migration (EPIC-006).
- The owner merged keycloak-psr15-middleware #2; 0.1.1 is released. The bridge's local CI passed again against
  the release, on a fresh clone of yii3-keycloak-bridge #1.
- [TASK-079](backlog/tasks/TASK-079-stand-yii3.md) is in review as a draft (branch `feat/task-079-stand-yii3`): the
  stand's `yii3` app with the other apps' commands.
  - Passed: `make suite-yii3`; the three-app parity check (10 of 10 commands); `make events-flow-yii3` (5 of 5
    paths).
  - Found and fixed: the middleware answered a request without a token unlike the other apps
    (keycloak-psr15-middleware #3, proposed 0.1.2). The Yii3 bridge did not bind the catch-up cursor store
    (yii3-keycloak-bridge #1).
  - As built: with Keycloak down, a cached key still verifies, and an uncached one gets 401
    `token_validation_failed`, not the 503 TDD-006 §5 expected.
  - Five-role review (2026-12-30), in TASK-079. Deferred:
    - an HTTP client timeout for the Symfony apps, which wait 60 s for a key during an outage;
    - the Laravel app's unused imports.
- The owner merged keycloak-psr15-middleware #3; 0.1.2 is released. The Yii3 bridge requires `^0.1.2`, and its local
  CI passed (59 tests). `make suite-yii3` passed again on the release. Five-role review of this release step
  (2026-12-30): no findings.
  - Checked: the CHANGELOG compare links; the stand's lock (middleware 0.1.2 at the merge commit, the bridge at
    f32a966); the bridge's consumer test takes the middleware by its constraint.
  - The ruleset that restricts tag creation let the owner's token through.
- The owner merged yii3-keycloak-bridge #1; 0.1.0 is released (GitHub tag only). The owner merged #84 (the TASK-078
  docs). TASK-079 moves to the bridge `^0.1`. `make demo-yii3` passed on a fresh clone with empty volumes (kc-t79); #85 is out of
  draft.

### 2026-12-29 — TASK-073 and TASK-074 done; the Yii3 spike opens

- The owner merged #77 and #78. The Laravel side of M7 is in place:
  - the core;
  - the bundle on the core;
  - laravel-keycloak-bridge 0.1.1;
  - the stand's `laravel` app with the Symfony app's commands.
- [TASK-075](backlog/tasks/TASK-075-yii3-spike.md), the Yii3 spike on the core, is done. The core works
  unchanged: JWT, mapping a plain entity, bootstrap, export of a `yiisoft/security` hash with the first login,
  and the webhook with Yii's PSR-14 dispatcher.
- Found:
  - `yiisoft/auth`'s `Authentication` middleware loses the failure reason and cannot answer 503. The PSR-15
    middleware (TDD-005 §9 Q4: its own package, on demand) now has its demand.
  - Yii3 has no standard user store, so the app provides the users to export.
  - Client PSR-16 support (§9 Q1) is due before the Yii3 bridge.
- Waiting for the owner: creating `keycloak-psr15-middleware`, then TDD-006 (Proposed).
- Still deferred until the owner decides on a 0.1.2: the bridge patch for `keycloak:users:export` and classes
  that are not Eloquent models.

### 2026-12-29 — TASK-074: the Symfony app's commands in the Laravel app; webhook checks

- The owner asked for the same commands in the Laravel app, with the same results, and for more than one command
  to check the webhooks.
- [TASK-074](backlog/tasks/TASK-074-laravel-commands.md):
  - every Symfony stand command runs in the Laravel app on the core and the bridge, with
    `keycloak:advanced-suite`;
  - `scripts/test-app-parity.py` runs ten commands in both apps and compares their results;
  - `keycloak:events:webhook-check` (11 signed-delivery scenarios) and `keycloak:events:status` are in the
    Symfony, Symfony 8 and Laravel apps;
  - `test-events-flow.py --app laravel` runs the five events paths on the Laravel app.
- Changed from TASK-073: the Laravel guard runs in token mode, as the Symfony app's, because the flows' users are
  in-memory.
- Deferred, for a bridge patch: `keycloak:users:export` without `--model` fails on a mapped class that is not an
  Eloquent model, although `keycloak:check` accepts it. Proposed: skip it with a note.

### 2026-12-24 — review of baseline work and this plan (5 roles)

- Prototyper: spike events (push vs poll) and Laravel before building; no core extraction
  before a second adapter exists. → Steps 4, 5.
- Builder: `bootstrap-keycloak.sh` overwrites flows of an existing client; demo bootstrap
  command hardcodes entities; step 1 needs a regression e2e; hasher needs vectors from real PHP.
  → Steps 1, 2, 3a.
- Sweeper: drop TYPO3/Spring/shaded BC from the extension; dead `argon2` id; Xdebug noise
  workaround in every composer script; README too long. → Steps 2, 3a.
- Grower: libraries are not on Packagist (404) — nobody can `composer require` them; no bulk
  migration tool although migration is the product; need a 15-minute quickstart.
  → Steps 2, 3b.
- Maintainer: service account has realm `admin` in `master` (least privilege, dedicated
  realm); hash cost limits against DoS; keep old hash ids as aliases; events must not block
  login and must be signed/idempotent; old Keycloak 26.0.5; no CI for the stand / client e2e.
  → Steps 2, 3a, 4.

### 2026-12-24 — review of the step-1 documentation set (5 roles)

- Prototyper: write the e2e lock-out test first and see it fail on 0.1.0 before implementing
  (TASK-005 case 1 moved ahead of TASK-002).
- Builder: document the `KeycloakBootstrapper` constructor change in the bundle CHANGELOG (TASK-008).
- Sweeper: drop `AttributeRequirement::equalsRule()`; reconciliation already compares whole
  attributes (TDD-001 §4.1–4.2, TASK-002).
- Grower: the epic states the user outcome (bootstrap never locks out an evaluating team);
  no further change.
- Maintainer: ADR 0002 was marked Accepted without owner approval — reset to Proposed and
  added to TASK-001 (no self-approval, ADR 0001).

### 2026-12-24 — TASK-001 done; client `main` vs 0.1.0

- ADR 0002–0006 accepted by the owner (TASK-001).
- Builder: client `main` has diverged from the 0.1.0 tag (user-profile DTO namespace moves); bundle
  0.1.1 does not run against it. Recorded in TASK-007; patch releases for `^0.1` consumers must be
  built from the 0.1.0 tag, not from `main`.

### 2026-12-24 — client 0.1.1 / bundle 0.1.2 released; TASK-002 done

- Owner authorised commits, pushes and merges. Released client 0.1.1 (branch `0.1`, from tag 0.1.0)
  and bundle 0.1.2 (requires client ^0.1.1). PRs to `main` (client #30, bundle #12, stand #9) wait
  for an approving review: the `main` rulesets require one, and it is not bypassed.
- TASK-002 (`AttributeRequirement`, `AttributeDto::withRequired()`): 487 unit tests, phpstan,
  phpcs, rector green. Review: Sweeper — `withRequired()` / `withPermissions()` repeat the full
  constructor; deferred: fold into `copy()` when a third such wither appears.

### 2026-12-24 — PHP 8.6; TASK-003 done

- PHP 8.6 (8.6.1): client 0.1.2 and bundle 0.1.3 released (CI matrix 8.4/8.5/8.6, no code
  changes); `main` PRs client #31, bundle #13. Stand: `SYMFONY_PHP_VERSION` build arg (stand #10).
  Maintainer: no stable Xdebug supports 8.6 (3.5.3 stops at 8.5), so the stand uses 3.6.0alpha1
  only on 8.6 and keeps 8.4 as default; switch the default when a stable Xdebug ships. PECL is
  gone from 8.6 images, Xdebug now comes from PIE for every version. `symfony/flex` 2.10.0 emits a
  deprecation on 8.6 (vendor). One JWT demo run failed right after a container rebuild, 4 reruns
  green: watch for flakiness.
- TASK-003: undeclared requirement creates an optional attribute (FF-1 in the create test),
  `optional()` / `required(rule)` written exactly. 492 unit, e2e 40/40. Review (Sweeper): the
  client's attribute docs still listed `edit: admin, user` after the edit-permission fix — fixed
  in the same commit.

### 2026-12-24 — CI runs locally; TASK-004 done

- GitHub Actions minutes are exhausted for the year: `scripts/ci-local.sh` mirrors the libraries'
  `ci.yml` on PHP 8.4/8.5/8.6 in Docker; library branches are pushed only when a PR is opened.
  (A tag run had also failed on codeload HTTP 429 — infra, the same commit was green.)
- TASK-004: declared requirement reconciled with validators and edit permission in ≤ 1 write
  (FF-2), 503 unit, e2e 40/40. Builder found that the update merge keeps the realm's rule for a
  `null` rule, so `optional()` could not remove it: TDD-001 §4.2 amended with an explicit
  `AttributeRequirement` on `UpdateUserProfileAttributeDto` (backward compatible). Maintainer:
  TASK-005 e2e must prove the removal on a real Keycloak — added to its criteria.

### 2026-12-24 — key cache hardening (recorded, not started)

- Owner's request: review how the client caches Keycloak signing keys and discovery. Findings and a
  fix plan were first kept local; disclosed 2026-12-24 by the owner's decision (no users yet), the
  public record is ADR 0008 §Context. Item added below to "Hardening backlog": whole-set
  key cache with shorter, configurable TTLs, bounded refresh for unknown keys, stale grace on
  Keycloak outage, a default cache pool in the bundle, wider key/algorithm support. Scheduled after
  the EPIC-001 0.2.0 release; urgent parts may go to 0.1.x patches.

### 2026-12-24 — TASK-005 done; client PR #32

- TASK-005: `IdentifierAttributeLockoutE2ETest` (5 tests), full e2e 45/45, local CI green on
  8.4/8.5/8.6. Red proven against the pre-TASK-003 service (case 1 was not committed first —
  deviation recorded in TASK-005).
- Finding (TDD-001 §8.1): on Keycloak 26.0.5 a missing required value blocks the login only while
  users may edit the attribute; since 0.1.1 (admin-only edit) the 0.1 rule shows as rejected admin
  creates/updates (`error-user-attribute-required`), i.e. failing user sync. FF-3 checks both;
  TASK-006 release notes must name both symptoms.
- TASK-002…005 opened as client PR #32, stacked on #30.

### 2026-12-24 — PRs merged; SEC-001 disclosed (EPIC-002 done)

- Owner approved all open PRs; merged (owner is the PR author, so the ruleset's admin bypass was
  used on the owner's instruction): client #32 → #30, #31; bundle #12, #13; stand #10 → #9.
- EPIC-002 ([epic](backlog/epics/EPIC-002-identifier-attribute-must-be-tamper-proof.md),
  [ADR 0007](architecture/adr/0007-identifier-attribute-admin-editable-only.md)): the identifier
  attribute was created user-editable (`permissions.edit: [admin, user]`), so a Keycloak user could
  rewrite it through the Account API and be resolved by the application as another local user.
  Fixed in client 0.1.1 / bundle 0.1.2 and on `main`; advisories GHSA-9w52-vfcx-64q8 (client) and
  GHSA-f9cc-wgh4-rmfq (bundle) published. Upgrade, then run bootstrap once.
- Deferred: the stand impersonation check becomes a stand command in TASK-009 (was a throwaway
  script); ADR 0007 option C (cross-check `sub`) waits for a later epic.

### 2026-12-24 — TASK-006: client 0.2.0 prepared

- keycloak-php-client#33: CHANGELOG (BC breaks since 0.1.0 found by API diff; "Upgrading from 0.1" with
  both symptoms and a `kcadm` recipe verified on Keycloak 26.0.5), README links. Local CI 8.4/8.5/8.6
  green, e2e 45/45. Tag `0.2.0` and the GitHub release wait for the owner.

### 2026-12-24 — client 0.2.0 released; TASK-007 in review

- Owner approved: client#33 and stand#11 merged, tag `0.2.0` and GitHub release published (TASK-006 done).
- TASK-007, bundle#14: requires client ^0.2; `required` maps onto the client's declared requirement
  (TDD-001 §4.3); the bootstrapper's own profile sync and HTTP-client dependency removed. Local CI
  8.4/8.5/8.6 green (92 tests). BC breaks (`KeycloakBootstrapper` constructor, `getRequired()`)
  go into the bundle 0.2.0 CHANGELOG (TASK-008). Real-Keycloak check of the bundle: TASK-009.
- `ci-local.sh`: anonymous GitHub API calls hit 403 and Composer will not clone without a token, so
  the throwaway copy marks VCS repositories `no-api` (git over https, no credentials).
- The 5-role review for this batch was first written inline. At the owner's request it was rerun
  through the skill. Findings: admin-only edit applies to every bootstrapped attribute (documented in
  bundle#14, goes into the TASK-008 CHANGELOG); a duplicated test was removed. Details in TASK-007.

### 2026-12-24 — TASK-007 merged; TASK-008 prepared

- bundle#14 and stand#12 merged on the owner's go. bundle#15 prepares 0.2.0: CHANGELOG with BC
  breaks, the new default, admin-only edit, and "Upgrading from 0.1", including the implicit
  identifier mapping. Local CI green with client 0.2.0 from its tag.
- The skill review found that the TASK-007 sweep had removed the only test of the explicit `id`
  mapping defaults. Restored.

### 2026-12-24 — bundle 0.2.0 released; stand on 0.2 (TASK-008, TASK-009 done)

- Bundle 0.2.0 tagged and released on the owner's go.
- The stand requires both libraries `^0.2`. It declares the identifier `required: false`.
- New `keycloak:identifier-attribute:check` in `advanced-suite` checks three things:
  - the attribute's permissions and that it has no `required` rule;
  - a user without a value can log in and can be updated through the admin API (FF-4);
  - Account API impersonation is refused (ADR 0007), with a positive control.
- Red proof against realms left by clients 0.1.0 and 0.1.1. One bundle 0.2 bootstrap repairs both.
- Fresh-volume run green: suite, realm admin login 200, client e2e 45/45.
- The stand's `composer.json` reads GitHub repositories with `no-api`.

### 2026-12-24 — EPIC-001 closed (TASK-010)

- Whole-epic 5-role review via the skill. All acceptance criteria are met: AC1 on the fresh volume;
  AC2–AC4 by the client e2e tests; AC5 by both releases and the stand. ADR 0002–0006 are Accepted,
  and TDD-001 is Implemented.
- Sweeper: 7 merged branches of this epic were deleted from GitHub. The `0.1` maintenance branches stay.
- Deferred to the control audit (next entry): FF cadences that assume GitHub Actions; a support
  policy for `0.1`; the client e2e network note in `docs/e2e-testing.md`.

### 2026-12-24 — control audit after step 1 (flashlight rule, 5 roles via the skill)

Question: is everything step 1 found or deferred carried into a later step, the hardening backlog
or a decision? Gaps found, each with where it went:

| # | Role | Gap | Goes to |
|---|------|-----|---------|
| 1 | Builder | "Green in CI" and TDD-001 FF cadences assume GitHub Actions; minutes are exhausted | Working rules (ci-local + e2e) and step 2 CI items rewritten |
| 2 | Maintainer | Library workflows run on every push and tag and fail without minutes: a red mark on every PR | Step 2 |
| 3 | Builder | The stand identifier check depends on `master` + realm-admin service account; step 2 moves to `demo` + least privilege | Step 2, realm item |
| 4 | Grower | Packagist missing: consumers need two VCS repos and hit the GitHub API limit | Step 2, moved first |
| 5 | Sweeper | e2e helper duplication deferred in TASK-011 → TASK-005 was lost | Step 2 carry-overs |
| 6 | Maintainer | Client e2e network note not in client docs | Step 2 carry-overs |
| 7 | Grower | Client CHANGELOG says "identifier" for the admin-only edit, but it applies to all ensured attributes | Step 2 carry-overs |
| 8 | Maintainer | JWT demo flakiness only "watched" | Step 2 carry-overs |
| 9 | Maintainer | Xdebug default on PHP 8.6 waits for a stable release | Step 2 carry-overs (trigger) |
| 10 | Maintainer | Key cache risks unblocked by 0.2.0, but not placed in the order of work | Order of work row H1 (proposed) |
| 11 | Maintainer | No support policy for `0.1`; H1 backports depend on it | Hardening backlog, decision |
| 12 | Maintainer | ADR 0007 option C only "a later epic" | Hardening backlog, decided with step 4 |
| 13 | Grower | Admin-only edit of every bootstrapped attribute may be unwanted for profile fields | Hardening backlog, owner decision |
| 14 | Sweeper | Trigger-based deferrals (`copy()`, stand HTTP helper) not listed anywhere durable | Hardening backlog, trigger list |
| 15 | Sweeper | Old branches not created in this revival (`fix/jwt-issuer-audience-validation`, `feat/jwt-acceptance-policy`, `fix/jwt-policy-env-config`, `feat/jwt-policy-demo`, `6--improve-…`, `chore/ignore-phpstorm-settings` ×3) | Owner decides; not deleted |
| 16 | Prototyper | Step 3a starts from the assumption that BouncyCastle ships with Keycloak | Step 3a: verify first (already written as "verify presence"); spike before design freeze |
| 17 | Builder | Step 3a/4 will add Keycloak-version-dependent behavior; TDD-001 §8.1 showed behavior changes with permissions | ADR 0006 applies: each step's TDD lists the Keycloak semantics it proves by e2e |
| 18 | Grower | No milestones: steps have no target versions | Milestones below |
| 19 | Sweeper | A local uncommitted `.gitignore` change in the client (duplicate lines, not ours) | Owner |

Milestones (target versions; flashlight: names and order only, no dates):

| Milestone | Content | Releases |
|---|---|---|
| M1 ✓ | Step 1 + EPIC-002 | client 0.1.1/0.2.0, bundle 0.1.2/0.2.0 |
| M2 ✓ | H1 key cache hardening (EPIC-003, closed 2026-12-25) | client 0.3.0 (TTL/config change), bundle 0.3.0 (default cache pool); no backports (0.1 not maintained) |
| M3 ✓ | Step 2: stand hardening, local CI (Packagist deferred by the owner); EPIC-004, closed 2026-12-25 | stand; client 0.4.0, bundle 0.4.x (Keycloak 26.8, Symfony 8) |
| M4 ✓ | Step 3a: new hash provider; EPIC-005, closed 2026-12-25 | extension 0.1.0, client 0.5.0, bundle 0.5.0 |
| M5 ✓ | Quality baseline across all repositories (EPIC-007, closed 2026-12-26) | client 0.5.1, 0.5.2, 0.6.0; bundle 0.5.3 |
| M6 ✓ | Step 4: webhooks through a transactional outbox (EPIC-008, closed 2026-12-28) | keycloak-event-delivery 0.1.0; client 0.7.0, 0.8.0; bundle 0.5.4, 0.6.0 |
| M7 | Step 5: Laravel and Yii3 bridges (EPIC-009) | core 0.1.0, bundle 0.7.0 (released 2026-12-28); Laravel/Yii3 packages 0.1 |
| later | Step 3b: bulk migration and cut-over safeguards (EPIC-006) | bundle minor |

The 2026-12-25 project review split the old M4 (3a + 3b). The owner then set the order: quality (M5), webhooks
(M6), bridges (M7). Bulk migration and the cut-over safeguards come later, step by step, while services follow the
rules by discipline. The extension shipped as 0.1.0, not 1.0: 1.0 waits for the first real cut-over.

### 2026-12-24 — ADR 0008 accepted; TDD-002 and EPIC-003 tasks (TASK-014 done)

- Owner approved ADR 0008 and EPIC-003 and lifted the embargo on the key-cache findings.
- TDD-002 written. It found one more weakness not in the ADR's context: a JWKS that contains any
  key without `use`/`alg`/`n`/`e` (for example an EC key) fails to parse as a whole. It is covered by
  rule 5 (unusable keys are skipped). Also from TDD-002: an unsupported `alg` is rejected before any
  lookup, so it never costs a network call.
- E2E for rotation runs only in provisioned mode: rotating keys needs an administrator, while the
  library under test still uses only the API client's credentials (ADR 0006).

### 2026-12-24 — client signing-key cache implemented (TASK-015…017), 5-role review

- Client branch `feat/signing-key-cache`. Unit 541 tests, local CI green on 8.4/8.5/8.6, e2e 46/46
  including the key-rotation test (AC3).
- Skill review: discovery had no retry limit and no grace, so AC4 broke for outages longer than the
  discovery TTL. Fixed red-first. The low-level verifier's unbounded realm names were deferred to the
  hardening backlog. Pool added to the quick start. Details in TASK-015.

### 2026-12-24 — ADR 0008 Addendum 1 (accepted by the owner): stampede protection, scheduled refresh

- Owner's question: does the cache prevent an avalanche of requests from many nodes at once? Partly. Found:
  no atomic claim in PSR-6, synchronized expiry for processes sharing a pool, and 401s for valid tokens
  on a cold start (and with grace 0 during a refresh).
- Addendum 1: refresh ahead with jitter (rule 8), bounded wait with a failure flag in the marker (rule 9),
  `refreshSigningKeys()` for cron (rule 10; the owner asked for a command in any framework). Implemented
  on the client PR #34 (559 unit tests, local CI green, e2e 46/46).
- Skill review: wait capped at the refresh interval (a stuck marker expires then); docs corrected (a cold
  start costs up to twice the wait, short HTTP timeouts recommended). A true parallel race cannot be
  shown by sequential unit tests: stand load run added to TASK-020.

### 2026-12-24 — client 0.3.0 released; bundle TASK-019 in review (PR #16)

- Owner approved Addendum 1; client PR #34 merged, tag and release 0.3.0; stand docs PR #16 merged.
- Bundle: `cache_pool` defaults to `cache.app`, `signing_keys` options, `keycloak:signing-keys:refresh`, and a cache
  warmer on `cache:warmup` / `cache:clear` (owner's idea). Checked on the stand before release.
- Skill review: build-log warning when the pool is APCu (CLI and FPM do not share it), verified in a real
  build. Details in TASK-019.

### 2026-12-24 — TASK-020: stand on 0.3, fresh-volume run, load run; bundle 0.3.0 released

- Owner approved bundle PR #16, which was merged; tag and release 0.3.0 followed. The stand requires client and
  bundle `^0.3.0`, and the advanced suite runs `keycloak:signing-keys:refresh`.
- Fresh-volume run in a separate compose project (the stand's volumes untouched): advanced suite and client
  e2e 46/46 green. The temporary project's volume `kc-fresh_postgres-data` is left for the owner to remove;
  deleting volumes is not done without the owner's request.
- Load run (`scripts/load-run-signing-keys.sh`): steady state is exactly one fetch per refresh-ahead cycle, with
  no 401 across ~150 000 verifications. A synchronised cold start fetches 3–8 times out of 8 processes; the warmer
  avoids it. Details and the recommendation are in TASK-020.
- Skill review (five roles):
  - an invented figure in the first draft of the results was replaced with measured runs;
  - the token file is removed on failure too;
  - the script's labels were corrected;
  - the cold-start claim ("rare" race) was corrected and the measurement limits recorded (one host,
    filesystem pool);
  - the new backlog item narrows the race.

### 2026-12-25 — EPIC-003 closed; step 2 (M3) started

- The owner merged stand PR #17 and closed EPIC-003. Option A (distributed lock) stays deferred; narrowing the
  cold-start race stays in the hardening backlog.
- Next by the order of work: step 2 (stand hardening, local CI, Packagist) as EPIC-004.

### 2026-12-25 — EPIC-004: TASK-021…023 (Xdebug off, make targets, bootstrap keeps flows)

- Xdebug is off by default and can be turned on via env. `make demo` / `make test` / `make e2e` cover the stand,
  the library CI and the client e2e without Actions minutes. Bootstrap resets only the secret and the service
  account of an existing client.
- Fresh project with empty volumes: `make demo` green twice in a row (create path, then update path); `make e2e`
  46/46; `make test` green.
- Skill review (five roles):
  - macOS GNU make 3.81 ignores `.SHELLFLAGS`, so `make test` hid a failed library behind a passing one; each
    loop step now stops on failure (checked);
  - `make demo` creates `.env` from the example on a fresh clone;
  - the README lists make, curl and Python 3;
  - the generated `symfony/config/reference.php` changes with the last-built environment and is not committed.
- Leftover volumes of the temporary projects: `kc-fresh_postgres-data`, `kc-demo_postgres-data`. They are for
  the owner to remove (`docker volume rm`).

### 2026-12-25 — ADR 0009 accepted; TASK-024 merged; Packagist deferred

- The owner accepted ADR 0009 and merged client #35, bundle #17, extension #1 (workflows manual-only) and stand #19.
- Packagist: the owner prefers to publish when the libraries are reasonably complete. TASK-028 is out of
  EPIC-004, and the stand keeps the `vcs` repositories.
- TASK-025 started.

### 2026-12-25 — TASK-025: `demo` realm, least-privilege service account

- Minimal service-account roles: `manage-users`, `manage-clients`, `manage-realm` (ADR 0009 table). Bootstrap
  reconciles them, removes `admin` from the old `master` service account, and fails on broad roles.
- A real fresh clone found two older defects: placeholder credentials in `.env.example`, and `symfony/.env`
  not committed. Both fixed. It also found a client 0.3.0 defect against the bundle docs: a failed warm-up
  blocks key fetches for 30 s. ADR 0008 Addendum 2 is Proposed; the stand refreshes the keys after bootstrap
  meanwhile.
- The temporary project volume `kc-clone_postgres-data` is left for the owner to remove.

### 2026-12-25 — TASK-025 merged; ADR 0008 Addendum 2 accepted (TASK-031)

- The owner merged stand PR #20 and accepted ADR 0008 Addendum 2.
- TASK-031: client 0.3.1 dates the marker of a failed `refreshSigningKeys()` one interval back. It still
  reports `failed`, so waiting processes stop, but the next request may fetch. Red test first: after a failed
  warm-up the first request inside the interval verifies, without waiting, with one fetch. Client PR #36 pending
  owner approval; the stand moves to `^0.3.1` after the release.
- Owner approved: client PR #36 and stand PR #21 merged, client 0.3.1 tagged and released. The stand requires
  `^0.3.1`; the failed-warm-up scenario passes, `make demo` green, `make e2e` 46/46. TASK-031 done.

### 2026-12-25 — TASK-026: bundle `keycloak:bootstrap`

- Bundle: `keycloak:bootstrap [--entity=...]` bootstraps every configured user entity (identifier attribute and
  mapper, then the other synced attributes, each once); a failing entity is reported, the others run, exit code
  non-zero. `KeycloakBootstrapper::bootstrap()` / `userEntityClasses()`. The demo's own command is removed.
- Name: `keycloak:bootstrap` instead of the roadmap's `keycloak-bridge:bootstrap`, consistent with
  `keycloak:signing-keys:refresh` and the stand's composer scripts. An application command of the same name
  would be shadowed, so the bundle release is a minor one (proposed 0.4.0).
- Stand trap found: compose projects of one checkout share `symfony/var`, so `cache.app` carried the main
  stand's service-account token into an empty-volume project (401 on bootstrap). `make suite` now clears
  `cache.app` first.
- Owner approved: stand #22 and bundle #18 merged, bundle 0.4.0 released; the stand requires `^0.4`
  (`make demo` green, `make e2e` 46/46). TASK-026 done.

### 2026-12-25 — TASK-027: Keycloak 26.8.4

- The stand defaults to Keycloak 26.8.4 (`KEYCLOAK_VERSION=26.0.5` for the oldest). 26.8 broke four things, all
  fixed (TASK-027 table): extension JAR clashed with Keycloak's BouncyCastle; client rejected non-UUID `jti` and
  partial user `access`; the Admin API needs the `kc-admin-api` scope.
- Checked: 26.8.4 on empty volumes, 26.0.5, and the 26.0.5 → 26.8.4 upgrade, each with suite and client e2e 46/46.
- Owner approved all four steps: extension PR #2 and client PR #37 merged, client 0.4.0 and bundle 0.4.1 released,
  stand on them. The main stand upgraded in place to 26.8.4: `make demo` green, `make e2e` 46/46. TASK-027 done.

### 2026-12-25 — TASK-029: README quickstart first

- Stand, client and bundle READMEs open with a quickstart of at most 15 lines; the rest moved to `docs/` (stand:
  new `docs/stand/`). The stand's README and `docs/README.md` named client 0.1.0 / bundle 0.1.1; now the
  composer constraints.
- Each quickstart was run as written: the stand from a fresh clone of the branch (`make demo` green, `make e2e`
  46/46); the client's script in an empty project lists the `demo` realm's users; the bundle in an empty
  Symfony 7.4 skeleton, `keycloak:bootstrap` OK.
- Found: a plain `composer config repositories.x vcs <url>` fails without a GitHub token (Composer falls back to
  SSH). The quickstarts and the bundle's install docs use `"no-api": true`, as the stand does.
- Found: the bundle requires Symfony `^7.4`; a new `symfony/skeleton` installs 8.2, where `composer require`
  fails. Documented as a requirement; Symfony 8 support added to the hardening backlog for the owner.
- Five-role review: Sweeper removed a duplicated suite one-liner in `docs/stand/checks.md`; Grower replaced the
  bare `/api/protected/me` hint (no way to get a token) with a link to the endpoints doc. Maintainer: the demo
  secret shown in the quickstarts is the public `.env.example` value and is named "not-for-production"; the bundle
  quickstart keeps it in `.env.local`. No other findings.
- Owner approved: client #38, bundle #21, stand #25 merged. TASK-029 done.

### 2026-12-25 — TASK-030: step 1 carry-overs

- Client: e2e helpers moved into `E2ETestCase`; e2e network note; CHANGELOG clarifies that the admin-only edit
  covers every ensured attribute (the bundle ensures each synced `attributes_map` entry). Client CI 8.4/8.5/8.6
  green, `make e2e` 46/46. Docs and tests only, no release.
- Stand: `JWT policy demo` 24/24 over 3 forced rebuilds; Xdebug still has no stable release for PHP 8.6. Both
  moved to the trigger list.
- Owner, 2026-12-25: support Symfony 8, shown by a second app on the stand running the same commands on
  Symfony 8 (next task).

### 2026-12-25 — TASK-032: Symfony 8 (ADR 0010)

- Owner decision: a second app `symfony8/` on the stand, a full copy at first and separate code from then on;
  run by `make demo-sf8`, not by `make demo`. Recorded as ADR 0010 (Accepted).
- Bundle: `^7.4 || ^8.0`; `eraseCredentials()` without `#[\Override]`; PHPStan 2 / Rector 2; CI PHP × Symfony
  (6 lanes, green). Proposed release 0.4.2: nothing breaks for 7.4 users.
- Stand: the copied flows passed on Symfony 8.2 unchanged (`monolog-bundle` ^4 was the only dependency change).
  Found: recreating Postgres cuts Keycloak's connections (500); the compose change that caused it was removed.
- Owner approved: client #39 and stand #26 merged (TASK-030 done); bundle #22 merged and 0.4.2 released. Both
  stand apps on 0.4.2; from a fresh clone `make demo`, `make demo-sf8` green and `make e2e` 46/46.

### 2026-12-25 — EPIC-004 closed; step 3a design set (TASK-033)

- The owner closed EPIC-004 and started step 3a. TASK-032 is Done.
- Spike on the stand (Keycloak 26.8.4):
  - BouncyCastle 1.86 ships with Keycloak;
  - an `md5` credential was re-hashed to Keycloak's `argon2` at the first login, with no password policy;
  - `additionalParameters` is a map of string lists.
- Written: ADR 0011 (Proposed), TDD-003 (Draft), EPIC-005, TASK-033; glossary terms.
- Owner approved (2026-12-25): ADR 0011 as a whole; dropping TYPO3's pre-hash; the Maven coordinates
  `io.github.apacheborys:keycloak-legacy-hash`; deferring the argon2 concurrency cap. TASK-033 Done.
- 5-role review:
  - Prototyper: three assumptions are not yet proven. TASK-034 checks them first (TDD-003 §9):
    - the shape of Symfony's hasher map;
    - BouncyCastle bcrypt with `$2y$` and with passwords over 72 bytes;
    - the re-hash on 26.0.x.
  - Builder: fixed:
    - the bcrypt cost has a lower bound;
    - the over-limit stand case uses a hand-written hash, so the stand never computes a 1 GiB argon2.
  - Sweeper: no shading; AutoService dropped; one verifier per format. Nothing more to remove at the design stage.
  - Grower: operators cannot see how many users still have a legacy hash. Deferred to step 3b, where the migration
    report lives (backlog item below).
  - Maintainer: fixed: the stand checks the jar against a SHA-256 committed in the stand, not against one downloaded
    with the jar. Many argon2 verifications at once can strain Keycloak's heap; deferred (backlog item below).

### 2026-12-25 — TASK-034: test vectors, Maven lanes in local CI

- Owner approved ADR 0011 and TDD-003; PR #28 merged; TASK-033 Done.
- Extension: `tools/vectors/generate.php` writes 110 vectors (41 positive) from PHP 8.4 and
  `symfony/password-hasher` 8.2. `ci.yml` has a matrix of Keycloak 26.0.5 and 26.8.4.
- Stand: `scripts/ci-local.sh` runs Maven projects once per Keycloak version, so `make test REPO=<extension>`
  works. Both lanes are green with the current code.
- The three TDD-003 assumptions hold (see TASK-034):
  - Symfony's hasher map has the same shape on 7.4 and 8.2;
  - BouncyCastle bcrypt behaves the same on 1.78.1 and 1.86;
  - Keycloak 26.0.5 re-hashes at the first login.
  Found: BouncyCastle throws on malformed bcrypt, accepts `$2x$` and computes cost 16 in full. The verifier
  checks the format and the limits first.
- TDD-003: the parameter is named `hashAlgorithm`, not `algorithm`, to avoid confusion with the credential's id.
- 5-role review: no findings to fix. Noted: the generator self-checks only the PHC and bcrypt positives; the digest
  and PBKDF2 vectors come straight from Symfony's own hashers, and the Java vector test (TASK-035) checks them all.

### 2026-12-25 — TASK-035: extension rewritten

- Owner approved; extension PR #3 and stand PR #29 merged; TASK-034 Done.
- Extension PR #4:
  - one module, `io.github.apacheborys:keycloak-legacy-hash`, with no third-party code in the jar (31 KB);
  - five canonical ids and four aliases, own PHC parser, constant-time comparisons;
  - limits checked before any hashing; unknown parameters fail closed;
  - 127 tests, including all 111 vectors, green on Keycloak 26.0.5 and 26.8.4.
- Smoke in throwaway Keycloak 26.0.5 and 26.8.4 containers, 17/17 on each:
  - every id and alias logs in and is re-hashed to `argon2`;
  - the over-limit hash is rejected with one WARN;
  - no hash material in the logs.
- Found:
  - the default `encode(String, int)` does not refuse, so it is overridden;
  - Keycloak 26.8 adds `Config.Scope.root()`;
  - 26.0.5 ignores the double-dash SPI option form, so the docs show the single-dash form;
  - 26.8 answers a rejected password grant with 400, 26.0 with 401.
- 5-role review:
  - Maintainer/Builder: a long PBKDF2 key multiplied the cost; fixed by counting iterations × output blocks, with a
    test.
  - Sweeper: the planned `ConstantTime` wrapper and the subpackages were dropped; one flat package.
  - Grower: the README now states ids, parameters, limits and the first-login re-hash; the migration guide follows
    in TASK-039.
  - Prototyper: nothing.

### 2026-12-25 — TASK-036: admin console info, stand checks per id

- Owner approved; extension PR #4 and stand PR #30 merged; TASK-035 Done.
- Owner request: a modest UI in Keycloak that shows the provider is installed and working. The owner chose Server
  info + self-test over a realm status page or a verify form (ADR 0011 Addendum 1).
- Extension PR #5: operational info per id and a startup self-test; 130 tests green on 26.0.5 and 26.8.4; checked
  in the admin console of both.
- Stand:
  - `make legacy-hash` runs 58 cases plus the server-info check, green; it is red with the 0.0.1 jar;
  - `make extension` downloads a pinned, checksummed jar, and `make extension-local` builds the sibling checkout;
  - the committed jar is gone.
- Waiting for the owner: merge PR #5, then release 0.1.0; the stand PR is finished with the checksum after that.

### 2026-12-25 — TASK-036 done, TASK-037: client 0.5.0 for the provider's ids

- The owner approved the merges and the release.
  - Extension: PR #5 and the release PR #6 merged; `v0.1.0` released with the jar and its `.sha256`.
  - Stand PR #31: the checksum is pinned.
  - Fresh-clone `make demo` and `make demo-sf8` are green.
  - TASK-036 is Done.
- Client branch `feat/task-037-legacy-hash-ids`:
  - new ids, `PasswordDto` named constructors and parameters;
  - the base64 salt fix: a salted import could not log in on 0.4;
  - unit vectors copied from the extension;
  - a salted message digest e2e test, which fails with the old raw salt.
  - Local CI and `make e2e` are green.
- The version is 0.5.0, not the 0.4.0 the TDD first named: 0.4.0 shipped the Keycloak 26.8 fixes. TDD-003 is
  corrected.
- Waiting for the owner: the client PR and release 0.5.0.

### 2026-12-25 — TASK-037 done, TASK-038: bundle PasswordHashExporter

- The owner approved: client PR #40 and stand PR #32 merged, client 0.5.0 released; TASK-037 is Done.
- Bundle branch `feat/task-038-password-hash-exporter`: `PasswordHashExporter` with `PasswordHasherMapPass`, which
  reads SecurityBundle's resolved hasher map.
- TDD-003 §4.7 is widened, for the owner to review. The exporter also follows `migrate_from` sources and the PBKDF2
  and SHA-512 fallbacks Symfony adds to native hashers. Ambiguity is settled by output length; when it cannot be, the
  exporter throws.
- Integration tests run against a real SecurityBundle on Symfony 7.4 and 8.2. Each export is checked by verifying it
  with Symfony's own hashers. Local CI: 6 lanes green.
- Waiting for the owner: the bundle PR and release 0.5.0. Then TASK-039: the stand moves to client 0.5 and bundle 0.5,
  plus the migration guide and the epic review.

### 2026-12-25 — TASK-038 done, TASK-039: stand on the new libraries, migration guide, epic review

- The owner approved the TDD-003 §4.7 widening.
  - Bundle PR #24 and stand PR #33 are merged; bundle 0.5.0 is released. TASK-038 is Done.
- Stand branch `feat/task-039-stand-on-new-libraries`:
  - both apps run client 0.5 and bundle 0.5;
  - the functional suite covers every provider id;
  - the new password export flow starts from Symfony users through `PasswordHashExporter`, with hashers declared in
    `security.yaml`;
  - the migration guide (use case 01) is rewritten.
- Checks: `make suite`, `make suite-sf8` and `make legacy-hash` are green on the main stand; a fresh clone passed
  `make demo` and `make demo-sf8`.
- The EPIC-005 review table is in the epic: all 8 criteria are met. Waiting for the owner: the stand PR, and closing
  EPIC-005 / M4.

### 2026-12-25 — EPIC-005 / M4 closed; five-role review of the whole project

- The owner approved: stand PR #34 merged, EPIC-005 closed, M4 closed. TDD-003 is Implemented.
- The owner asked for a five-role review of the whole project before the next milestone, with plans updated
  directly.
- Checked on the stand while reviewing: with admin events and representations on, Keycloak 26.8.4 stores a created
  user's representation without the imported hash (no `credentialData`, no `secretData`). This is not a risk; it is
  re-checked on 26.0 in EPIC-006.

| # | Role | Finding | Action |
|---|------|---------|--------|
| P1 | Prototyper | Bulk migration is still unproven: `partialImport` against per-user create, and the cut-over login storm (legacy verification plus an argon2 hash per first login) | EPIC-006 spike |
| P2 | Prototyper | Could admin events leak imported hashes? | Checked: no, on 26.8.4; re-check on 26.0 in EPIC-006 |
| B1 | Builder | Coexistence: a password changed in Symfony after export, even Symfony's re-hash on login, leaves Keycloak with the old hash; and the reverse | EPIC-006: decision record first, then re-export or block |
| B2 | Builder | No rollback path after users have logged in to Keycloak | EPIC-006 runbook |
| B3 | Builder | The bundle accepts an `http://` `base_url`; secrets, tokens and now hashes in clear | EPIC-007 item 1 (minor release) |
| B4 | Builder | The two stand apps are copies with no drift check | EPIC-007 item 7 |
| S1 | Sweeper | The milestone table was stale | Fixed here: M3 and M4 ticked, M5–M7 renumbered |
| S2 | Sweeper | Old branches from before the revival | Still the owner's call (item 15 above) |
| G1 | Grower | No cut-over runbook from pre-flight to decommission | EPIC-006 |
| G2 | Grower | Operators cannot see migration progress | Legacy-credential report, now in EPIC-006 |
| G3 | Grower | Three repositories with no stack page or compatibility matrix | EPIC-007 item 8 |
| G4 | Grower | No Packagist blocks adoption | Recommend revisiting after M5 (backlog note) |
| M1 | Maintainer | Offline JWT verification: disabled or logged-out users keep valid tokens until expiry, and this is undocumented | EPIC-007 item 2 |
| M2 | Maintainer | The FIPS distribution of Keycloak cannot run the provider, and this is undocumented | EPIC-007 item 3 |
| M3 | Maintainer | Locally built releases cannot be reproduced or verified by others | EPIC-007 item 4 |
| M4 | Maintainer | No dependency audit in local CI | EPIC-007 item 5 |
| M5 | Maintainer | Only two Keycloak versions are tested, and the supported range is unwritten | EPIC-007 item 6 |

Still open for the owner, unchanged:
- user-editable profile fields;
- the strict `JwtPayload`;
- old branches;
- the identity key, which is now a prerequisite of EPIC-006.

### 2026-12-25 — Java quality gates (EPIC-007 items 4 and 10)

- The owner asked whether the Java repository follows the same discipline as the PHP libraries. It did not: it
  had compiler warnings as errors and tests on two Keycloak versions, but no code style, static analysis or
  coverage gate.
- Extension PR #7 adds all of them to `./mvnw verify`:
  - Spotless (google-java-format 1.28.0, AOSP style; the last release on Java 17). The code was reformatted with no
    behavior change.
  - SpotBugs with Find Security Bugs. Its only finding, MD5 in `Md5Verifier`, is excluded with a reason:
    verify-only by design.
  - JaCoCo floor of 90 % lines and 80 % branches (measured 93.8 % and 84.8 %).
  - maven-enforcer: Java 17+, Maven 3.9+, every plugin version pinned.
  - A reproducible build: two clean builds gave identical jar bytes.
- Local CI is green on 26.0.5 and 26.8.4. Waiting for the owner: merge PR #7. It ships with the next extension
  release.

### 2026-12-25 — owner sets the next order: quality, webhooks, bridges

- The owner on the review findings: document them, but do not go deeper now. Services act with discipline, and the
  libraries will add the safeguards step by step. EPIC-006 is Deferred. Its findings stay documented, and
  EPIC-007 item 10 writes the operator-facing rules.
- The owner's focus is cleaning and the quality of the code and of the solution. EPIC-007 becomes the quality
  baseline (M5), with the facts per repository. The PHP findings:
  - PHPStan at level 9, not `max`; the client's tests are not analysed and one ignore is global;
  - Rector runs only PHP sets;
  - no coverage gate, no mutation testing, no dependency audit;
  - the stand's scripts are not linted.
- The owner proposed Laravel and Yii3 bridges: EPIC-009 (M7).
- The owner raised a second Keycloak extension for webhooks: non-blocking, preferably through an outbox, so that a
  dead service never slows down Keycloak. ADR 0012 (Proposed) chooses a transactional outbox in Keycloak's
  database with a cluster-aware background dispatcher. It replaces the async-executor idea of the step 4 plan.
  EPIC-008 (M6) holds the scope.
- The owner approved ADR 0012 and the order M5 → M6 → M7, merged extension PR #7 and this docs PR, and started M5.
  The new repositories are created when their epics start, after the owner agrees.

### 2026-12-25 — M5 started: TASK-040, PHPStan at max

- The owner accepted ADR 0012 and the order M5 → M6 → M7. Extension PR #7 and stand PR #36 are merged, and EPIC-007
  is in progress.
- TASK-040 (EPIC-007 item 1) is in review as client #41 and bundle #25:
  - PHPStan runs at `max` with strict rules on `src` and `tests`;
  - the client keeps a shrink-only baseline of 214 test errors;
  - fixes found on the way: `JwtPayload` checks every claim it maps, object endpoints reject a list, and the
    bundle exception checks the data it unserializes.
- Local CI is green on 9 lanes, and the client e2e passes 47/47.
- The owner approved: both are merged and released as 0.5.1, and the stand apps require `^0.5.1`. `make suite`,
  `make suite-sf8` and `make legacy-hash` are green on 0.5.1. Next: EPIC-007 item 2 (Rector quality sets).

### 2026-12-25 — TASK-041: Rector quality sets

- EPIC-007 item 2 is in review as client #42 and bundle #26:
  - the same quality sets in both libraries, on `src` and `tests`, applied once (refactors only);
  - seven rules skipped, each with its reason;
  - `rector/rector ^2.9`.
- Local CI is green on 9 lanes, and the e2e passes 47/47. No release: nothing public changed. Merged by the owner;
  next: item 3 (style rules and tool versions).

### 2026-12-25 — TASK-042: one code style, the same tool versions

- EPIC-007 item 3 is in review as client #43 and bundle #27:
  - PHP CS Fixer applies PER-CS 2.0 in both libraries, and PHP_CodeSniffer keeps the line limit, PSR-1 and a ban on
    debug functions;
  - `composer cs:check` and `composer cs:fix`; `scripts/ci-local.sh` follows;
  - the bundle moves to PHPUnit `^13.5` and PHP_CodeSniffer `^4.0`, as the client has.
- Found on the way: the bundle's password-export error called the user class a "hasher". It is fixed, and the fix
  ships in bundle 0.5.2.
- Merged by the owner; bundle 0.5.2 released, and the stand apps require `^0.5.2` (`make suite`, `make suite-sf8`
  and `make legacy-hash` green). Next: item 4 (coverage floor).

### 2026-12-29 — TASK-073: the stand's Laravel app in review; bridge 0.1.0 released

- The owner merged laravel-keycloak-bridge #1 and stand #76. Bridge 0.1.0 is released as a GitHub tag and
  release; it is not on Packagist. TASK-072 is done.
- [TASK-073](backlog/tasks/TASK-073-stand-laravel.md): the `laravel` service (Laravel 13, port 8009, database
  `laravel`) and `scripts/test-laravel.py`. It covers:
  - bootstrap, with the identifier staying optional;
  - bcrypt and argon2id export, then the first login;
  - eight refused tokens with the same status and reason as the Symfony app (§6.3);
  - the events: webhook, catch-up and reconcile.
  - `scripts/check-one-copy.sh` is the §6.2 fitness function.
- Checks: the fresh-clone `make demo-laravel` is green. The Symfony suite and its events flow stay green.
- Found:
  - 0.1.0 does not install in a new Laravel 13 app (Guzzle 8). Fixed in bridge #2 and tested on Guzzle 7 and 8;
    the release waits for the owner.
  - The client reports a token that lacks required claims as `malformed_token` before it checks the issuer.
    Both apps answer the same.
- Five-role review: four findings fixed; the skeleton's unused migrations are kept on purpose (TASK-073).
- The owner merged bridge #2, and 0.1.1 is released. The stand app is on `^0.1.1`.
- Next: the owner merges #77. TASK-074 brings the Symfony app's commands to the Laravel app (owner, 2026-12-29).

### 2026-12-29 — TASK-072: the Laravel bridge in review

- The owner merged stand #75 (the stand on bundle 0.7.0) and bundle #41 (README: the core's repository).
- [TASK-072](backlog/tasks/TASK-072-laravel-bridge.md): laravel-keycloak-bridge #1. It contains the provider, the
  config, the `keycloak` guard in both user modes, Eloquent support, six commands and events. 110 Testbench tests
  run against a PSR-18 fake Keycloak that signs real tokens. Local CI green on PHP 8.4 to 8.6, coverage 97.65%,
  MSI 96%.
- `events.enabled` requires a secret, as the core's handler does (a change from TDD-005).
- Five-role review: the README example, a redundant Guzzle option and an unexplained raw config read are fixed.
- Deferred: the Guzzle timeouts of the bridge are not under test (the tests bind the fake client). Low risk: the
  values come straight from `keycloak.http`.
- Next: the owner's decision on #1 and 0.1.0, then TASK-073.

### 2026-12-28 — bundle 0.7.0 released; the stand on it (TASK-071 done)

- The owner merged symfony-keycloak-bundle #40 and stand #74. Bundle 0.7.0 is tagged and has a GitHub release;
  it is not on Packagist.
- The release commit adds the core's VCS repository to the quick-start install and the upgrade notes: Composer
  does not inherit repositories, so `composer require` of 0.7.0 needed it.
- The stand pins bundle `^0.7` (core 0.1.0 in the locks), imports the moved classes by their core names, and
  `shared-policy.php` reads the policy from the core authenticator. A fresh clone of the pin branch runs `make
  demo`, `demo-sf8` and `events-flow` green.
- Deferred: in that run, `events-flow` after `demo-sf8` recreated the Keycloak containers, and nginx kept their
  old addresses until it was restarted. nginx resolves its upstreams once at start; a `resolver` with
  re-resolution would remove the manual restart. Stand hardening, not blocking M7.
- Next: TASK-072, the Laravel bridge.

### 2026-12-28 — core 0.1.0 released; TASK-071: the bundle on the core

- The owner merged keycloak-bridge-core #1 and stand #73. Core 0.1.0 is tagged and has a GitHub release; it is
  not on Packagist.
- [TASK-071](backlog/tasks/TASK-071-bundle-on-core.md): bundle 0.7.0 on the core (symfony-keycloak-bundle #40).
  - The fresh-clone stand runs the 0.6 apps unchanged on it. That found three gaps that the class aliases did
    not cover, and each is now fixed and tested:
    - old service ids;
    - the old mapper name in config;
    - listeners on the old event names.
  - Messenger handlers that name the two moved events must be switched by hand. The CHANGELOG says so.
  - `make demo`, `demo-sf8` and `events-flow` green.
- `scripts/ci-local.sh`: a lane was reported FAILED after all its steps passed, whenever the last file of a tar
  batch was missing. Fixed.
- TDD-005 §4.3 corrected as built: aliases load eagerly, and static analysis shows no deprecation for them.
- Five-role review (skill): two findings, fixed.
  - The Messenger sink had lost its test.
  - The events doc named the moved interfaces without a namespace.

### 2026-12-28 — TDD-005 accepted; TASK-070: the bridge core

- The owner merged #72 and accepted TDD-005 with the recommendations of §9:
  - the client gets PSR-16 support later, after the Laravel bridge 0.1.0;
  - Laravel 13 only;
  - `token` is the guard's default user;
  - the PSR-15 middleware comes on demand.

  The two later items are in the hardening backlog.
- [TASK-070](backlog/tasks/TASK-070-bridge-core.md): keycloak-bridge-core PR #1.
  - What it holds:
    - the bundle's plain-PHP classes and their tests;
    - the property reader and `fromArray()` (the spike's two blockers);
    - the JWT authenticator, the webhook handler, catch-up and reconcile without Symfony types;
    - the bundle's quality baseline.
  - Five-role review (skill): one finding, fixed. Empty webhook secrets are refused when the handler is built,
    not on every request.
  - Local CI green on PHP 8.4, 8.5 and 8.6: 181 tests, line coverage 98.3% (floor 97), MSI 94% on all of `src`
    (floor 94).
  - TDD-005 §4.2 corrected as built: 10 reason codes, not 11 (the bundle's deprecated one is not carried over),
    and `WebhookRequestHandler` reads the body through a closure.
- Next: the owner reviews the core PR; then the release of 0.1.0, and TASK-071 (the bundle on the core).

### 2026-12-28 — ADR 0016 accepted; repositories created; TDD-005 proposed

- The owner merged #71, accepted ADR 0016 (option A), and approved the three repositories with the same policies.
- Created, public, each with one baseline commit:
  - repositories: `apacheborys/keycloak-bridge-core`, `laravel-keycloak-bridge`, `yii3-keycloak-bridge`;
  - files: MIT licence, security policy, code of conduct, contributing, issue and PR templates, code owners;
  - no workflow, so no Actions run.
- Settings, checked against `keycloak-event-delivery` (identical):
  - rulesets `main` and `tags`;
  - private vulnerability reporting, secret scanning with push protection, Dependabot alerts without automatic
    PRs;
  - only GitHub-owned actions and `shivammathur/setup-php` allowed, a read-only workflow token, approval for
    every external contributor's workflows;
  - no wiki, branches deleted after merge.
- [TDD-005](architecture/tdd/TDD-005-bridge-core-and-laravel.md) Proposed:
  - what moves into the core, class by class;
  - the property reader for Eloquent, and `fromArray()` with the Config tree's defaults;
  - the bundle 0.7.0 with aliases, its configuration unchanged;
  - the Laravel bridge: config, the `keycloak` guard with the bundle's reasons and statuses, the trait,
    commands, events, the PSR-16 adapter;
  - the stand's `laravel` service;
  - rollout TASK-070 to TASK-073.

  Four questions for the owner (§9): PSR-16 in the client, Laravel 13 only, the default guard user, the PSR-15
  middleware.
- Five-role review in TDD-005 §10.
- Next: the owner reviews TDD-005; then TASK-070 (the core).

### 2026-12-28 — M7 opened; TASK-069: Laravel spike

- The owner merged #9 and #70, approved release 0.2.0 of keycloak-event-delivery, and opened M7.
- [TASK-069](backlog/tasks/TASK-069-laravel-spike.md) done. A throwaway Laravel 13 app on client 0.8.0 ran four
  flows against the stand:
  - JWT guard: a Keycloak token reaches `/api/me`, and a missing or forged one gets 401;
  - password export of bcrypt and argon2id hashes, then the first login in Keycloak;
  - mapping through the bundle's `LocalEntityMapper`;
  - the bundle's bootstrapper, in a throwaway realm.
- Found:
  - the bundle's mapping and bootstrap code (about 1,400 lines) is plain PHP, but only reachable with
    13 Symfony packages;
  - Eloquent attributes fail the attribute config's `ReflectionProperty`;
  - the config defaults live in the Symfony Config tree;
  - the JWT acceptance logic would be copied.
- [ADR 0016](architecture/adr/0016-shared-bridge-core-for-framework-adapters.md) Proposed:
  - `keycloak-bridge-core`;
  - the bundle on it from 0.7.0, with deprecated aliases;
  - `laravel-keycloak-bridge`, then `yii3-keycloak-bridge`.
- Next: the owner decides on ADR 0016, and on creating the repositories.

### 2026-12-28 — TASK-068: per-user order (audit B1)

- The owner merged the audit (#69) and gave the go for B1.
- [TASK-068](backlog/tasks/TASK-068-per-user-order.md) in review, in the keycloak-event-delivery PR and this PR:
  - the dispatcher claims oldest first and holds a user's row behind an earlier pending one;
  - `aws-sqs` FIFO calls carry one event per group;
  - two indexes in new changeSets;
  - `make events-e2e` test 9b.
- The new test fails on 0.1.0 (2 of 2) and passes on the fix, on 26.8.4 and on a fresh 26.0.5.
- TDD-004 §1, §4.2 and §4.3 amended; stack rule 6 updated.
- The owner merged #9 and approved the release: keycloak-event-delivery 0.2.0 (release PR #10, tag `v0.2.0`,
  three jars with `.sha256`, two clean builds identical). This PR pins it; `make events-e2e` 10/10 and
  `make events-flow` 5/5 on the released jars.

### 2026-12-28 — Five-role audit of the whole codebase after M6

The owner closed EPIC-008 and M6, and started the audit the milestone rule asks for.
- Read: the extension's settings, outbox store and dispatcher; the client's signature verifier; the bundle's
  webhook route and handler; the stand app's listener; the stack page.
- Checked on the stand (Keycloak 26.8.4, the released 0.1.0 jars), in throwaway realms that were removed
  afterwards:
  - the Admin API masks the webhook secret (`**********`);
  - the order of two updates of one user (B1);
  - a password changed by the user in Keycloak's own form.
- `composer audit` for both stand apps and the bundle; the Dependabot alerts of every repository; the pinned
  actions.

| # | Role | Finding | Action |
|---|------|---------|--------|
| B1 | Builder | **A user's events can arrive out of order, on every transport.** The dispatcher claims due rows by `next_attempt_at` and never holds a user's later rows while an earlier one waits. A retried event is overtaken by the next one, and two nodes can send a user's two events at once. The README says "order holds" on a FIFO queue, and TDD-004 §1 says order is kept per user where the target supports it. Reproduced on the stand twice out of twice (`http`: the first update got a 503, the second was delivered before its retry). The stand app is not affected: it reads the user from Keycloak on every event. A consumer that trusts FIFO order is affected, and the bundle's events doc says nothing about order | Docs corrected here: no order across retries or nodes; handlers must not depend on order (stack rule 6). Backlog: the same paragraph in the bundle's `keycloak-events.md` and the extension README, with their next PRs. Proposed for the owner: a task that holds a user's later rows while an earlier row of that user is pending or leased, with the cost spelled out (one stuck event holds that user's later events until it goes dead). TDD-004 amendment first |
| B2 | Maintainer | The supported Keycloak floor, 26.0.5, is in the range of two published Keycloak advisories (fixed after 26.5.2). The Dependabot alerts on keycloak-event-delivery (#1, #2) and on the legacy-hash extension (#1, #2) are about that build baseline. The jars do not contain Keycloak, and osv-scanner finds nothing in them | Stack rule 5 now says to run the latest 26.x patch. Dismissing the alerts as "not used in the shipped jar" is the owner's call |
| B3 | Maintainer | Dependabot alert #3 on keycloak-event-delivery, Micrometer 1.13.5: the provided Keycloak 26.0 copy, not shipped | Same as B2 |
| B4 | Grower | `docs/stack.md` was stale. It listed client 0.6.0 and bundle 0.5.3, left out keycloak-event-delivery, and had no rule for event consumers | Fixed here: repositories and versions, compatibility rows for event delivery and the catch-up, rule 6 (at least once, no order, deduplicate, read the user from Keycloak) |
| B5 | Maintainer | Pinned actions: `shivammathur/setup-php` (client, bundle) is one commit behind its `v2` tag. `actions/checkout` and `actions/setup-java` are current for `v4`, but v7 and v6 exist | Backlog: refresh setup-php with the next library PR (every push starts a workflow). Major bumps are the owner's call |
| B6 | Builder | The bundle's deduplication is check, then dispatch, then save. Two copies of one event that arrive together are both dispatched | Accepted: delivery is at least once, and handlers are idempotent (rule 6). No code change |
| B7 | Prototyper | ADR 0007 option C (the authenticator checks `sub` against the stored Keycloak id) was to be decided "together with step 4". Step 4 is closed and it is still open. Bulk migration (EPIC-006) and the Laravel and Yii3 bridges (M7) remain unproven | ADR 0007 C: owner decision. The rest is unchanged |

Closed by the audit:
- The live `UPDATE_CREDENTIAL` check from TASK-058. A user changed their own password in Keycloak's form, and the
  stand receiver got `user.password_changed` (26.8.4).

Unchanged:
- The cursor-pool warning, and A2, A3, A4 and A6, stay in the hardening backlog.
- No dead code was found. The extension's guards hold: the secret is masked, the policy is checked against the
  connected address, the payloads carry no personal data, and the outbox write has a timeout.

### 2026-12-28 — M6 closed

- The owner merged stand #68 and closed EPIC-008 and M6.
- Released in M6:
  - keycloak-event-delivery 0.1.0;
  - client 0.7.0 and 0.8.0;
  - bundle 0.5.4 and 0.6.0.

### 2026-12-28 — EPIC-008 acceptance check

- The owner merged stand #67 (TASK-067).
- [EPIC-008](backlog/epics/EPIC-008-keycloak-event-webhooks.md) checked against its five criteria on the released
  0.1.0 jars. All five are met: latency, restart, one sender, payloads and the bound. The evidence is in the epic.
- Found:
  - an admin user change costs about 1 ms more with delivery on. That is the outbox row in its own transaction,
    and logins are not affected;
  - the latency fitness check was flaky, because the modes ran one after another and machine drift landed on the
    last one. The modes now take turns over four rounds, with pooled samples: five runs out of five pass.
  - the bound check now requires the drop to be logged at ERROR.
- TDD-004 §6 note amended. Next: the owner decides on closing EPIC-008 and M6, then the post-M6 audit.

### 2026-12-27 — keycloak-event-delivery 0.1.0; TASK-067: the stand on the released jars

- The owner merged keycloak-event-delivery #7 and stand #66 (TASK-065).
- With the owner's approval, keycloak-event-delivery 0.1.0 was released:
  - release PR #8, tag `v0.1.0`;
  - three jars (core, aws-sqs, gcp-pubsub), each with a `.sha256`;
  - two clean builds gave the same bytes.
- [TASK-067](backlog/tasks/TASK-067-stand-pins-event-delivery.md) in review:
  - `make events-extension` downloads the pinned jars and checks them against checksums in the Makefile;
  - `make events-extension-local` builds `EVENTS_SRC`;
  - the vectors check reads the tag.
- `make events-e2e` passes 9/9, and `make events-flow` passes all five paths, on the released jars. TDD-004 §4.10
  amended.
- Next: check EPIC-008 against its acceptance criteria, then run the post-M6 audit.

### 2026-12-27 — TASK-065: `gcp-pubsub` transport, emulator

- The owner merged keycloak-event-delivery #6 and stand #65 (TASK-064).
- [TASK-065](backlog/tasks/TASK-065-gcp-pubsub-transport.md) in review:
  - the `gcp-pubsub` transport in its own shaded jar (7.1 MB, reproducible), REST publish with ordering keys,
    tokens from Application Default Credentials and only over https, `allowed-projects`;
  - its shaded libraries at Google's versions, not the older ones of Keycloak's BOM (osv clean);
  - the stand runs the flow through the Pub/Sub emulator (`make events-flow`: five paths).
- TDD-004 §4.1, §4.4 and §4.10 amended. Next: release 0.1.0 of the three jars (owner's approval), then the
  post-M6 audit.

### 2026-12-27 — TASK-064: `aws-sqs` transport, ElasticMQ, TLS trust

- The owner merged stand #64 (TASK-063).
- [TASK-064](backlog/tasks/TASK-064-aws-sqs-transport.md) in review:
  - the `aws-sqs` transport in its own shaded jar (5.5 MB, reproducible); credentials only from the AWS default
    chain; operator policy on accounts, regions and the endpoint; README with a least-privilege IAM policy;
  - the stand runs the flow through ElasticMQ (`make events-flow`: webhook, catch-up, reconcile, SQS);
  - `truststore-paths` reaches the transport (`make events-e2e` test 9), TASK-060's open question;
  - local CI scans the shaded libraries with osv-scanner (TDD-004 §4.11).
- TDD-004 §4.4, §4.10 and §4.11 amended. Next: TASK-065 (`gcp-pubsub`).

### 2026-12-27 — TASK-063: event flow into the Symfony app, fitness functions

- The owner merged bundle #38 and stand #63 (TASK-062); bundle 0.6.0 released.
- [TASK-063](backlog/tasks/TASK-063-events-flow-and-fitness.md) in review:
  - the demo apps keep a local copy of Keycloak users from events (client 0.8, bundle 0.6);
  - `make events-bootstrap`, `make events-flow` (webhook, catch-up, reconcile; each event once), and
    `make events-fitness` (latency with the target down or slow, restart, payloads, the 100 000-row bound,
    throughput).
- All green on 26.8.4; login and update latency with the target down or slow stayed at the baseline. TASK-059's
  and TASK-060's open measurements are answered (0.3 s with 100 500 due rows elsewhere; 45 events/s).
- TDD-004 §4.10 and §6 amended. Moved: the TLS trust-store check to TASK-064; a live `UPDATE_CREDENTIAL` to the
  post-M6 audit backlog.

### 2026-12-27 — TASK-062: bundle events route, catch-up and reconcile

- The owner merged keycloak-event-delivery #5, client #56 and stand #62 (TASK-061); client 0.8.0 released.
- [TASK-062](backlog/tasks/TASK-062-bundle-events.md) in review:
  - symfony-keycloak-bundle: `keycloak_bridge.events` with the webhook route (signature, dedupe, dispatch of the
    client's event classes, or Messenger), `keycloak:events:catch-up` with a stored cursor, and
    `keycloak:events:reconcile` with missing-user checks by id; `docs/keycloak-events.md`; in the mutation gate.
- Found in review and fixed: the body bound now checks the declared length first; the reconcile holds ids only
  when it needs them.
- TDD-004 §4.9 amended (event classes, config shape, the catch-up's starting point, the reconcile's check).
- Moved: the real-Keycloak run of both commands to TASK-063; a cursor-pool warning to the hardening backlog.
  Release 0.6.0 waits for the owner.

### 2026-12-27 — TASK-061: client verifier, parser, stored-event feed

- The owner merged keycloak-event-delivery #4 and stand #61 (TASK-060).
- [TASK-061](backlog/tasks/TASK-061-client-event-feed.md):
  - keycloak-event-delivery: 33 mapping vectors (stored events in, envelopes out), read by the listener's tests;
  - keycloak-php-client: `WebhookSignatureVerifier`, `EnvelopeParser` with typed events, `StoredEventMapper`,
    `KeycloakEventFeed` with its cursor, and `docs/keycloak-events.md`; in the mutation gate;
  - stand: `make events-vectors-check`.
- Checked by hand on throwaway Keycloak: the feed on 26.8.4 gives each event once, across reads and the overlap;
  26.0.5 gives the "unsupported" error.
- Found in review and fixed: personal data in the exception of a broken answer; an endless loop if paging is
  ignored.
- TDD-004 §4.8 amended (namespaces, the verifier's clock and secrets, the feed's shape).
- Moved: the automated catch-up check against Keycloak to TASK-063. Release 0.8.0 waits for the owner.

### 2026-12-27 — TASK-060: `http` transport and stand checks (keycloak-event-delivery PR #4)

- The owner merged keycloak-event-delivery #3 and stand #60 (TASK-059).
- [TASK-060](backlog/tasks/TASK-060-http-transport.md) in review:
  - the `http` transport: signed POSTs, status mapping and `Retry-After`;
  - the operator policy, checked on save and at send, against the address actually connected to;
  - shared signature vectors;
  - the SPI's send deadline.
- Stand: `make events-e2e` on both nodes, green on 26.8.4 and 26.0.5 with fresh databases. It checks:
  - the policy on save;
  - signed delivery, once per event, from both nodes;
  - retry, then delivery; dead after 410;
  - a node killed mid-send (resent 12–13 s later);
  - a broken table, and a locked table (222–230 ms against a 17–25 ms baseline).
- Found and fixed on the stand: on a fresh 26.0.5 database the PostgreSQL timeouts were off until a restart, so a
  locked table held a request for 4.5 s. The database type is now read at the first write.
- TDD-004 amended:
  - the send deadline;
  - the socket client for DNS pinning;
  - policy refusals at send time are retried;
  - the events overlay instead of a profile;
  - the demo realm's bootstrap moved to TASK-063.
- Review findings, deferred:
  - the trust store with Keycloak's `truststore-paths` is to be checked in TASK-063;
  - keep-alive and its cost go to the fitness runs (TASK-063);
  - socket writes without a timeout of their own are a recorded residual risk.

### 2026-12-26 — TASK-059: event dispatcher (keycloak-event-delivery PR #3)

- The owner merged keycloak-event-delivery #2 and stand #59 (TASK-058).
- [TASK-059](backlog/tasks/TASK-059-event-dispatcher.md): claim with a lease and `SKIP LOCKED`, send
  outside transactions on a bounded pool, settle with backoff and dead rows, a circuit breaker per realm, and
  housekeeping (retention, deleted realms, the per-realm bound, the depth gauge).
- Checked by hand on two clustered nodes, 26.8.4 and 26.0.5:
  - every event was sent exactly once, and the two nodes shared the work;
  - retry, the circuit breaker and dead rows behaved as designed;
  - when a node was killed mid-send, the other node sent the event after the lease expired;
  - the bound and the cleanup of deleted realms worked.
- TDD-004 amended:
  - every node ticks, with no cluster-aware runner;
  - the time budget is per realm send;
  - housekeeping runs every minute;
  - new option `send-timeout-ms`.
- Review: the per-tick query of due realms is to be measured in the fitness runs (TASK-063), and TASK-060 keeps
  response bodies out of `LAST_ERROR`.

### 2026-12-26 — TASK-058: event recording (keycloak-event-delivery PR #2)

- [TASK-058](backlog/tasks/TASK-058-event-recording.md): realm settings component and tab, envelope v1
  with Keycloak's event id, the `event-delivery` listener (global on 26.8), and the outbox insert after commit
  with a 200 ms timeout.
- Checked by hand on 26.0.5 and 26.8.4 with PostgreSQL:
  - nine mapped events gave nine rows, each with the id Keycloak stored, for admin events too (ADR 0015's open
    point);
  - a missing table and a locked table never failed the request (242 ms against a 31–38 ms baseline);
  - metrics reach `/metrics`.
- Found and fixed: a transport's validation message with braces gave 500.
- TDD-004 amended: no settings cache of its own, listener registration on 26.0, provider id `Event delivery`.
  The stand profile and the broken-table test move to TASK-060, since delivery needs an installed transport.
- Review: two points for TASK-059 (rows accumulate until the dispatcher exists; the timeout does not bound the
  wait for a pooled connection).

### 2026-12-26 — ADR 0015 accepted; TASK-057 merged; TASK-058 started

- The owner accepted [ADR 0015](architecture/adr/0015-catch-up-through-keycloak-stored-events.md) as proposed
  (option B: Keycloak's stored events through the Admin API, with its personal data exposure, newer Keycloak only).
- TDD-004 amended to match: the outbox `ID` and envelope `id` are Keycloak's event id (§4.2), the bundle gets
  `keycloak:events:catch-up` (§4.9), and TASK-061/062 carry the feed, the stored-event mapper and the command.
- The owner merged keycloak-event-delivery PR #1 (TASK-057) and this docs PR. Next: TASK-058 (core recording).

### 2026-12-26 — TASK-057: event delivery skeleton (keycloak-event-delivery PR #1)

- [TASK-057](backlog/tasks/TASK-057-event-delivery-skeleton.md):
  - a multi-module build with the legacy-hash extension's gates;
  - the transport SPI contract in `core`;
  - a script-only wrapper, and a CI file with pinned actions.
- Local CI is green on 26.0.5 and 26.8.4.
- Checked in Keycloak:
  - the jar loads;
  - Micrometer counters reach `/metrics`, but a gauge needs a strong reference;
  - a component secret is masked by the API and partial export, and written in clear by `kc.sh export`. The
    README will recommend a vault reference.

### 2026-12-26 — TDD-004 accepted; repository renamed; catch-up checked (TASK-066), ADR 0015 proposed

- TDD-004 is accepted (stand #57 merged), and the repository is renamed to `apacheborys/keycloak-event-delivery`.
  GitHub redirects the old name.
- The owner asked for a way for offline consumers to catch up, and assumed Keycloak's Admin API serves stored
  events. TASK-066 confirmed it on 26.0.5 and 26.8.4:
  - `/events` and `/admin-events` exist, and `view-events` is enough. On 26.8 the client also needs `kc-admin-api`;
  - storage is off by default and keeps events forever once on;
  - a usable cursor (`id`, epoch `dateFrom`, `direction=asc`) exists on 26.8.4 only;
  - the listener sees the same event id that Keycloak stores;
  - stored user events carry IP addresses and changed values.
- [ADR 0015](architecture/adr/0015-catch-up-through-keycloak-stored-events.md) is Proposed:
  - catch-up through that API, with the envelope id equal to Keycloak's id, so push and pull deduplicate;
  - the mapping in PHP too, kept in step by shared vectors;
  - newer Keycloak only;
  - the full reconcile stays as the last resort.

### 2026-12-26 — TDD-004 proposed (event delivery)

- The owner accepted ADR 0014 as proposed: one transport per realm, and the tab needs `declarative-ui`. Stand #56
  is merged.
- [TDD-004](architecture/tdd/TDD-004-event-delivery-extension.md) is Proposed. It covers:
  - three modules: core with `http`, and the optional AWS SQS and GCP Pub/Sub jars;
  - recording after commit with a 200 ms bounded transaction;
  - the outbox table, with no foreign keys;
  - the dispatcher: lease with `SKIP LOCKED`, backoff, circuit breaker per realm, retention and bound;
  - the transport SPI and its result mapping per transport;
  - one realm component with a dynamic tab;
  - envelope v1, ids and field names only;
  - an operator policy against SSRF;
  - the PHP verifier and parser (client 0.8.0), and the route, dedupe, events and reconcile (bundle);
  - the stand profile and fitness functions;
  - the rollout as TASK-057 to TASK-065.
- The owner accepted TDD-004 with its proposals: `user.locked` stays, the repository is renamed to
  `keycloak-event-delivery`, and the defaults stand.

### 2026-12-26 — Releases client 0.7.0 and bundle 0.5.4; transports spike (TASK-056), ADR 0014 proposed

- Approved by the owner and released:
  - client 0.7.0: only access tokens are accepted;
  - bundle 0.5.4: works with client 0.5.2, 0.6 and 0.7.
  - The new tag ruleset did not get in the way: admins bypass it.
- The stand apps run client 0.7.0 and bundle 0.5.4. The suites, jwt-policy, legacy-hash and `make lint` are green.
- The owner asked for an extensible extension that also delivers to AWS SQS and GCP Pub/Sub, with one set of
  settings per realm in the admin console. Spike (TASK-056) on 26.0.5 and 26.8.4:
  - the shaded SQS (5.1 MB) and Pub/Sub (6.5 MB) jars load together and deliver to ElasticMQ and the Pub/Sub
    emulator;
  - a `UiTabProvider` stores one component per realm, with validation and a masked secret;
  - the console shows the tab only with the experimental `declarative-ui` feature. The settings work over the
    Admin REST API without it.
- [ADR 0014](architecture/adr/0014-pluggable-delivery-transports-and-realm-settings.md), accepted by the owner the same day as proposed:
  - a transport SPI, with `http` in the core and the cloud transports in optional jars;
  - one realm component for the settings;
  - cloud credentials from the default chains;
  - an operator allowlist against SSRF.
- Residual risks of the GitHub hardening, as promised:
  - the admin bypass means a stolen admin token can still move tags. The owner should keep 2FA on, and keep the
    local `gh` token's scopes in mind (`repo`, `workflow`);
  - SHA-pinned actions do not update themselves, so they are refreshed at the audit after each milestone.

### 2026-12-26 — GitHub repository hardening; new repository keycloak-event-webhook

- The owner accepted ADR 0013 and allowed a new public repository. `apacheborys/keycloak-event-webhook` was
  created with the same policy files as the extension (MIT, SECURITY, code of conduct, contributing, templates,
  code owners) and the same `main` ruleset as the client.
- Audit of the GitHub settings of all repositories, done at the owner's request.
  - Already right: the owner is the only collaborator; there are no deploy keys, webhooks or Actions secrets; the
    workflow token is read-only and cannot approve PRs.
  - Gaps found: tags unprotected everywhere, although Composer installs by tag; no `main` ruleset on the
    extension; `SECURITY.md` asking for private reports while private reporting was off (bundle, extension,
    stand); secret scanning and push protection off (extension, stand); Dependabot alerts off; third-party
    actions referenced by tag, with any action allowed; fork workflows approved only for first-time contributors;
    no LICENSE, SECURITY or CODEOWNERS in the stand; unused wikis; branches not deleted after merge.
- Applied with the owner's approval, on all five repositories:
  - a `tags` ruleset: no deletion, update or force-push, and creation by admins only, who bypass it to release;
  - a `main` ruleset on the extension;
  - private vulnerability reporting, secret scanning with push protection, and Dependabot alerts (alerts only,
    no automatic PRs, so no Actions minutes);
  - approval for workflows from every external contributor;
  - only GitHub-owned actions and `shivammathur/setup-php` allowed;
  - delete-branch-on-merge on, and wikis off on the client and bundle.
- In PRs: actions pinned by SHA with `permissions: contents: read` in each workflow (client #54, bundle #36,
  extension #9, which also adds CODEOWNERS); MIT LICENSE, SECURITY.md and CODEOWNERS for the stand (this PR).
  After that, the stand's ruleset also requires code-owner review.
- Signed commits are not required: with merge commits and local CI they add friction for little gain.

### 2026-12-26 — M6 opened: outbox spike (TASK-055), ADR 0013 proposed

- The owner merged client #53, bundle #35 and stand #53 (TASK-053, TASK-054) and opened M6. Client 0.7.0 and the
  bundle release still wait for the owner's go-ahead.
- Spike on throwaway two-node clusters, 26.0.5 and 26.8.4 (details in TASK-055):
  - every event tested arrives inside an active transaction;
  - admin events reach listeners without `adminEventsEnabled`;
  - `ClusterAwareScheduledTaskRunner` only prevents concurrent runs, so a row lease is required;
  - a JPA entity needs `keycloak-model-jpa` at compile time only;
  - both SPIs are flagged internal.
- New finding: an outbox insert that fails in the same transaction fails the login (500) and rolls back admin
  changes. In its own transaction after commit it costs 2–3 ms instead of 30–90 µs and never fails the request.
  [ADR 0013](architecture/adr/0013-outbox-row-in-its-own-transaction-after-commit.md) proposes that, and makes
  reconcile part of the contract. The owner accepted it the same day, and allowed a new public repository for the
  extension, with the same policies as the other Keycloak repositories.
- Next: audit the GitHub settings of every repository (owner's request), create the new repository with the same
  settings, then TDD-004.

### 2026-12-26 — Before M6: TASK-053 (access tokens only) and TASK-054 (stand on loopback)

- The owner merged the audit (stand #52) and took A1 and A5 before M6. A2, A3 and A4 stay in the hardening
  backlog.
- TASK-053 is in review as client #53 and bundle #35:
  - the client's acceptance path and the bundle's authenticator accept only `typ` "Bearer";
  - on the stand an ID token had been kept out only by the missing `scope` claim;
  - the client release will be 0.7.0.
- TASK-054 is in review: the stand publishes its ports on `127.0.0.1` by default, and the Symfony containers'
  localhost proxy goes to `nginx:80` on the compose network.
- Checks: client ci-local on 3 lanes and e2e 47/47; bundle ci-local on 6 lanes; the stand suites, jwt-policy,
  legacy-hash and `make lint`; port 8080 refused on the LAN address.

### 2026-12-26 — Five-role audit of the whole codebase after M5

The owner asked for an audit of all four repositories before M6, and made it a rule: every milestone ends with
one. Read: the client's JWT, token, cache and HTTP paths; the bundle's authenticator, user and wiring; the
extension's verifiers and provider; the stand's compose file. Checked on the stand (Keycloak 26.8.4) with a
temporary user, removed afterwards.

| # | Role | Finding | Action |
|---|------|---------|--------|
| A1 | Builder | The token type is never checked. A Keycloak ID token (`typ` "ID", `aud` = the client) is signed with the same key and issuer. On the stand it is rejected only because it has no `scope` claim, which `JwtPayload` happens to require. Once that strictness is relaxed (backlog), or a mapper adds `scope` to ID tokens, an app whose allowed audiences include its own client id accepts ID tokens as access tokens | Backlog: acceptance requires `typ` "Bearer". Must land before the `JwtPayload` relaxation |
| A2 | Builder | Admin token cache: a cached token is kept until 1 s before `expires_in`, and a 401 from the Admin API does not evict it. Clock skew or a revoked token gives 401s until the cached copy expires | Backlog: on a 401, drop the cached token and retry once; a wider default skew |
| A3 | Maintainer | The admin access token (manage-users power) is cached in plain text in the application's cache pool, `cache.app` by default, which may be a shared filesystem or Redis | Backlog: a separate pool option for the admin token, and a rule in `docs/stack.md` |
| A4 | Grower | Roles from every client in `resource_access` become Symfony roles: a user who is `admin` in another client is `admin` here unless the callsign prefix is set. Keycloak's own roles (`offline_access`, `uma_authorization`, `default-roles-*`) also arrive | Backlog: an option listing the clients whose roles count (default: all, as today), and a warning in the bundle's security doc |
| A5 | Maintainer | The stand publishes Postgres, both Keycloak nodes, Nginx and the apps on all interfaces, with the well-known passwords of `.env` (`admin`/`admin`) | Backlog: bind the stand's ports to `127.0.0.1` by default |
| A6 | Builder | The realm is put into Admin and OIDC paths without URL encoding (role names are encoded). It comes from configuration, except in the low-level verifier, which takes it from the token | Folded into the existing realm-allowlist item of the hardening backlog |
| A7 | Sweeper | The "token parsing is stricter than OIDC" backlog item still listed `resource_access.account`, accepted since client 0.6.0 | Fixed here |
| A8 | Prototyper | Bulk migration and cut-over are still unproven, and so is the load on Keycloak of a webhook outbox | Unchanged: EPIC-006 (later); M6 starts with its own spike (EPIC-008) |

No new dead code (TASK-051 was the sweep). The extension's checks hold: constant-time comparisons, cost limits
checked before any work, buffers cleared, and hashing refused (verify-only).

### 2026-12-26 — M5 closed: client 0.6.0, bundle 0.5.3

- The owner approved: stand #50 and the README links (client #51, bundle #33, extension #8) merged; EPIC-007 and
  M5 closed; client 0.6.0 and the bundle released.
- Client 0.6.0 (#52): `php-http/discovery` dropped, tokens without role claims accepted, the Internal namespaces
  `@internal`; upgrade notes in the CHANGELOG. ci-local green on 3 lanes; e2e against the stand 47/47.
- Bundle 0.5.3 (#34), a patch: it requires `^0.5.2 || ^0.6`, so nobody is forced onto client 0.6. The deprecated
  signature-failure reason stays until 0.6. Tests green with client 0.5.2; ci-local green on 6 lanes with 0.6.0.
- The stand apps run client 0.6.0 and bundle 0.5.3: suite, suite-sf8, jwt-policy, legacy-hash and `make lint`
  green.
- EPIC-007 acceptance checked (see the epic). The last three PHPStan ignores without an inline reason got one.
- Five-role review of the close:
  - Maintainer: bundle 0.5.3, a patch, no longer sets the undocumented `_keycloak_bridge.jwt.*` request
    attributes. They were never documented, and the upgrade note names them. Accepted.
  - Builder, Sweeper and Grower: no findings.
  - Deferred to bundle 0.6: remove the deprecated signature-failure reason, and require client ^0.6 only.
- Next by the owner's order: M6, webhooks through a transactional outbox (EPIC-008, ADR 0012 Accepted).

### 2026-12-26 — TASK-052: stack page and operating rules (item 10)

- TASK-051 is merged (client #50, bundle #32, stand #49), so item 9 is done.
- TASK-052 is in review. [`docs/stack.md`](stack.md) holds the repositories, a compatibility matrix (supported
  against tested), and five operating rules for the review's safeguard gaps: TLS for `base_url`, offline JWTs valid
  until `exp`, FIPS mode not supported by the extension, the password freeze between export and cut-over, and the
  Keycloak range. The libraries' READMEs link it: client #51, bundle #33, extension #8.
- With this, every item of EPIC-007 is done or in review (item 8: extension #7, merged). The epic's acceptance
  criteria can then be checked, and M5 closed.
- Pending owner decisions: the client 0.6.0 release (php-http/discovery drop and optional role claims), then the
  bundle release.

### 2026-12-26 — TASK-051: library sweep (last part of item 9)

- TASK-050 was approved by the owner and merged (client #49, stand #48).
- TASK-051 is in review as client #50 and bundle #32.
  - Client: the Internal namespaces are marked `@internal` and documented as outside the public API, and the dead
    `KeycloakHttpCore::decodeJson()` is removed. The quality commands in the docs are current.
  - Bundle: the signature-failure reason it no longer emits is deprecated, to be removed in 0.6, and the
    quick-start asks for client ^0.5.2.
- With this, every part of item 9 is done or in review. Next: item 10, documenting the safeguard gaps.
- Pending release: client 0.6.0, which collects the changes since 0.5.2. Two of them are breaking: dropping
  `php-http/discovery`, and accepting tokens without role claims. Then bundle 0.5.3 or 0.6.0, owner's call.

### 2026-12-26 — TASK-050: role claims optional

- TASK-049 is merged (#47).
- TASK-050 is in review as client #49. The proposed decision on the TASK-040 finding: `JwtPayload` no longer needs
  `resource_access.account`, and a missing `realm_access` or `resource_access` means no roles. Keycloak leaves them
  out when a realm drops its default roles, and every such token used to fail. This is a behaviour change, and the
  owner decides at merge.
- The wider "parsing stricter than OIDC" item stays open for the other claims.
- Item 9 still open: dead code and over-wide public API in the libraries, and stale library docs.

### 2026-12-26 — TASK-049: stand sweep

- In review. Composer now comes from the official image in the stand and local CI images (CI tag `-3`). The unused
  Symfony CLI is gone, and with it both installers piped from `curl` (the TASK-046 deferral is closed).
- Stale stand docs fixed: library versions, the image contents, the Python version.
- The HTTP helper trigger is not reached (2 services, trigger 4).
- Old branches, approved by the owner: 62 deleted (60 merged, plus the two `0.1` release lines, whose heads are
  recorded in TASK-049). The old local CI images were removed. TASK-047 and TASK-048 are merged (client #48,
  bundle #31, stand #46).
- Item 9 still open: dead code and over-wide public API in the libraries, stale library docs, and the
  `resource_access.account` decision (TASK-040 finding).

### 2026-12-26 — TASK-047: client PHPStan test baseline cleared

- TASK-046 is merged (#45). EPIC-007 item 9 starts, split into tasks by repository.
- TASK-047 is in review as client #48. The test baseline (142 entries, 208 errors) is gone and PHPStan max passes
  with no baseline. 7 inline ignores remain, each with a reason. Only tests changed: typed providers and helpers, and
  real assertions in place of always-true type checks.
- TASK-048 is in review as bundle #31. The bundle requires client ^0.5.2, and roles are checked by the client and
  normalised only in `KeycloakJwtUser`. Decision: the client's debug logs written before an exception stay. They
  carry masked identifiers and realms that the exception messages leave out.
- Next in item 9: the stand (HTTP helper, stale docs, installer checksums). The old branches are listed for the
  owner.

### 2026-12-26 — TASK-046: stand lint

- TASK-045 is merged: client #47, bundle #30, stand #44. Stand #43 landed in the stale `chore/client-0.5.2` branch,
  so #44 brought the same commit to main.
- EPIC-007 item 7 is in review. `make lint` runs shellcheck, hadolint and ruff (pinned images) and a drift check
  between `symfony/` and `symfony8/`.
- Fixed: bootstrap's `grep -q` under `pipefail` could misread a role check. The image build now fails when an
  installer download fails.
- Deferred: `make lint` stays out of `make demo` (it is in the DoD instead). The composer and symfony-cli
  installers are piped without a checksum (item 9).

### 2026-12-25 — TASK-045: dependency hygiene

- EPIC-007 item 6 is in review as client #47 and bundle #30. `composer deps:check` (validate, normalize, audit,
  composer-dependency-analyser) is in `check`, CI and ci-local. The audit is clean.
- Client: the unused `php-http/discovery` is dropped; `ext-openssl` and `ext-ctype` are declared; the stale Flex
  bundle-class is gone. Bundle: five dependencies it uses are declared.
- The stand apps used `php-http/discovery` without requiring it, and now require it. Applications like them break,
  so the next client release is 0.6.0, not a patch.
- Deferred: widen the bundle's client constraint `^0.5` when client 0.6.0 is released.

### 2026-12-25 — TASK-044: mutation testing

- EPIC-007 item 5 is in review as client #45 and bundle #29. Infection runs on the security-critical code with a
  floor that only goes up. Covered-code MSI: client 77 % → 96 % (floor 95), bundle 74 % → 93 % (floor 92).
- Found: the client rejected `acr` "0" (SSO-cookie sessions), so `verifyJwt()` refused those users. Fixed, and
  waiting for a client patch release, which is the owner's call. Rejected claims now say which claim failed.
- Dead code removed, guards pinned (wrong-realm and wrong-user mappers, `temporary: false`, exact e-mail lookup),
  and the exporter tied to Symfony's own hasher defaults.
- Deferred to item 9: the bundle's duplicate role normalisation, and debug logs written just before an exception.
- Merged by the owner; client 0.5.2 released with the `acr` fix. Stand apps on client ^0.5.2: suite, suite-sf8 and
  legacy-hash green. Next: item 6 (dependency hygiene).

### 2026-12-25 — TASK-043: line-coverage floor

- EPIC-007 item 4 is in review as client #44 and bundle #28:
  - measured: client 85.87 %, bundle 85.52 % of lines; the floor is 85 % and only goes up;
  - `composer test:coverage` with pcov; the CI step runs once; `ci-local` images now have pcov, which the PHP 8.6
    image cannot install yet.
- Found: the bundle's test kernels reused a compiled container between runs, so some tests depended on earlier runs.
  Fixed with a cache per process.
- Branch coverage is not measured: Xdebug ran out of memory, and pcov measures lines only. Mutation testing (item 5)
  is the stronger signal.

## Hardening backlog

- [x] H1 Key cache hardening (keycloak-php-client, bundle config): see the 2026-12-24 review-log
      entries. Delivered as M2 (client and bundle 0.3.0); EPIC-003 closed by the owner 2026-12-25: [EPIC-003](backlog/epics/EPIC-003-signing-key-cache-hardening.md),
      ADR 0008 (Accepted 2026-12-24), TDD-002.
- [x] Support policy for maintenance branches. Owner decision, 2026-12-24: the libraries have no users yet, so
      `0.1` is not maintained and fixes are not backported. Revisit when the first consumer appears.
- [ ] Audit B1 (post-M6): keep a user's events in order. The owner gave the go on 2026-12-28:
      [TASK-068](backlog/tasks/TASK-068-per-user-order.md) done, released in keycloak-event-delivery 0.2.0.
      Still open: the bundle's `keycloak-events.md` gets an "Order" paragraph with its next PR; a gauge of
      held users (deferred in TASK-068).
- [ ] Audit F4 (post-M10): remove the event-delivery tab of 0.2 in 0.4 or later. First the stand's events suites
      switch transports on a page destination instead of the tab (`scripts/bootstrap-events.py`).
- [ ] Audit B2/B3: dismiss the Dependabot alerts on the provided Keycloak and Micrometer (owner's call).
- [ ] Audit B5: refresh the `shivammathur/setup-php` pin in the client and the bundle with their next PR. The
      checkout v7 and setup-java v6 majors are the owner's call.
- [ ] Bundle events (TASK-062): warn at container build when `events.catch_up` keeps its cursor in `cache.app` or
      another pool cleared on deploy.
- [ ] ADR 0007 option C: the authenticator cross-checks `sub` with the persisted Keycloak id, as
      defense in depth. Decide together with step 4, where local copies carry `keycloakId`. Step 4 closed
      2026-12-28 without the decision (audit B7): open for the owner.
- [ ] Bundle: support Symfony 8 (TASK-029 finding). Taken up by the owner on 2026-12-25 as TASK-032 (ADR 0010):
      bundle on `^7.4 || ^8.0`, CI on both lines, and a Symfony 8 app on the stand.
- [ ] Decision: should non-identifier mapped attributes (for example a first name) stay user-editable?
- [ ] Client token parsing is stricter than OIDC (TASK-027 review): `JwtPayload` requires `acr`, `scope`,
      `email_verified`, `preferred_username` and a UUID `sub` (`resource_access.account` is optional since client
      0.6.0). Prerequisite: the `typ` check of audit finding A1. Today the required `scope` is what rejects ID
      tokens. Lightweight access tokens,
      clients without the `account` audience, or transient federated users (non-UUID `sub`) would fail to parse.
      Relax to what the library actually uses; needs a decision on the public getters' types.
- [ ] Audit A1 ([TASK-053](backlog/tasks/TASK-053-accept-only-access-tokens.md), in review): the acceptance path (client `KeycloakService::verifyJwt()`, bundle authenticator) requires `typ`
      "Bearer", so an ID token is never accepted as an access token. Client minor, with an upgrade note.
- [ ] Audit A2: the admin token provider drops its cached token on a 401 from the Admin API and retries once.
      The default safety skew grows from 1 s to about 30 s.
- [ ] Audit A3: the admin access token gets its own cache option in the bundle (default: no cache, or a pool
      named by the application). `docs/stack.md` states where it lives.
- [ ] Audit A4: a bundle option listing the clients whose `resource_access` roles count (default: all, as
      today), and a warning in `docs/security.md`.
- [ ] Audit A5 ([TASK-054](backlog/tasks/TASK-054-stand-ports-on-loopback.md), in review): the stand binds its published ports to `127.0.0.1` by default; one variable opens them.
- [ ] Narrow the cold-start refresh race (ADR 0008 residual). TASK-020 load run: 3–8 of 8 processes that start
      in the same millisecond fetch JWKS or discovery once; steady state is exact. Option: write a unique
      marker, re-read it after a short random delay, refresh only if still ours (needs an ADR 0008 addendum).
      Deferred: the cache warmer removes the cold start on deploy; option A (distributed lock) stays deferred.
- [ ] Low-level `KeycloakJwtVerificationService` derives the realm from the token's `iss`: unbounded realm names
      (one discovery request and cache entry each). Older than ADR 0008; the acceptance path and the bundle
      check the issuer allowlist first. Option: an optional allowlist of realms in the verifier. Found in the
      TASK-015 review, 2026-12-24. The same change should URL-encode the realm in every path (audit A6).
      Bootstrap makes every ensured attribute admin-editable only (since client 0.1.1 / bundle
      0.1.2). That is safe, but users can no longer edit their profile in the Account Console.
      Owner decides. Implement in step 2 if it changes.
- [ ] Identity key and idempotency across services (owner, 2026-12-24; design when step 3b starts).
  - A person must be exactly one Keycloak user, and every service must agree who that is. The
    Keycloak user id is technical. The idempotency key is a business rule, for example "one
    user per email".
  - Questions for the design:
    - Is the rule realm policy (`duplicateEmailsAllowed=false`, `loginWithEmailAllowed`,
      `registrationEmailAsUsername`, `editUsernameAllowed`), bridge configuration, or both? For
      example, a bundle option `identity_key: email | username | attribute:<name>`, with bootstrap
      checking or enforcing the matching realm settings and refusing an unsafe combination, so
      the developer chooses consciously.
    - Custom attributes: check whether Keycloak can enforce uniqueness of an attribute at all.
      If it cannot, the bridge must look the user up before it creates one.
    - Today `external-user-id` is the service-local id prefixed with a callsign. It identifies the
      user inside one service; it is not the cross-service identity.
  - Consumers: step 3b (migration links or skips users by this key), step 4 (events are mapped to
    local users by it), step 5 (several frameworks and services share one realm), and the
    bundle's create/update paths (create-or-link instead of failing on a duplicate).
- [ ] Extension: cap the number of argon2 verifications running at once (TDD-003, open question 2). Deferred
      2026-12-25: the limits bound the cost of one login; revisit when a load test or a real cut-over shows heap
      pressure. **Triggered 2026-12-31** (TASK-086): 20 first logins at once with PHP's default argon2id overloaded the
      stand. Now in EPIC-006 (M11).
- [ ] Step 3b: report how many users still have a legacy credential (by algorithm id), so operators know when the
      migration is complete and when to expire the remaining hashes (TASK-033 review). Now in EPIC-006.
- [x] M5 quality baseline (closed 2026-12-26): [EPIC-007](backlog/epics/EPIC-007-project-review-hardening.md). Item 10 documents the
      review's safeguard gaps; the code safeguards (TLS guard, coexistence rule) wait, as the owner asked.
- [ ] Packagist (owner deferral of 2026-12-25): the review recommends revisiting after M5. With bulk migration,
      the libraries cover the core promise, and VCS installs cost every consumer GitHub API limits.
- Trigger-based deferrals, picked up only when the trigger happens:
  - client `AttributeDto`: fold `withRequired()` / `withPermissions()` into a private `copy()` when
    a third such wither appears (TASK-002);
  - stand: an HTTP helper is duplicated across flow services. Extract it when a fourth service
    needs it (TASK-009);
  - stand: if `JWT policy demo` fails again, keep the output and fix it (TASK-030: 24/24, not reproduced);
  - stand: make PHP 8.6 the default when a stable Xdebug supports it (TASK-030: 3.6.0alpha1 only on
    2026-12-25).
- [x] Client accepts a PSR-16 cache for signing keys and the realm list, so the Laravel bridge can drop
      `symfony/cache` (TDD-005 §9 Q1, decided by the owner 2026-12-28: after the Laravel bridge 0.1.0).
      2026-12-29: due before the Yii3 bridge (owner); design TDD-006 §4.2, TASK-076 (client 0.9.0).
      2026-12-29: done ([TASK-076](backlog/tasks/TASK-076-client-psr16.md)): `Cache\SimpleCachePool`, the
      factory takes either cache. Client 0.9.0 released (keycloak-php-client #58); core 0.1.1 accepts it
      (keycloak-bridge-core #2). The Laravel bridge moves to it in 0.2.0 (TDD-006 §9 Q2).
