# TASK-009. Stand on 0.2 with a no-lock-out check

| | |
|---|---|
| Status | Todo |
| Epic | EPIC-001 |
| Repo | keycloak-cluster |
| Depends on | TASK-008 |
| Implements | ADR 0003 (FF-4), ADR 0005; TDD-001 §7 |
| Size | M |

## What

- Branch includes the uncommitted baseline stand fixes from 2026-12-23 (Dockerfile, postgres
  init, `scripts/bootstrap-keycloak.sh`, `keycloak:bootstrap`, README) plus `docs/`.
- `symfony/composer.json`: both libraries `^0.2`; `composer update apacheborys/*`.
- FF-4: after `keycloak:bootstrap`, verify the realm admin password grant returns 200 — add it
  as a step of `keycloak:bootstrap` output or a dedicated suite step, failing the suite otherwise.
- Remove the manual workaround (no more hand-edited user profile).
- Add a stand check that a user cannot change their own identifier attribute through the
  Account API and that `/api/protected/me` resolves their own local user (ADR 0007, carried
  over from TASK-011, which used a throwaway script).

## Acceptance criteria

- From `docker compose down` + removed volume (owner runs `docker compose down -v` or approves
  it): `up -d` → `bootstrap-keycloak.sh` → migrations → `advanced-suite` green, including FF-4.
- Client e2e green against this stand.

## Notes

Deleting the Postgres volume destroys local Keycloak data: ask the owner first.
