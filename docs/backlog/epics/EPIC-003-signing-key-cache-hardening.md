# EPIC-003. Signing-key cache: fresh, bounded and outage-tolerant

| | |
|---|---|
| Status | Draft — waits for ADR 0008 approval |
| Roadmap | H1 / milestone M2 |
| Decision | [ADR 0008](../../architecture/adr/0008-signing-keys-cached-as-a-set-with-bounded-refresh.md) (Proposed) |
| Design | TDD-002, written after ADR 0008 is accepted |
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

## Tasks (to be detailed after ADR 0008 is accepted)

| Task | Repo | Status | Depends on |
|------|------|--------|------------|
| TASK-014 Approve ADR 0008; write TDD-002 | cluster | Todo | — |
| TASK-015 `JwksCache`: set entry, TTL, refresh interval, stale grace (red tests first) | client | Todo | 014 |
| TASK-016 Key selection by `kid` + `kty` + `use` + `alg`, key from `n`/`e` | client | Todo | 014 |
| TASK-017 Discovery TTL and early refresh on JWKS 404 | client | Todo | 015 |
| TASK-018 e2e: key rotation and removal; release client 0.3.0 | client | Todo | 015–017 |
| TASK-019 Bundle: default pool, options; release bundle 0.3.0 | bundle | Todo | 018 |
| TASK-020 Stand on 0.3; epic review and close | cluster | Todo | 019 |
