# Running the stand

## How to run

- Requirements: Docker + Docker Compose, GNU make, curl and Python 3.9 or newer (for `make demo`).
- Copy `.env.example` to `.env` and adjust credentials if needed (`make demo` creates it from the example when it is missing).
- One command, from a fresh clone to a green stand: `make demo` (build and start, wait for both Keycloak nodes and
  nginx, bootstrap, migrate, advanced suite, JWT policy checks). It is idempotent; run it again at any time.
  `make help` lists all targets.
- Start only: `docker compose up -d` (or `make up`).
- Keycloak version: 26.8.4 by default. `KEYCLOAK_VERSION=26.0.5` starts the oldest supported version; it needs empty
  volumes, because Keycloak does not migrate a database back.
- PHP version of the `symfony` container: `SYMFONY_PHP_VERSION` (8.4 by default; 8.5 and 8.6 work), e.g. `SYMFONY_PHP_VERSION=8.6 docker compose up -d --build symfony`. On 8.6 Xdebug is a pre-release (3.6 alpha): no stable Xdebug supports 8.6 yet.
- Prepare Keycloak once per fresh database (idempotent): `./scripts/bootstrap-keycloak.sh`
  - creates the realm `demo` (`KEYCLOAK_BRIDGE_CLIENT_REALM`) if it is missing and sets `sslRequired=none` there and in `master`;
  - creates the confidential client from `KEYCLOAK_BRIDGE_CLIENT_ID` / `KEYCLOAK_BRIDGE_CLIENT_SECRET` (service account + direct access grants) in that realm;
  - gives its service account exactly the `realm-management` roles the bridge needs (see [Permissions the bridge needs](permissions.md)), never `admin` or `realm-admin`. It fails if one of them remains. On a stand bootstrapped before ADR 0009 it removes `admin` from the old service account in `master` and keeps the old client.
  - on an existing client it resets only the secret, `enabled` and the service account; flows (standard flow, direct access grants) set by hand are kept.
  - then makes the same client for each app (`scripts/bootstrap-app-clients.sh`): `backend-symfony`, `backend-symfony8`, `backend-laravel` and `backend-yii3`, from `KEYCLOAK_<APP>_CLIENT_ID` / `_SECRET`. Each app writes to Keycloak with its own client, so Keycloak's admin events name the app that made a change (TDD-009). `backend` stays for the mapper flows, the client e2e and the Python checks.
