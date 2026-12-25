# TASK-024. Library workflows: manual runs only while there are no Actions minutes

| | |
|---|---|
| Status | Done 2026-12-25 — client PR #35, bundle PR #17, extension PR #1 merged |
| Epic | EPIC-004 |
| Repo | keycloak-php-client, symfony-keycloak-bundle, keycloak-legacy-password-hash-provider-extension |
| Depends on | — |
| Implements | EPIC-004 AC8 |
| Size | S |

## What

The workflows run on `workflow_dispatch` only. A comment in each file lists the triggers to restore when
minutes return (`pull_request`, `push` to `main`).

Deviation from the roadmap wording ("`pull_request` + `workflow_dispatch`"): a `pull_request` trigger would
still start a failing run on every PR, which is the red mark the item wants to remove.

## Result

- No run started for the pushed branches (checked with `gh run list`).
- Checked locally before the push: client and bundle via `make test` (8.4/8.5/8.6), extension via
  `./mvnw test` on Temurin 17 (17 tests).
- The extension repository on GitHub is `apacheborys/keycloak-legacy-password-hash-provider-extension`; the
  local folder keeps the old name.
