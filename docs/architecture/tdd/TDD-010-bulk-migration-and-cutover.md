# TDD-010. Bulk migration and a safe cut-over

| | |
|---|---|
| Status | Accepted 2026-12-31 by the owner, with the recommendations of §9 and the rule of boundaries (§4.0) |
| Epic | [EPIC-006](../../backlog/epics/EPIC-006-bulk-migration-and-cutover.md) (milestone M11) |
| Decisions | [ADR 0019](../adr/0019-migration-identity-key-and-idempotency.md) (identity key, idempotency), [ADR 0020](../adr/0020-keycloak-owns-the-password-from-export.md) (coexistence) — both Accepted |
| Builds on | [TDD-003](TDD-003-legacy-hash-provider.md) (legacy hashes), [TDD-005](TDD-005-bridge-core-and-laravel.md) and [TDD-006](TDD-006-psr15-middleware-psr16-and-yii3.md) (core and bridges), [TDD-007](TDD-007-catch-up-on-a-schedule.md) (job lock), [TDD-009](TDD-009-shared-user-pool.md) (author of a change) |
| Repos | `keycloak-bridge-core`, `symfony-keycloak-bundle`, `laravel-keycloak-bridge`, `yii3-keycloak-bridge`, `keycloak-php-client`, `standalone-keycloak-password-hashprovider-extension`, `keycloak-cluster` |
| Author / date | Claude, 2026-12-31 |

## 1. Problem

EPIC-005 moved one user at a time. A real move needs every user of an app moved in batches. Each user must keep
their password. A re-run must be safe, and the operator must know how far the move is. While both systems accept
logins, a password changed on either side must be the one that works afterwards.

## 2. Goals and non-goals

Goals:
- `keycloak:users:migrate` in the three frameworks, on one service in the core:
  - batches and `--dry-run`, `--limit`;
  - resume by re-running;
  - idempotent (ADR 0019);
  - a controlled pace with retries;
  - a JSON or CSV report.
- Users without an exportable hash are created with the `UPDATE_PASSWORD` required action.
- The coexistence rule of ADR 0020: forward the app's changes, and drop the app's hash on a change in Keycloak.
- A report of users still on a legacy credential, by algorithm.
- A cap on argon2 verifications running at once in the legacy-hash extension.
- A cut-over runbook with a pre-flight check.
- The stand: `keycloak:migration:flow`.

Non-goals:
- other identity providers' formats;
- `partialImport` (TASK-086: a batch fails on one bad user, and `OVERWRITE` changes ids);
- migrating into several realms in one run (one run per user class, each class has one realm through its mapper).

## 3. Current state

- The Laravel and Yii3 bridges have `keycloak:users:export`:
  - users without a Keycloak id are created one by one, with their bcrypt or argon2 hash;
  - the id is written back after each user;
  - any other hash is refused.
  - It has no pace, retries, report or lookup: a lost write-back makes a duplicate attempt that ends in a 409.
- The Symfony bundle has `PasswordHashExporter`. It turns any hash Symfony can check into a `PasswordDto`, and throws
  `UnsupportedPasswordHasher` for the rest. No bulk command uses it; the stand's `keycloak:password-export:flow`
  shows it per user.
- The client creates a user with its hash (`createUser`), finds one by Keycloak id or local-id attribute
  (`KeycloakUserLookup`), and maps attributes on create through the user's mapper.
- The core has `JobLockInterface`, `JobRunner` and `JobStatus` (TDD-007).
- Spike TASK-086, on the stand:
  - one request per user, 4 at once: 274 users/s;
  - first login with bcrypt 10 or 12: under 1.3 s p95;
  - first login with argon2id at PHP's defaults, 20 at once: 27–64 s, with 500 and 504 answers.

## 4. Target design

### 4.0 Boundaries (the owner, 2026-12-31)

- **The writer.** The app that creates, changes or deletes a user writes it to Keycloak. It keeps what it needs for
  itself, such as the Keycloak id in its own table. It writes for no other app.
- **Keycloak tells every participant.** Each registered destination gets the event, the writer included.
- **Each participant keeps its own records** from the event. An app that needs more than the event carries (the
  Keycloak id, the type, the realm) reads it from Keycloak itself.
