# TDD-003. Legacy hash provider: verify-only providers, client and bundle export

| | |
|---|---|
| Status | Accepted 2026-12-25 — extension implemented (TASK-035); client, bundle and stand to follow |
| Epic | [EPIC-005](../../backlog/epics/EPIC-005-legacy-password-hash-provider.md) |
| Decisions | [0011](../adr/0011-verify-only-legacy-hash-providers.md) (Accepted), [0005](../adr/0005-release-identifier-requirement-change-as-0-2-0.md) (versioning), [0006](../adr/0006-prove-keycloak-semantics-with-e2e.md) (e2e) |
| Repos | extension (`keycloak-legacy-password-hash-provider-extension`), `keycloak-php-client`, `symfony-keycloak-bundle`, `keycloak-cluster` |
| Author / date | Claude, 2026-12-25 |

## 1. Problem

An application that moves its users to Keycloak must import their password hashes, or every user has to reset
their password. The extension that verifies those hashes in Keycloak has two kinds of problems:

- It verifies the wrong things: `argon2` is shadowed by Keycloak's built-in provider, and the Symfony
  message-digest and PBKDF2 formats are missing.
- It is unsafe: the cost parameters have no limit, the MD5 comparison is not constant-time, and the TYPO3 fallback
  doubles the bcrypt cost.

The PHP side also falls short:

- The client knows only `argon`, `bcrypt` and `md5`.
- It sends an empty salt and no parameters.
- The application has to choose the algorithm by hand.

## 2. Goals and non-goals

Goals:

- Every hash produced by PHP `password_hash` or by a Symfony password hasher verifies in Keycloak. The covered
  hashers are native, sodium, bcrypt, argon2i, argon2id, pbkdf2 and message digest. The `auto` hasher is covered
  when the hash is PHC or bcrypt.
- The legacy hash is replaced by Keycloak's own credential at the first successful login.
- A crafted hash cannot make a login attempt cost more than the configured limits.
- The bundle turns a Symfony user into a `PasswordDto` without the application choosing an algorithm.

Non-goals (flashlight rule):

- The batch migration command (step 3b).
- TYPO3, Laravel-specific or Django formats.
- Encoding new passwords with these providers.
- Plaintext hashers and custom hasher services. The bundle reports both as unsupported.

## 3. Current state

- **Extension** (`com.inventage.keycloak.passwordhashprovider`, version 0.0.1, never tagged).
  - Ids: `argon`, `argon2`, `argon2i`, `argon2id`, `bcrypt`, `md5`.
  - Spring Security Crypto is shaded into the jar; BouncyCastle is `provided`.
  - `policyCheck` returns `true` for its own id. This makes no difference: Keycloak asks the realm's own provider,
    not the credential's.
  - The stand mounts a committed jar from `extensions/`.
- **Client** (0.3.x).
  - `HashAlgorithm` has the cases `bcrypt`, `argon` and `md5`.
  - `PasswordDto` requires `hashIterations` and `hashSalt` for argon and bcrypt.
  - The client writes `credentialData = {algorithm, hashIterations}` and `secretData = {value, salt}`. `salt` is sent
    as given, and the stand sends `''`.
- **Bundle.** Never builds a `PasswordDto`. The application does (`KeycloakPasswordDtoFactory` on the stand).
- **Keycloak 26.8.4** (checked on the stand, 2026-12-25).
  - After a successful login with an `md5` credential, Keycloak stored
    `{"algorithm":"argon2","hashIterations":5,"additionalParameters":{…}}`. The realm had no password policy.
  - `additionalParameters` is a map of string lists.
  - `PasswordSecretData` reads `salt` as base64.
  - BouncyCastle 1.86 is in `/opt/keycloak/lib/lib/main`.

## 4. Target design

### 4.1 Extension layout

Maven coordinates: `io.github.apacheborys:keycloak-legacy-hash`, version 0.1.0. One module, Java 17. Dependencies:

- `provided`: `keycloak-server-spi`, `keycloak-server-spi-private`, `keycloak-core`, BouncyCastle `bcprov`, JBoss
  Logging;
