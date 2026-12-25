# TASK-037. Client: provider ids, PasswordDto named constructors, base64 salt; release 0.5.0

| | |
|---|---|
| Status | In review — client PR (branch `feat/task-037-legacy-hash-ids`); release 0.5.0 after the owner approves |
| Epic | EPIC-005 |
| Repo | keycloak-php-client |
| Depends on | TASK-033 |
| Implements | ADR 0011; TDD-003 §4.6 |
| Size | S |

## What

- **`HashAlgorithm`.** New cases `PHP_ARGON2`, `PHP_BCRYPT`, `SYMFONY_MESSAGE_DIGEST`, `SYMFONY_PBKDF2`. `MD5` stays.
  `BCRYPT` and `ARGON` stay, `@deprecated`; the provider still serves them as aliases.
- **`PasswordDto`:**
  - new `hashParameters`;
  - no longer requires `hashIterations` and `hashSalt` for a hash;
  - new named constructors: `fromPhpHash`, `symfonyMessageDigest`, `symfonyPbkdf2`, `md5`. They validate the input,
    so a malformed hash fails in PHP rather than at the user's first login.
- **Credential JSON.** `additionalParameters` is sent as lists of strings. The salt is sent as base64, and an empty
  salt is not sent; this is the fix.
- **Docs:** `docs/importing-password-hashes.md`, `docs/e2e-testing.md`, the CHANGELOG with upgrade notes.

## Acceptance criteria

- For each id, the credential built from a `PasswordDto` equals the one the extension's vector verifies.
- A salted Symfony message digest round-trips through the admin API and logs in (e2e).
- With the salt sent raw, as in 0.4, that e2e test fails.
- Code written against 0.4 keeps working: the deprecated cases, and the old constructor with an empty salt.

## Tests

- **Unit:**
  - `PasswordDtoTest`: detection and rejection, including `$2x$`, `argon2d`, a trailing newline, and every
    out-of-range option.
  - `LegacyHashCredentialTest`: 8 vectors copied from the extension.
- **Local CI** (PHP 8.4, 8.5 and 8.6): green.
- **`make e2e`** against the stand with keycloak-legacy-hash 0.1.0: 46 tests, none skipped, green. With the old raw
  salt, the digest test fails.
