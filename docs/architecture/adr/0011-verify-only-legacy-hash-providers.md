# 0011. Legacy passwords are verified by own verify-only providers with canonical ids

## Status

Accepted

## Context

Migrating users to Keycloak without a password reset means importing the application's password hashes, so that
Keycloak can verify them on the first login. Keycloak verifies a credential with the `PasswordHashProvider` whose id
equals the credential's `algorithm`. The extension (a fork of inventage's provider, never tagged) has these issues:

- Its id `argon2` is shadowed by Keycloak's built-in provider of the same id. The built-in provider expects Keycloak's
  own format, not PHP's PHC string, so the README's `argon2` never works.
- The `bcrypt` provider first tries TYPO3's pre-hash (SHA-384 + base64), then plain bcrypt. A wrong password costs two
  bcrypt runs.
- The MD5 comparison is not constant-time.
- Symfony's `MessageDigestPasswordHasher` and `Pbkdf2PasswordHasher` are not supported. Both still exist in
  Symfony 7.4 and 8.
- Nothing bounds the cost parameters, so a crafted hash can make each login attempt arbitrarily expensive.
- It shades Spring Security Crypto. It also bundled BouncyCastle, which broke Keycloak 26.8; that copy has been removed.

Facts checked on the stand (2026-12-25, Keycloak 26.8.4):

- Keycloak ships BouncyCastle 1.86 (`bcprov`, `bcpkix`, `bcutil`); 26.0 ships 1.78.1.
- After a successful login with a legacy (`md5`) credential, Keycloak replaced it with its own default `argon2`
  credential. The realm had no password policy. The legacy hash therefore lives only until the user's first login.

## Alternatives

| Option | For | Against |
|--------|-----|---------|
| A. Fix the fork in place: rename `argon2`, drop TYPO3, add hashers | Smallest diff | Keeps Spring, the inventage package and its design. Every fix is a patch on code we did not choose |
| B. Rewrite: own package and verifiers on Keycloak's BouncyCastle and the JCA; canonical ids; old ids as aliases | No runtime dependency of our own. One design for limits, logging and constant time. Ids say what produced the hash | More code to write and test |
| C. Convert hashes to Keycloak's built-in formats in PHP; no extension | Nothing to deploy into Keycloak | Impossible for bcrypt and the digest hashers: a hash cannot be converted without the password. Keycloak's `argon2` uses its own format |

Bottom line: C is impossible for most hashes, and A keeps the problems. We choose B.

## Decision

We will rewrite the extension as verify-only `PasswordHashProvider`s in a new package
`io.github.apacheborys.keycloak.legacyhash`, with no runtime dependency except Keycloak and the BouncyCastle Keycloak
ships (both `provided`).

1. **Canonical ids name the source format:**

   | id | Format |
   |---|---|
   | `php-argon2` | PHC `$argon2i$` / `$argon2id$` |
   | `php-bcrypt` | `$2y$` / `$2a$` / `$2b$` |
   | `symfony-message-digest` | `MessageDigestPasswordHasher` |
   | `symfony-pbkdf2` | `Pbkdf2PasswordHasher` |
   | `md5` | 32 hex characters, unsalted |

   Parameters that the hash string does not contain travel in `credentialData.additionalParameters`: algorithm,
   iterations, encoding, key length, bcrypt pre-hash. The salt travels in `secretData.salt`.
2. **Verify only.** `encode` and `encodedCredential` throw `UnsupportedOperationException` with a clear message.
   `policyCheck` returns `false`. Keycloak re-hashes into the realm's algorithm after the first successful login. An
   e2e test on the stand proves this.
3. **Old ids stay as aliases** (`argon`, `argon2i`, `argon2id`, `bcrypt`), so credentials already imported keep
   verifying. `md5` keeps its id. `argon2` belongs to Keycloak and is never registered; the client never emits it.
4. **TYPO3's pre-hash is dropped.** The `bcrypt` alias means plain PHP bcrypt. TYPO3 is not a target system of this
   project. Support could return later as its own id (`typo3-bcrypt`).
5. **Safety limits.** Each limit is configurable per provider through SPI options, for example
   `--spi-password-hashing-php-argon2-max-memory-kib`.

   | Parameter | Default limit |
   |---|---|
   | argon2 memory | ≤ 256 MiB |
   | argon2 time | ≤ 10 |
   | argon2 parallelism | ≤ 4 |
   | bcrypt cost | ≤ 15 |
   | pbkdf2 and message-digest iterations | ≤ 1 000 000 |

   A hash over a limit fails to verify. The provider logs one WARN with the credential id and the parameter, never with hash
   material.
