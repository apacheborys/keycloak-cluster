# TASK-022. `make demo`, `make test`, `make e2e`

| | |
|---|---|
| Status | Done 2026-12-25 |
| Epic | EPIC-004 |
| Repo | keycloak-cluster |
| Depends on | TASK-021 |
| Implements | EPIC-004 AC2 |
| Size | M |

## What

- `make demo`: `docker compose up -d --build`, wait until both Keycloak nodes and nginx answer, bootstrap,
  migrate, advanced suite, JWT policy script.
- `make test REPO=<name>` (default: all libraries): `scripts/ci-local.sh`.
- `make e2e`: client e2e against the running stand (`--network container:<keycloak-1>`, `localhost:8080`, admin
  credentials read from `.env` without sourcing it).
- `make help` lists the targets.
- Step 1 carry-over: the JWT policy demo once failed after a rebuild. `make demo` reports it like every other
  step; record pass/fail over repeated runs.

## Acceptance criteria

- On a fresh project (separate compose project name, empty volumes) `make demo` ends green with no manual step.
- `make e2e` is green against the stand.

## Tests

The targets themselves: fresh-project `make demo` twice in a row, `make e2e`, `make test REPO=keycloak-php-client`.

## Result

- `Makefile` with `help`, `demo` (up, wait, bootstrap, migrate, suite, jwt-policy), `test`, `e2e`;
  `scripts/e2e-local.sh` installs a copy of the client's working tree inside the container, so the checkout's
  `vendor/` and its local, stale lock file are not used. Admin credentials go by variable name, not on the
  command line or in make's echo.
- Fresh project with empty volumes (`COMPOSE_PROJECT_NAME=kc-demo`): `make demo` was green twice in a row
  (43 s and 25 s). The first run created the client, the second updated it. `make e2e` 46/46;
  `make test REPO=keycloak-php-client` green on 8.4/8.5/8.6.
- JWT policy demo (step 1 carry-over): 2 of 2 runs passed after a fresh build; earlier record 1 failure after a
  rebuild. `make demo` keeps running it, so a recurrence shows up as a red step.

## Correction (2026-12-25, TASK-025)

The fresh-project run above used empty volumes, but also the existing checkout and its `.env`. A real
`git clone` then found two defects that `make demo` hit on a fresh clone: placeholder credentials in
`.env.example`, and `symfony/.env` not committed. TASK-025 fixed both and verified `make demo` from a clean clone.
