# TASK-027. Keycloak latest 26.x; 26.0.x stays the oldest

| | |
|---|---|
| Status | Done 2026-12-25 — extension PR #2, client 0.4.0, bundle 0.4.1, stand PR #24 |
| Epic | EPIC-004 |
| Repo | keycloak-cluster, keycloak-php-client, extension |
| Depends on | TASK-022 |
| Implements | EPIC-004 AC6 |
| Size | M |

## What

- Stand: `quay.io/keycloak/keycloak:${KEYCLOAK_VERSION:-26.8.4}` (latest 26.x on quay.io on 2026-12-25; there
  is no 27 yet). `KEYCLOAK_VERSION=26.0.5` starts the oldest supported version.

## Found on 26.8.4, fixed

| # | Symptom | Cause | Fix |
|---|---|---|---|
| 1 | Keycloak does not start: `NISTObjectIdentifiers does not have member field ...` | the extension JAR bundled BouncyCastle 1.78.1; Keycloak 26.8 ships 1.86 | extension: `bcprov-jdk18on` `provided`, not shaded (extension PR #2); stand JAR rebuilt |
| 2 | every token: "invalid response" from the token endpoint | `jti` is `trrtcc:<uuid>`; the client required a UUID | client: `jti` opaque string, `getJti(): string` (client PR #37, proposed 0.4.0) |
| 3 | Admin API 401 with a valid service-account token | Keycloak 26.8 requires the Admin API audience; the built-in scope `kc-admin-api` adds it (Keycloak debug log: "Expected audience not available in the token") | bootstrap adds `kc-admin-api` as a default scope when the realm has it; client docs and e2e provisioning do the same |
| 4 | user lookups: "invalid response" | user `access` lists only granted flags | client: a missing flag means not granted |

## Checks

| Keycloak | Run | Result |
|---|---|---|
| 26.8.4, empty volumes | advanced suite (hash scenarios argon/bcrypt/md5 included), JWT policy, client e2e | green, e2e 46/46 |
| 26.0.5 (main stand) | `make demo`, `make e2e` | green, 46/46; the `kc-admin-api` step is skipped |
| 26.0.5 → 26.8.4 upgrade, separate project | `make demo` on 26.0.5, then on 26.8.4, then e2e | green, 46/46 |

The library fixes were checked by copying them into the stand's `vendor`.

## Result

- Released: client 0.4.0, bundle 0.4.1 (client `^0.4`). The stand requires client `^0.4` and bundle `^0.4.1`; its
  extension JAR is built from the extension's `main` after PR #2.
- The main stand was upgraded in place from 26.0.5 to 26.8.4 (Keycloak migrated the database): `make demo` green
  (bootstrap added `kc-admin-api`), `make e2e` 46/46.
- Going back to 26.0.5 needs empty volumes (`KEYCLOAK_VERSION=26.0.5` with another `COMPOSE_PROJECT_NAME`).
