# TASK-045. PHP libraries: dependency hygiene

| | |
|---|---|
| Status | Done 2026-12-26 — keycloak-php-client#47, symfony-keycloak-bundle#30 and keycloak-cluster#44 merged |
| Epic | EPIC-007, item 6 |
| Repos | keycloak-php-client, symfony-keycloak-bundle, keycloak-cluster (`scripts/ci-local.sh`, stand apps) |
| Size | S |

## What

- **`composer deps:check`** in both libraries. It is part of `composer check` and has its own CI step. It runs:
  - `composer validate --strict --no-check-lock` (the libraries commit no lock file);
  - `composer normalize --dry-run` (ergebnis/composer-normalize, on `composer.json` only);
  - `composer audit` (clean in both);
  - shipmonk/composer-dependency-analyser: unused, shadow and dev-only dependencies.
- **`scripts/ci-local.sh`** runs `deps:check` on the `composer.json` as committed, before the `no-api` edit it makes
  for its own installs.

## Found

- **Client:**
  - `php-http/discovery` was required but never used. It is removed, with its plugin permission.
  - `ext-openssl` (JWT signatures) and `ext-ctype` (hash checks) were used but not declared. Both are declared now.
  - `extra.symfony.bundle-class` and `suggest` pointed at `KeycloakPhpClientBundle`, which no longer exists (left
    from an early skeleton). Symfony Flex would try to register it. Both are removed.
- **Bundle:**
  - `psr/http-client`, `psr/http-factory`, `ramsey/uuid`, `symfony/cache` and `symfony/password-hasher` were used
    but only arrived through other packages. They are declared now.
  - `psr/http-message` and `symfony/filesystem` are used by tests only, so they are dev requirements.
  - `composer-dependency-analyser.php` keeps two reasoned ignores:
    - FrameworkBundle is wired by service id, which no class reference shows;
    - the dependency-injection configurator functions are loaded with their file, not autoloaded.
- **Stand:** both Symfony apps got `php-http/discovery` only through the client, yet their
  `config/packages/http_discovery.yaml` uses `Http\Discovery\Psr17Factory`. They now require it themselves. The
  lock file changed only its hash.

## Checks

- `scripts/ci-local.sh`: the client is green on PHP 8.4, 8.5 and 8.6; the bundle is green on 6 lanes.
- Client e2e against the stand: 47/47.

## Review (five roles)

- **Builder:**
  - one script in `check`, CI and ci-local;
  - lock-file normalisation is off, because there is no lock file;
  - no findings.
- **Sweeper:**
  - an unused dependency and stale Flex metadata are gone;
  - no findings.
- **Grower:**
  - a missing `ext-openssl` now fails at install time, not at the first token check;
  - no findings.
- **Maintainer:**
  - dropping `php-http/discovery` breaks applications that relied on getting it through the client. The stand was
    one of them and is fixed here. The CHANGELOG says so, and the next client release should be 0.6.0, not a
    patch;
  - `composer audit` is clean.
- **Deferred:** widen the bundle's `apacheborys/keycloak-php-client: ^0.5` constraint when client 0.6.0 is released.
