# TASK-015. Signing-key cache: set entry, TTL, refresh interval, stale grace

| | |
|---|---|
| Status | Done 2026-12-24 — client PR (branch `feat/signing-key-cache`), in review |
| Epic | EPIC-003 |
| Repo | keycloak-php-client |
| Depends on | TASK-014 |
| Implements | ADR 0008 rules 1–3, 6; TDD-002 §4.1–4.3 |
| Size | L |

## What

- `SigningKeyCachePolicy` value object; `KeycloakClientConfig` carries it.
- Internal `SigningKeyCache` with the TDD-002 §4.3 algorithm; in-memory pool when none is given.
- `KeycloakHttpClientInterface`: remove `getJwk()`, add `findSigningKey()`, `getJwks(realm)`.
- Factory: optional logger and PSR-20 clock (`psr/clock`).

## Acceptance criteria

- AC1, AC2, AC4 of EPIC-003 proven by unit tests with a counting HTTP fake and a mutable clock.
- Tests written red first (they fail on 0.2.0 behavior).

## Tests

`tests/Http/Internal/SigningKeyCacheTest.php`, `tests/ValueObject/SigningKeyCachePolicyTest.php`.

## Result

- One commit for TASK-015…017: discovery and selection are inseparable from the cache class
  (deviation from "one commit per task").
- Unit 541 tests (local CI green on 8.4/8.5/8.6); e2e 46/46 on the stand, including the rotation test.

## Review (product-lifecycle-5-roles, via the skill)

- Builder: discovery had neither a retry limit nor a grace period. The verifier reads it on every
  request, so an outage longer than the discovery TTL turned every request into a failing call to
  Keycloak, and the key-set grace never applied (AC4 broken). Fixed with red tests first: discovery
  follows the same interval and grace as the key set.
- Maintainer: the low-level verifier takes the realm from the token's `iss`, so the number of realms
  per attacker is unbounded (one discovery request and one cache entry per name). This predates the
  branch. The acceptance path and the bundle check the issuer allowlist first. Documented in the client
  docs; deferred to the roadmap hardening backlog.
- Grower: the quick start built the client without a pool, which under FPM means fetching keys on every
  request. The pool and logger were added to the example.
- Sweeper: removed `getJwk()` (both layers), `findByKid()`, the per-kid helpers and the duplicate test pool.
  Kept `JwkDto::getFirstCertificate()`, a data accessor whose removal would be a needless BC break.
- Prototyper: no temporary code; the rotation e2e is mutation-checked (fails inside the TTL).
