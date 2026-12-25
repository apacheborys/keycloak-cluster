# TASK-023. Bootstrap sets client flows only on create

| | |
|---|---|
| Status | Done 2026-12-25 |
| Epic | EPIC-004 |
| Repo | keycloak-cluster |
| Depends on | — |
| Implements | EPIC-004 AC3 |
| Size | S |

## What

`scripts/bootstrap-keycloak.sh` updates an existing client with every field, including `standardFlowEnabled`
and `directAccessGrantsEnabled`. That silently undoes changes an operator made. Flows are set on create
only; on update only the secret, `enabled` and the service account are reconciled.

## Acceptance criteria

- Change a flow flag of the existing client by hand, re-run bootstrap: the flag stays; the secret is reset to
  the configured one.

## Tests

Manual run against the stand (both cases), then the advanced suite.

## Result

Fields split into reconciled (enabled, confidential, secret, service account) and initial flows (create only).
Checked on the stand: `standardFlowEnabled=true` and a changed secret set by hand → after bootstrap the flag
stayed `true` and the secret was the configured one again; the create path ran in the fresh `make demo`.
