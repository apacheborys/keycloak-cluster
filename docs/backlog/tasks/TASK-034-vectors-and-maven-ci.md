# TASK-034. Test vectors from real PHP and Symfony; Maven branch in `ci-local.sh`

| | |
|---|---|
| Status | Done 2026-12-25 — extension PR #3, stand PR #29 merged |
| Epic | EPIC-005 |
| Repo | extension, keycloak-cluster |
| Depends on | TASK-033 |
| Implements | ADR 0011 (Compliance: vectors); TDD-003 §4.4, §4.5, §9 |
| Size | M |

## What

Extension:
- `tools/vectors/` holds `composer.json` (`symfony/password-hasher`, ext-sodium) and `generate.php`. The generator
  runs in the stand's PHP image and writes `src/test/resources/vectors.json`:
  - 110 vectors, 41 of them positive;
  - every id and alias;
  - the credential shape clients 0.1–0.3 sent (an empty salt);
  - wrong passwords, mutations, unknown parameters, and every limit plus one.
  It self-checks the positive PHC and bcrypt vectors with PHP before writing.
  `src/test/resources/` is at the repository root: TASK-035 moves the code into one module there (TDD-003 §4.1).
- `ci.yml`: matrix `keycloak: ['26.0.5', '26.8.4']`, `./mvnw -B verify -Dkeycloak.version=…` (manual runs only).

Stand:
- `scripts/ci-local.sh`: a repository with `pom.xml` runs `mvn verify` in `maven:3-eclipse-temurin-17` once per
  Keycloak version of its `ci.yml` (`KEYCLOAK_VERSIONS` overrides), with `~/.m2` in the `keycloak-ci-m2` volume.
  `make test REPO=standalone-keycloak-password-hashprovider-extension` works.

## Assumptions checked (TDD-003 §9)

| Assumption | Result |
|---|---|
| Symfony's hasher map has the same shape on 7.4 and 8.2 | Yes: `Reference`, `{class, arguments}`, or the raw configuration |
| BouncyCastle bcrypt handles PHP and Symfony hashes on 1.78.1 and 1.86 | Yes, with our pre-hash rule. It throws on malformed input, accepts `$2x$` and computes a cost-16 hash in full, so the verifier checks the format and the limits first |
| Keycloak 26.0.x re-hashes at the first login | Yes, on 26.0.5 (throwaway container, `md5` → `argon2`) |

## Acceptance criteria

- The vectors come from real PHP 8.4 and `symfony/password-hasher` 8.2, and their positive PHC and bcrypt entries pass
  PHP's own check.
- `make test REPO=<extension>` runs both Keycloak lanes; both are green with the current code.
- The PHP path of `ci-local.sh` is unchanged (client, PHP 8.4: green).

## Tests

- `make test REPO=standalone-keycloak-password-hashprovider-extension`: Keycloak 26.0.5 and 26.8.4 OK (17 tests;
  the vectors are wired into JUnit in TASK-035, red first).
- `PHP_VERSIONS=8.4 ./scripts/ci-local.sh ../keycloak-php-client`: OK.
- The bcrypt check against BouncyCastle was a throwaway Java program in the scratchpad, not committed. TASK-035
  covers it with the vector test.
