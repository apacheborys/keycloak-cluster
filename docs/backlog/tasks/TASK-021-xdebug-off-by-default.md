# TASK-021. Xdebug off by default

| | |
|---|---|
| Status | Done 2026-12-25 |
| Epic | EPIC-004 |
| Repo | keycloak-cluster |
| Depends on | — |
| Implements | EPIC-004 AC1 |
| Size | S |

## What

- Image: `xdebug.mode=off` in the ini, so `docker run` of the image (library checks, CI script) is quiet.
- Compose: `XDEBUG_MODE: ${XDEBUG_MODE:-off}`; debugging is `XDEBUG_MODE=debug,develop docker compose up -d`.
- Remove the `XDEBUG_MODE=off` prefixes from Composer scripts, stand scripts, CLAUDE.md and the README; document
  how to turn debugging on.

## Acceptance criteria

- `php -v` in the container shows Xdebug loaded but `xdebug.mode` off; no connection warnings in the suite.
- With `XDEBUG_MODE=debug,develop` the mode is on again.

## Tests

Advanced suite; `./scripts/ci-local.sh` for one library; manual mode check both ways.

## Result

Image ini `xdebug.mode=off`, compose `${XDEBUG_MODE:-off}`; prefixes removed from Composer scripts, stand
scripts, CLAUDE.md, README and use case 08. Checked: `xdebug_info('mode')` is empty in the container and in
the plain image; `-e XDEBUG_MODE=debug,develop` turns step debugging on; the advanced suite has no Xdebug output.
