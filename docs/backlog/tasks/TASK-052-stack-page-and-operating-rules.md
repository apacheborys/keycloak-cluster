# TASK-052. Stack page and operating rules (no code)

| | |
|---|---|
| Status | In review — keycloak-cluster PR (this branch); README links: keycloak-php-client#51, symfony-keycloak-bundle#33, extension#8 |
| Epic | EPIC-007, item 10 |
| Repos | keycloak-cluster (page), client, bundle, extension (one-line links) |
| Size | S |

## What

- **[`docs/stack.md`](../../stack.md):**
  - the repositories, with their latest releases (dated);
  - a compatibility matrix that separates what is supported from what is tested. PHP 8.4 to 8.6. Symfony 7.4
    and 8. Keycloak 26.0 to 26.8 for the extension (tested on 26.0.5 and 26.8.4); 26.8.4 only for the client and
    bundle end-to-end tests. Java 17. FIPS mode not supported.
- **The review's safeguard gaps (2026-12-25, B1, B3, M1, M2, M5) as operating rules:**
  1. TLS for `base_url`. Over plain HTTP the client secret, tokens and exported hashes travel in clear.
  2. A verified JWT stays valid until `exp`, because verification is offline. Keep the access-token lifespan short.
     The client does not wrap token introspection yet.
  3. The extension does not support Keycloak in FIPS mode, which replaces the BouncyCastle the extension uses.
  4. Freeze password changes, Symfony's re-hash on login included, between export and cut-over, or re-export.
     The reverse direction does not sync either.
  5. Stay inside the tested Keycloak range, and how to check an upgrade first.
- **Links:**
  - the stand README and `docs/README.md` link the page;
  - the client, bundle and extension READMEs each get one line linking it, and do not copy its text;
  - the extension README also says that FIPS mode is not supported.
- The safeguards in code (a TLS guard, the coexistence rule) stay deferred, as the owner decided on 2026-12-25.

## Checks

`scripts/ci-local.sh` is green: client on 3 lanes, bundle on 6, extension on 2 (Keycloak 26.0.5 and 26.8.4).

## Review (five roles)

- **Builder:**
  - each rule states what fails, why, and what to do;
  - found and fixed: a draft named a command (`keycloak:password:export`) that does not exist, and the rule now
    names `PasswordHashExporter` and `createUser`.
- **Sweeper:** one page, linked from four places, with no copies. No findings.
- **Grower:** operators find the rules and the matrix in one place. No findings.
- **Maintainer:**
  - where nothing is tested, the page says so;
  - the release column is dated;
  - no findings.
- **Deferred:** the code safeguards (TLS guard, coexistence rule, token introspection).