- `test`: JUnit 5 and Jackson (for the vectors).

The jar ships no third-party classes, so there is no shade plugin.

```
io.github.apacheborys.keycloak.legacyhash          (one flat package; only the factories are public)
├── LegacyHashFactories           public nested factories, one per id: PhpArgon2, PhpBcrypt, SymfonyMessageDigest,
│                                 SymfonyPbkdf2, Md5, ArgonAlias, Argon2iAlias, Argon2idAlias, BcryptAlias
├── LegacyHashProviderFactory     abstract; id, verifier, limits read from the canonical id's scope
├── LegacyHashProvider            implements PasswordHashProvider (verify-only; delegates to a Verifier)
├── Verifier                      interface: canonical id, limit options, verify(byte[] password, Credential, Limits)
├── PhpArgon2Verifier + PhcArgon2 (parser), PhpBcryptVerifier, SymfonyMessageDigestVerifier,
│   SymfonyPbkdf2Verifier, Md5Verifier
├── Credential                    hash value, salt bytes, parameters (from PasswordCredentialModel)
├── Limits, LimitOption           defaults and ceilings per canonical id; SPI overrides
└── LimitExceededException        message: id, parameter, value, max; never hash material
```

- Each factory is registered in `META-INF/services/org.keycloak.credential.hash.PasswordHashProviderFactory`, written
  by hand. AutoService is dropped. Comparisons call `MessageDigest.isEqual` directly; a wrapper class added nothing.
- An alias factory has its own id but reads its limits from the canonical id's scope
  (`Config.scope("password-hashing", "php-argon2")`). One setting therefore covers the canonical id and its aliases.
- `verify(rawPassword, credential)` works as follows:
  1. Encode the password as UTF-8 bytes.
  2. Build a `Credential`. Any exception during parsing means `false`.
  3. Call the verifier.
  4. Zero the password bytes in `finally`.
- `encode` and `encodedCredential` throw `UnsupportedOperationException`. `encode(String, int)` is deprecated in
  Keycloak, but its default does not refuse, so it is overridden. The message is "verify-only legacy
  provider <id>; set the realm's password hashing to a built-in algorithm".
- `policyCheck` returns `false`.

### 4.2 Verification rules per id

Every verifier compares bytes with `ConstantTime.equals`. It never compares strings, and it never returns early on
the first differing byte.

| id (aliases) | Input | Rule |
|---|---|---|
| `php-argon2` (`argon`, `argon2i`, `argon2id`) | PHC `$argon2{i,id}$[v=19$]m=<KiB>,t=<n>,p=<n>$<salt>$<hash>`, unpadded base64 | 1. Parse with the own parser. A missing `v` means `0x10`. `argon2d` is rejected. 2. Check the limits. 3. Run BouncyCastle `Argon2BytesGenerator` with the parsed type, version, memory, iterations, parallelism and salt; the output length is the decoded hash length. 4. Compare. Accepted lengths: salt 8–64 bytes, hash 16–64 bytes |
| `php-bcrypt` (`bcrypt`) | `$2a$` / `$2b$` / `$2y$` + 2-digit cost + 53 characters | 1. Check the limits (cost 4 to max). 2. If `additionalParameters.prehash = symfony-sha512` and the password is longer than 72 bytes or contains a NUL byte, replace the password with `base64(sha512(password))`, as Symfony's `NativePasswordHasher` and `SodiumPasswordHasher` do. 3. Otherwise cut the password to 72 bytes, as PHP does. 4. Call BouncyCastle `OpenBSDBCrypt.checkPassword(hash, bytes)`. An alias behaves exactly like its canonical id. There is no TYPO3 pre-hash any more, so TYPO3 hashes no longer verify (ADR 0011 rule 4) |
| `symfony-message-digest` | `value` is a base64 or hex digest; `salt` is optional | Parameters: `hashAlgorithm` ∈ {md5, sha1, sha256, sha384, sha512}, default sha512; `iterations` ≥ 1, default 5000; `encoding` ∈ {base64, hex}, default base64. Let `salted = password` if the salt is empty, otherwise `password + "{" + salt + "}"`. Compute `d = H(salted)`, then repeat `d = H(d ‖ salted)` `iterations − 1` times. Compare `d` with the decoded value. A salt containing `{` or `}` is rejected, as Symfony rejects it |
| `symfony-pbkdf2` | `value` is base64 or hex; `salt` may be empty | Parameters: `hashAlgorithm` ∈ {sha1, sha256, sha384, sha512}, default sha512; `iterations` default 1000; `keyLength` in bytes, 1–512, default 40; `encoding` default base64. Use BouncyCastle `PKCS5S2ParametersGenerator` with the matching `HMac`, not JCA `PBEKeySpec`, which rejects an empty salt. Compare the derived key with the decoded value |
| `md5` | 32 hexadecimal characters | Decode the hex value to 16 bytes and compare them with `MD5(password)` |

