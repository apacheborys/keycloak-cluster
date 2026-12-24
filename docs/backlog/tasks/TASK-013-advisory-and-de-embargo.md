# TASK-013. Advisories and lifting the embargo

| | |
|---|---|
| Status | Done 2026-12-24 — advisories GHSA-9w52-vfcx-64q8 (client) and GHSA-f9cc-wgh4-rmfq (bundle) published on the owner's go |
| Epic | [EPIC-002](../epics/EPIC-002-identifier-attribute-must-be-tamper-proof.md) |
| Repo | all |
| Depends on | TASK-012 |
| Implements | ADR 0001 (single system of record after disclosure) |
| Size | S |

## What

- Owner publishes GitHub security advisories for client and bundle (affected ≤ 0.1.0 / ≤ 0.1.1,
  patched 0.1.1 / 0.1.2 and 0.2.0), with upgrade steps (upgrade, run bootstrap once).
- Move ADR 0007 to `docs/architecture/adr/`, EPIC-002 and tasks to `docs/backlog/`, add to the
  indexes and the roadmap review log; remove the SEC-001 files from the local
  `docs/security-embargo/` folder.
- Update memory notes.

## Acceptance criteria

- No SEC-001 document remains embargoed; public indexes list ADR 0007 and EPIC-002.

## Result (2026-12-24)

- Advisories published after PRs client#30 and bundle#12 were merged (owner approved).
- ADR 0007, EPIC-002 and TASK-011…013 moved into the public tree and indexes.
- SEC-001 documents and patches removed from the local working folder.
