# 0006. Prove Keycloak-dependent behavior with e2e tests against a real Keycloak

## Status

Accepted

## Context

The client has 475 unit tests on a stub HTTP client (`TestKeycloakHttpClient`) and an e2e
suite (`tests/E2E`, disposable realm) that runs only when `KEYCLOAK_E2E_*` is set and is not
part of CI. The lock-out bug passed every unit test: the payload was "correct", but Keycloak's
reaction to it (VERIFY_PROFILE on the password grant) is not something a stub knows. Stubs are
point-in-time snapshots and drift from the real service (MAA ch. 2, integration-testing
guideline).

## Decision

We will cover every behavior whose correctness depends on how Keycloak reacts — user-profile
rules, required actions, token contents, mapper output — with at least one e2e test in the
client's `tests/E2E` suite against a real Keycloak. Unit tests stay the base of the pyramid
for payloads and branching; e2e tests guard the semantics.

Making the e2e suite a CI job is roadmap step 2 (flashlight rule: not designed here). Until
then the e2e suite is run on the stand before every client release.

## Consequences

- Regressions like the lock-out are caught before release.
- Slower feedback for those tests (≈10 s per run on the stand today).
- Releases depend on a running Keycloak until step 2 adds CI.

## Compliance

- Manual until roadmap step 2: TASK-006 acceptance requires a green e2e run against the stand,
  with the output attached to the PR.
- Holistic, triggered: the regression tests from TASK-005.

## Notes

- Author: Claude
- Created: 2026-12-24
- Approved by / date: Borys, 2026-12-24
- Related: ADR 0003, 0005; TASK-005, TASK-006
