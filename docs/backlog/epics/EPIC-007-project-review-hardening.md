# EPIC-007. Quality baseline across all repositories

| | |
|---|---|
| Status | Proposed — the owner's focus after M4 (2026-12-25): cleaning and the quality of the code and of the solution |
| Roadmap | Milestone M5 |
| Repos | keycloak-php-client, symfony-keycloak-bundle, keycloak-legacy-hash, keycloak-cluster |

## Goal

Every repository holds the same, stricter bar, enforced by the tools rather than by review. New bridges (Laravel,
Yii3) and the webhook extension then start from that bar instead of copying today's uneven setup.

## Facts (2026-12-25)

| | client | bundle | extension | stand |
|---|---|---|---|---|
| Static analysis | PHPStan level 9 on `src` only; `missingType.iterableValue` ignored globally; 3 inline ignores | PHPStan level 9; 2 inline ignores | SpotBugs + FindSecBugs (PR #7) | — |
| Style | php-cs-fixer + phpcs PSR-12 on `src` | phpcs PSR-12 on `src` and `tests` | Spotless (PR #7) | — |
| Refactoring rules | Rector: PHP sets only, `src` | Rector: PHP 8.4 set, `src` and `tests` | — | — |
| Coverage gate | none | none | JaCoCo 90/80 (PR #7) | — |
| Mutation testing | none | none | none | — |
| Dependencies | no `composer audit`, no unused/missing-dependency check | same | enforcer (PR #7) | — |
| Scripts | — | — | — | Python, shell and Dockerfiles not linted |

## Tasks (to split into TASK files when the epic starts)

1. **One PHP baseline for both libraries**, shared and aligned:
   - PHPStan at `max` with `phpstan-strict-rules` and `phpstan-deprecation-rules`, on `src` and `tests`;
   - remove the global ignore; each remaining inline ignore gets a reason.
2. **Rector quality sets** (`deadCode`, `codeQuality`, `typeDeclaration`, `earlyReturn`, `privatization`; the
   Symfony set for the bundle) on `src` and `tests`, applied once, then enforced with `--dry-run`.
3. **One style tool per library**, the same rules in both, `tests` included. Today the client runs php-cs-fixer and
   phpcs, and the bundle runs phpcs only.
4. **Coverage floor** in CI with pcov (measure first, then set a floor that only goes up).
5. **Mutation testing** (Infection) on the code that guards security and correctness, with an MSI floor: JWT
   verification and acceptance, the signing-key cache, credential building, `PasswordHashExporter`.
6. **Dependency hygiene:** `composer audit`, `composer-dependency-analyser` (unused or missing dependencies),
   `composer normalize`.
7. **Stand:** `ruff` for the Python scripts, `shellcheck` for `scripts/*.sh`, `hadolint` for the Dockerfile, a
   drift check between `symfony/src` and `symfony8/src`. All of it in `make test REPO=keycloak-cluster`, or in a new
   `make lint`.
8. **Extension: Java gates and a reproducible build.** In review as extension PR #7.
9. **Sweeper pass over each repository**, with the tools above as guide:
   - dead code, duplicated helpers, over-wide public API;
   - stale docs;
   - the stand's duplicated HTTP helper (trigger reached?);
   - the old branches (owner).
10. **Cheap documentation** of the review's safeguard gaps (no code), so that operators know the rules the services
    must follow by discipline:
    - TLS for `base_url`;
    - offline JWTs stay valid until they expire;
    - FIPS is not supported;
    - the password-change rule during coexistence;
    - the supported Keycloak range;
    - a stack page with a compatibility matrix.

## Acceptance criteria

- All repositories pass the new gates in local CI, with each exception written down with its reason.
- The gates are part of the Definition of Done (`docs/backlog/README.md`).
- Library releases that change only tooling or internals are patch releases; any public API change is a minor
  release with an upgrade note.
