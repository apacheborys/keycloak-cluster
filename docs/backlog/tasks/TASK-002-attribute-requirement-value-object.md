# TASK-002. Add `AttributeRequirement` value object

| | |
|---|---|
| Status | Done 2026-12-24 — client branch `feat/identifier-requirement` (stacked on the edit-permission fix) |
| Epic | EPIC-001 |
| Repo | keycloak-php-client |
| Depends on | TASK-001 |
| Implements | ADR 0003; TDD-001 §4.1 |
| Size | S |

## What

- Add `src/ValueObject/AttributeRequirement.php` (final readonly): `optional()`,
  `required(AttributeRequiredDto $rule)`, `getRule(): ?AttributeRequiredDto`. No comparison
  method: reconciliation compares whole attributes via `toArray()` (TDD-001 §4.2).
- Add `AttributeDto::withRequired(?AttributeRequiredDto $required): self`, consistent with
  `withGroup()` / `withSelector()`, keeping unknown fields (`extra`).

## Acceptance criteria

- Invalid state (declared but meaningless) is not constructible: private constructor, only
  the two named constructors.
- `withRequired(null)` produces an attribute whose `toArray()` has no `required` key.

## Tests

`tests/ValueObject/AttributeRequirementTest.php`: optional has null rule; required keeps the
rule, including "always" (empty roles and scopes). `AttributeDto` test for `withRequired` set/replace/remove and
preservation of `extra`.

## Notes

Branch `feat/identifier-requirement` in keycloak-php-client; TASK-002…005 can share one PR
with one commit per task.
