# 0004. The client library is the single owner of attribute reconciliation

## Status

Accepted

## Context

Reconciliation of the identifier attribute is split across two libraries:

- client `KeycloakUserIdentifierAttributeService` creates the attribute and reconciles
  **validators**;
- bundle `KeycloakBootstrapper::synchronizeRequiredConfiguration()` reconciles **required**,
  with a second `GET users/profile` and its own comparison helper (`requiredRulesAreEqual`).

ADR 0003 makes `required` a declared field of the ensure DTO. Keeping the bundle's path as
well would leave two owners of one field, two reads and two possible writes per bootstrap,
and every future framework adapter (roadmap step 5) would have to reimplement the bundle part.

## Alternatives

| Option | For | Against |
|--------|-----|---------|
| A. Keep split (client: validators, bundle: required) | No bundle change | Two owners; adapters duplicate logic; extra round trip |
| B. **Client reconciles all declared fields** | One owner, one read, at most one write; adapters get it for free | Bundle code and tests are removed/rewritten |
| C. Bundle reconciles all fields | Symfony users unaffected | Client-only users get nothing; contradicts framework-agnostic client |

## Decision

We will reconcile every declared field of the identifier attribute (validators and the
requirement) inside the client's ensure call, in one read-compare-write pass. The bundle maps
its configuration to the ensure DTO and deletes `synchronizeRequiredConfiguration()` and
`requiredRulesAreEqual()`.

## Consequences

- One HTTP read and at most one write per ensure; repeat calls are read-only.
- Framework adapters only map configuration.
- Bundle behavior for `required` stays the same from the user's point of view (same config
  keys), but its implementation moves; bundle tests for required sync move to the client.

## Compliance

- Atomic, triggered: client unit test counts HTTP calls — one profile read, zero writes when
  everything matches, exactly one write otherwise (TASK-004).
- Manual, at bundle PR review: no direct `updateUserProfileAttribute` calls remain in the
  bundle's bootstrapper (`grep` in TASK-007 acceptance criteria).

## Notes

- Author: Claude
- Created: 2026-12-24
- Approved by / date: Borys, 2026-12-24
- Related: ADR 0002, 0003; TDD-001; TASK-004, TASK-007
