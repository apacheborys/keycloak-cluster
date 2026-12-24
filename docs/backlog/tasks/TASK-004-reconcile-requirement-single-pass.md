# TASK-004. Reconcile requirement and validators in one pass

| | |
|---|---|
| Status | Done 2026-12-24 — client branch `feat/identifier-requirement`; TDD-001 §4.2 amended (explicit requirement on update) |
| Epic | EPIC-001 |
| Repo | keycloak-php-client |
| Depends on | TASK-003 |
| Implements | ADR 0002, ADR 0004; TDD-001 §4.2 (existing branch) |
| Size | M |

## What

Rename `reconcileValidators()` to `reconcileAttribute()`; apply declared validators (logic
unchanged) and, if declared, the requirement via `withRequired()`; compare
`updated->toArray()` with `existing->toArray()`; write at most once. Debug log lists changed
field names only (no values).

## Acceptance criteria

- Undeclared requirement: existing rule untouched (ADR 0002).
- `optional()` removes an existing rule; `required(...)` sets or changes it.
- Validators and requirement both changed → exactly one `updateUserProfileAttribute` call.
- Everything equal → zero writes. Fitness function FF-2 (TDD-001 §6) counts calls via
  `TestKeycloakHttpClient::getCalls()`.
- Existing validator tests stay green without modification of their assertions.

## Tests

New cases in `KeycloakUserIdentifierAttributeServiceTest` for each criterion above.
