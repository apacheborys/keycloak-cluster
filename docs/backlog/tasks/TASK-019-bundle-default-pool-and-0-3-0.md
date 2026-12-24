# TASK-019. Bundle: default pool, signing-key options; release bundle 0.3.0

| | |
|---|---|
| Status | Todo |
| Epic | EPIC-003 |
| Repo | symfony-keycloak-bundle |
| Depends on | TASK-018 |
| Implements | ADR 0008 rule 7; TDD-002 §4.5 |
| Size | M |

## What

- `cache_pool` defaults to `cache.app`; compiler pass falls back and warns when no pool exists.
- `signing_keys` options mapped to `SigningKeyCachePolicy`; logger and clock passed to the factory.
- Docs and CHANGELOG; require client `^0.3`; release 0.3.0 after owner approval.

## Acceptance criteria

- AC6: container tests for default, explicit and null pool, option ranges and mapping.

## Tests

`ContainerBootTest`, new compiler-pass test.
