# EPIC-006. Bulk migration and a safe cut-over

| | |
|---|---|
| Status | Opened by the owner 2026-12-31 (milestone M11), after M10. Spike [TASK-086](../tasks/TASK-086-bulk-import-spike.md) done; [ADR 0019](../../architecture/adr/0019-migration-identity-key-and-idempotency.md), [ADR 0020](../../architecture/adr/0020-keycloak-owns-the-password-from-export.md) and [TDD-010](../../architecture/tdd/TDD-010-bulk-migration-and-cutover.md) proposed 2026-12-31 |
| Roadmap | Step 3b / milestone M11 |
| Decision | [ADR 0019](../../architecture/adr/0019-migration-identity-key-and-idempotency.md) (identity key, idempotency) and [ADR 0020](../../architecture/adr/0020-keycloak-owns-the-password-from-export.md) (coexistence), both Proposed |
| Design | [TDD-010](../../architecture/tdd/TDD-010-bulk-migration-and-cutover.md) (Proposed) |
| Repos | client → keycloak-event-delivery → legacy-hash extension → keycloak-bridge-core → bundle, Laravel and Yii3 bridges → keycloak-cluster (TDD-010 §7) |

## Goal

An operator moves every user of a Symfony application to Keycloak in batches, without passwords being reset. The
operator knows at each moment how far the migration is and how to roll back, and no password change gets lost
between the two systems while both are live.

Business value: EPIC-005 proved one user at a time. A real cut-over needs batches, a resume point, a report, and a
plan for the days when the old application and Keycloak both accept logins.

## Scope

In:
- **A spike** comparing `partialImport` and per-user create: throughput, error reporting, reading back the ids. It
  also measures the login storm at cut-over: each first login costs one legacy verification plus one Keycloak argon2
  hash.
- **`keycloak-bridge:migrate-users`** over a `MigrationUserSource` (Doctrine by default):
  - batches, `--dry-run`, `--limit`, a resume cursor;
  - idempotent, by the identity key (design first);
  - writes `keycloakId` back;
  - copies roles and attributes;
  - JSON/CSV report;
  - backoff on 429 and 5xx.
- **Users without an exportable hash** (`UnsupportedPasswordHasher`) are created with the `UPDATE_PASSWORD`
  required action, never with a random secret.
- **The coexistence rule (project review B1).** A password changed in the Symfony app after export, including
  Symfony's own re-hash on login (`PasswordUpgraderInterface`), would leave Keycloak with the old hash. The bundle
  must either re-export on change or block local password changes after export. A decision record comes first.
- **A report of users still on a legacy credential**, by algorithm id. It tells when the migration is complete and
  when the provider can be removed.
- **A cut-over runbook** (project review G1, B2) with these phases:
  1. pre-flight: provider self-test, limits against the application's costs, realm settings, TLS;
  2. export;
  3. coexistence;
  4. cut-over;
  5. decommission: expire the remaining legacy hashes, remove the provider;
  6. rollback: what stays valid where, after which step.
- **The stand:** `keycloak:migration:flow` seeds N users with mixed hashes, migrates them, logs in as a sample, and
  re-runs the migration to prove idempotency.

- **A cap on argon2 verifications running at once** in the legacy-hash extension (TDD-003, open question 2): the
  spike's first-login storm with PHP's default argon2id overloaded the stand (TASK-086).

The owner's rule, 2026-12-31: delays of seconds are normal in everyday work. A migration runs at a controlled pace,
and a failure on the way (a PostgreSQL problem, a 5xx, a 429, a lost connection) is retried, not fatal.

Since the epic was written: the bridges for Laravel and Yii3 and the shared core exist (M7, ADR 0016), and the
Laravel and Yii3 bridges already have a simple `keycloak:users:export`. The command belongs in the core, with each
bridge adding its source of users. Keycloak events (M6) and several destinations (M10) exist: a migration's own
events reach every app.

Out:
- other identity providers' formats.

## Acceptance criteria (draft)

1. A re-run creates no duplicate and changes no migrated user; the report says what was skipped and why.
2. An interrupted run resumes from its cursor.
3. A user without an exportable hash must set a password at the first login.
4. A password changed on either side during coexistence is the one that works after cut-over, following the
   recorded rule.
5. The runbook's pre-flight catches a provider that fails its self-test and a hash cost above the provider's limit.
6. The legacy-credential report reaches zero on the stand after every seeded user has logged in.

## Facts already checked

- Keycloak 26.8.4 with admin events and representations on: creating a user with an imported hash stores a
  representation without `credentialData`, `secretData` or the hash (stand spike, 2026-12-25). Re-check this on
  26.0 in the epic's e2e test.
- The spike of 2026-12-31 (TASK-086): create users one request at a time, about 4 at once, with retries;
  `partialImport` fails a whole batch on one bad user and its `OVERWRITE` changes ids. Keycloak cannot make an
  attribute unique; username and email are the keys it enforces.

## Tasks

Planned in TDD-010 §7; each opens once the ADRs and the TDD are accepted.

| Task | What | Status |
|---|---|---|
| [TASK-086](../tasks/TASK-086-bulk-import-spike.md) | Spike: bulk import, the first-login storm, the identity key | Done 2026-12-31 |
| TASK-091 | Client: create with required actions and no credential, read credentials, `reset-password`, `clientId` on typed events | Planned |
| TASK-092 | keycloak-event-delivery 0.4.0: the envelope's `clientId` | Planned |
| TASK-093 | Legacy-hash extension 0.2.0: the argon2 cap (TDD-010 §4.7) | Planned |
| TASK-094 | Core: `UserMigrator`, `PasswordForwarder`, the legacy report, the pre-flight | Planned |
| TASK-095 | Symfony bundle: `keycloak:users:migrate`, Doctrine source, forward store and worker, listener | Planned |
| TASK-096 | Laravel and Yii3 bridges: the same, `export` kept as an alias | Planned |
| TASK-097 | Stand: `keycloak:migration:flow`, `make migration-check`, the runbook, the console | Planned |
