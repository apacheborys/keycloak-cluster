# 0019. A migrated user is found by its Keycloak id, then by its local-id attribute; a run never overwrites

## Status

Accepted by the owner on 2026-12-31, with the recommendations of TDD-010 §9. Proposed 2026-12-31 with [TDD-010](../tdd/TDD-010-bulk-migration-and-cutover.md). It settles the
open item "identity key" (roadmap, still open since the project review of 2026-12-25) that EPIC-006 needs first.

## Context

- A bulk migration (EPIC-006) creates every local user in Keycloak. It must be safe to run again: after a crash,
  after a partial run, by mistake. A re-run must create no duplicate and change no migrated user.
- What the code already has:
  - each local user exposes `getKeycloakId()`; the exports of the Laravel and Yii3 bridges (TDD-005 §4.5.4,
    TDD-006 §4.4.5) write it back after each create and skip users that have one;
  - each mapper names a local-id attribute (for example `external_user_id`, prefixed by the app's callsign,
    ADR 0016); the client finds a user by it (`KeycloakUserLookup`) when the Keycloak id is unknown.
- What Keycloak enforces (spike TASK-086): username, and email unless `duplicateEmailsAllowed`, both ignoring case.
  It cannot make an attribute unique: two users with the same attribute value are both created, and a lookup before
  create races.
- Write-back can be lost: Keycloak created the user, then the app's database failed before it stored the id.

## Options

| Option | For | Against |
|--------|-----|---------|
| A. Keycloak id, then local-id attribute, then a create that Keycloak guards by username/email; on a conflict, link only when the attribute matches | Uses what the libraries already have; the lost write-back heals on the next run; a stranger with the same email is never taken over | The attribute lookup races if two runs go at once: needs one run at a time |
| B. Username or email as the key | Keycloak enforces it | A user who changed email in the app, or an existing Keycloak account with that email, would be linked to the wrong person |
| C. The attribute only, made unique by a custom extension | Strong guarantee | One more Java extension to install and keep; Keycloak has no hook for it in user creation without patching |

## Decision

We will take **option A**. For each local user the migration:
1. skips it when it has a Keycloak id (`skipped: already migrated`), without a request. With `--verify` the run
   also reads each such user from Keycloak: one Keycloak no longer knows is a conflict, reported, never re-created
   by itself;
2. otherwise looks it up by the local-id attribute. One match: the id is written back (`linked`), nothing in
   Keycloak changes. More than one: a conflict;
3. otherwise creates it. A 409 (username or email taken) is a conflict, reported with the field, never resolved by
   overwriting or by linking.

A run never updates, overwrites or deletes a user in Keycloak, and never uses `partialImport` with `OVERWRITE`
(it changes ids, TASK-086). One run at a time per app: the run takes the bridge's job lock (`JobLockInterface`,
TDD-007), which closes the race of step 2.

Why it is worth it: re-running is the normal way to finish a migration, so it must be boring. A wrong link gives one
person another person's account, which is worse than a reported conflict an operator resolves by hand.

## Consequences

- The lost write-back heals: the next run finds the user by its attribute and links it.
- A conflict stops nothing else: it is counted, reported with the user and the reason, and the run goes on.
- The local-id attribute must be declared in the realm's user profile (an undeclared attribute is dropped without
  an error, TASK-086). The pre-flight checks it (TDD-010 §4.6).
- Two apps migrating into one realm do not race on the same user: each app has its own callsign in the attribute.
- The migration is a writer like any other (the owner's rule of boundaries, ADR 0020): it creates users and keeps
  their Keycloak ids in its own app. Other apps learn of the new users from Keycloak's events and keep their own
  records.

## Compliance

- The stand's `keycloak:migration:flow` runs a migration twice: the second run reports only `skipped`, and Keycloak's
  user count does not change (triggered, every stand check).
- Unit tests of the core's migration service cover each branch above, including a 409 and a lost write-back.

## Notes

- Author: Claude
- Created: 2026-12-31
- Approved by / date: the owner, 2026-12-31
- Related: ADR 0016 (callsign), ADR 0020 (coexistence), TDD-010, EPIC-006, TASK-086
- Last modified: 2026-12-31
