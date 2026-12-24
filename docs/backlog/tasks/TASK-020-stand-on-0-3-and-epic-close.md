# TASK-020. Stand on 0.3; epic review and close

| | |
|---|---|
| Status | Todo |
| Epic | EPIC-003 |
| Repo | keycloak-cluster |
| Depends on | TASK-019 |
| Implements | EPIC-003 AC7 |
| Size | S |

## What

- Stand requires `^0.3`; fresh-volume run; advanced suite and client e2e green.
- Load run (ADR 0008 Addendum 1 compliance): parallel workers verifying tokens against one shared pool
  across several TTLs, cold start included; count requests to the JWKS and discovery endpoints (nginx or
  Keycloak access log). Expected: about one per realm per TTL and no 401 for valid tokens. If not, revisit
  option A (distributed lock).
- Five-role review of the epic; close EPIC-003; roadmap review log.

## Acceptance criteria

- AC7 evidence recorded in the epic.

## Tests

Stand advanced suite; client e2e.
