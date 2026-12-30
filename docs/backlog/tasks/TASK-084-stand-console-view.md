# TASK-084. The stand console: reading and showing

| | |
|---|---|
| Status | Done 2026-12-30 (keycloak-cluster #92, merged by the owner; TDD-008 §11 as built) |
| Epic | [EPIC-011](../epics/EPIC-011-stand-console.md) (milestone M9) |
| Design | [TDD-008](../../architecture/tdd/TDD-008-stand-console.md) §4.1–4.3 |
| Repos | keycloak-cluster |

## Plan

1. `console/`: the poller, the join by event id, the SSE stream, the page (diagram, timeline, search).
2. The `stand_console` role script, the compose service (profile `console`), `make console`.
3. Unit tests, `scripts/test-console.py` without commands, `make console-check`, lint.
