# TASK-036. Admin console info and self-test; stand checks per id; release extension 0.1.0

| | |
|---|---|
| Status | Done 2026-12-25 — extension PR #5 and #6 merged, 0.1.0 released (tag `v0.1.0`), stand PR #31 merged |
| Epic | EPIC-005 |
| Repo | extension, keycloak-cluster |
| Depends on | TASK-035 |
| Implements | ADR 0011 rule 7, Addendum 1; TDD-003 §4.4, §4.8, §4.9 |
| Size | M |

## What

Extension (PR #5), at the owner's request for a modest UI in Keycloak:
- Under **Server info → Provider info → password-hashing → Show more**, each id shows:
  - `version`;
  - `self-test`;
  - `mode`;
  - `alias-of`;
  - the limits in force.
- A self-test runs at startup. Each algorithm verifies a known PHP/Symfony hash and rejects a wrong password. A
  failure is logged as ERROR and shown as `FAILED: …`.

Stand (this PR):
- `make legacy-hash` runs `scripts/test-legacy-hash.py`, and `make demo` runs it too. The script:
  - checks `/admin/serverinfo` for every id;
  - takes 58 cases from `scripts/legacy-hash-cases.json` (every positive vector plus 17 rejections). Each case
    creates a user, logs in, and checks either the re-hash to `argon2` followed by a second login, or
    `invalid_grant` with the credential unchanged.
- `make extension` downloads the pinned release and checks it against the SHA-256 in the Makefile.
  `make extension-local` builds the sibling checkout instead. `make up` depends on `make extension`.
- The committed 0.0.1 jar is gone, and `extensions/*.jar` is git-ignored.
- Docs: `docs/stand/checks.md`, `docs/stand/running.md`.

After the owner approves:
1. Merge PR #5.
2. Set the version to 0.1.0 and the CHANGELOG date.
3. Tag `v0.1.0` and create a GitHub Release with `keycloak-legacy-hash-0.1.0.jar` and its `.sha256`.
4. Put `EXTENSION_SHA256` in the Makefile.
5. Check from a fresh clone: `make demo`, `make demo-sf8`.

`scripts/refresh-legacy-hash-cases.sh` rewrites `scripts/legacy-hash-cases.json` from the extension's vectors.

## Acceptance criteria

- The admin console of Keycloak 26.0.5 and 26.8.4 shows every id with `self-test: OK` and the version.
- `make legacy-hash` is green with the new jar.
- With the 0.0.1 jar, `make legacy-hash` fails (it was red before the change).
- The advanced suite stays green: the `argon`, `bcrypt` and `md5` scenarios now run through the aliases.
- From a fresh clone, `make demo` downloads the pinned jar, checks it and is green (after the release).

  Result: the fresh clone with a separate project name passed `make demo` and `make demo-sf8`. A wrong checksum stops
  `make extension` and keeps the installed jar.

## Tests

- Extension: 130 tests, green on 26.0.5 and 26.8.4.
- `/admin/serverinfo` in throwaway Keycloak 26.0.5 and 26.8.4 containers: all 9 ids report `self-test=OK`.
  Screenshot of the 26.8.4 admin console taken.
- Main stand on the locally built jar:
  - `make legacy-hash`: 2 tests, 58 cases, green in 11 s;
  - with the 0.0.1 jar: 10 failures (every id missing from server info, and the unknown-parameter case);
  - `make suite`: green.
