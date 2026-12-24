# 0003. Identifier attribute is optional unless the application declares otherwise

## Status

Accepted

## Context

`buildIdentifierAttribute()` (client 0.1.0) creates `external-user-id` with
`required: {roles: [admin, user]}`. Keycloak then demands the attribute from every user who
lacks it: the password grant fails with `invalid_grant` / "Account is not fully set up"
(`resolve_required_actions`, VERIFY_PROFILE). Reproduced on the stand on 2026-12-23: after
`keycloak:bootstrap` the `master` admin could no longer obtain a token.

Who lacks the attribute: realm administrators, service accounts, users of other applications
in the same realm, and — the core use case — every user that exists before or during a
gradual migration. The library's purpose is a painless migration; this default blocks it on
the first bootstrap. Bundle users can escape with an explicit `required: false`; users of the
client alone cannot.

## Alternatives

| Option | For | Against |
|--------|-----|---------|
| A. Keep required for admin+user | Guarantees the attribute on users created through the UI | Locks out every existing user; breaks the migration use case |
| B. Required for `admin` only | UI-created users get it | Same lock-out for admin-context checks; still a hidden default |
| C. Required only for scopes (`required.scopes`) | Enforced only when a client requests the scope | Couples login of unrelated clients to our scope; hidden default |
| D. **Optional unless declared** | No lock-out; consistent with ADR 0002; caller opts in to any rule | UI-created users may lack the attribute unless the realm/app requires it |

Bottom line: only D removes the lock-out without inventing a policy for the realm.

## Decision

We will create the identifier attribute without a `required` rule by default. The caller may
declare a requirement explicitly — `optional` or `required` with roles/scopes — through the
ensure DTO; an undeclared requirement leaves an existing attribute untouched (ADR 0002).

Business justification: the first bootstrap must not lock users out; otherwise the library
fails at the exact moment it is evaluated for a migration.

## Consequences

- Bootstrap is safe in realms with existing users.
- Users created outside the application (admin console, other apps) may have no local id.
  The bundle authenticator already rejects such tokens with a clear reason ("Configured JWT
  user identifier attribute is missing"); this ADR does not change that behavior.
- Realms already broken by 0.1.0 are not healed automatically; see ADR 0005.
- Applications that relied on the hidden default must declare `required` explicitly.

## Compliance

- Atomic, triggered: client unit test — the create payload of an undeclared requirement has
  no `required` key (TASK-003).
- Holistic, triggered: client e2e — a user created before `ensureUserIdentifierAttribute()`
  still gets a password-grant token afterwards (TASK-005).
- Holistic, triggered: stand — fresh volume, bootstrap, admin password grant returns 200 (TASK-009).

## Notes

- Author: Claude
- Created: 2026-12-24
- Approved by / date: Borys, 2026-12-24
- Related: ADR 0002, 0004, 0005, 0006; TDD-001; EPIC-001
