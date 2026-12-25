# TASK-038. Bundle: PasswordHashExporter; release 0.5.0

| | |
|---|---|
| Status | Done 2026-12-25 — bundle PR #24 merged, 0.5.0 released; stand PR #33 merged; TDD widening approved by the owner |
| Epic | EPIC-005 |
| Repo | symfony-keycloak-bundle |
| Depends on | TASK-037 |
| Implements | ADR 0011; TDD-003 §4.7 |
| Size | M |

## What

- `PasswordHashExporter::export(PasswordAuthenticatedUserInterface $user): PasswordDto` and
  `UnsupportedPasswordHasher`.
- `PasswordHasherMapPass` copies SecurityBundle's resolved hasher map into the exporter. Custom hasher services become
  ids, so they are never instantiated.
- **Resolution** (TDD-003 §4.7):
  - the PHP hash first;
  - otherwise the PBKDF2 and digest candidates Symfony would try, including `migrate_from` and the fallbacks of native
    hashers. Only candidates that fit the hash's length and encoding remain, and exactly one must remain.
  - This widens the TDD's steps 2 and 3, which ignored `migrate_from` sources and native fallbacks; the TDD now
    records the wider rule.
- Requires client `^0.5`; `symfony/security-bundle` is a dev dependency for the integration test.
- **Docs:** `docs/migrating-passwords.md`, README, CHANGELOG.

## Acceptance criteria

- For every Symfony hasher kind, a hash made by Symfony's own configured hasher is exported, and the exported
  options verify it with Symfony's hashers. A wrong password is rejected. This holds on Symfony 7.4 and 8.2, where
  the map comes from a real SecurityBundle.
- A `migrate_from` source hash is exported with the source's options.
- Unsupported cases throw with the hasher's name and never the hash.

## Tests

- **Integration (`PasswordHasherKernel`):**
  - hashers `auto`, `native`, `bcrypt`, `argon2id`, `pbkdf2` (defaults and sha256/hex), `sha512`, `sha1` hex,
    `migrate_from`, native fallbacks;
  - unsupported: plaintext and custom service.
- **Unit:**
  - map shapes;
  - first matching class wins;
  - a string `iterations`;
  - no hashers, an unconfigured class, a missing named hasher, no hash;
  - a malformed `$2x$` hash, an unverifiable digest, a wrong length, the ambiguous case, a brace salt, a native
    `migrate_from` source.
- **Pass:** map copy, reference replacement, no SecurityBundle.
- **Local CI** (PHP 8.4, 8.5, 8.6 × Symfony 7.4, 8.2): green.
