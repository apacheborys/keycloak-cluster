# EPIC-003. Signing-key cache: fresh, bounded and outage-tolerant

| | |
|---|---|
| Status | Done 2026-12-25 — closed by the owner. Option A stays deferred; narrowing the cold-start race is in the roadmap hardening backlog |
| Roadmap | H1 / milestone M2 |
| Decision | [ADR 0008](../../architecture/adr/0008-signing-keys-cached-as-a-set-with-bounded-refresh.md) (Accepted) |
| Design | [TDD-002](../../architecture/tdd/TDD-002-signing-key-cache.md) |
| Repos | keycloak-php-client → symfony-keycloak-bundle → keycloak-cluster |

## Goal

JWT verification stays fast and available, puts a bounded load on Keycloak whatever tokens arrive,
and stops trusting a removed key within minutes.

Business value: authentication is on every request of every service that adopts the bridge. A cache
that is either stale for a day or chatty towards Keycloak is a reason not to adopt it.

## Scope

In:
- JWKS cache as a set (ADR 0008 rules 1–3 and 6);
- discovery TTL (rule 4);
- key selection (rule 5);
- bundle defaults and options (rule 7);
- client 0.3.0 and bundle 0.3.0;
- stand on 0.3.

Out (flashlight):
- PS/ES algorithms;
- push invalidation through events (step 4);
- the client's own access-token cache for the service account, which already has a separate TTL.

## Acceptance criteria

1. With a warm cache, verifying a token makes no HTTP call (unit).
2. Tokens with distinct unknown `kid`s cause at most one JWKS fetch per realm and refresh interval
   (unit, counting HTTP fake).
3. After the realm's old key is removed, a token signed with it is rejected once the TTL has passed
   (client e2e with a short TTL).
4. With Keycloak unreachable, verification keeps working for the grace period, then fails closed
   (unit).
5. An `enc` key or a key whose `alg` differs from the token's `alg` is never used (unit).
6. The bundle verifies through `cache.app` by default; the options are documented (bundle tests and docs).
7. Client 0.3.0 and bundle 0.3.0 are released with CHANGELOG notes; the stand suite is green on them.

## Tasks

| Task | Repo | Status | Depends on |
|------|------|--------|------------|
| [TASK-014](../tasks/TASK-014-approve-adr-0008-and-tdd-002.md) Approve ADR 0008; write TDD-002 | cluster | Done | — |
| [TASK-015](../tasks/TASK-015-jwks-set-cache.md) Signing-key cache: set entry, TTL, refresh interval, stale grace (red tests first) | client | Done | 014 |
| [TASK-016](../tasks/TASK-016-key-selection.md) Key selection by `kid` + `kty` + `use` + `alg`, key from `n`/`e` | client | Done | 014 |
| [TASK-017](../tasks/TASK-017-discovery-ttl.md) Discovery TTL and early refresh on JWKS 404 | client | Done | 015 |
| [TASK-018](../tasks/TASK-018-e2e-rotation-and-client-0-3-0.md) e2e: key rotation and removal; release client 0.3.0 | client | Done | 015–017 |
| [TASK-019](../tasks/TASK-019-bundle-default-pool-and-0-3-0.md) Bundle: default pool, options, refresh command, cache warmer; release bundle 0.3.0 | bundle | Done | 018 |
| [TASK-020](../tasks/TASK-020-stand-on-0-3-and-epic-close.md) Stand on 0.3; epic review and close | cluster | Done | 019 |

## Evidence

| AC | Evidence |
|---|---|
| 1, 2, 4, 5 | Client unit tests (`SigningKeyCacheTest`, `JwksDtoTest`, verification tests), 559 tests, client 0.3.0 |
| 3 | Client e2e `SigningKeyRotationE2ETest` (mutation-checked) |
| 6 | Bundle container tests (`SigningKeyCacheContainerTest`), `docs/configuration.md#signing_keys`, bundle 0.3.0 |
| 7 | Client 0.3.0 and bundle 0.3.0 released with CHANGELOG notes. The stand on them: advanced suite and client e2e green on fresh volumes, and the load run of [TASK-020](../tasks/TASK-020-stand-on-0-3-and-epic-close.md) |
