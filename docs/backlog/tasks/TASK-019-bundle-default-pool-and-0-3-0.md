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
- `signing_keys` options (incl. `refresh_ahead_ratio`, `cold_start_wait_ms`) mapped to `SigningKeyCachePolicy`; logger and clock passed to the factory.
- Command `keycloak:signing-keys:refresh [--realm=...]` (ADR 0008 rule 10): realms from `allowed_issuers`; non-zero exit on failure; docs with a cron example and the APCu caveat.
- Docs and CHANGELOG; require client `^0.3`; release 0.3.0 after owner approval.

## Acceptance criteria

- AC6: container tests for default, explicit and null pool, option ranges and mapping.

## Tests

`ContainerBootTest`, new compiler-pass test.
