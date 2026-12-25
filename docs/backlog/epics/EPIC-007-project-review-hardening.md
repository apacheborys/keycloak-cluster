# EPIC-007. Hardening from the project review of 2026-12-25

| | |
|---|---|
| Status | Proposed — the owner chooses whether it goes before, after or alongside M5 |
| Roadmap | Hardening backlog H2 |
| Repos | bundle, client, extension, keycloak-cluster |

## Goal

Close the gaps the five-role review of the whole project found, before the libraries get their first real users.
Each item is small. Together they decide whether an operator can trust the stack in production.

## Items

| # | Role | Finding | Proposed fix | Repo | Release |
|---|------|---------|--------------|------|---------|
| 1 | Builder | `base_url` accepts `http://`. The client secret, tokens and now imported password hashes would cross the network in clear text | Reject `http://` except for `localhost` and `127.0.0.1`, unless `allow_insecure_http: true` is set (the stand sets it); upgrade note | bundle | minor |
| 2 | Maintainer | The bundle verifies access tokens offline. A user disabled or logged out in Keycloak keeps a valid token until it expires, and the docs do not say so | Document it in `docs/security.md`: keep the access-token lifespan short (default 5 min), and know where revocation matters. Token introspection for chosen routes is a later option, recorded as a decision | bundle docs | — |
| 3 | Maintainer | Keycloak's FIPS distribution ships BC-FIPS, not `bcprov`. Argon2 and bcrypt verification cannot load there | README: FIPS is not supported. The self-test already shows `FAILED` on a `LinkageError`; check that its message names the missing class | extension | patch if code changes |
| 4 | Maintainer | Releases are built on the owner's machine (no Actions), and nobody can rebuild the jar and compare its checksum | Reproducible Maven build (`project.build.outputTimestamp`, fixed order); README: how to rebuild and compare with the release `.sha256`. **In review: extension PR #7; two clean builds gave identical bytes** | extension | patch |
| 5 | Maintainer | No dependency audit in local CI | Add `composer audit` to the library CI (and so to `ci-local.sh`); a Maven dependency check for the extension, if it stays cheap | client, bundle, cluster | — |
| 6 | Maintainer | Only 26.0.5 and 26.8.4 are tested; a new Keycloak minor or a BouncyCastle change could break the provider silently | Write the supported range in the extension README. Trigger: on each new Keycloak minor, run `KEYCLOAK_VERSIONS=<new>` and the stand's `make legacy-hash` before declaring support | extension, cluster | — |
| 7 | Builder | `symfony/src` and `symfony8/src` are copies by design (ADR 0010), and nothing stops them from drifting | `scripts/check-app-drift.sh` in `make demo`: the sources are identical, apart from an explicit allowlist | cluster | — |
| 8 | Grower | A newcomer has to find three repositories and match their versions | A stack page in the stand README: which package does what, plus a compatibility matrix (extension × client × bundle × Keycloak × Symfony) | cluster | — |
| 10 | Maintainer | Owner question of 2026-12-25: the Java repository had only `-Xlint:all -Werror`, with no code style, static analysis or coverage gate, unlike the PHP libraries | In `./mvnw verify`: Spotless (google-java-format, AOSP), SpotBugs with Find Security Bugs, a JaCoCo floor of 90 % lines and 80 % branches, maven-enforcer. **In review: extension PR #7** | extension | patch |
| 9 | Sweeper | The milestone table was stale: M3 not ticked, and M4 named "3a + 3b, extension 1.0" | Fixed in this review (roadmap) | cluster | — |

## Acceptance criteria

- Items 1–8 are done or dropped with a reason recorded here and in the roadmap.
- Item 1 has an upgrade note, and the stand runs with the new option.
