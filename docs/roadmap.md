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
| 2 | Stand hardening, CI, Packagist, commit | stand, client, bundle | 1 |
| 3a | Rewrite the legacy password hash provider | extension, client, bundle | 2 |
| 3b | Bulk user migration command | bundle, client, stand | 3a |
| 4 | Keycloak events → PHP sync | extension, client, bundle, stand | 2 (3b helpful) |
| 5 | Other frameworks (Laravel, Yii3, PSR-15) | new packages, stand | 1–4 |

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

**Implementation.**
- [ ] Client: `EnsureUserIdentifierAttributeDto` gets `?AttributeRequiredDto $required = null`
      (default: not required) and `bool $reconcileRequired = false`.
- [ ] Client: `buildIdentifierAttribute()` uses the DTO value; when the attribute exists and
      `reconcileRequired` is true, write `required` (incl. removing it) in the same
      read-compare-write path as validators (no write when unchanged).
- [ ] Bundle: identifier attribute config passes `required` (already parsed by
      `UserEntityAttributeConfig::normalizeRequired`) into the DTO; default `null`.
      Add `reconcile_required` option to the bootstrapper/config.
- [ ] Tests — client unit: default payload has no `required`; explicit required is sent;
      reconcile removes/sets; no write when equal.
- [ ] Tests — client e2e: a user created *before* `ensureUserIdentifierAttribute()` can still
      log in with a password afterwards (regression for this bug).
- [ ] Tests — bundle: container/bootstrapper test for the default and the explicit option.
- [ ] Release client 0.2.0 + bundle 0.2.0 (behavior change), CHANGELOG + upgrade note with
      the one-off fix for already-broken realms (`reconcile_required: true` run, or kcadm snippet).
- [ ] Stand: bump to 0.2.x, drop the manual profile edit; advanced-suite + admin login green
      on a fresh volume.

**Done when** a fresh stand runs bootstrap + suite and `admin` can still log in.

## Step 2 — stand hardening, CI, Packagist, commit

- [ ] `bootstrap-keycloak.sh`: set flow flags (`standardFlowEnabled`, etc.) only on create,
      never overwrite an existing client's flows; only secret/service-account are reconciled.
- [ ] Move demo users out of `master` into a dedicated realm (`demo`); give the service
      account least-privilege `realm-management` roles (manage-users, view-users, query-users,
      manage-realm, view-realm, manage-clients, query-clients) instead of realm `admin`.
      Update `.env.example` (issuer/realms) and docs.
- [ ] Bootstrap entity list: the bundle ships `keycloak-bridge:bootstrap` that iterates all
      configured `user_entities`; remove the demo's hardcoded `KeycloakBootstrapCommand`.
- [ ] Xdebug off by default (`XDEBUG_MODE=off` in compose, opt-in via env); drop the
      per-script `XDEBUG_MODE=off` prefixes.
- [ ] Keycloak image: latest 26.x (check current release at implementation time); keep
      26.0.x in CI matrix as the oldest supported.
- [ ] One command for a fresh clone: `make demo` (up → wait healthy → bootstrap → migrate →
      advanced-suite). `make test` for library suites inside the PHP image.
- [ ] CI (`keycloak-cluster/.github/workflows/stand.yml`): compose up, bootstrap,
      advanced-suite, `scripts/test-jwt-policy-demo.py`.
- [ ] Client CI: add an e2e job against a Keycloak service container (disposable realm mode).
- [ ] Packagist: register `apacheborys/keycloak-php-client` and
      `apacheborys/symfony-keycloak-bundle` (owner action), then drop the `vcs` repositories
      from the stand's `composer.json`.
- [ ] README: quickstart first (≤ 15 lines), details moved to `docs/`.
- [ ] Branch + PR(s); merge after review.

## Step 3a — rewrite the legacy password hash provider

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
  | `symfony-message-digest` | base64/hex digest of `pass{salt}`, N iterations | Symfony ≤ 4 legacy encoders |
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
- [ ] Own PHC parser + verifiers (argon2 via BC `Argon2BytesGenerator`, bcrypt via BC
      `OpenBSDBCrypt.checkPassword`, PBKDF2 via JCA, message digest via JCA).
- [ ] Test vectors generated by real PHP/Symfony (`tools/generate-vectors.php` in the PHP
      image) committed as JSON; JUnit runs them + negative/malformed/limit cases.
- [ ] Maven: Java 17, KC version matrix (26.0.x, latest 26.x) in CI; jar published to GitHub
      Releases with checksum; stand downloads a pinned version instead of a committed jar.
- [ ] Client: `HashAlgorithm` new cases + `PasswordDto` salt/parameters; legacy cases kept.
- [ ] Bundle: map the app's configured Symfony password hasher to a Keycloak algorithm id
      automatically (no manual algorithm choice for the common case).
- [ ] Stand: functional suite covers all ids + aliases + "rehash after first login" check.
- [ ] Docs: rewrite README of the extension; migration guide for old ids.

## Step 3b — bulk user migration command

The stand proves one user at a time; real migrations need a batch tool.

- [ ] Spike (Prototyper, throwaway): `POST /admin/realms/{realm}/partialImport` with
      credentials vs. per-user create — throughput, error reporting, how to read back ids.
- [ ] Bundle: `keycloak-bridge:migrate-users` over a `MigrationUserSource` interface
      (Doctrine default): batches, `--dry-run`, `--limit`, resume cursor, idempotent (skip /
      link users found by local-id attribute, username or email), write `keycloakId` back,
      roles + attributes, JSON/CSV report, conservative concurrency and backoff on 429/5xx.
- [ ] Users without a usable hash → created with `UPDATE_PASSWORD` required action.
- [ ] Client: partial import endpoint + DTOs if the spike picks it.
- [ ] Stand: `keycloak:migration:flow` — seed N local users with mixed hashes, migrate,
      log in as a sample of them, re-run to prove idempotency.

## Step 4 — Keycloak events → PHP sync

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

- [ ] Spike Laravel directly on the client (guard + user provider + one Artisan command)
      before extracting anything.
- [ ] Extract `apacheborys/keycloak-bridge-core` only for code the second adapter needs:
      user-entity mapping config, bootstrapper, JWT request authentication, webhook handling,
      migration runner. Symfony bundle then depends on core.
- [ ] `apacheborys/laravel-keycloak-bridge`: ServiceProvider, publishable `config/keycloak.php`,
      `keycloak` auth guard, Artisan commands (bootstrap, migrate-users, events:poll),
      webhook route → Laravel events, Laravel hasher → algorithm id. Tests with Testbench.
- [ ] `apacheborys/yii3-keycloak-bridge`: DI config, `yiisoft/auth` authentication method
      (PSR-15), console commands, PSR-14 events.
- [ ] Generic PSR-15 middleware (in core) for Mezzio/Slim.
- [ ] Stand: `laravel` (and later `yii3`) service with the same flow suite.

---

## Review log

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
  fix plan are recorded (owner has the details). Item added below to "Hardening backlog": whole-set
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

## Hardening backlog

- [ ] Key cache hardening (keycloak-php-client, bundle config): see the 2026-12-24 review-log
      entry. Starts with a Proposed ADR on the caching policy.