6. **Fail closed.** Every comparison is constant-time (`MessageDigest.isEqual`). A null, blank or malformed input,
   or an unknown parameter, verifies as `false`.
7. **Distribution.** The extension is built for Java 17 and tested against the oldest and latest supported Keycloak
   (26.0.x and 26.8.x). The jar goes to GitHub Releases with a SHA-256 checksum. After the first release the stand
   downloads a pinned version and checks it against a SHA-256 committed in the stand, instead of committing the jar.
   The checksum published with the release is for other consumers; a checksum fetched from the same place as the
   jar proves nothing.
8. **Versioning.** The rewrite is released as 0.1.0 under the Maven coordinates `io.github.apacheborys:keycloak-legacy-hash`.
   The client's new algorithm cases ship as a minor release. The bundle's mapping from the Symfony hasher ships as
   a minor release too (ADR 0005 rules).

Why it is worth it: importing hashes is what makes the migration painless for end users; a forced password reset is
the main reason migrations stall. The common Symfony setups are `auto`, `bcrypt`, `argon2i`/`argon2id`, `sodium`,
`pbkdf2` and message digests. With this decision every one of them works without a reset, and none can be used to
exhaust Keycloak.

## Consequences

- Positive: every common PHP and Symfony hash verifies. A legacy hash disappears at the user's first login. Login cost
  is bounded. The jar carries only our code.
- Negative: TYPO3 bcrypt hashes stop verifying under the `bcrypt` alias. No such credentials are known to exist; the
  extension has never been released.
- Negative: users who never log in keep a legacy hash indefinitely. Keycloak cannot re-hash without the password.
  The migration guide tells operators to set an expiry policy (a required action after N days) if this matters.
- Follow-up: client `HashAlgorithm` and `PasswordDto`; the bundle maps the configured Symfony hasher to an id; the
  stand covers every id and alias; the extension README and a migration guide (EPIC-005).

## Compliance

- Atomic, triggered (every extension build): JUnit runs test vectors produced by real PHP and Symfony for every id and
  alias, plus negative, malformed and over-limit cases.
- Atomic, triggered: a JUnit test asserts that no registered id equals one of Keycloak's built-in ids (`argon2`,
  `pbkdf2`, `pbkdf2-sha256`, `pbkdf2-sha512`).
- Holistic, triggered (`make demo`): the stand logs in with a credential of every id and alias, then asserts that the
  stored credential has been re-hashed to Keycloak's default algorithm.
- Manual: the reviewer checks that the extension's jar contains only `io/github/apacheborys/**` and
  `META-INF/**`, on every release.

## Addendum 1 (2026-12-25): the admin console shows that the providers work

Accepted by the owner on 2026-12-25. The owner asked for a modest UI in Keycloak that shows the extension is
installed and working, and chose the smallest option.

9. **Server info.** Each factory implements `ServerInfoAwareProviderFactory`. Under **Server info → Provider info
   → password-hashing**, the admin console shows for each id:
   - its version;
   - its self-test result;
   - its mode (verify-only);
   - its canonical id, for an alias;
   - the limits in force.
10. **Self-test at startup.** Each algorithm verifies a known password, made by real PHP and Symfony, and rejects a
    wrong one. A failure is logged as ERROR and shown as `FAILED: <reason>`. The self-test uses the default limits,
    because it checks the algorithm in this Keycloak (its BouncyCastle, its JCA), not the operator's configuration.

Rejected options:
- **A realm status page** (users still on each legacy algorithm). It needs a new admin endpoint. The count of legacy
  credentials stays in the step 3b backlog.
- **A "verify this hash" form.** It would be a password oracle.

Compliance: the stand's `make legacy-hash` asserts `self-test: OK` and the version for every id through
`/admin/serverinfo`, the data behind the admin console page.

## Notes

- Author: Claude
- Created: 2026-12-25
- Approved by / date: Borys, 2026-12-25 (TYPO3 pre-hash dropped; Maven coordinates confirmed; argon2 concurrency cap deferred)
- Related: roadmap step 3a; [TDD-003](../tdd/TDD-003-legacy-hash-provider.md);
  [EPIC-005](../../backlog/epics/EPIC-005-legacy-password-hash-provider.md); ADR 0005 (versioning), ADR 0006 (e2e)
- Last modified: 2026-12-25 (Addendum 1)
