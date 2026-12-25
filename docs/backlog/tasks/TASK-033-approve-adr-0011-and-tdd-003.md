# TASK-033. Approve ADR 0011 and TDD-003

| | |
|---|---|
| Status | Done 2026-12-25 — owner approved ADR 0011, dropping TYPO3, the Maven coordinates and the deferred cap |
| Epic | EPIC-005 |
| Repo | keycloak-cluster |
| Depends on | — |
| Implements | ADR 0011 |
| Size | S |

## What

- Check the facts the design depends on, on the stand (Keycloak 26.8.4):
  - BouncyCastle 1.86 is in the distribution;
  - Keycloak re-hashes a legacy credential at the first login, even with no password policy;
  - `additionalParameters` is a map of string lists.
- Write ADR 0011 (Proposed), TDD-003, EPIC-005 and this task.
- Close EPIC-004 (owner decision, 2026-12-25).
- The owner decides on:
  - ADR 0011 as a whole;
  - dropping TYPO3's pre-hash (rule 4);
  - the Maven coordinates (TDD-003, open question 3);
  - deferring the argon2 concurrency cap (TDD-003, open question 2).

## Acceptance criteria

- Every ADR 0011 rule and every acceptance criterion of EPIC-005 has a test in the TDD-003 test plan.
- The roadmap corrects step 3a where the facts differ. Symfony's message-digest and PBKDF2 hashers still exist in
  Symfony 7.4 and 8, not only in Symfony ≤ 4. PBKDF2 uses BouncyCastle, because JCA rejects an empty salt.

## Tests

Documentation only. The spike script that checked the re-hash is not committed. TASK-036 turns it into a stand case.
