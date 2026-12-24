# TASK-003. Create identifier attribute from the declared requirement

| | |
|---|---|
| Status | Done 2026-12-24 — client branch `feat/identifier-requirement` |
| Epic | EPIC-001 |
| Repo | keycloak-php-client |
| Depends on | TASK-002 |
| Implements | ADR 0003; TDD-001 §4.1, §4.2 (create branch) |
| Size | S |

## What

- `EnsureUserIdentifierAttributeDto`: new trailing argument
  `?AttributeRequirement $requirement = null`, getters `getRequirement()`,
  `hasDeclaredRequirement()`; docblock in the style of the existing `$validators` docblock.
- `KeycloakUserIdentifierAttributeService::buildIdentifierAttribute()`: replace the hardcoded
  `new AttributeRequiredDto(roles: [admin, user])` with `$dto->getRequirement()?->getRule()`.

## Acceptance criteria

- Undeclared and `optional()` produce a create payload without `required`.
- `required(new AttributeRequiredDto(roles: ['admin']))` produces exactly that rule.
- Fitness function FF-1 (TDD-001 §6) exists and is green.
- README sentence "the default user-profile payload also marks the attribute as required for
  admin and user" (client `README.md`) and the defaults list in
  `docs/user-profile-attributes.md` are updated.

## Tests

Update `KeycloakUserIdentifierAttributeServiceTest::testEnsureUserIdentifierAttributeCreatesMissingAttributeWhenAllowed`
and add one test per create case above.
