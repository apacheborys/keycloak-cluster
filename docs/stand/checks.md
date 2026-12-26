# Checks and flows

## What `make demo` checks

After bootstrap and the migrations, `make demo` runs three sets of checks:
- the advanced suite (`make suite`);
- the JWT policy checks (`make jwt-policy`);
- the legacy password hash checks (`make legacy-hash`, below). To run the suite alone: `make suite`, or
`docker compose exec symfony sh -lc 'php bin/console doctrine:migrations:migrate --no-interaction && composer run keycloak:advanced-suite'`.

- The suite starts with the bundle's `keycloak:bootstrap`, which ensures the user-profile attributes and JWT claim mappers of every configured user entity (`external-user-id` / `external_user_id` and the custom mapper's).
- It then runs `keycloak:identifier-check` (`keycloak:identifier-attribute:check`), which fails the suite if the identifier attribute:
  - is editable by users or still has a `required` rule;
  - prevents a user without a value from logging in or being updated through the admin API (the realm admin and pre-migration users are such users);
  - lets a user rewrite it through the Account API and be resolved as another local user by `/api/protected/me`.
- The stand declares the identifier `required: false` (`config/packages/keycloak_bridge.yaml`), so bootstrap also repairs a realm that an older client release made required.

## Legacy password hashes (`make legacy-hash`)

`scripts/test-legacy-hash.py` checks the legacy-hash provider in the stand's Keycloak (ADR 0011):

- **The admin console** (Server info → Provider info → password-hashing) lists every id and alias, each with a
  version and `self-test: OK`.
- **For each case in `scripts/legacy-hash-cases.json`**, the script creates a user in the `demo` realm with the
  imported credential and logs in with the password grant. The cases are every positive vector of the extension,
  plus a sample of rejections; the hashes were made by real PHP and Symfony.
  - **A hash that verifies:** Keycloak must have re-hashed it into its own `argon2`, and the user must log in again.
  - **A rejected hash** (wrong password, unknown parameter, over a limit): the answer is `invalid_grant`, and the
    stored credential stays as it was.

The users are named `legacy-hash-check-*` and are deleted afterwards.

## Keycloak functional checks

- Plain password flow:
  - `docker compose exec symfony php bin/console keycloak:create-user-with-plain-password username email@example.com StrongPass123 --first-name=John --last-name=Doe --email-verified`
- Hashed password flow:
  - `docker compose exec symfony php bin/console keycloak:create-user-with-hashed-password username email@example.com StrongPass123 php-argon2 --first-name=John --last-name=Doe --email-verified`
  - Algorithms: the provider ids `php-argon2`, `php-bcrypt`, `symfony-message-digest`, `symfony-pbkdf2`, `md5`.
    The old names `argon` and `bcrypt` are accepted too.
- Full suite with step-by-step output: one user with a plain password, then one per provider id, each built with
  the client's named constructors.
  - `docker compose exec symfony composer run keycloak:functional-suite`
- Password export flow: users move with the hashes the stand's `security.yaml` hashers made, through the bundle's
  `PasswordHashExporter`.
  - The scenarios: `auto`, legacy `sha512` with a salt, legacy `pbkdf2` with a salt, and `migrate_from` before the
    re-hash.
  - A user without a hash is refused with `UnsupportedPasswordHasher`.
  - `docker compose exec symfony composer run keycloak:password-export-flow`

## Advanced Keycloak flows

- Role management flow (create user with initial roles -> reconcile roles -> verify in JWT -> cleanup):
  - `docker compose exec symfony composer run keycloak:role-flow`
- JWT authorization flow (create/login + direct debug verify + protected Symfony authenticator smoke checks + refresh + cleanup):
  - `docker compose exec symfony composer run keycloak:jwt-flow`
- Authenticator failure flow (synthetic verification failures, validates `KeycloakJwtAuthenticator` status/reason mapping without real Keycloak outage injection):
  - `docker compose exec symfony composer run keycloak:authenticator-failure-flow`
- Custom mapper flow (separate user entity mapper + JWT flow + cleanup):
  - `docker compose exec symfony composer run keycloak:mapper-flow`
- Local-id fallback flow (operate with `keycloakId=null`, verify fallback find/update/delete + callsigned JWT identifier):
  - `docker compose exec symfony composer run keycloak:local-id-fallback-flow`
- Run the full all-in-one suite (functional suite + role/jwt/authenticator-failure/mapper/local-id-fallback/password-export flows):
  - `docker compose exec symfony composer run keycloak:advanced-suite`

By default, flows clean up both:
- Keycloak resources (users, and temporary role when created by role flow)
- Symfony fixture data in PostgreSQL (`keycloak_flow_fixture_users`)

To keep data for debugging, pass `--no-cleanup` to a command.

## JWT issuer / audience / requesting-client demo

```bash
docker compose exec symfony composer keycloak:jwt-policy
```

Shows 12 signed-token scenarios as a table: exact issuer trust, string/array
`aud`, multiple allowed values, and why `azp` never replaces `aud`. The default
matrix runs entirely in memory with real RSA verification and no database or
Keycloak mutations. Use `--single` to try your own claim/policy values or
`--token-file=-` to check a real token through stdin.

[Examples and Keycloak audience-mapper setup](../use-cases/08-jwt-issuer-audience-azp.md).

## JWT debug endpoints (Symfony HTTP)

