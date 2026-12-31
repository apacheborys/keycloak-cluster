# TASK-086. Spike: bulk import into Keycloak, the first-login storm, and the identity key

| | |
|---|---|
| Status | Done 2026-12-31 — findings below; they feed the design of EPIC-006 (milestone M11) |
| Epic | [EPIC-006](../epics/EPIC-006-bulk-migration-and-cutover.md) |
| Repos | none (throwaway script; no code kept) |
| Size | S |

## Question

How should a bulk migration create users in Keycloak: `partialImport` or one request per user? What does the first
login of many migrated users cost? What can Keycloak enforce for an identity key?

## Setup

The stand on Keycloak 26.8.4 (two nodes behind nginx), with the legacy-hash extension 0.1.0. A throwaway realm
`spike-m10`, deleted after the spike. Test hashes of one password, made by PHP: bcrypt cost 10 and 12, and argon2id
with PHP's defaults (64 MiB, 4 passes). A script on the host, through nginx.

## Findings

**Creating users:**

| How | Throughput | Errors | The new id |
|---|---|---|---|
| One request per user, one at a time | 72/s | per user | in `Location` |
| One request per user, 4 at once | 274/s | per user; an existing user is 409 | in `Location` |
| `partialImport`, batches of 100 | ~400/s | one bad user fails the whole batch with a 500 and no reason (a NullPointerException in the server log) | in the result |
| `partialImport`, batches of 500 | 241/s | the same | in the result |

- `partialImport` with `ifResourceExists: SKIP` reports each skipped user; with `FAIL` an existing user is a 409.
- `partialImport` with `OVERWRITE` deletes the user and creates a new one: **the id changes**, so every link to the
  old id breaks. A migration must never use it.

**The first-login storm** (60 migrated users, 20 logins at once, through nginx):

| Imported hash | First login p50 / p95 | Second login p50 / p95 |
|---|---|---|
| bcrypt, cost 10 | 356 / 618 ms | 93 / 191 ms |
| bcrypt, cost 12 | 872 / 1229 ms | 107 / 214 ms |
| argon2id, PHP defaults | 27 / 64 s; answers 500 and 504 | 8 / 10 ms |

- After the first login every credential is Keycloak's own argon2 hash.
- With argon2id the stand was overloaded: queries took 44 s, Keycloak could not get a database connection, the
  re-hash failed in some requests. 20 verifications of 64 MiB each at once exceeded what the stand's nodes have.
  This is the trigger of the deferred item "cap the number of argon2 verifications running at once" (TDD-003, open
  question 2).

**The identity key:**
- Keycloak cannot make an attribute unique: the user profile has no `unique` validator (400 "doesn't exist"), and two
  users with the same declared attribute value are both created. A lookup before create is the only guard, and it
  races; usernames and emails are the only keys Keycloak enforces.
- Email is unique by default (`duplicateEmailsAllowed=false`), ignoring case: `SEQ-00002@Spike.Test` is a 409 when
  `seq-00002@spike.test` exists.
- An attribute the realm's user profile does not declare is dropped without an error.
- Search by attribute (`q=name:value&exact=true`) finds every user with that value.

**Events:**
- No hash and no `secretData` in the admin events of either path (1,902 events checked).
- Each imported user produces its own admin event `CREATE USER`, `partialImport` too. A migration of 100,000 users
  sends 100,000 events to every destination.

## Answer

- Create users one request at a time, a few at once (about 4), with a retry on 429, 5xx and connection errors:
  close to `partialImport` in speed, with an error and an id per user, and without the batch failure or the id
  change. `partialImport` is not worth its failure mode.
- The identity key is a lookup by a key Keycloak enforces (username or email), or by an attribute with a lookup
  before create; the design must say which, per realm (EPIC-006).
- The extension needs a cap on argon2 verifications before a real cut-over of argon2id users.
- The design of EPIC-006 must plan for the migration's own events reaching every app.

The owner, 2026-12-31: delays of seconds are normal in everyday work; a migration runs at a controlled pace, and a
failure such as a PostgreSQL problem is retried.