- Client e2e against the running stand: `make e2e` (`./scripts/e2e-local.sh`). It installs a copy of the client's working tree in a container, so the checkout's `vendor/` and lock file are not used.
- Library CI locally (instead of GitHub Actions): `make test` (both libraries) or `make test REPO=keycloak-php-client`; directly: `./scripts/ci-local.sh ../keycloak-php-client` or `../symfony-keycloak-bundle` runs the library's `ci.yml` steps in Docker on PHP 8.4, 8.5 and 8.6 (`PHP_VERSIONS="8.6"` to pick) and, for the bundle, on Symfony 7.4 and 8.2 (`SYMFONY_VERSIONS="8.2"` to pick). It checks the working tree, including uncommitted files, without touching the host `vendor/`.
- Stop: `docker compose --profile sf8 down` (with the profile, so the Symfony 8 app stops too).
- What `make demo` runs and checks: see [Checks and flows](checks.md#what-make-demo-checks).

## Access

- Admin: `admin` / `admin` (set via `KC_BOOTSTRAP_ADMIN_*` in `.env`).
- Every port below is published on `127.0.0.1` only, because the passwords are well known. To reach the stand from
  another machine, set `STAND_BIND_ADDRESS=0.0.0.0`, and change the passwords first.
- Nginx load balancer: http://localhost:8080 (routes to both nodes)
- Direct access (if needed): http://localhost:8081, http://localhost:8082
- Symfony app: http://localhost:8000
- PostgreSQL (external): `localhost:5433` (maps to container port `5432`)
- Local SQL client examples:
  - Keycloak DB: `postgresql://keycloak:keycloak@localhost:5433/keycloak`
  - Symfony DB: `postgresql://symfony:symfony@localhost:5433/symfony`

## Symfony 8 app

- `./symfony8` is the same demo on Symfony 8.2: started as a copy of `./symfony`, from now on its own code (ADR 0010).
- `make demo-sf8` brings up the stand if needed, then the `symfony8` service (compose profile `sf8`), creates its
  database `symfony8`, runs its migrations and its advanced suite. `make up-sf8` and `make suite-sf8` do the parts.
- http://localhost:8008 (`SYMFONY8_PORT` to change it); the endpoints and console commands are those of the 7.4
  app, e.g. `docker compose exec symfony8 composer run keycloak:jwt-flow`.
- Plain `docker compose up -d` and `make demo` leave it out; stop it with `docker compose --profile sf8 down` or
  `docker compose stop symfony8`.
- A change to a flow is made in both apps, unless a Symfony line needs it to differ.

## Symfony service

- Image built from `symfony.Dockerfile` (PHP 8.4 CLI with Composer from its official image, pdo_pgsql, Xdebug off).
- Code lives in `./symfony` (mounted into the container).
- Database for Symfony uses the same Postgres server but a separate DB (`POSTGRES_DB_SYM`), created on first init via `postgres-init/02-symfony-db.sh`.
- Auto-bootstrap on container start:
  - If `composer.json` is missing in `./symfony`, a Symfony skeleton is created.
  - If `vendor/` is missing, `composer install` runs.
  - A local proxy `127.0.0.1:8080 -> nginx:80` can be started (controlled by `KEYCLOAK_LOCALHOST_PROXY*` env vars) so JWT verification works when Keycloak publishes `localhost:8080` in OIDC metadata.
  - PHP built-in server starts in foreground on `0.0.0.0:8000` with docroot `public/`.
- Doctrine:
  - Fixture storage now uses ORM (`Entity + Repository`) with migrations.
  - Run once on fresh install (or after dependency updates): `docker compose exec symfony php bin/console doctrine:migrations:migrate --no-interaction`
- Local bundle development:
  - The default Composer lock installs approved library releases from GitHub, independently of local unpublished library changes.
  - `BUNDLE_PATH` / `CLIENT_PATH` still mount sibling checkouts at `/app/symfony-keycloak-bundle` and `/app/keycloak-php-client`.
  - To work against these checkouts, explicitly add path repositories to the application's Composer configuration and assign accurate versions in each repository's `options.versions`. Restore the committed Composer configuration/lock to return to the reproducible demo.

## Extensions

- `extensions/` is mounted to `/opt/keycloak/providers` on both nodes. After changing it, run
  `docker compose restart keycloak-1 keycloak-2`.
- The legacy password hash provider is not committed. `make up` (and so `make demo`) runs `make extension`. That
  downloads the pinned release `EXTENSION_VERSION` and checks it against `EXTENSION_SHA256`; both are set in the
  Makefile.
- `make extension-local` builds the provider from the sibling checkout `EXTENSION_SRC` instead, installs it and
  restarts Keycloak. It leaves `extensions/.local-build` behind, so that `make extension` keeps the local jar; delete
  the file to return to the release.
- To see that the provider is installed and working, open the admin console and go to
  **Server info → Provider info → password-hashing → Show more**. Each of its ids shows a version, `self-test: OK`
  and its limits.
- **Event delivery** (TDD-004):
  - `make events-extension` downloads the pinned release `EVENTS_VERSION` (0.2.0) into
    `extensions/keycloak-event-delivery.jar`, `…-aws-sqs.jar` and `…-gcp-pubsub.jar`, and checks each jar against
    its checksum in the Makefile (`EVENTS_SHA256`, `EVENTS_SQS_SHA256`, `EVENTS_PUBSUB_SHA256`);
  - `make events-extension-local` builds the three jars from the checkout `EVENTS_SRC` (default
    `../keycloak-event-delivery`) instead. It leaves `extensions/.events-local-build` behind, so that
    `make events-extension` keeps the local jars; delete the file to return to the release;
  - `make events-up` starts the stand with `docker-compose.events.yml` layered on: the stand receiver
    `events-receiver` (port 8090; with TLS on 8443 and 8444), the `http` operator policy that lets Keycloak reach
    it, ElasticMQ for the `aws-sqs` transport (queues `keycloak-events.fifo` and `keycloak-events`), the Pub/Sub
    emulator for `gcp-pubsub` (port 8085 on loopback; topics live in memory; the image is about 1 GB), a stand CA in
    Keycloak's `truststore-paths`, and a short lease. `scripts/events-tls.sh` writes the CA and the receiver's
    certificates into `events-tls/` first (not committed; stand only);
  - `make events-e2e` then runs `scripts/test-events.py` in its own realm, `events-e2e`.
  - `make events-bootstrap` sets up the demo realm (TASK-063): it stores user and admin events for 7 days, gets
    the reader client `events-reader` (only `view-events`) for the catch-up, and delivers over `http` to the
    Symfony app's route `http://symfony:8000/keycloak/events`. `scripts/bootstrap-events.py --delivery off`
    turns delivery off; `--transport aws-sqs` delivers to the ElasticMQ queue instead, which
    `bin/console keycloak:events:consume-sqs` reads (`--stop-when-empty` to stop when it is drained), and
    `--transport gcp-pubsub` publishes to the emulator's topic with ordering (the script creates the topic and
    subscription), which `bin/console keycloak:events:consume-pubsub` pulls.
  - `make events-flow` runs `bin/console keycloak:events:flow` five times: by webhook, then with delivery off
    by `keycloak:events:catch-up` and by `keycloak:events:reconcile`, then through SQS (`--via=sqs`) and
    Pub/Sub (`--via=pubsub`), and
    switches delivery back to the webhook. Each time a user changes in Keycloak
    (profile, email, role, password, delete) and the app's local copy (`keycloak_user_copies`) must follow, with
    each event received once (`keycloak_received_events`).
  - `make events-fitness` runs the fitness functions of TDD-004 §6 in the realm `events-fitness`: login and
    admin-change latency with the receiver down or slow, a restart of both nodes (it stops and starts them),
    the payload check, and the 100 000-row bound. It takes a few minutes. `FITNESS_LOGINS`, `FITNESS_UPDATES` and `FITNESS_SLACK_MS` change the sample.
  - `make events-vectors-check` checks that the client's copies of the extension's signature and mapping
    vectors (`../keycloak-php-client/tests/Fixtures/events/`) match `docs/` of the release tag `v$EVENTS_VERSION`.
  - `make pool` (TDD-009, TASK-089) starts the four apps and makes each a destination of the demo realm: the
    Symfony app stays on the realm's tab of 0.2 (the destination `default`), and `scripts/bootstrap-destinations.py`
    adds the destinations `symfony8`, `laravel` and `yii3` (`--off` disables them). Each app writes with its own
    client (`backend-symfony`, `backend-symfony8`, `backend-laravel`, `backend-yii3`, made by
    `scripts/bootstrap-app-clients.sh` in `make bootstrap`), so each admin event names its app.
    `keycloak:pool create|update|delete first.last` in any app changes a user of the pool; `make pool-check` runs a
    create, an update and a delete from three apps and checks all four copies. `scripts/test-events-flow.py`
    disables the three destinations while it runs and turns them back on afterwards.
  - In the admin console, realm `demo` → Configure → *Event destinations* lists the destinations (Keycloak runs with
    the feature `declarative-ui` for it), and Realm settings → *Event delivery* is the tab of 0.2.
  A plain `make up` recreates Keycloak without that overlay. Delete the jar to run the stand without the
  extension.

## Cluster notes

- Cache stack `tcp` with TCPPING discovery: nodes communicate directly over the Docker network.
- Starting with plain `start`; hostname strict modes are disabled for local convenience. Hostname is set via `KC_HOSTNAME_URL` / `KC_HOSTNAME_ADMIN_URL` for the reverse proxy on :8080.
- Nginx uses `least_conn` balancing.
- Nginx waits until both Keycloak nodes open port 8080 (simple `nc` wait) to avoid early 502s.
- If you see “HTTPS required” from Keycloak when using HTTP, set Realm Settings → Require SSL to `none` (or run `kcadm.sh update realms/demo -s sslRequired=none` inside a Keycloak container; bootstrap does it for `master` and the demo realm).

## Non-obvious implementation details

- Why `socat` is installed in `symfony.Dockerfile`:
  - Keycloak metadata may publish `issuer` / `jwks_uri` as `http://localhost:8080/...`.
  - Inside a container, `localhost` points to the container itself, not your host.
  - `symfony-entrypoint.sh` starts a local TCP proxy `127.0.0.1:8080 -> nginx:80` (controlled by `KEYCLOAK_LOCALHOST_PROXY*`) so JWT verification works consistently.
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
