# TASK-044. PHP libraries: mutation testing of the security-critical code

| | |
|---|---|
| Status | In review — keycloak-php-client#45, symfony-keycloak-bundle#29 |
| Epic | EPIC-007, item 5 |
| Repos | keycloak-php-client, symfony-keycloak-bundle, keycloak-cluster (`scripts/ci-local.sh`) |
| Size | M |

## What

- **Infection** 0.35 in both libraries. `composer test:mutation` mutates only the code that guards security and
  correctness, and the file list lives in that script. `infection.json5` holds the floor (`minMsi`,
  `minCoveredMsi`). Raise the floor when the score rises; never lower it to pass.
  - Client (8 files): `KeycloakJwtVerificationService`, `RsaPublicKeyPem`, `KeycloakService` (acceptance),
    `JsonWebToken`, `JwtPayload`, `SigningKeyCache`, `PasswordDto`, `KeycloakUserManagementService`.
  - Bundle (5 files): `PasswordHashExporter`, `KeycloakJwtAuthenticator`, `KeycloakJwtUser`, `LocalEntityMapper`,
    `CallsignValuePrefixer`.
- **Score, before → after** (covered-code MSI):

  | Library | Mutants | Before | After | Floor |
  |---|---|---|---|---|
  | Client | 709 | 77 % | 96 % | 95 % |
  | Bundle | 323 | 74 % | 93 % | 92 % |

- **CI:** one step, "Mutation testing of the critical code (once)". It runs on the same lane as the coverage floor.
  `ci-local.sh` runs it on the first lane only (`RUN_MUTATION`), as ci.yml does. It takes about 2.5 minutes for the
  client and 1 minute for the bundle.

## Found on the way

- **Bug: `acr` "0" was rejected.** Keycloak issues "0" for a session re-used through the SSO cookie. `JwtPayload`
  asserted `notEmpty()`, and PHP counts "0" as empty, so `verifyJwt()` returned false for such users. Fixed in the
  client, with a test. The e2e suite did not catch it because it logs in with a password grant (`acr` "1").
- **Diagnostics:** a rejected payload now names its claim. The claim is the exception's property path, and a
  missing claim gets "The required claim "exp" is missing.". `JsonWebToken` says what is wrong with a malformed
  token.
- **Dead code that tests could never reach, removed:**
  - `openssl_pkey_get_public` before `openssl_verify` (a bad key already gives -1);
  - a refresh-ahead guard that the probability already covered;
  - a claim-name loop that ran twice;
  - a loop over the token parts that `explode` makes pointless;
  - the exporter's `custom` and `plaintext` checks (`fits()` already filters them);
  - the authenticator's request-attribute cache and its catch list (every listed exception is a `KeycloakException`).
- **Tests that were too loose:**
  - credential vectors used `assertEquals`, so 5000 and "5000" counted as equal. The extension reads
    `additionalParameters` as lists of strings, so they are now compared strictly;
  - malformed-input tests now check the message.
- **Guards now covered by tests:**
  - a mapper that disagrees with itself (another realm, local user or Keycloak user) never reaches a Keycloak write;
  - migrated passwords are set with `temporary: false`;
  - the e-mail lookup is `exact`;
  - the exporter follows Symfony's own hasher defaults and nested `migrate_from`.
- **Remaining survivors** are equivalent mutants (a map's `true` values, casts of values that are already typed,
  constants nobody reads), debug logs written just before an exception, or the authenticator's role
  normalisation, which `KeycloakJwtUser` repeats. The duplicate role checks and the debug-then-throw logs belong to
  item 9.

## Checks

- `scripts/ci-local.sh`:
  - client is green on PHP 8.4, 8.5 and 8.6 (coverage 87.49 %, mutation 96 %);
  - bundle is green on 6 lanes (coverage 86.91 %, mutation 93 %).
- Client e2e against the stand: 47/47.

## Review (five roles)

- **Builder:**
  - the `acr` fix and the claim-naming errors are tested;
  - the verifier's new clock is optional and comes last;
  - exception classes did not change, the messages did (CHANGELOG).
- **Sweeper:** only unreachable code was removed. Each removal states why it was unreachable; `RsaPublicKeyPem` is
  extracted code, not new code.
- **Grower:**
  - operators see which claim failed;
  - users re-authenticated through the SSO cookie are no longer refused once a client release carries the fix.
- **Maintainer:**
  - mutation runs once per CI run;
  - `infection/extension-installer` is not allowed to run as a plugin;
  - dev dependency only;
  - removing the bundle's undocumented `_keycloak_bridge.jwt.*` request attributes is in its CHANGELOG.
- **Deferred:**
  - the client patch release with the `acr` fix (owner's call);
  - role normalisation duplication and debug-then-throw logs (item 9).
