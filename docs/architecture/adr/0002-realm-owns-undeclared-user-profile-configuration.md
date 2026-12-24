# 0002. Realm owns user-profile configuration the application does not declare

## Status

Accepted

## Context

A Keycloak realm's user profile is shared: administrators, other applications and Keycloak
itself configure attributes. The client library already behaves as if the application owns
only what it explicitly asks for:

- `KeycloakUserIdentifierAttributeService::reconcileValidators()` writes only declared
  validator types and keeps the others ("the realm, not the application, owns everything the
  application does not ask for").
- `docs/user-profile-attributes.md` (client): `null` for `validators`, `required` or
  `selector` means "kept, the caller is not managing that field".

The identifier attribute's `required` rule is the exception: it is hardcoded on create and
never declared by the caller.

## Decision

We will treat every user-profile field the application does not declare as owned by the
realm: the library neither sets it on create beyond Keycloak's defaults nor changes it on an
existing attribute. A declared field is written on create and reconciled on existing
attributes, with no write when it already matches.

## Consequences

- Applications coexist with administrators and other applications in one realm.
- Re-running bootstrap is safe and, when nothing changed, read-only.
- Anything the application needs enforced must be declared explicitly; there are no hidden
  defaults.

## Compliance

Atomic, triggered (client unit tests, every CI run):
`KeycloakUserIdentifierAttributeServiceTest::testExistingAttributeIsNotTouchedWhenNoValidatorsAreDeclared`
and `testNothingIsWrittenWhenTheExistingAttributeAlreadyMatchesTheDeclaration`; extended to
`required` by TASK-004.

## Notes

- Author: Claude
- Created: 2026-12-24
- Approved by / date: Borys, 2026-12-24
- Related: ADR 0003, ADR 0004, TDD-001
