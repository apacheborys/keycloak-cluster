# TASK-009. Stand on 0.2 with a no-lock-out check

| | |
|---|---|
| Status | Done 2026-12-24 — stand on client 0.2.0 + bundle 0.2.0; fresh-volume run green |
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

## Progress (2026-12-24)

- The stand runs client 0.2.0 and bundle `dev-main as 0.2.0`. That alias is temporary and not
  committed. After the bundle tag the constraint becomes `^0.2`.
- `symfony/composer.json`: the VCS repositories use `"no-api": true`. Anonymous GitHub API calls
  hit 403, and Composer will not clone without a token.
- `keycloak_bridge.yaml`: both entities declare `- { property: 'id', required: false }`.
- New `keycloak:identifier-attribute:check` (composer `keycloak:identifier-check`) runs in
  `advanced-suite` right after bootstrap. Its three steps:
  1. The attribute has `edit` with admin and without user, and no `required` rule.
  2. FF-4: a user created without a value can log in with a password, and can be updated through
     the admin API. This user stands in for the realm admin, service accounts and pre-migration
     users.
  3. ADR 0007: a user's Account API rewrite of the attribute is refused or ignored, and
     `/api/protected/me` resolves the user's own local id. A positive control (changing the first
     name with the same call returns 204) shows that a refusal is real and not a broken request.
  Cleanup is by username through the admin API.
- Results: advanced-suite green; it runs 13 commands including the new check. Client e2e against the stand 45/45.
- Red proof. Set the attribute state with kcadm, run single steps (by temporarily slicing `$steps`),
  then run `keycloak:bootstrap`:
  - client 0.1.0 state (`required [admin,user]`, `edit [admin,user]`): step 2 fails (create 400),
    step 3 fails (the attacker rewrote the attribute);
  - client 0.1.1 state (`required [admin,user]`, `edit [admin]`): step 2 fails with
    `error-user-attribute-required`;
  - in both cases one `keycloak:bootstrap` with bundle 0.2 repairs the realm (`required` removed,
    `edit [admin]`), and the whole check is green. This is the bundle's repair path, verified
    against a real Keycloak.
  - Found while proving red: the first version of step 3 sent `userProfileMetadata` back, got
    "Cannot parse the JSON" (400) and passed vacuously. Fixed, and the positive control was added.
- Bundle 0.2.0 tagged (owner's go); `symfony/composer.json` requires both libraries `^0.2`.
- Fresh-volume run (owner approved `docker compose down -v`; only `postgres-data` removed):
  - `up -d`, `bootstrap-keycloak.sh`, migrations, then `advanced-suite`: all green, including the new
    check;
  - realm admin password grant (`admin-cli`): HTTP 200 (FF-4 literally);
  - client e2e against the fresh stand: 45/45.

## Review (5 roles, via the skill)

- Builder: cleanup of the user without a value no longer depends on the `Location` header.
- Builder: step 3 accepts "refused" and "ignored" alike, as ADR 0007's compliance allows.
- Maintainer: each admin call fetches a new service token, about 12 per run. That is fine for a stand check.
- Maintainer: the checks create users in `master`, the stand's only realm. They are cleaned up even
  when a check fails, and this was verified after a red run.
- Sweeper: an HTTP helper is duplicated across stand services (`requestJson`). Left as it is, because the
  stand's flow services are independent demos.
- Grower: README documents the new step and the `required: false` declaration.
- Prototyper: the red proof is manual. Its procedure is recorded above so that it can be repeated.
