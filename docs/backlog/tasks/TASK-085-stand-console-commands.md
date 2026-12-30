# TASK-085. The stand console: commands

| | |
|---|---|
| Status | Waits for the owner's decision on TDD-008 |
| Epic | [EPIC-011](../epics/EPIC-011-stand-console.md) (milestone M9) |
| Design | [TDD-008](../../architecture/tdd/TDD-008-stand-console.md) §4.4–4.5 |
| Repos | keycloak-cluster |

## Plan

1. The command list, `POST /commands/{id}` through Docker `exec`, output over SSE, one run per app, the caps.
2. The checks of §4.5: `Host`, `Origin`, the page token.
3. The check: `flow-webhook` end to end, a forbidden `Host`, a missing token, an unknown id.