- **What follows for this design:**
  - the migration is a writer: it creates users and keeps their ids in its own app; the other apps learn of the
    users from the events;
  - a password change is written to Keycloak by the app that made it; every app, that one too, reacts to
    `user.password_changed` on its own;
  - no part needs to know who made a change. No bridge calls another app.

### 4.1 The core: the migration service

`Apacheborys\KeycloakBridgeCore\Migration`:

- `MigrationUserSourceInterface`, implemented by each bridge:
  - `pending(string $className, ?string $afterKey, int $batch): iterable<MigrationCandidate>` gives users without a
    Keycloak id, in key order, after the cursor;
  - `markMigrated(KeycloakUserInterface $user, string $keycloakId): void` writes the id back, in the app's
    database, before the next user.
- `MigrationCandidate`: the user, its key (for the cursor and the report), and its `PasswordDto`. The candidate may
  have no `PasswordDto` and a reason instead (no hash, unsupported hasher).
- `UserMigrator::run(MigrationOptions): MigrationReport`. For each candidate, ADR 0019:
  1. look up by the local-id attribute: one match is `linked`, more than one is `conflict`;
  2. otherwise create, with the hash, or without one and with `UPDATE_PASSWORD` (§4.3): `created`, or `conflict`
     on a 409;
  3. on success, `markMigrated`. It writes the id only if the user's hash is still the one exported (a
     conditional update). If the app changed the password in the meantime, the forward of ADR 0020 had no Keycloak
     id to go to. The migrator then deletes the user it has just created, and the user stays pending for the next
     run, with its new hash (`retried: password changed during the export`).
  - With `--verify`, users who already have a Keycloak id are read back too. They come out `skipped` or `conflict`.
- **Pace:**
  - one request at a time by default: 72 users/s in the spike, so 100 000 users take about 25 minutes;
  - `--concurrency=N` (the spike found 4 best, 274 users/s) needs a client that sends requests asynchronously
    (HTTPlug's `HttpAsyncClient`, which Symfony's HttpClient and Guzzle offer). Otherwise the run refuses the
    option and says why;
  - each request is retried on 429 (after `Retry-After`), 5xx and lost connections, with exponential backoff and
    jitter: 5 tries, up to 30 s apart;
  - a failure of the app's own database in `markMigrated` is retried the same way (the owner's rule, 2026-12-31).
  - A user still failing after the retries is `failed`, and the run goes on.
- **One run at a time:** the run takes the job lock `migration:<class>` with a TTL above its longest batch. It
  renews the lock between batches. A second run exits at once with "already running".
- **Resume:** pending users are those without a Keycloak id, so a re-run starts where the last one stopped.
  `--after=<key>` skips conflicts that are already reported.
- **Report:**
  - one line per user: key, outcome (`created`, `linked`, `skipped`, `conflict`, `failed`, `would-create` in a dry
    run), Keycloak id, reason;
  - a summary at the end;
  - written as JSON lines or CSV (`--report=<file>`), never with a hash;
  - exit 0 only when nothing is `conflict` or `failed`.
- **Progress:** a line every batch (done of total, users per second, time left) on the console, and the same in
  `JobStatus`.
- `JobStatus` records the last run, as for the catch-up, so `keycloak:events:status` and the stand console can show
  it.

### 4.2 The commands

- `keycloak:users:migrate` in each framework:
  - options `--class=*`, `--batch=100`, `--limit`, `--dry-run`, `--concurrency=1`, `--after`,
    `--verify`, `--report`;
  - a thin wrapper over `UserMigrator` and the framework's source.
- Sources:
  - **Symfony:** `DoctrineMigrationUserSource`, from the bundle's user entity config, with `PasswordHashExporter`
    for the hash (any hash Symfony can check, through the legacy-hash extension).
  - **Laravel:** `EloquentMigrationUserSource`, the query of today's export.
  - **Yii3:** an adapter over the app's `ExportableUserSourceInterface`.
- The Laravel and Yii3 `keycloak:users:export` stay as aliases of `migrate` for one minor version, with a
  deprecation line.

### 4.3 Users without an exportable hash

Created without a credential and with the required action `UPDATE_PASSWORD`. That covers:
- a hash Symfony cannot export (`UnsupportedPasswordHasher`);
- a hash other than bcrypt or argon2 in Laravel and Yii3;
- a user with no password.

