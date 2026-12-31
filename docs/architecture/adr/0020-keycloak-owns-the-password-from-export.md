# 0020. Keycloak owns a user's password from its export; the app forwards a change and drops its stale hash

## Status

Proposed 2026-12-31, for the owner, with [TDD-010](../tdd/TDD-010-bulk-migration-and-cutover.md). It answers the
project review's B1 (2026-12-25), which EPIC-006 requires before any code.

## Context

- Between the export and the cut-over, the old app and Keycloak both accept logins (coexistence). It can last days.
- A password changed in the app after the export leaves Keycloak with the old hash: after the cut-over the user's
  new password fails and the old one works. The reverse: a password reset in Keycloak leaves the app's old hash, and
  the old password still opens the app.
- Symfony re-hashes a password on login when its hasher settings change (`PasswordUpgraderInterface`); Laravel does
  the same (`rehashPasswordIfRequired`). This changes the hash, **not the password**: the exported hash still checks
  the same password in Keycloak. It needs no forwarding.
- At the moment of a real change the app holds the new password in plain text, once. Keycloak can set it through its
  admin API (`reset-password`) and hash it with its own algorithm.
- Keycloak tells every app of a password change: the event `user.password_changed` (EPIC-008, ADR 0018) reaches each
  destination, and the catch-up brings it late if push is off (TDD-007).

## Options

| Option | For | Against |
|--------|-----|---------|
| A. Keycloak owns the password from the export. The app forwards a change (the new plain password, through an outbox, retried), and drops its own hash when Keycloak reports a change | Either side's change is the one that works after the cut-over; the old password stops working in the app; non-blocking | The app must route its password-change code through the bridge; a forward waits in the outbox when Keycloak is down |
| B. Block password changes in the app after the export; users change it in Keycloak | Simplest; one place | Breaks the app's own forms and reset flow during coexistence; Keycloak's reset must still drop the app's hash |
| C. Re-export the hash on change | No plain password leaves the app's request | Keycloak keeps a legacy hash longer; a re-export replaces a credential Keycloak may already have upgraded, and races a login there |

## Decision

We will take **option A**:
1. **From the export, Keycloak is the owner.** A user with a Keycloak id is "exported".
2. **A change in the app is forwarded.** The bridge gives the app one call, `passwordChanged(user, plainPassword)`.
   It records the change in the app's outbox (its database, in the app's transaction) and a worker sends it to
   Keycloak's `reset-password`, with retries on 429, 5xx and lost connections, never in the user's request. The plain
   password is kept only until it is sent, encrypted with the app's key, then deleted; it is never logged. A
   change made while the migration is creating that user is caught by the migration itself (TDD-010 §4.1).
3. **A change in Keycloak drops the app's hash.** On `user.password_changed` for an exported user, the bridge's
   listener empties the local hash, so the old password stops working in the app. A change the app forwarded
   itself comes back as the same event; the listener knows it by the client that made it, the app's own client
   (TDD-009), and keeps the hash. Today's envelope does not carry that client: keycloak-event-delivery 0.4 adds it
   (`clientId`, optional, from the event's auth details; an additive change), and the catch-up reads it from the
   stored event. Without it, the listener would also drop the hash of the app's own change: the user would then
   log in to the app through Keycloak, which is still correct, only earlier than planned.
4. **A re-hash on login is not a change.** The bridges' password upgraders keep re-hashing locally and forward
   nothing.
5. **After the cut-over** the app checks no password; the forwarding stops being used.

Why it is worth it: the owner's rule (2026-12-31) is that delays of seconds are fine and failures are retried. A
password change that silently does not reach the other side is a support call per user; a forward that waits a few
seconds in an outbox is invisible.

## Consequences

- keycloak-event-delivery 0.4.0: the envelope's `clientId`; the client library reads it.
- Each bridge adds the call, the outbox table (one migration), the worker command, and the listener. The Symfony
  bundle uses Messenger's Doctrine transport, Laravel its queue, Yii3 a table the app migrates (TDD-010 §4.4).
- The plain password sits in the app's database for seconds. That table needs the same protection as the users
  table; the README says so, and the row is deleted on success and after its last attempt.
- An app that changes passwords without calling the bridge breaks the rule. The runbook's coexistence phase lists
  it as a check, and the legacy-credential report shows users whose hash in Keycloak is still the export's.
- Option C stays possible later for an app that may not send plain passwords; not now.

## Compliance

- The stand's `keycloak:migration:flow` changes a password in the app and logs in to Keycloak with it, and resets
  one in Keycloak and checks that the app refuses the old one (triggered, every stand check).
- Unit tests: the forward is written in the app's transaction; a failed send is retried and its plain text deleted
  after the last attempt; a re-hash forwards nothing; the app's own change does not drop its hash.

## Notes

- Author: Claude
- Created: 2026-12-31
- Approved by / date:
- Related: ADR 0012 and 0013 (outbox), ADR 0019, TDD-010, EPIC-006, project review B1
- Last modified: 2026-12-31
