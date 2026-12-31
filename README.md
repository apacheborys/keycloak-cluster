# Keycloak Cluster (PostgreSQL, 2 nodes)

A local stand for migrating Symfony users to Keycloak with
[`keycloak-php-client`](https://github.com/apacheborys/keycloak-php-client) and
[`symfony-keycloak-bundle`](https://github.com/apacheborys/symfony-keycloak-bundle): two Keycloak 26 nodes behind
nginx, PostgreSQL and a Symfony app that runs every integration flow against them.

## Quickstart

Needs Docker with Compose, GNU make, curl and Python 3.

```bash
git clone https://github.com/apacheborys/keycloak-cluster.git && cd keycloak-cluster
make demo   # build, start, bootstrap Keycloak, migrate, run all flows; idempotent
```

- Keycloak admin console: http://localhost:8080 (`admin` / `admin`); users live in the realm `demo`.
  With the event-delivery extension (`make events-up`): realm `demo` → Configure → *Event destinations* (the
  destinations of `make pool`), and Realm settings → *Event delivery* (the realm's tab of 0.2, the Symfony app's).
- Legacy password hash provider: admin console → Server info → Provider info → `password-hashing` shows its
  version and `self-test: OK`.
- Symfony app: http://localhost:8000; its [JWT endpoints](docs/stand/checks.md#jwt-debug-endpoints-symfony-http).
- `make demo-sf8` runs the same flows in a second app on Symfony 8 (http://localhost:8008).
- `make demo-laravel` runs a Laravel 13 app on laravel-keycloak-bridge (http://localhost:8009): bootstrap, password
  export and first login, the same JWT answers and command results as the Symfony app; `make events-flow-laravel`
  adds its events. `keycloak:events:webhook-check` checks an app's webhook route with signed deliveries, and
  `keycloak:events:copies` shows what the events did.
- `make console` opens the stand console at http://localhost:8095 (TDD-008): each change made in Keycloak on its way
  to every app's local copy, live, and the apps' `keycloak:events:*` commands with their output. `make console-check`
  checks it against the running stand. With `make pool` it also shows the author of each change, each destination's
  delivery, and a playground: pick an app, create, update or delete a user such as `anna.kowalska`, and watch every app get the change.
- `make pool` shows one pool of users shared by four apps (TDD-009). Each app writes to Keycloak with a client of
  its own, and gets every change through its own event destination. Create a user from one app, change it from
  another and delete it from a third:
  `docker compose exec laravel php artisan keycloak:pool create anna.kowalska`, then
  `docker compose exec yii3 ./yii keycloak:pool update anna.kowalska`, then
  `docker compose exec symfony8 php bin/console keycloak:pool delete anna.kowalska`. A name is `first.last` (up to 3 digits may follow), and the user's
  e-mail is `first.last@example.com`; update and delete touch only such users. An update gives another last name. Each app's
  `keycloak:events:copies` shows the change, and the admin console's admin events name the app that made it.
  `make pool-check` runs these three steps and checks all four apps.
- `make catch-up-schedule` (and `-laravel`, `-yii3`) runs an app's catch-up in the background, as a scheduler would
  (TDD-007): each change once without push, an overlapping run skipped, and `keycloak:events:status` OK, then STALE
  once the runner stops.
- `make demo-yii3` runs a Yii3 app on yii3-keycloak-bridge (http://localhost:8010) with the same checks, a Keycloak
  outage check, and the command results of the Symfony and Laravel apps; `make events-flow-yii3` adds its events.
- `make lint` checks the stand's shell and Python scripts, the Dockerfile, and that `symfony/` and `symfony8/` share
  the same code.
- `make e2e` runs the client's end-to-end tests against the stand (needs `../keycloak-php-client`).
- `make events-e2e` checks event delivery on both Keycloak nodes (with the pinned event delivery 0.3.0 jars);
  `make events-flow` checks that user changes in Keycloak reach the Symfony app (webhook, catch-up, reconcile, SQS, Pub/Sub), and
  `make events-fitness` runs the fitness functions; see [Extensions](docs/stand/running.md#extensions).
- `make help` lists all targets; `docker compose --profile sf8 --profile laravel --profile yii3 down` stops the stand.

## Documentation

- [The stack](docs/stack.md): which versions work together, and the rules a service keeps by itself (TLS,
  offline JWTs, FIPS, password changes during migration, the Keycloak range).
- [Running the stand](docs/stand/running.md): requirements, bootstrap, Keycloak and PHP versions, ports, the Symfony
  container, extensions, cluster notes, Xdebug.
- [Checks and flows](docs/stand/checks.md): what `make demo` checks, each flow, the JWT policy demo, the debug
  endpoints, environment variables.
- [Permissions the bridge needs](docs/stand/permissions.md): the least-privilege service account.
- [Failover and load runs](docs/stand/operations.md): stopping a node under a monitor, the signing-key load run.
- Use cases with sequence diagrams, from migrating existing users to JWT authorization:
  [docs/use-cases](docs/README.md#documentation-map).
- Project work: [roadmap](docs/roadmap.md), [architecture decisions](docs/architecture/README.md),
  [backlog](docs/backlog/README.md).
