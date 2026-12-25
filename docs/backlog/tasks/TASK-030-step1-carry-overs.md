# TASK-030. Step 1 carry-overs

| | |
|---|---|
| Status | Done 2026-12-25 — client PR #39, stand PR #26 |
| Epic | EPIC-004 |
| Repo | keycloak-php-client, keycloak-cluster |
| Depends on | — |
| Implements | EPIC-004 AC9 (second half) |
| Size | S |

## What

The step 1 carry-overs from the roadmap (audit 2026-12-24):

| # | Item | Done |
|---|---|---|
| 1 | client: duplicated e2e helpers `profileScopeId()` / `identifierMappers()` | moved into `E2ETestCase` as `clientScopeId($httpClient, $scope)` and `attributeMappers($httpClient, $scope, $attribute)`; both tests use them |
| 2 | client: e2e network note | `docs/e2e-testing.md` § "Running the Suite in a Container": the base URL must be the published issuer; join the Keycloak container's network namespace, as `make e2e` does |
| 3 | client CHANGELOG: admin-only edit | the 0.2.0 and 0.1.1 entries say that it applies to every attribute ensured through the service; the bundle ensures each synced `attributes_map` entry that way |
| 4 | stand: `JWT policy demo` failed once after a rebuild | 24 runs over 3 forced rebuilds of the `symfony` container (8 each, the first right after the rebuild): 24 passed. Not reproduced; the item stays open as a watch: fix it if it recurs |
| 5 | stand: Xdebug on PHP 8.6 | checked 2026-12-25: the latest Xdebug is 3.6.0alpha1 (`php <8.7`), and the latest stable 3.5.3 requires `php <8.6`. The default stays 8.4; switch when a stable 3.6 is out |

## Checks

- Client: local CI on PHP 8.4, 8.5 and 8.6 green (566 tests, phpstan, phpcs, rector); `make e2e` against the
  stand 46/46 with the moved helpers.
- Stand: the JWT policy runs above.

## Result
