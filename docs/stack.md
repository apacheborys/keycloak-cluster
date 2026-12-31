# The stack: what works together, and the rules operators keep

The project is six PHP packages, two Keycloak extensions and this demo stand. This page says which versions work together, and which rules a
service must follow by itself, because the libraries do not enforce them yet (EPIC-007 item 10). Safeguards in code
come later, one at a time, as the owner decided on 2026-12-25.

## Repositories

| Repository | What it is | Latest release (2026-12-30) |
|---|---|---|
| [keycloak-php-client](https://github.com/apacheborys/keycloak-php-client) | PHP client for the Keycloak Admin API and OIDC: users, roles, user profile, JWT verification, password-hash import, webhook signature verifier, event parser, stored-event feed; PSR-6 or PSR-16 cache | 0.9.0 |
| [keycloak-bridge-core](https://github.com/apacheborys/keycloak-bridge-core) | Framework-free core shared by the bridges: user-entity mapping, profile bootstrap, JWT request authentication, webhook handling, catch-up and reconcile; since 0.2 the bridge configuration and the assembly of its services | 0.3.0 |
| [symfony-keycloak-bundle](https://github.com/apacheborys/symfony-keycloak-bundle) | Symfony bundle on the core: service wiring, JWT authenticator, password-hash export, Keycloak events route, catch-up and reconcile commands | 0.8.0 |
| [laravel-keycloak-bridge](https://github.com/apacheborys/laravel-keycloak-bridge) | Laravel bridge on the core: `keycloak` guard, publishable config, Artisan commands, events route | 0.3.0 |
| [keycloak-psr15-middleware](https://github.com/apacheborys/keycloak-psr15-middleware) | PSR-15 middleware on the core: JWT authentication with the bridges' answers, and the signed events webhook, for any PSR-15 stack | 0.1.3 |
| [yii3-keycloak-bridge](https://github.com/apacheborys/yii3-keycloak-bridge) | Yii3 bridge on the core's assembly and the PSR-15 middleware: `yiisoft/config` params and DI, console commands, events route | 0.2.0 |
| [keycloak-legacy-password-hash-provider-extension](https://github.com/apacheborys/keycloak-legacy-password-hash-provider-extension) | Keycloak extension: verifies imported PHP and Symfony hashes on first login, then Keycloak re-hashes | v0.1.0 |
| [keycloak-event-delivery](https://github.com/apacheborys/keycloak-event-delivery) | Keycloak extension: user and admin events about users go to an outbox and are sent in the background, over `http` (signed webhook), AWS SQS or GCP Pub/Sub; several destinations per realm in the admin console | v0.3.0 (core, aws-sqs and gcp-pubsub jars) |
| keycloak-cluster (this repository) | Demo stand: two Keycloak nodes, Postgres, Nginx, Symfony 7.4 and 8, Laravel 13 and Yii3 apps; the docs of record | — |

None of them is on Packagist yet. Install them from GitHub as each README shows.

## Compatibility

| | Supported | Tested |
|---|---|---|
| PHP (client, core, bundle, Laravel bridge, PSR-15 middleware) | 8.4 or newer | 8.4, 8.5, 8.6 in local CI |
| PHP (Yii3 bridge) | 8.4 and 8.5 | 8.4, 8.5 in local CI (yiisoft/router 4.1 does not support 8.6 yet) |
| Laravel (bridge) | 13 | local CI with Testbench; a Laravel 13 app on the stand |
| Yii3 (bridge) | `yiisoft/config`, `yiisoft/di`, `yiisoft/auth` 3.3, `yiisoft/router` 4.1 | local CI; a `yiisoft/app-api` 1.4 app on the stand |
| Symfony (bundle) | 7.4 and 8 | 7.4 and 8.2 in local CI; Symfony 7.4 and 8 apps on the stand |
| Keycloak (legacy-hash extension) | 26.0 to 26.8 | builds and tests against 26.0.5 and 26.8.4; login checks on the stand with 26.8.4 |
| Keycloak (client, bundle) | 26.x | end-to-end tests and the stand on 26.8.4 only. Older 26.x releases are expected to work but are not tested |
| Keycloak (event-delivery extension) | 26.0 to 26.8 | builds and tests against 26.0.5 and 26.8.4; the stand's event checks on 26.8.4 |
| Catch-up through Keycloak's stored events (client feed, bundle `catch-up`) | 26.8 | 26.8.4. 26.0.5 lacks the API it needs; there only the full reconcile closes gaps (ADR 0015) |
| Java (extensions) | built for Java 17; run in Keycloak's own JVM | JDK 17 build |
| Keycloak FIPS distribution | **not supported** | — |

One line of versions since TASK-082: the bundle 0.8.0, the Laravel bridge 0.3.0 and the Yii3 bridge 0.2.0 need
core 0.3 and client 0.9; the Yii3 bridge also needs the PSR-15 middleware 0.1.3, which accepts core 0.1 to 0.3 and
client 0.8 or 0.9.

Client 0.5.2 or newer is needed for tokens with `acr` "0" (SSO-cookie sessions); 0.6.0 also accepts tokens without
role claims, and 0.7.0 accepts only access tokens. All the stand's apps run client 0.9.0 and core 0.3.0: the
Symfony apps with the bundle 0.8.0, the Laravel app with its bridge 0.3.0, and the Yii3 app with the middleware 0.1.3
and the Yii3 bridge 0.2.0. All of them run with the legacy-hash extension 0.1.0 and keycloak-event-delivery 0.3.0.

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

Run Keycloak 26.0 to 26.8 for the extensions, and 26.8 for the client and the bundle, the version their end-to-end
tests use. Inside that range, run the latest patch: Keycloak up to 26.5.2 is affected by published Keycloak
advisories. The extensions build against 26.0.5 only to prove they still work there. That build baseline is what
the repositories' Dependabot alerts point at; the jars do not contain Keycloak. Before upgrading Keycloak, run the extension's `./mvnw verify -Dkeycloak.version=<new>` and the stand's
`make demo` with `KEYCLOAK_VERSION=<new>`.

### 6. Event handlers accept repeats and any order

keycloak-event-delivery sends each event at least once. Since 0.2.0 it keeps each user's events in the order
they were recorded (0.1.0 did not: a retried event was overtaken by the user's next one). That order holds only
on the webhook, a FIFO queue and Pub/Sub with ordering. A dead event lets the user's next ones pass. Events of
one user in the same millisecond have no order. So write handlers that do not depend on order.
- The bundle drops a repeated event id for `dedupe_ttl` seconds. Two copies that arrive together may both be
  dispatched, so handlers must also be idempotent.
- An event says that a user changed, not to what: payloads carry ids and changed field names, no values. Read the
  user from Keycloak in the handler, and treat "not found" as deleted, as the stand app does
  (`UserCopySynchronizer`). Then repeats and order do no harm.
- Run `keycloak:events:reconcile` now and then: it closes any gap the events left.
- An admin change of a user costs about 1 ms more with delivery on (the outbox row, ADR 0013). Logins record no
  event and cost nothing.

### 7. Give the HTTP client timeouts; an outage refuses unknown keys

The Laravel and Yii3 bridges build their Guzzle client with a 5 s connect timeout and a 10 s total
(`http.connect_timeout`, `http.timeout`). The Symfony bundle uses the app's PSR-18 client and sets none: give it
timeouts, as the stand does (`framework.http_client.default_options`, and a `Psr18Client` over `@http_client`).
A bare `Psr18Client` waits `default_socket_timeout`, 60 s by default.

With every Keycloak node down, a token signed with a cached key is still accepted. A token whose key is not cached
gets 401 `token_validation_failed` after the timeout, in every bridge: the client fails closed when it cannot fetch
a key (TASK-079). Keep the key cache warm (`keycloak:signing-keys:refresh`, ADR 0008) so that an outage refuses
only tokens with new keys.

### 8. Run the catch-up on a schedule, under a shared lock, and alert on its status

Push delivery can miss an event. Since core 0.3 each bridge runs `keycloak:events:catch-up` on a schedule
(every 10 minutes, say) and `keycloak:events:reconcile` daily, from the recipe in its README (TDD-007).
- Give the lock a store that all hosts share once the app runs on more than one: Redis, a database, PostgreSQL
  advisory locks. Symfony 8 turns on `flock` by itself, and `flock` keeps runs apart on one host only.
- Keep `lock_ttl` above the longest run, the reconcile included. One TTL serves both jobs. On a store whose
  locks expire (Redis, Laravel's cache stores) a longer run loses its lock without notice, and the next run
  starts beside it. That does no harm, as handlers are idempotent, but it doubles the load.
- A run killed mid-way keeps an expiring lock until `lock_ttl`, and runs are skipped until then. `flock`, PostgreSQL
  advisory locks and the Yii3 file mutex go with the process.
- Alert on `keycloak:events:status --max-age=30m`: it exits 1 once no run has succeeded within that time. It reads
  only the cache, so it answers while Keycloak is down. A cleared cache also loses the cursor: every run then fails
  until `catch-up --since=…`, and the alert is what shows it.

## Where the decisions live

- Plan and review log: [roadmap](roadmap.md).
- Decisions and designs: [architecture](architecture/README.md). Offline verification and the key cache are in
  ADR 0008. The legacy-hash provider is in ADR 0011 and TDD-003. Webhooks through an outbox are in ADR 0012 to ADR 0015 and TDD-004.
- Delivery: [backlog](backlog/README.md).
