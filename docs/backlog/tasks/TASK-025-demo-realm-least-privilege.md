# TASK-025. `demo` realm and least-privilege service account

| | |
|---|---|
| Status | Blocked (ADR 0009 is Proposed; waits for the owner) |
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