- Parameters come from `credentialData.additionalParameters`: `hashAlgorithm`, `iterations`, `keyLength`,
  `encoding`, `prehash`. `hashAlgorithm` is named after Symfony's `hash_algorithm` option, so that it cannot be
  confused with the credential's own `algorithm`. A value is the first element of its list. An unknown parameter
  name, or a parameter the id does not use, means `false`, so that a typo cannot silently fall back to a default.
- BouncyCastle throws on malformed bcrypt strings and accepts `$2x$`. The verifier checks the format itself and
  turns every exception into `false` (TASK-034).
- The defaults equal Symfony's constructor defaults, so a bundle that leaves out a default value still verifies.
- `hashIterations` in `credentialData` is informational and is not used for verification. The client fills it with
  the cost, the time cost or the iterations.

### 4.3 Limits and configuration

| Option (scope of the canonical id) | Default |
|---|---|
| `max-memory-kib` (php-argon2) | 262144 (256 MiB) |
| `max-iterations` (php-argon2) | 10 |
| `max-parallelism` (php-argon2) | 4 |
| `max-cost` (php-bcrypt) | 15 |
| `max-iterations` (symfony-message-digest, symfony-pbkdf2) | 1000000. For PBKDF2 it counts iterations × output blocks, because each block repeats every iteration (TASK-035 review) |

- An option is set with the usual Keycloak SPI syntax, for example
  `--spi-password-hashing-php-argon2-max-memory-kib=524288`.
  - Checked in TASK-035: this single-dash form works on 26.0.5 and 26.8.4.
  - 26.8.4 also accepts `--spi-password-hashing--php-argon2--max-memory-kib`, but 26.0.5 silently ignores it. The
    README therefore shows the single-dash form.
- A value that is not a whole number from 1 to the option's ceiling fails at startup in `init()` with a clear
  message, so a bad option fails loudly rather than being silently ignored. The ceilings are bcrypt cost 31,
  argon2 parallelism 255, and `Integer.MAX_VALUE` otherwise.
- Unknown option names are not rejected, because Keycloak puts its own options (for example `enabled`) into the
  same scope.
- Over a limit, the provider returns `false` and logs once per breach:

  ```
  WARN legacy-hash: credential <id> rejected: php-argon2 memory 1048576 KiB > max 262144
  ```

  The log never contains the hash, the salt or the password.

### 4.4 Build, CI and release

- `./mvnw verify` runs on the minimum and maximum `keycloak.version` (26.0.x and 26.8.x). The pair is defined in the
  extension's `ci.yml` matrix.
- Locally, `scripts/ci-local.sh` gains a Maven branch: it detects `pom.xml` and runs
  `maven:3-eclipse-temurin-17` per Keycloak version, with a cache volume for `~/.m2`. `make test REPO=<extension>`
  then works like it does for the PHP libraries.
- A release attaches `keycloak-legacy-hash-<v>.jar` and `keycloak-legacy-hash-<v>.jar.sha256` to the GitHub Release.
  It is a manual step after the owner approves.
- Stand:
  - `make extension` downloads `EXTENSION_VERSION` into `extensions/` and checks it against `EXTENSION_SHA256`,
    which is committed in the stand next to the version. It never trusts a checksum downloaded with the jar;
  - `make demo` and `make up` depend on it;
  - `extensions/*.jar` is git-ignored;
  - the committed 0.0.1 jar is removed in the same PR.