- Direct debug verification endpoints:
  - `POST http://localhost:8000/api/keycloak/verify`
  - Accepts Bearer token in `Authorization` header, or JSON body: `{"token":"..."}`
  - Calls `KeycloakJwtVerificationServiceInterface` directly and can return scrubbed Keycloak diagnostics for typed upstream failures.
  - `GET http://localhost:8000/api/keycloak/me`
  - Requires `Authorization: Bearer <token>`
  - Calls `KeycloakJwtVerificationServiceInterface` directly and returns decoded JWT identity/role data after successful verification.
- Real firewall-protected endpoint:
  - `GET http://localhost:8000/api/protected/me`
  - Requires `Authorization: Bearer <token>`
  - Goes through Symfony Security and `Apacheborys\\SymfonyKeycloakBridgeBundle\\Security\\KeycloakJwtAuthenticator`.
- Use the endpoints for different purposes:
  - `/api/keycloak/verify` and `/api/keycloak/me` are direct debug endpoints that do not go through the Symfony firewall.
  - `/api/protected/me` is the route to use when validating real authenticator success and controlled authenticator failure responses.
- Authenticator failure behavior:
  - `KEYCLOAK_BRIDGE_EXPOSE_INFRASTRUCTURE_FAILURE_STATUS=1` is the default.
  - `1` allows infrastructure and upstream failures to surface as `429`, `502`, or `503`.
  - `0` forces all authentication failures to return `401`, while safe diagnostics still go to logs.
  - Example protected-route failure response:
    ```json
    {
      "message": "Authentication failed.",
      "reason": "keycloak_unavailable"
    }
    ```
- Safe output rules:
  - Clients never receive raw JWTs, `Authorization` headers, `client_secret`, `access_token`, `refresh_token`, passwords, or raw Keycloak response bodies.
  - Debug endpoints may include scrubbed fields such as method, URI, status code, Keycloak error code, and correlation id for troubleshooting.

## Extra mapper env vars

Set these in `.env`:
- `KEYCLOAK_BRIDGE_CALLSIGN`
- `KEYCLOAK_BRIDGE_MAPPER_REALM`
- `KEYCLOAK_BRIDGE_MAPPER_CLIENT_ID`
- `KEYCLOAK_BRIDGE_MAPPER_CLIENT_SECRET`
- `KEYCLOAK_BRIDGE_MAPPER_SCOPE`
- `KEYCLOAK_BRIDGE_MAPPER_ROLE_PREFIX`
- `KEYCLOAK_BRIDGE_MAPPER_ROLE_SUFFIX`

Recommended for custom mapper flow:
- include `roles` in `KEYCLOAK_BRIDGE_MAPPER_SCOPE` (for example: `openid profile email roles`)

Optional JWT/localhost proxy vars for Symfony container:
- `KEYCLOAK_LOCALHOST_PROXY`
- `KEYCLOAK_LOCALHOST_PROXY_PORT`
- `KEYCLOAK_LOCALHOST_PROXY_TARGET`

Keycloak infrastructure failure mapping:
- `KEYCLOAK_BRIDGE_EXPOSE_INFRASTRUCTURE_FAILURE_STATUS`
- Default: `1`
- Set `1` to expose infrastructure and upstream failures as `429` / `502` / `503`.
- Set `0` to force those failures to return `401` while still logging safe diagnostics.

## What the stand shows about the libraries

The stand installs the releases pinned in `symfony/composer.json` and `symfony/composer.lock` (client `^0.5.2`,
bundle `^0.5.2`) from GitHub. Behaviour the flows rely on:

- Typed HTTP exceptions from the client: `KeycloakRateLimitException`, `KeycloakInvalidResponseException`,
  `KeycloakServerException`, `KeycloakTransportException`, `KeycloakAuthenticationException`,
  `KeycloakAuthorizationException`.
- The bundle's `KeycloakJwtAuthenticator` maps failures to safe responses. JWT flows go through it, including tokens
  it rejects. The firewall-protected route returns minimal JSON such as:
  ```json
  {
    "message": "Authentication failed.",
    "reason": "keycloak_unavailable"
  }
  ```
- `keycloak_bridge.security.expose_infrastructure_failure_status` is on in this stand
  (`KEYCLOAK_BRIDGE_EXPOSE_INFRASTRUCTURE_FAILURE_STATUS=1`):
  - `1` keeps `429` / `502` / `503` when an injected acceptance service propagates typed upstream exceptions. The
    default client reports technical failures as `false`, which gives `401`;
  - `0` turns those into `401`; the bundle still logs diagnostics through the configured Symfony logger.
- Neither the authenticator nor the debug endpoints return raw JWTs, `Authorization` headers, `client_secret`,
  `access_token`, `refresh_token`, passwords or raw Keycloak response bodies.
- `KeycloakUserInterface` separates the stable local id (`getId()`) from the persisted Keycloak id
  (`getKeycloakId()`). The local-id fallback flow keeps `keycloakId` `null` on purpose.
- `keycloak_bridge.callsign` is required. Here it namespaces the local id in Keycloak and in JWTs: attribute
  `external-user-id`, claim `external_user_id`.
- `KEYCLOAK_BRIDGE_BASE_URL` (default `http://localhost:8080`) is where the client connects. JWT trust is configured
  separately with `KEYCLOAK_BRIDGE_TOKEN_ISSUER` and `KEYCLOAK_BRIDGE_AUDIENCE`.
- Flow commands validate their input with `symfony/validator` before any Keycloak call, so a failure points at the
  libraries and not at a malformed fixture.
