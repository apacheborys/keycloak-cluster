# TASK-035. Extension rewrite: verifiers, limits, aliases

| | |
|---|---|
| Status | Done 2026-12-25 — extension PR #4, stand PR #30 merged |
| Epic | EPIC-005 |
| Repo | extension |
| Depends on | TASK-034 |
| Implements | ADR 0011 rules 1–6; TDD-003 §4.1–4.3 |
| Size | L (one PR: the old code had to go at once) |

## What

- One Maven module at the repository root, `io.github.apacheborys:keycloak-legacy-hash` 0.1.0-SNAPSHOT.
  - Everything Keycloak ships is `provided`: SPI, core, BouncyCastle, JBoss Logging.
  - The build runs with `-Xlint:all -Werror`.
  - Spring Security Crypto, AutoService and the inventage package are gone.
- Package `io.github.apacheborys.keycloak.legacyhash`, flat; only the factories are public (TDD-003 §4.1).
  - Five canonical ids and four aliases. An alias reads its limits from the canonical id's scope.
  - The PHC parser is our own.
  - Argon2, bcrypt and PBKDF2 run on BouncyCastle; message digests and MD5 on the JCA.
  - Every comparison is constant-time.
  - Unknown parameters fail closed.
- Limits are checked before any hashing; a breach logs one WARN with the credential id.
  - A malformed option fails Keycloak's startup.
  - PBKDF2 counts iterations × output blocks (review finding).
- README rewritten for the new ids, parameters, limits and build; CHANGELOG lists the breaking changes.

## Found on the way

| # | Finding | Fix |
|---|---|---|
| 1 | Keycloak's default `encode(String, int)` does not refuse | overridden; it throws like `encodedCredential` |
| 2 | Keycloak 26.8 adds the abstract `Config.Scope.root()` | the test scope implements it without `@Override`, so it compiles on 26.0 and 26.8 |
| 3 | 26.0.5 silently ignores the double-dash option form (`--spi-password-hashing--php-argon2--max-memory-kib`); the single-dash form works on both | README and TDD-003 show the single-dash form |
| 4 | Keycloak 26.8 answers a rejected password grant with 400, 26.0 with 401 | noted for the stand cases (TASK-036): assert `invalid_grant`, not the status |
| 5 | Review: a long PBKDF2 key multiplies the cost (26 blocks for 512 bytes of sha1) | the limit counts iterations × blocks; test |

## Acceptance criteria

- All 111 vectors pass on Keycloak 26.0.5 and 26.8.4.
- The contract tests pass:
  - exactly the nine ids are registered, and none clashes with a built-in provider;
  - `encode` throws, and `policyCheck` returns `false`;
  - a null input returns `false`.
- The limit tests pass:
  - a limit set on the canonical id also applies to its aliases;
  - a malformed option fails at startup;
  - the PBKDF2 limit counts blocks.
- The jar contains only `io/github/apacheborys/**` and `META-INF/**`.

## Tests

- `make test REPO=standalone-keycloak-password-hashprovider-extension`: 127 tests, green on 26.0.5 and 26.8.4.
  Before the code existed, 123 of 126 failed.
- `unzip -l` on the jar shows 31 KB and only our classes.
- Throwaway smoke in real Keycloak 26.0.5 and 26.8.4 containers (scratchpad script, not committed): 17/17 on each.
  - Every id and alias logs in, is re-hashed to `argon2`, and logs in again.
  - A wrong password and an over-limit hash are rejected; the over-limit hash logs one WARN.
  - The logs contain no hash material.
  - TASK-036 turns this into stand cases.
- SPI option syntax checked on both versions with `max-memory-kib=512`.