### 4.5 Test vectors

- `tools/vectors/` in the extension repo holds a `composer.json` (`symfony/password-hasher`) and `generate.php`.
  - The script runs in the stand's PHP image:

    ```
    docker run --rm -v "$PWD:/w" -w /w/tools/vectors keycloak-cluster-symfony sh -c 'composer install && php generate.php'
    ```

  - It writes `src/test/resources/vectors.json`, which is committed.
  - Each vector records: `id`, `credentialData`, `secretData`, `password`, `expected`.
- Cases:
  - every id and alias;
  - argon2i and argon2id at low cost, plus one vector at PHP and Symfony defaults;
  - bcrypt `$2y$` from PHP;
  - bcrypt `$2a$` and `$2b$` written by hand (PHP produces only `$2y$`);
  - a password longer than 72 bytes, both plain PHP (truncated) and Symfony (pre-hashed);
  - Unicode passwords;
  - message digest with md5, sha1 and sha512, base64 and hex, with and without salt, 1 and 5000 iterations;
  - PBKDF2 with sha256 and sha512, key lengths 20, 40 and 64, empty salt;
  - md5 in upper and lower case.
- Negative cases are generated too:
  - a wrong password;
  - a truncated hash and a wrong prefix;
  - non-numeric and out-of-range parameters;
  - invalid base64;
  - a salt with `{`;
  - an unknown parameter;
  - every limit plus one.

### 4.6 Client (minor release, 0.5.0)

The TDD first said 0.4.0; client 0.4.0 shipped the Keycloak 26.8 fixes first, so this is 0.5.0.


- `HashAlgorithm` gains `PHP_ARGON2 = 'php-argon2'`, `PHP_BCRYPT = 'php-bcrypt'`,
  `SYMFONY_MESSAGE_DIGEST = 'symfony-message-digest'` and `SYMFONY_PBKDF2 = 'symfony-pbkdf2'`. `MD5` stays. `ARGON` and
  `BCRYPT` stay, marked `@deprecated` with their replacement named.
- `PasswordDto`:
  - gains `array<string, string|int> $hashParameters = []`;
  - stops requiring `hashIterations` and `hashSalt` for argon and bcrypt. This relaxes the rule, so nothing breaks;
  - gains named constructors that validate their input, so that a malformed DTO fails in PHP rather than at login.
    Each throws an `InvalidArgumentException`. The pattern checks are anchored with `D`, so a trailing newline is
    rejected:
    - `fromPhpHash(string $hash, bool $symfonyPrehash = false)`: detects `$argon2i`, `$argon2id` or `$2?$`, otherwise
      throws;
    - `symfonyMessageDigest(string $hash, ?string $salt, string $algorithm = 'sha512', int $iterations = 5000, bool $base64 = true)`;
    - `symfonyPbkdf2(string $hash, ?string $salt, string $algorithm = 'sha512', int $iterations = 1000, int $keyLength = 40, bool $base64 = true)`;
    - `md5(string $hash)`.
- Credential JSON:
  - `credentialData = {"algorithm": id, "hashIterations": n, "additionalParameters": {k: [v]}}`;
  - `secretData = {"value": hash, "salt": base64(salt)}`, or no `salt` key when there is none.
  - The base64 salt is a fix: Keycloak decodes `salt` as base64.
  - An e2e test proves that a salted message digest verifies.
- The upgrade note maps old cases to new ones: `ARGON` → `fromPhpHash`, `BCRYPT` → `fromPhpHash`.

### 4.7 Bundle (minor release, 0.5.0)

- `PasswordHashExporter::export(PasswordAuthenticatedUserInterface $user): PasswordDto`.
- A compiler pass copies the hasher map, argument 0 of `security.password_hasher_factory`, into the exporter. It
  replaces each custom hasher service reference with its id, so the exporter never instantiates the service. Without
  SecurityBundle the map stays empty, and `export()` throws with a hint.
  - This is the configuration Symfony itself resolved, so the bundle never re-parses `security.yaml`.
  - The pass runs after `SecurityExtension`.
