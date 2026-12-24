# TASK-017. Discovery TTL and early refresh on JWKS 404

| | |
|---|---|
| Status | Done 2026-12-24 — same branch as TASK-015 |
| Epic | EPIC-003 |
| Repo | keycloak-php-client |
| Depends on | TASK-015 |
| Implements | ADR 0008 rule 4; TDD-002 §4.3 |
| Size | S |

## What

- Discovery cached for `discoveryTtl` (default 1 h) in the same pool.
- A 404 from `jwks_uri` refetches discovery once, bypassing the cache, and retries with the new URI.

## Acceptance criteria

- Unit tests: discovery hit within TTL, refetch after it; 404 path makes exactly one discovery refetch.

## Tests

`SigningKeyCacheTest`.
