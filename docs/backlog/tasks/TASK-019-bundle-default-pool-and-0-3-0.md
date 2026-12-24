# TASK-019. Bundle: default pool, signing-key options; release bundle 0.3.0

| | |
|---|---|
| Status | Done 2026-12-24 — bundle PR #16; merge and tag wait for the owner |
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

## Result

- `cache_pool` defaults to `cache.app`; `signing_keys` options; `keycloak:signing-keys:refresh`; optional cache
  warmer (owner's idea: warm up on `cache:warmup` instead of waiting for the first request). 123 tests, local CI
  green on 8.4/8.5/8.6.
- Stand check before release (client 0.3.0 + bundle branch):
  - the warmer refreshes the entries on `cache:warmup` and `cache:clear` and is skipped with
    `--no-optional-warmers`;
  - with Keycloak unreachable the warm-up exits 0 and logs a warning;
  - the command exits 0/1;
  - advanced suite green.
- Symfony 7.4 keeps `cache.app` in `var/share/<env>/pools`, so entries survive `cache:clear`.

## Review (product-lifecycle-5-roles, via the skill)

- Maintainer: the new default `cache.app` may be APCu in an application, and then the command and warmer
  write into CLI memory. The compiler pass now warns in the build log; verified on the stand with a temporary
  `framework.cache.app: cache.adapter.apcu`.
- Builder: the `cache:clear` and unreachable-Keycloak claims in the docs were checked on the stand, not assumed.
- Grower: the README mentions the cache, the warm-up and the command; the stand suite will run the command (TASK-020).
- Sweeper / Prototyper: nothing to remove; the distributed lock stays deferred (TASK-020 load run decides).