- Resolution for the user's class (or its configured parent):
  1. A hash starting with `$argon2` or `$2` gives `fromPhpHash($hash, symfonyPrehash: true)`. This covers native,
     sodium, auto, bcrypt and the argon2 variants, and the targets of `migrate_from`.
  2. Otherwise the candidates are the PBKDF2 and message-digest hashers that Symfony's `PasswordHasherFactory` would
     try for this user (TASK-038 widened this step). The exporter mirrors `createHasher()`,
     `getHasherConfigFromAlgorithm()` and `getMigratingPasswordConfig()`. The candidates are:
     - the hasher itself (`algorithm: pbkdf2`, or a digest name such as `sha512`);
     - its `migrate_from` sources;
     - the PBKDF2 and SHA-512 fallbacks that Symfony chains after native, sodium and auto hashers. Such a hash still
       logs in in Symfony, so it is exported too.

     Only candidates whose output length and encoding fit the stored hash remain. Exactly one must remain; it gives
     `symfonyPbkdf2(...)` or `symfonyMessageDigest(...)` with its options and the user's salt.
  3. Anything else throws `UnsupportedPasswordHasher`, naming the hasher and the reason, never the hash. That covers:
     - a plaintext hasher;
     - a custom service id;
     - a digest the provider does not verify;
     - no hash;
     - no fitting candidate, or more than one (for example `auto` with a 64-byte PBKDF2 key next to SHA-512).

     Step 3b turns this exception into "create with `UPDATE_PASSWORD`".
- The salt comes from `LegacyPasswordAuthenticatedUserInterface::getSalt()` when the user implements it.
- The stand's `KeycloakPasswordDtoFactory` disappears from the flows that start from a Symfony user. The
  per-algorithm demo flows keep building DTOs on purpose.

### 4.8 Stand

- The advanced suite gains one hashed-login case per id and alias:
  - `php-argon2` (i and id), `php-bcrypt` (PHP and Symfony long password), `symfony-message-digest` (salted, hex
    and base64), `symfony-pbkdf2`, `md5`;
  - the aliases `argon`, `argon2i`, `argon2id` and `bcrypt`.
- Each case:
  1. Creates the user.
  2. Logs in with the right password.
  3. Asserts through the admin API that the credential's algorithm is now Keycloak's default (`argon2`).
  4. Logs in again with the new credential.
  5. Checks that a wrong password fails.
- One case logs in with an over-limit argon2 hash and expects `invalid_grant`. The hash is written by hand (for
  example `m=1048576`): the verifier rejects it before any work, so the stand never computes a 1 GiB argon2. The jar is the same for both stand
  apps, so `make demo-sf8` runs the suite as it is.

### 4.9 Admin console (ADR 0011 Addendum 1)

- `LegacyHashProviderFactory` implements `ServerInfoAwareProviderFactory`. `getOperationalInfo()` returns `version`
  (read from a filtered `version.properties`), `self-test`, `mode`, `alias-of` (aliases only) and every limit
  option with its value.
- `SelfTest` holds one known hash per canonical id, made by PHP 8.4 and Symfony 8.2 (password
  `legacy-hash self-test`).
  - `postInit` runs it once per canonical id. It checks that the known password verifies and a wrong one does not,
    with the default limits.
  - A failure is logged as ERROR and shown as `FAILED: <reason>`. A `LinkageError`, such as a BouncyCastle class
    missing in some Keycloak, counts as a failure too.
- Keycloak exposes the same data at `GET /admin/serverinfo` (`providers.password-hashing.providers.<id>.operationalInfo`);
  the stand checks it there.

## 5. Test plan (test pyramid)

