# TASK-025. `demo` realm and least-privilege service account

| | |
|---|---|
| Status | Done 2026-12-25 — stand PR #20 merged |
| Epic | EPIC-004 |
| Repo | keycloak-cluster |
| Depends on | TASK-023, ADR 0009 |
| Implements | ADR 0009, EPIC-004 AC4 |
| Size | M |

## What

- Bootstrap: create realm `demo` (`sslRequired=none`), the client there, service-account roles from
  `demo`'s `realm-management`; remove `admin`/`realm-admin` if present; fail if they remain.
- Old stands: if `service-account-<client>` in `master` holds `admin`, remove that grant and print it; the old
  client itself stays.
- `.env.example`, compose defaults and docs: realms and issuer → `demo`.
- Find the minimal role set: drop one role at a time and run `make demo` + `make e2e`; record the set and the
  reason for each role in ADR 0009 and the stand README.
- Carry-over: `keycloak:identifier-attribute:check` works in `demo` (it uses `KEYCLOAK_BRIDGE_USER_REALM` and
  `admin-cli`).

## Acceptance criteria

- Fresh project: `make demo` and `make e2e` green with the reduced service account; the service account has
  neither `admin` nor `realm-admin`.
- Re-running bootstrap on an old stand (client in `master` with `admin`) moves to the new setup without manual steps.

## Tests

Fresh-project `make demo`; `make e2e`; bootstrap on the existing stand.

## Result

- Bootstrap:
  - creates `demo` and sets `sslRequired=none` there and in `master`;
  - reconciles the service account to exactly `manage-users`, `manage-clients` and `manage-realm`, removing
    anything else, `realm-admin` included (checked);
  - removes `admin` from the old service account in `master` and keeps the old client;
  - fails if `admin` or `realm-admin` remains.
- The minimal set was found by removing one role at a time; table and evidence are in ADR 0009.
  `manage-realm` only shows up as needed on a fresh realm: in an already configured realm the user profile
  needs no write.
- `.env.example` uses `demo` and working local demo credentials, so `make demo` runs on a fresh clone. The
  stand's `.env` was switched to `demo` (realm lines only).
- Fresh clone (`git clone` into a scratch directory, separate compose project) found two older defects, and
  this task fixed both:
  1. `.env.example` had placeholder credentials that bootstrap rejects;
  2. `symfony/.env` was not committed, because the root `.gitignore` pattern `.env` also matched it, so Symfony
     could not boot. Now `/.env` is ignored, `symfony/.env` is committed without `APP_SECRET`, and the local
     secret moved to `symfony/.env.local`.
- The fresh clone also found a client 0.3.0 behaviour that contradicts the bundle docs: a failed warm-up
  blocks request-path key fetches for 30 s. ADR 0008 Addendum 2 (Proposed) covers it. The stand now
  refreshes the keys right after bootstrap; reproduced (failed warm-up, then the suite inside the window) and
  green.
- Checks: `make demo` green on the stand and on the clone; `make e2e` 46/46; bootstrap re-run idempotent;
  identifier check green in `demo` (carry-over done). TASK-022's "fresh project" run had used the existing `.env`
  and checkout, which is why it missed the first two defects.
