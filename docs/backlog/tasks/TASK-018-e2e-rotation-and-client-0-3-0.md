# TASK-018. e2e key rotation; release client 0.3.0

| | |
|---|---|
| Status | In progress — e2e and changelog done; merge and tag wait for the owner |
| Epic | EPIC-003 |
| Repo | keycloak-php-client |
| Depends on | TASK-015…017 |
| Implements | ADR 0008 compliance; ADR 0005; TDD-002 §5, §7 |
| Size | M |

## What

- E2E (provisioned mode): add a new RSA key provider, delete the old one; with a mutable clock the
  old token verifies within the TTL, is rejected after it; a new token verifies.
- CHANGELOG 0.3.0 with BC breaks and upgrade notes; docs (`http-layer.md`, `service-layer.md`).
- Local CI on 8.4/8.5/8.6, e2e against the stand; PR, merge and tag after owner approval.

## Acceptance criteria

- AC3 proven on Keycloak 26.0.5; AC7 (client part).

## Tests

`tests/E2E/SigningKeyRotationE2ETest.php`.