The user sets a password at the first Keycloak login. The report counts them as `created (password to set)` with
the reason. Never a random secret. `--refuse-without-hash` keeps today's behaviour (`refused`) for an operator who
wants to decide user by user.

### 4.4 Coexistence (ADR 0020)

- **The core** has `PasswordForwarder`:
  - `record(user, plainPassword)` writes a forward through the bridge's `PasswordForwardStoreInterface`;
  - `sendPending()` sends each forward to `PUT /users/{id}/reset-password`, with the retries of §4.1;
  - a forward is deleted on success or after its last attempt (then reported as failed in `JobStatus`).
- **Stores:**
  - Symfony: a Messenger message on the app's Doctrine transport, with `keycloak:passwords:forward` as its consumer;
  - Laravel: a queued job;
  - Yii3: a table the app migrates (one migration shipped), sent by `keycloak:passwords:forward`.
  - The row holds the plain password only until it is sent, encrypted with the app's key: Laravel's
    `ShouldBeEncrypted`, sodium with `APP_SECRET` in Symfony, the configured key in Yii3.
- **The app's call:** after it changes a password, the app calls `KeycloakPasswords::changed($user, $plain)`.
  - If the user has no Keycloak id, the call does nothing.
  - The bridges' READMEs show the one line to add in the change-password and reset flows.
- **A password change, from anywhere:** the bridges' listener for `UserPasswordChanged` (the client's typed event)
  empties the local hash of the user with that Keycloak id, whoever made the change (§4.0). The user's next login
  to the app goes through Keycloak.
- **Re-hash on login** (Symfony's `PasswordUpgraderInterface`, Laravel's re-hash) is left alone and forwards
  nothing.

### 4.5 The legacy-credential report

`keycloak:users:legacy-report`:
- reads, for each migrated user, `GET /users/{id}/credentials` with the pace of §4.1;
- counts the password credentials by `credentialData.algorithm`. Keycloak's own (`argon2`, `pbkdf2-sha512`) are
  "done"; the legacy-hash ids (`php-bcrypt`, `symfony-pbkdf2`, …) are "still legacy";
- also counts users who have not logged in since the export: a credential still `php-*` or `symfony-*` means the
  user never logged in to Keycloak;
- `--list` prints the users who are still legacy;
- exit 0 at zero. The runbook's decommission phase waits for it.

### 4.6 Pre-flight and the runbook

`keycloak:migration:preflight` checks, before any write:
- **Keycloak:** reachable over TLS (except on the stand); the client's roles are enough to create and delete
  users, read credentials and reset passwords (`manage-users`, `view-users`).
- **The realm:**
  - the local-id attribute is declared in the user profile (ADR 0019);
  - `duplicateEmailsAllowed` is noted;
  - the brute-force settings are noted.
- **The legacy-hash provider:**
  - it is installed;
  - its self-test passes (TDD-003);
  - the app's hash costs are within the provider's limits: a sample of hashes, the same rule the provider uses.
- **A dry run** of the first batch.

