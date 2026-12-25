# Keycloak Cluster (PostgreSQL, 2 nodes)

Local Keycloak 26.x cluster (26.8.4; `KEYCLOAK_VERSION=26.0.5 docker compose up -d` for the oldest supported version) with two nodes, shared PostgreSQL database, and an external directory for extensions.

## Repository purpose
- This repository is intentionally built as a demonstration environment for:
  - `apacheborys/keycloak-php-client`
  - `apacheborys/symfony-keycloak-bundle`
- It provides a reproducible local setup to validate real Keycloak integration flows (user management, role management, JWT auth, custom mapper behavior).

## Compatibility notes for current library versions
- The demo is currently aligned with:
  - `apacheborys/keycloak-php-client: 0.1.0`
  - `apacheborys/symfony-keycloak-bundle: 0.1.1`
- The demo now covers the release line that adds:
  - typed Keycloak HTTP exceptions in `apacheborys/keycloak-php-client`, including `KeycloakRateLimitException`, `KeycloakInvalidResponseException`, `KeycloakServerException`, `KeycloakTransportException`, `KeycloakAuthenticationException`, and `KeycloakAuthorizationException`
  - safe Symfony authenticator failure mapping in `apacheborys/symfony-keycloak-bundle`
- JWT verification flows now exercise the bundle authenticator path directly, including explicit handling when the authenticator rejects a token.
- `keycloak_bridge.security.expose_infrastructure_failure_status` is enabled by default in this test stand via `KEYCLOAK_BRIDGE_EXPOSE_INFRASTRUCTURE_FAILURE_STATUS=1`.
  - `1` preserves `429` / `502` / `503` when an injected acceptance service propagates typed upstream exceptions. The default client reports technical failures as `false`, resulting in `401`.
  - `0` forces those paths to return `401` instead, while the bundle still logs diagnostics through the configured Symfony logger.
- The firewall-protected authenticator route returns minimal safe JSON such as:
  ```json
  {
    "message": "Authentication failed.",
    "reason": "keycloak_unavailable"
  }
  ```
- Neither the authenticator nor the debug endpoints expose raw JWTs, `Authorization` headers, `client_secret`, `access_token`, `refresh_token`, passwords, or raw Keycloak response bodies to HTTP clients.
- `KeycloakUserInterface` now separates:
  - local stable id: `getId()`
  - persisted external Keycloak id: `getKeycloakId()`
- `keycloak_bridge.callsign` is now required. In this repository it namespaces local-id data exposed to Keycloak and JWTs, for example:
  - attribute: `external-user-id`
  - JWT claim: `external_user_id`
- `KEYCLOAK_BRIDGE_BASE_URL` defaults to `http://localhost:8080` for client connections. JWT trust is configured separately through `KEYCLOAK_BRIDGE_TOKEN_ISSUER` and `KEYCLOAK_BRIDGE_AUDIENCE`.
- The demo now includes a dedicated local-id fallback flow where `keycloakId` is intentionally `null` and the libraries must continue working through the local-id attribute fallback.
- Flow commands now validate their input with `symfony/validator` before making Keycloak calls. This keeps integration failures focused on library behavior instead of malformed local fixtures.

## JWT issuer / audience / requesting-client demo

```bash
docker compose exec symfony composer keycloak:jwt-policy
```

Shows 12 signed-token scenarios as a table: exact issuer trust, string/array
`aud`, multiple allowed values, and why `azp` never replaces `aud`. The default
matrix runs entirely in memory with real RSA verification and no database or
Keycloak mutations. Use `--single` to try your own claim/policy values or
`--token-file=-` to check a real token through stdin.

[Examples and Keycloak audience-mapper setup](docs/use-cases/08-jwt-issuer-audience-azp.md).

## Detailed documentation
- Full documentation index: [docs/README.md](docs/README.md)
- Use-case guides with Mermaid sequence diagrams and code examples:
  - [Use Case 1: Migrating Existing Symfony Users to Keycloak](docs/use-cases/01-migrating-existing-users-to-keycloak.md)
  - [Use Case 2: Delegating Authentication and Authorization to Keycloak](docs/use-cases/02-delegating-authentication-to-keycloak.md)
  - [Use Case 3: Local Registration with Keycloak as Source of Truth](docs/use-cases/03-local-registration-with-keycloak-source-of-truth.md)
  - [Use Case 4: JWT Identification for Protected Symfony Resources](docs/use-cases/04-jwt-identification-and-authorization.md)
  - [Use Case 5: Custom User Mapper for Advanced Domain Mapping](docs/use-cases/05-custom-user-mapper.md)
  - [Use Case 6: Role Lifecycle Automation and JWT Role Verification](docs/use-cases/06-role-management-lifecycle.md)
  - [Use Case 7: Operating Without Persisted Keycloak Id](docs/use-cases/07-local-id-fallback-without-persisted-keycloak-id.md)

