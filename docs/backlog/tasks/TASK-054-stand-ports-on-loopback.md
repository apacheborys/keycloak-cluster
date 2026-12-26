# TASK-054. Stand ports on loopback only

| | |
|---|---|
| Status | In review — keycloak-cluster PR (this branch) |
| Source | Post-M5 audit, finding A5 (2026-12-26); taken before M6 by the owner |
| Repos | keycloak-cluster |
| Size | XS |

## Why

The stand published Postgres, both Keycloak nodes, Nginx and both apps on every interface, with the well-known
passwords from `.env` (`admin`/`admin`, `keycloak`/`keycloak`). Anyone on the same network could reach them.

## What

- `docker-compose.yml` publishes every port on `${STAND_BIND_ADDRESS:-127.0.0.1}`. Setting `0.0.0.0` opens them
  again; `.env.example` and `docs/stand/running.md` explain this.
- The Symfony containers' localhost proxy now targets `nginx:80` on the compose network, instead of
  `host.docker.internal:8080`.
  - It no longer depends on how the host publishes the port.
  - It works on Linux, where `host.docker.internal` is not defined by default.
  - Nginx forwards the `localhost:8080` Host header, so Keycloak's issuer is unchanged.

## Checks

- The stand image was rebuilt and the stand recreated, with the volumes kept.
- suite, suite-sf8, jwt-policy, legacy-hash, `make lint` and the client e2e (47/47) are green.
- Port 8080 refuses connections on the machine's LAN address and answers on `127.0.0.1`.

## Review (five roles)

- **Builder:** one variable controls the binding, and the default is safe.
- **Sweeper:** `KEYCLOAK_LOCALHOST_PROXY_TARGET` had been listed in `.env.example` but was never passed by
  compose. It is now passed, with the new default.
- **Grower:** a user who needs the stand from another machine has one documented switch.
- **Maintainer:**
  - a local `.env` copied from the old example still sets the proxy target to `host.docker.internal:8080`;
  - that still works on Docker Desktop, and running.md shows the new value;
  - no findings.
