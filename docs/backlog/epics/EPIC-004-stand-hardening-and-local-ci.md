# EPIC-004. Stand hardening and local CI

| | |
|---|---|
| Status | Done 2026-12-25 — closed by the owner. Packagist (TASK-028) and the `stand.yml` workflow stay in the roadmap |
| Roadmap | Step 2 / milestone M3 |
| Decision | [ADR 0009](../../architecture/adr/0009-demo-realm-and-least-privilege-service-account.md) (Accepted): demo realm and least-privilege service account |
| Repos | keycloak-cluster; keycloak-php-client, symfony-keycloak-bundle (small changes) |

## Goal

A fresh clone reaches a green demo and green library checks with one command each, without GitHub Actions
minutes. The stand shows a production-like setup: users outside `master`, a least-privilege service account,


Business value: the stand is the first thing an adopter runs. If it is slow, noisy, needs manual steps or
shows an admin-level service account, the migration story is not credible.

## Scope

In: the step 2 items of the roadmap (see the task table).
Out (flashlight): the `stand.yml` workflow and the e2e job wait for Actions minutes (roadmap); the hash
provider (step 3a).

## Acceptance criteria

1. Xdebug is off unless asked for. No command or script needs an `XDEBUG_MODE=off` prefix.
2. `make demo` takes a fresh clone to a green advanced suite. `make test` runs the library CI locally, and
   `make e2e` runs the client e2e against the stand.
3. Re-running bootstrap never changes an existing client's flows.
4. Demo users live in a `demo` realm. The service account has only the `realm-management` roles it needs, and
   the advanced suite stays green (ADR 0009).
5. The bundle bootstraps every configured user entity; the demo's own bootstrap command is gone.
6. The stand runs the latest Keycloak 26.x; 26.0.x stays the oldest version the client e2e is run against.
7. ~~The stand installs the libraries from Packagist.~~ Moved out of the epic: the owner publishes on Packagist
   when the libraries are ready (2026-12-25).
8. Library pushes no longer start workflows that fail for lack of minutes.
9. The READMEs start with a quickstart of at most 15 lines; the step 1 carry-overs are done.

## Tasks

| Task | Repo | Status | Depends on |
|------|------|--------|------------|
| [TASK-021](../tasks/TASK-021-xdebug-off-by-default.md) Xdebug off by default | cluster | Done | — |
| [TASK-022](../tasks/TASK-022-make-demo-test-e2e.md) `make demo`, `make test`, `make e2e` | cluster | Done | 021 |
| [TASK-023](../tasks/TASK-023-bootstrap-keeps-client-flows.md) Bootstrap sets client flows only on create | cluster | Done | — |
| [TASK-024](../tasks/TASK-024-library-workflows-manual-only.md) Library workflows: manual runs only while there are no minutes | client, bundle, extension | Done | — |
| [TASK-025](../tasks/TASK-025-demo-realm-least-privilege.md) `demo` realm and least-privilege service account (ADR 0009) | cluster | Done | 023 |
| [TASK-026](../tasks/TASK-026-bundle-bootstrap-command.md) Bundle `keycloak:bootstrap` for all user entities | bundle, cluster | Done | 025 |
| [TASK-027](../tasks/TASK-027-keycloak-26-8.md) Keycloak latest 26.x (26.8.4); 26.0.x as the oldest | cluster, client, extension | Done | 022 |
| TASK-028 Packagist; drop the `vcs` repositories | cluster | Dropped from EPIC-004 (owner, 2026-12-25: publish when the libraries are ready) | — |
| [TASK-029](../tasks/TASK-029-readme-quickstart-first.md) README quickstart first | cluster, client, bundle | Done | 022 |
| [TASK-030](../tasks/TASK-030-step1-carry-overs.md) Step 1 carry-overs | client, cluster | Done | — |
| [TASK-032](../tasks/TASK-032-symfony-8.md) Symfony 8 support; Symfony 8 app on the stand (ADR 0010) | bundle, cluster | Done | 029 |
| [TASK-031](../tasks/TASK-031-failed-explicit-refresh-does-not-hold-interval.md) Client 0.3.1: a failed explicit refresh does not hold the interval (ADR 0008 Addendum 2) | client, cluster | Done | 025 |

Task files for 024–030 are written when each task starts (flashlight rule).