## How to run
- Requirements: Docker + Docker Compose, GNU make, curl and Python 3 (for `make demo`).
- Copy `.env.example` to `.env` and adjust credentials if needed (`make demo` creates it from the example when it is missing).
- One command, from a fresh clone to a green stand: `make demo` (build and start, wait for both Keycloak nodes and
  nginx, bootstrap, migrate, advanced suite, JWT policy checks). It is idempotent; run it again at any time.
  `make help` lists all targets.
- Start only: `docker compose up -d` (or `make up`).
- PHP version of the `symfony` container: `SYMFONY_PHP_VERSION` (8.4 by default; 8.5 and 8.6 work), e.g. `SYMFONY_PHP_VERSION=8.6 docker compose up -d --build symfony`. On 8.6 Xdebug is a pre-release (3.6 alpha): no stable Xdebug supports 8.6 yet.
- Prepare Keycloak once per fresh database (idempotent): `./scripts/bootstrap-keycloak.sh`
  - creates the realm `demo` (`KEYCLOAK_BRIDGE_CLIENT_REALM`) if it is missing and sets `sslRequired=none` there and in `master`;
  - creates the confidential client from `KEYCLOAK_BRIDGE_CLIENT_ID` / `KEYCLOAK_BRIDGE_CLIENT_SECRET` (service account + direct access grants) in that realm;
  - gives its service account exactly the `realm-management` roles the bridge needs (see [Permissions the bridge needs](#permissions-the-bridge-needs)), never `admin` or `realm-admin`. It fails if one of them remains. On a stand bootstrapped before ADR 0009 it removes `admin` from the old service account in `master` and keeps the old client.
  - on an existing client it resets only the secret, `enabled` and the service account; flows (standard flow, direct access grants) set by hand are kept.
- Client e2e against the running stand: `make e2e` (`./scripts/e2e-local.sh`). It installs a copy of the client's working tree in a container, so the checkout's `vendor/` and lock file are not used.
- Library CI locally (instead of GitHub Actions): `make test` (both libraries) or `make test REPO=keycloak-php-client`; directly: `./scripts/ci-local.sh ../keycloak-php-client` or `../symfony-keycloak-bundle` runs the library's `ci.yml` steps on PHP 8.4, 8.5 and 8.6 in Docker (`PHP_VERSIONS="8.6"` to pick versions). It checks the working tree, including uncommitted files, without touching the host `vendor/`.
- Stop: `docker compose down`.
- What the advanced suite checks (`make suite`, or after the bootstrap script):
  - `docker compose exec symfony sh -lc 'php bin/console doctrine:migrations:migrate --no-interaction && composer run keycloak:advanced-suite'`
  - the suite starts with the bundle's `keycloak:bootstrap`, which ensures the user-profile attributes and JWT claim mappers of every configured user entity (`external-user-id` / `external_user_id` and the custom mapper's).
  - it then runs `keycloak:identifier-check` (`keycloak:identifier-attribute:check`), which fails the suite if the identifier attribute:
    - is editable by users or still has a `required` rule;
    - prevents a user without a value from logging in or being updated through the admin API (the realm admin and pre-migration users are such users);
    - lets a user rewrite it through the Account API and be resolved as another local user by `/api/protected/me`.
  - The stand declares the identifier `required: false` (`config/packages/keycloak_bridge.yaml`), so bootstrap also repairs a realm that an older client release made required.

## Access
- Admin: `admin` / `admin` (set via `KC_BOOTSTRAP_ADMIN_*` in `.env`).
- Nginx load balancer: http://localhost:8080 (routes to both nodes)
- Direct access (if needed): http://localhost:8081, http://localhost:8082
- Symfony app: http://localhost:8000
- PostgreSQL (external): `localhost:5433` (maps to container port `5432`)
- Local SQL client examples:
  - Keycloak DB: `postgresql://keycloak:keycloak@localhost:5433/keycloak`
  - Symfony DB: `postgresql://symfony:symfony@localhost:5433/symfony`

## Observe failover when a Keycloak node is stopped

Start the full stack and wait until both Keycloak nodes are healthy:

```bash
docker compose up -d
docker compose ps
./scripts/watch-keycloak-cluster.sh
```

While the monitor runs, stop either `keycloak-1` or `keycloak-2` in Docker Desktop.
You can also use a second terminal:

```bash
docker compose stop keycloak-1
# Observe node1=DOWN, node2=UP, Nginx=OK in the monitor.
docker compose start keycloak-1
```

Repeat with `keycloak-2` after the first node has recovered. Keep Nginx and
PostgreSQL running. The monitor never stops or starts containers itself.
`UP`/`DOWN` means direct HTTP reachability, not Docker container status.
Each `Nginx=OK` requires HTTP 200 from both OIDC discovery and JWKS through
`localhost:8080`. Failures, curl exit codes (`rc`) and request times are shown
without client retries. Press Ctrl+C for totals, including checks observed
with exactly one responding node. Single-node success demonstrates HTTP
failover; it does not verify login, refresh tokens or session replication.

For a finite run: `CHECKS=5 ./scripts/watch-keycloak-cluster.sh`.
Use `--help` for URL, realm, interval and timeout settings. The script requires
Bash and curl; it reads no credentials and changes no application data.
It exits with code 1 if any load balancer check failed during the run.

## Signing-key load run

`./scripts/load-run-signing-keys.sh [--warm] [workers] [duration]` checks the signing-key cache of
client/bundle 0.3 under concurrency (ADR 0008 Addendum 1). Parallel PHP processes verify real tokens for
`duration` seconds (default 8 workers, 300 s). They use the `loadrun` environment: TTL 60 s, refresh interval
5 s, an empty pool at the start. With `--warm` the pool is filled first, as the cache warmer does on deploy.
The script then counts JWKS and discovery requests in the nginx log. It reports the fetches at the start,
the scheduled refreshes against a budget, and duplicate refreshes. It exits 1 if a valid token was not
accepted, if there were more refreshes than the budget, or if a later refresh was duplicated. Do not run the
cluster monitor at the same time.

## Extensions
- Place your JARs/extension folders into `extensions/` (mounted to `/opt/keycloak/providers` on both nodes).
- After changing `extensions/`: `docker compose restart keycloak-1 keycloak-2`.

## Cluster notes
- Cache stack `tcp` with TCPPING discovery: nodes communicate directly over the Docker network.
- Starting with plain `start`; hostname strict modes are disabled for local convenience. Hostname is set via `KC_HOSTNAME_URL` / `KC_HOSTNAME_ADMIN_URL` for the reverse proxy on :8080.
- Nginx uses `least_conn` balancing.
- Nginx waits until both Keycloak nodes open port 8080 (simple `nc` wait) to avoid early 502s.
- If you see “HTTPS required” from Keycloak when using HTTP, set Realm Settings → Require SSL to `none` (or run `kcadm.sh update realms/demo -s sslRequired=none` inside a Keycloak container; bootstrap does it for `master` and the demo realm).

## Symfony service
- Image built from `symfony.Dockerfile` (PHP 8.4 CLI with Composer, Symfony CLI, pdo_pgsql).
- Code lives in `./symfony` (mounted into the container).
- Database for Symfony uses the same Postgres server but a separate DB (`POSTGRES_DB_SYM`), created on first init via `postgres-init/02-symfony-db.sh`.
- Auto-bootstrap on container start:
  - If `composer.json` is missing in `./symfony`, a Symfony skeleton is created.
  - If `vendor/` is missing, `composer install` runs.
  - A local proxy `127.0.0.1:8080 -> host.docker.internal:8080` can be started (controlled by `KEYCLOAK_LOCALHOST_PROXY*` env vars) so JWT verification works when Keycloak publishes `localhost:8080` in OIDC metadata.
  - PHP built-in server starts in foreground on `0.0.0.0:8000` with docroot `public/`.
- Doctrine:
  - Fixture storage now uses ORM (`Entity + Repository`) with migrations.
  - Run once on fresh install (or after dependency updates): `docker compose exec symfony php bin/console doctrine:migrations:migrate --no-interaction`
- Local bundle development:
  - The default Composer lock installs approved library releases from GitHub, independently of local unpublished library changes.
  - `BUNDLE_PATH` / `CLIENT_PATH` still mount sibling checkouts at `/app/symfony-keycloak-bundle` and `/app/keycloak-php-client`.
  - To work against these checkouts, explicitly add path repositories to the application's Composer configuration and assign accurate versions in each repository's `options.versions`. Restore the committed Composer configuration/lock to return to the reproducible demo.

## Non-obvious implementation details
- Why `socat` is installed in `symfony.Dockerfile`:
  - Keycloak metadata may publish `issuer` / `jwks_uri` as `http://localhost:8080/...`.
  - Inside a container, `localhost` points to the container itself, not your host.
  - `symfony-entrypoint.sh` starts a local TCP proxy `127.0.0.1:8080 -> host.docker.internal:8080` (controlled by `KEYCLOAK_LOCALHOST_PROXY*`) so JWT verification works consistently.
  - To disable it, set `KEYCLOAK_LOCALHOST_PROXY=0`.
- Why Nginx startup uses `nc` wait:
  - Keycloak nodes take time to bootstrap on first run.
  - Waiting for both node ports reduces initial `502 Bad Gateway` responses.
- Why Keycloak clustering uses `TCPPING`:
  - This local setup prefers explicit static node discovery (`keycloak-1`, `keycloak-2`) on the Docker network.
  - It avoids external discovery dependencies and is deterministic for local development.
- Why `postgres-init/02-symfony-db.sh` might not run again:
  - Docker entrypoint init scripts run only when the Postgres volume is initialized for the first time.
  - If you already have an existing volume, new DB/user env changes are not re-applied automatically.
  - In that case either recreate the volume (`docker compose down -v`) or create DB/user manually.
- Why Xdebug is off by default:
  - Flow commands are integration checks and should run fast and without noise.
  - Xdebug stays installed; it only connects to your IDE when you turn it on (see below).

## Xdebug (VS Code)
- Xdebug is installed but off. Turn it on for the stand with
  `XDEBUG_MODE=debug,develop docker compose up -d symfony`; plain `docker compose up -d symfony` turns it off again.
  For one command: `docker compose exec -e XDEBUG_MODE=debug symfony php bin/console …`.
- Rebuild and restart the Symfony container after changes:
  - `docker compose build symfony`
  - `docker compose up -d symfony`
- Xdebug listens on port `9003` and connects back to your host (uses `host.docker.internal`).
- Example VS Code launch config:
  ```json
  {
    "version": "0.2.0",
    "configurations": [
      {
        "name": "Listen for Xdebug",
        "type": "php",
        "request": "launch",
        "port": 9003,
        "pathMappings": {
          "/app": "${workspaceFolder}/symfony"
        }
      }
    ]
  }
  ```

## Keycloak functional checks
- Plain password flow:
  - `docker compose exec symfony php bin/console keycloak:create-user-with-plain-password username email@example.com StrongPass123 --first-name=John --last-name=Doe --email-verified`
- Hashed password flow:
  - `docker compose exec symfony php bin/console keycloak:create-user-with-hashed-password username email@example.com StrongPass123 argon --first-name=John --last-name=Doe --email-verified`
  - Supported algorithms: `argon`, `bcrypt`, `md5`.
- Full suite (plain + all hashed algorithms) with step-by-step output:
  - `docker compose exec symfony composer run keycloak:functional-suite`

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
- Run the full all-in-one suite (functional suite + role/jwt/authenticator-failure/mapper/local-id-fallback flows):
  - `docker compose exec symfony composer run keycloak:advanced-suite`
- Fresh install one-liner:
  - `docker compose exec symfony sh -lc 'php bin/console doctrine:migrations:migrate --no-interaction && composer run keycloak:advanced-suite'`

By default, flows clean up both:
- Keycloak resources (users, and temporary role when created by role flow)
- Symfony fixture data in PostgreSQL (`keycloak_flow_fixture_users`)

To keep data for debugging, pass `--no-cleanup` to a command.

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

## Permissions the bridge needs

Users, the bridge's client and the trusted issuer live in the `demo` realm, never in `master` (ADR 0009). The
client's service account holds only these roles of the realm's `realm-management` client:

| Role | Needed for |
|---|---|
| `manage-users` | users and their realm roles |
| `manage-clients` | client scopes and protocol mappers (the identifier claim) |
| `manage-realm` | user profile, realm roles, the realm's default client scopes |

Each `manage-*` role includes the matching view and query rights. Nothing else is needed: neither `admin`
nor `realm-admin`, and no role in `master`. TASK-025 checked the list by removing one role at a time on a
fresh realm. Use the same list for your own client.

On Keycloak 26.8 and later the client also needs the built-in client scope `kc-admin-api` as a default scope: it
puts the Admin API's audience into the token, and without it every Admin API call gets 401. Bootstrap adds it when
the realm has that scope.
