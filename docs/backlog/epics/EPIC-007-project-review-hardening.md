# EPIC-007. Quality baseline across all repositories

| | |
|---|---|
| Status | Done — closed by the owner 2026-12-26 (milestone M5) |
| Roadmap | Milestone M5 |
| Repos | keycloak-php-client, symfony-keycloak-bundle, keycloak-legacy-hash, keycloak-cluster |

## Goal

Every repository holds the same, stricter bar, enforced by the tools rather than by review. New bridges (Laravel,
Yii3) and the webhook extension then start from that bar instead of copying today's uneven setup.

## Facts (2026-12-25)

| | client | bundle | extension | stand |
|---|---|---|---|---|
| Static analysis | PHPStan level 9 on `src` only; `missingType.iterableValue` ignored globally; 3 inline ignores | PHPStan level 9; 2 inline ignores | SpotBugs + FindSecBugs (PR #7) | — |
| Style | phpcs PSR-12 on `src` | phpcs PSR-12 on `src` and `tests` | Spotless (PR #7) | — |
| Refactoring rules | Rector: PHP sets only, `src` | Rector: PHP 8.4 set, `src` and `tests` | — | — |
| Coverage gate | none | none | JaCoCo 90/80 (PR #7) | — |
| Mutation testing | none | none | none | — |
| Dependencies | no `composer audit`, no unused/missing-dependency check | same | enforcer (PR #7) | — |
| Scripts | — | — | — | Python, shell and Dockerfiles not linted |

## Tasks (to split into TASK files when the epic starts)

1. **One PHP baseline for both libraries** ([TASK-040](../tasks/TASK-040-php-static-analysis-at-max.md), done: 0.5.1),
   shared and aligned:
   - PHPStan at `max` with `phpstan-strict-rules` and `phpstan-deprecation-rules`, on `src` and `tests`;
   - remove the global ignore; each remaining inline ignore gets a reason.
2. **Rector quality sets** ([TASK-041](../tasks/TASK-041-rector-quality-sets.md), done) (`deadCode`, `codeQuality`, `typeDeclaration`, `earlyReturn`, `privatization`; the
   Symfony set for the bundle) on `src` and `tests`, applied once, then enforced with `--dry-run`.
3. **The same style rules in both libraries** ([TASK-042](../tasks/TASK-042-shared-code-style-and-tool-versions.md), done: bundle 0.5.2), `tests` included, stricter than bare PSR-12 (PER-CS 2.0 plus a
   fixer, so the style is applied rather than only reported). Today both run phpcs PSR-12, the client on `src`
   only. Align the dev tool versions too: the bundle has PHPUnit `^11` and
   PHP_CodeSniffer `^3.10`, the client `^13.5` and `^4.0`.
4. **Coverage floor** ([TASK-043](../tasks/TASK-043-coverage-floor.md), done) in CI with pcov (measure first, then set a floor that only goes up).
5. **Mutation testing** ([TASK-044](../tasks/TASK-044-mutation-testing.md), done) (Infection) on the code that guards security and correctness, with an MSI floor: JWT
   verification and acceptance, the signing-key cache, credential building, `PasswordHashExporter`.
6. **Dependency hygiene:** ([TASK-045](../tasks/TASK-045-dependency-hygiene.md), done) `composer audit`, `composer-dependency-analyser` (unused or missing dependencies),
   `composer normalize`.
7. **Stand:** ([TASK-046](../tasks/TASK-046-stand-lint.md), done) `ruff` for the Python scripts, `shellcheck` for `scripts/*.sh`, `hadolint` for the Dockerfile, a
   drift check between `symfony/src` and `symfony8/src`. All of it in `make test REPO=keycloak-cluster`, or in a new
   `make lint`.
8. **Extension: Java gates and a reproducible build.** Done: extension PR #7 merged by the owner.
9. **Sweeper pass over each repository**, with the tools above as guide:
   - dead code, duplicated helpers, over-wide public API ([TASK-051](../tasks/TASK-051-library-sweep.md), done);
   - stale docs (stand: [TASK-049](../tasks/TASK-049-stand-sweep.md), done; libraries:
     [TASK-051](../tasks/TASK-051-library-sweep.md), in review);
   - the stand's duplicated HTTP helper (trigger reached?) — not reached: 2 services, trigger 4
     ([TASK-049](../tasks/TASK-049-stand-sweep.md));
   - the old branches (owner): 62 deleted with approval ([TASK-049](../tasks/TASK-049-stand-sweep.md));
   - clear the client's PHPStan test baseline (214 entries at TASK-040)
     ([TASK-047](../tasks/TASK-047-clear-phpstan-test-baseline.md), done);
   - decide whether `JwtPayload` should accept a token without `resource_access.account` (TASK-040 finding)
     ([TASK-050](../tasks/TASK-050-optional-role-claims.md), done: yes, missing role claims mean no roles);
   - drop the bundle's duplicate role-type checks once it requires client 0.5.1
     ([TASK-048](../tasks/TASK-048-bundle-role-checks.md), done).
10. **Cheap documentation** ([TASK-052](../tasks/TASK-052-stack-page-and-operating-rules.md), done) of the review's safeguard gaps (no code), so that operators know the rules the services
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

Checked 2026-12-26 at closing:
- local CI is green in all four repositories (client 3 lanes, bundle 6, extension 2, stand `make lint`), with no
  PHPStan baseline. Every inline ignore states its reason; the last three without one got it in the release PRs.
  The hadolint and dependency-analyser ignores give theirs in their config files;
- the Definition of Done lists the gates;
- releases: client 0.5.1 and 0.5.2 (patches), client 0.6.0 (minor: `php-http/discovery` dropped, tokens without
  role claims accepted, Internal namespaces `@internal`; upgrade notes), bundle 0.5.3 (patch: works with client
  0.5.2 and 0.6, deprecations only; upgrade notes).
