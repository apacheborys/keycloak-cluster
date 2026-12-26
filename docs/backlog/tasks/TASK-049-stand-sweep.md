# TASK-049. Stand sweep: installers, stale docs, old branches

| | |
|---|---|
| Status | Done 2026-12-26 — keycloak-cluster#47 merged |
| Epic | EPIC-007, item 9 (sweeper pass) |
| Repos | keycloak-cluster |
| Size | S |

## What

- **No installer piped from the network.** Two images used to run `curl … | php` for the Composer installer: the
  stand image (`symfony.Dockerfile`) and the local CI image (`scripts/ci-local.sh`). Both now copy Composer from
  the official `composer:2.11` image. The CI image tag goes from `-2` to `-3`, so cached images are rebuilt.
- **Symfony CLI removed from the stand image.** Nothing used it: the entrypoint serves the app with `php -S`, and
  the Makefile and scripts call `php bin/console`. It was the second installer piped from the network
  (TASK-046 deferral).
- **Stale docs:**
  - `docs/stand/checks.md` named client `^0.4` and bundle `^0.4.1`. The stand is on `^0.5.2` for both.
  - `docs/stand/running.md` still listed the Symfony CLI. It also now says Python 3.9 or newer, which is the target
    of `ruff.toml`.
- **The stand's duplicated HTTP helper:** trigger not reached. Two services have their own request helper
  (`IdentifierAttributeCheckService`, `KeycloakJwtAuthorizationFlowService`); the trigger is a fourth. It stays
  deferred in the roadmap's trigger list.
- **Old branches, for the owner.** Counted on 2026-12-26 through the GitHub API, open PRs excluded:

  | Repository | Branches fully in `main` | Branches with commits not in `main` |
  |---|---|---|
  | keycloak-cluster | 25 | — |
  | keycloak-php-client | 13 | `0.1` (2 commits) |
  | symfony-keycloak-bundle | 16 | `0.1` (1 commit) |
  | extension | 6 | — |

  The owner approved deleting all of them, and on 2026-12-26 the 62 branches were deleted: the 60 merged ones and
  the two `0.1` release lines. Each branch was checked again just before deletion. Each repository now has only
  `main` and the branches of open PRs. The old local CI images (`keycloak-ci-php:8.x` and `:8.x-2`) were removed
  too. The heads of the `0.1` lines, for recovery:
  - client `0b434e1de230e2abb22789586a7d5bd19b29db88`;
  - bundle `97add63adb59ed6ce7b2ea0eadedeba8549aaf18`.

## Checks

- `make lint` is green.
- Both images (Symfony 7.4 and 8) were rebuilt with Composer 2.11.4. `make suite`, `suite-sf8`, `jwt-policy` and
  `legacy-hash` are green.
- `scripts/ci-local.sh` on the client built the new `-3` images and is green on PHP 8.4, 8.5 and 8.6.

## Review (five roles)

- **Builder:**
  - the images no longer depend on an installer downloaded at build time;
  - Composer comes from a pinned official image;
  - no findings.
- **Sweeper:** an unused tool and two stale doc claims are gone. No findings.
- **Grower:** the stand docs match what a newcomer installs. No findings.
- **Maintainer:**
  - the build has one less network dependency that ran unverified code;
  - the Composer version is pinned to its minor (2.11);
  - no findings.
- **Deferred:** the stand's HTTP helper (trigger: a fourth service).
