# The stack: what works together, and the rules operators keep

The project is three libraries and this demo stand. This page says which versions work together, and which rules a
service must follow by itself, because the libraries do not enforce them yet (EPIC-007 item 10). Safeguards in code
come later, one at a time, as the owner decided on 2026-12-25.

## Repositories

| Repository | What it is | Latest release (2026-12-26) |
|---|---|---|
| [keycloak-php-client](https://github.com/apacheborys/keycloak-php-client) | PHP client for the Keycloak Admin API and OIDC: users, roles, user profile, JWT verification, password-hash import | 0.6.0 |
| [symfony-keycloak-bundle](https://github.com/apacheborys/symfony-keycloak-bundle) | Symfony bundle: service wiring, JWT authenticator, password-hash export | 0.5.3 |
| [keycloak-legacy-password-hash-provider-extension](https://github.com/apacheborys/keycloak-legacy-password-hash-provider-extension) | Keycloak extension: verifies imported PHP and Symfony hashes on first login, then Keycloak re-hashes | v0.1.0 |
| keycloak-cluster (this repository) | Demo stand: two Keycloak nodes, Postgres, Nginx, Symfony 7.4 and 8 apps; the docs of record | — |

None of them is on Packagist yet. Install them from GitHub as each README shows.

## Compatibility

| | Supported | Tested |
|---|---|---|
| PHP (client, bundle) | 8.4 or newer | 8.4, 8.5, 8.6 in local CI |
| Symfony (bundle) | 7.4 and 8 | 7.4 and 8.2 in local CI; Symfony 7.4 and 8 apps on the stand |
| Keycloak (extension) | 26.0 to 26.8 | builds and tests against 26.0.5 and 26.8.4; login checks on the stand with 26.8.4 |
| Keycloak (client, bundle) | 26.x | end-to-end tests and the stand on 26.8.4 only. Older 26.x releases are expected to work but are not tested |
| Java (extension) | built for Java 17; runs in Keycloak's own JVM | JDK 17 build |
| Keycloak FIPS distribution | **not supported** | — |

Bundle 0.5.3 works with client 0.5.2 and 0.6. Client 0.5.2 or newer is needed for tokens with `acr` "0"
(SSO-cookie sessions); 0.6.0 also accepts tokens without role claims. The stand runs client 0.6.0 and bundle 0.5.3.

## Rules the services follow by themselves

### 1. Use TLS for `base_url`

The client and the bundle accept an `http://` Keycloak URL. Over plain HTTP, the client secret, access tokens and,
during migration, exported password hashes cross the network in clear. Use `https://` for every Keycloak that is
not a local throwaway like this stand.

### 2. A verified JWT stays valid until it expires

`verifyJwt()` checks the token offline: signature against the cached signing keys, issuer, audience, expiry. It does
not ask Keycloak whether the session is still alive. A user who is disabled, deleted or logged out keeps a working
access token until its `exp`.
- Keep the realm's access-token lifespan short. Keycloak's default is 5 minutes.
- Where an action must not run on a revoked session, check with Keycloak directly. The client does not yet wrap
  token introspection.

### 3. The extension does not support Keycloak in FIPS mode

The extension uses the BouncyCastle that standard Keycloak ships. A Keycloak in FIPS mode replaces it with
BouncyCastle FIPS, and the extension is neither built nor tested for that. Migrate before switching Keycloak to
FIPS mode, or keep a standard Keycloak until every imported hash has been re-hashed by Keycloak.

### 4. Freeze password changes between export and cut-over

Once a user is created in Keycloak with an imported hash (the bundle's `PasswordHashExporter`, or the client's
`createUser` with a `PasswordDto` hash), Keycloak holds a copy of that hash as it was at that moment.
- A password changed in Symfony afterwards leaves Keycloak with the old one, so the old password still logs in to
  Keycloak. This includes Symfony's own re-hash on login (`PasswordUpgraderInterface`, `migrate_from`).
- The reverse holds too: a password changed in Keycloak does not reach Symfony.

Until the libraries handle this (EPIC-006, coexistence rule), keep the window short and do one of these:
- block password changes and Symfony's upgrade-on-login between export and cut-over; or
- re-export every user whose password changed before you switch logins to Keycloak.

### 5. Stay inside the tested Keycloak range

Run Keycloak 26.0 to 26.8 for the extension, and 26.8 for the client and the bundle, the version their end-to-end
tests use. Before upgrading Keycloak, run the extension's `./mvnw verify -Dkeycloak.version=<new>` and the stand's
`make demo` with `KEYCLOAK_VERSION=<new>`.

## Where the decisions live

- Plan and review log: [roadmap](roadmap.md).
- Decisions and designs: [architecture](architecture/README.md). Offline verification and the key cache are in
  ADR 0008. The legacy-hash provider is in ADR 0011 and TDD-003. Webhooks through an outbox are in ADR 0012.
- Delivery: [backlog](backlog/README.md).