| Level | What | Where |
|---|---|---|
| Unit (Java) | PHC parser, each verifier, limits, constant-time helper, alias-to-canonical mapping, `encode` throws, `policyCheck` false, no id clashes with built-ins | extension, `./mvnw verify`, 26.0.x and 26.8.x |
| Vectors (Java) | `vectors.json` from real PHP and Symfony, positive and negative | extension |
| Unit (PHP) | `PasswordDto` named constructors and validation; credential JSON shape (list values, base64 salt) | client |
| Unit (PHP) | exporter resolution per hasher config; the compiler pass reads the map on Symfony 7.4 and 8.2 | bundle, both CI lanes |
| e2e | a salted message-digest credential round-trips through the admin API and logs in | client e2e against the stand (`make e2e`) |
| Unit (Java) | operational info per id: version, self-test OK, alias-of, limits; the self-test ignores strict operator limits | extension |
| Stand | every id and alias logs in and is re-hashed; rejections stay; `/admin/serverinfo` reports self-test OK per id | `make legacy-hash` (part of `make demo`) |

Red first: the vector tests are written before the verifiers. The stand cases for `php-argon2` and
`symfony-message-digest` fail against the 0.0.1 jar.

## 6. Fitness functions

The fitness functions of ADR 0011 (Compliance):

- vectors, on every build;
- the id-clash test, on every build;
- the re-hash assertion, in `make demo`;
- the jar content check, at each release. A `jar tf` step in the release checklist makes it repeatable.

## 7. Rollout

1. Extension 0.1.0: written and tested; the stand suite runs against a locally built jar. Then a release with a
   checksum, after the owner approves.
2. Client 0.5.0, released after the owner approves.
3. Bundle 0.5.0, released after the owner approves.
4. Stand: download the pinned jar, add the suite cases, move both apps to the new client and bundle, and remove the
   committed jar.

Old credentials keep working throughout, because the old ids are aliases.

## 8. Risks

| Risk | Mitigation |
|---|---|
| Many legacy users logging in at once (after the cut-over) each need argon2 memory (PHP's default is 64 MiB) on Keycloak's heap | Limits; the README sizes the heap. Open question 2 |
| BouncyCastle API differs between 1.78.1 and 1.86 | Build and test on both Keycloak versions; only long-stable classes are used (`Argon2BytesGenerator`, `OpenBSDBCrypt`, `PKCS5S2ParametersGenerator`) |
| BouncyCastle `OpenBSDBCrypt` treats passwords longer than 72 bytes or NUL bytes differently from PHP | The vectors cover both; the verifier cuts or pre-hashes before calling BouncyCastle |
| A future Keycloak adds a built-in id that equals one of ours | The id-clash test; the canonical ids carry the `php-`/`symfony-` prefix |
| Users who never log in keep a weak hash | The migration guide describes an expiry policy (ADR 0011 consequences) |

## 9. Open questions

Assumptions checked in TASK-034 (2026-12-25):
- The hasher map in `security.password_hasher_factory` has the same shape on Symfony 7.4 and 8.2. Per user class
  it holds one of three things:
  - a `Reference` to a custom service;
  - `{class, arguments}` for pbkdf2 (`[hash_algorithm, encode_as_base64, iterations, key_length]`), native, sodium
    and plaintext;
  - the raw configuration for `auto`, message digests (`algorithm: sha512`, …) and `migrate_from`.
- BouncyCastle `OpenBSDBCrypt` 1.78.1 and 1.86 behave the same:
  - they accept `$2a$`, `$2b$` and `$2y$`;
  - they cut passwords to 72 bytes themselves;
  - all PHP and Symfony bcrypt vectors pass once the pre-hash rule is applied;
  - they throw on a malformed string or a cost under 4, and accept `$2x$`;
  - they compute a cost-16 hash in full, so the limit check must come first.
- Keycloak 26.0.5 re-hashes an `md5` credential to `argon2` at the first login, as 26.8.4 does.

Owner decisions:

1. TYPO3 pre-hash: dropped (ADR 0011 rule 4). The owner confirms with the ADR.
2. Cap the number of concurrent argon2 verifications with a semaphore (default: number of CPUs)? Proposal: no, for
   now. The limits bound the cost of a single login; the cap is recorded as a backlog item until a load test shows
   the need.
3. Maven coordinates `io.github.apacheborys:keycloak-legacy-hash`: the owner confirms. They cannot be published to
   Maven Central without a registered namespace, but GitHub Releases does not need one.
