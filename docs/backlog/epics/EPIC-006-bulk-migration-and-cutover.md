# EPIC-006. Bulk migration and a safe cut-over

| | |
|---|---|
| Status | Deferred by the owner (2026-12-25): services follow these rules by discipline for now, and the libraries add the safeguards step by step. The findings stay documented here and in EPIC-007 item 10 |
| Roadmap | Step 3b, after M7 |
| Decision | to write: identity key and idempotency (roadmap backlog), coexistence rule for password changes |
| Repos | bundle → client → keycloak-cluster |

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

Out:
- Keycloak events (step 4 / M6). The coexistence rule may later use them.
- Other frameworks (M7).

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
