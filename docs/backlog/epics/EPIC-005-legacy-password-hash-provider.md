# EPIC-005. Legacy passwords verify in Keycloak without a reset

| | |
|---|---|
| Status | In review — all tasks delivered; closing waits for the owner (epic review below) |
| Roadmap | Step 3a / milestone M4 |
| Decision | [ADR 0011](../../architecture/adr/0011-verify-only-legacy-hash-providers.md) (Accepted) |
| Design | [TDD-003](../../architecture/tdd/TDD-003-legacy-hash-provider.md) (Accepted) |
| Repos | extension → keycloak-php-client → symfony-keycloak-bundle → keycloak-cluster |

## Goal

A Symfony application moves its users to Keycloak with their existing password hashes. Users log in with their old
password, and Keycloak quietly replaces the hash with its own.

Business value: a forced password reset is the main reason a migration stalls; users churn and support tickets pile
up. Verifying the old hashes, safely, is the core promise of the bridge.

## Scope

In:
- the extension rewrite (ADR 0011);
- test vectors from real PHP and Symfony;
- local CI for the extension and its release to GitHub Releases;
- the client's new algorithm cases and `PasswordDto` parameters;
- the bundle's export from the configured Symfony hasher;
- stand coverage of every id and alias, plus the re-hash check;
- the extension README and the migration guide.

Out (flashlight):
- the batch migration command (step 3b);
- TYPO3 and other non-PHP formats;
- the argon2 concurrency cap (TDD-003, open question 2);
- Maven Central.

## Acceptance criteria

1. Every id and alias in ADR 0011 verifies its vectors from real PHP and Symfony, on Keycloak 26.0.x and 26.8.x.
2. Wrong passwords, malformed hashes, unknown parameters and over-limit hashes verify as `false`. An over-limit hash
   logs one WARN that contains no hash material.
3. On the stand, a user with a credential of each id and alias logs in. Afterwards the stored credential uses
   Keycloak's default algorithm.
4. The jar contains only the extension's own classes and its service file. It is published with a SHA-256 checksum,
   and the stand downloads a pinned version.
5. The bundle turns a user of a Symfony app configured with `auto`, `bcrypt`, `argon2id`, `sodium`, `pbkdf2` or
   `sha512` into a `PasswordDto` without the application choosing an algorithm.
6. The client and the bundle are released as minor versions, each with an upgrade note. Old `HashAlgorithm` cases
   keep working.
7. The extension README and the migration guide explain the ids, the aliases, the limits and the first-login
   re-hash.
8. The admin console shows, for each id, the version, a passing self-test and the limits (ADR 0011 Addendum 1).

## Tasks

| Task | Repo | Status | Depends on |
|------|------|--------|------------|
| [TASK-033](../tasks/TASK-033-approve-adr-0011-and-tdd-003.md) Approve ADR 0011 and TDD-003 | cluster | Done | — |
| [TASK-034](../tasks/TASK-034-vectors-and-maven-ci.md) Test vectors from real PHP and Symfony; Maven branch in `ci-local.sh` | extension, cluster | Done | 033 |
| [TASK-035](../tasks/TASK-035-extension-rewrite.md) Extension rewrite: verifiers, limits, aliases (red vectors first) | extension | Done | 034 |
| [TASK-036](../tasks/TASK-036-stand-legacy-hash-and-server-info.md) Admin console info and self-test (ADR 0011 Addendum 1); stand checks per id and alias; release extension 0.1.0; the stand downloads the pinned jar | cluster, extension | Done | 035 |
| [TASK-037](../tasks/TASK-037-client-legacy-hash-ids.md) Client: new `HashAlgorithm` cases, `PasswordDto` named constructors and parameters, base64 salt; release 0.5.0 | client | Done | 033 |
| [TASK-038](../tasks/TASK-038-bundle-password-hash-exporter.md) Bundle: `PasswordHashExporter` from the Symfony hasher map; release 0.5.0 | bundle | Done | 037 |
| [TASK-039](../tasks/TASK-039-stand-on-new-libraries-and-guide.md) Stand flows on client 0.5 and bundle 0.5; migration guide; epic review | cluster | In review | 036, 038 |

All task files exist are written when each task starts (flashlight rule).

## Epic review (2026-12-25)

| Criterion | Evidence |
|---|---|
| 1. Vectors on 26.0.x and 26.8.x | TASK-035: 130 JUnit tests on 26.0.5 and 26.8.4 (110 vectors) |
| 2. Rejections, one WARN without hash material | TASK-035 tests; smoke: 0 hash strings in the logs |
| 3. Stand login per id and alias, re-hashed | `make legacy-hash`: 58 cases (TASK-036); functional suite per id (TASK-039) |
| 4. Own classes only, checksum, pinned download | jar of 36 KB; release `v0.1.0` with `.sha256`; `make extension` checks it (TASK-036) |
| 5. Bundle export without choosing an algorithm | `PasswordHashExporter`, with a real SecurityBundle on Symfony 7.4 and 8.2 (TASK-038). `argon2id` resolves to sodium where ext-sodium is present; `sodium` gives the same `$argon2id$` hash |
| 6. Minor releases with upgrade notes; old cases work | client 0.5.0, bundle 0.5.0; deprecated `BCRYPT`/`ARGON` tested (TASK-037) |
| 7. README and migration guide | extension README (TASK-035); use case 01 rewritten (TASK-039) |
| 8. Admin console | Server info: version, self-test, limits on 26.0.5 and 26.8.4 (TASK-036) |

Deferred, recorded in the roadmap:
- the argon2 concurrency cap;
- the count of legacy credentials per realm (step 3b);
- the bulk migration command with `UPDATE_PASSWORD` for users without an exportable hash (step 3b).