The runbook (`docs/use-cases/` on the stand, and the bundle's docs) has six phases, each with its check and its way
back:
1. **pre-flight**;
2. **export**: `keycloak:users:migrate`, then the report;
3. **coexistence**: the forwarding is on, and the listener is on;
4. **cut-over**: the app's login goes through Keycloak;
5. **decommission**: the legacy report at zero, or the remaining legacy hashes expired; then the provider is
   removed;
6. **rollback**: what stays valid where after each step.

### 4.7 The legacy-hash extension: a cap on argon2 verifications

- `--spi-password-hashing-php-argon2-max-concurrent` (default: the number of CPUs) bounds verifications of
  `php-argon2*` running at once. A fair semaphore holds the others.
- They wait at most `-max-wait-ms` (default 10 000). After that the verification throws, so Keycloak answers an
  error and does not report a wrong password. The login can be tried again.
- A metric counts the waits and the refusals.
- Only argon2 is capped: bcrypt's cost is CPU, not memory, and the spike's bcrypt storms stayed under 1.3 s.

### 4.8 The stand

`keycloak:migration:flow` (Symfony first, then Laravel and Yii3):
- seeds N local users (default 200) with mixed hashes:
  - bcrypt 10 and 12;
  - argon2id at the stand's limits;
  - Symfony PBKDF2 and message digest;
  - users with no password;
- runs the pre-flight;
- migrates them at the default pace and checks the report;
- runs the migration again: it must report only `skipped`;
- logs in to Keycloak as a sample of users of each kind;
- checks the legacy report going down and reaching zero once all of them have logged in;
- changes a password in the app and logs in to Keycloak with it;
- resets one in Keycloak and checks that the app refuses the old one;
- uses realistic people (`App\Stand\Person`).

`make migration-check` runs it. The stand console shows the migration's run (JobStatus) and its events.

## 5. Test plan (test pyramid)

- **Unit (core):**
  - `UserMigrator` branches: created, linked, skipped, conflict on 409, conflict on two matches, failed after
    retries, the lost write-back healed, a password changed during the export, the dry run;
  - the pace: concurrency, rate and `Retry-After`;
  - the report formats;
  - `PasswordForwarder`: written once, retried, the plain text deleted;
  - the listener: drops the hash on any password change; ignores a user it does not know.
- **Unit (bridges):** each source (keyset order, `markMigrated`); the command options.
- **Unit (extension):** the semaphore (wait, refusal after the wait, the metric).
- **Client e2e on the stand:** create without a credential with `UPDATE_PASSWORD`; the credentials read; a
  `reset-password`.
- **Stand:** `make migration-check` for the three frameworks; a storm of 50 first logins with argon2id at the stand's
  limits must give no 500 and no 504 with the cap on.

## 6. Fitness functions

- **Idempotency:** the second run of `migration-check` reports only `skipped`, and the realm's user count is
  unchanged (triggered, every stand check).
- **No secret in a report or a log:** `migration-check` searches the report and the app's log for every seeded hash
  and password (triggered).
- **The legacy report reaches zero** after all seeded users have logged in (triggered).
- **One copy of the logic:** `check-one-copy.sh` covers the new core classes (triggered).

## 7. Rollout

The order follows the dependencies:
1. **keycloak-php-client:** create without a credential with required actions; read credentials;
   `reset-password`.
2. **standalone-keycloak-password-hashprovider-extension 0.2.0:** the argon2 cap.
3. **keycloak-bridge-core:** migration, forwarder, legacy report, pre-flight.
4. **The three bridges:**
   - `migrate`, with `export` as an alias;
   - the forward store and worker;
   - the listener.
5. **The stand:** pinned releases, `keycloak:migration:flow`, `make migration-check`, the runbook.

Each release has its own PR and the owner's approval, as before. Packagist stays deferred.

## 8. Risks

| Risk | Mitigation |
|------|------------|
| 100 000 users make 100 000 `CREATE USER` events for every destination (TASK-086) | The pace bounds the rate; each app's handler is idempotent. The runbook says to expect them, and to size the outbox bound (TDD-004) |
| The plain password stays in the app's database until it is sent | Deleted on success and after the last attempt; never logged; the README asks for the users table's protection |
| An app changes passwords without calling the bridge | The runbook checks it in the coexistence phase; the legacy report shows users still on the export's hash |
| The argon2 cap turns a storm into errors instead of a slow page | A refused login can be tried again; the metric shows it; the pace of the cut-over (announce, then spread) is in the runbook |
| An attribute lookup races a run of another tool | The job lock covers our runs only; the runbook says one migration at a time |

## 9. Decisions (the owner, 2026-12-31: the recommendations below, and §4.0)

1. **Identity key (ADR 0019):** Keycloak id, then the attribute; a 409 is a conflict, never a link. *Recommended:*
   accept.
2. **Coexistence (ADR 0020):** option A, the app forwards its change, and every app drops its hash on a change.
   *Recommended:* accept. Decided with the rule of boundaries (§4.0), which removed the envelope's `clientId`.
3. **Users without an exportable hash:** created with `UPDATE_PASSWORD` by default, `--refuse-without-hash` for
   today's behaviour. *Recommended:* accept, as EPIC-006 says.
4. **The argon2 cap:** default the number of CPUs, wait 10 s. *Recommended:* accept; tune on the stand.
5. **Pace:** one request at a time by default, with `--concurrency` for an async client. *Recommended:* accept.
   Simple and enough for most apps; the operator can ask for more.
6. **Order of the work:** client and extensions first, then the core and Symfony, then Laravel and Yii3, then the
   stand. *Recommended:* accept. Symfony first, as it is the project's first audience.

## 10. As built

(Filled in as the tasks land.)
