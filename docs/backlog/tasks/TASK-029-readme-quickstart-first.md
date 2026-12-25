# TASK-029. README: quickstart first

| | |
|---|---|
| Status | Done 2026-12-25 — client PR #38, bundle PR #21, stand PR #25 |
| Epic | EPIC-004 |
| Repo | keycloak-cluster, keycloak-php-client, symfony-keycloak-bundle |
| Depends on | TASK-022 |
| Implements | EPIC-004 AC9 (first half) |
| Size | S |

## What

Each README opens with a quickstart of at most 15 lines that works when it is copied as is. Everything else moves
to `docs/` and the README links to it. No content is dropped. A fact that `docs/` already holds is removed from the
README and not repeated.

- Stand: `git clone` → `make demo` → URLs and logins → `make e2e`. Running, flows, endpoints, failover, the load run,
  Xdebug and the permissions table move to `docs/stand/`.
- Client: install, then the shortest working call against the stand's `demo` realm with the stand's `backend` client.
  Architecture, error handling, the local user contract and the identifier example are already in `docs/`.
- Bundle: install, enable, minimal config, `keycloak:bootstrap`. Install, enabling the bundle and the autowirable
  services move to `docs/`.

Found while doing it (flashlight):

- the stand's README and `docs/README.md` still give client 0.1.0 and bundle 0.1.1 as the current versions;
- neither library is on Packagist, so a plain `composer require` fails: the quickstarts must add the VCS
  repository first;
- a plain `composer config repositories.x vcs <url>` fails without a GitHub token: Composer cannot use the API
  anonymously and falls back to an SSH clone. The quickstarts use `"no-api": true`, as the stand does;
- the bundle requires Symfony `^7.4`. A new `symfony/skeleton` installs 8.2 and `composer require` fails there.
  The quickstart and `docs/quick-start.md` state Symfony 7.4; Symfony 8 support is in the roadmap's hardening
  backlog for the owner.

## Acceptance

1. Each of the three READMEs starts, after the title and at most two sentences, with a quickstart of at most 15
   lines.
2. Each quickstart is run as written: the stand's from a fresh `git clone` in a separate compose project, the
   client's and the bundle's in an empty project against the stand.
3. No link in the changed files is broken.

## Checks

| Quickstart | Run | Result |
|---|---|---|
| Stand | `git clone` of the branch, `COMPOSE_PROJECT_NAME=kc-qs make demo`, then `make e2e` with a clone of the client next to it | green; e2e 46/46 |
| Client | empty project, the README's two commands, the README's script against that stand | installs client 0.4.0 and Guzzle; lists `service-account-backend` |
| Bundle | empty `symfony/skeleton` 8.2, the README's commands | `composer require` fails (bundle needs `^7.4`) |
| Bundle | empty `symfony/skeleton:7.4.*`, the README's commands, config and a minimal `App\Entity\User` | installs bundle 0.4.1; `keycloak:bootstrap`: `OK App\Entity\User` |
| Links | relative links and anchors in every changed file | none broken |

## Result

- Stand: README is the quickstart and a documentation map; `docs/stand/` holds running, checks and flows,
  permissions, failover and load runs. The stale 0.1.x version notes are replaced by the composer constraints.
- Client: README is the quickstart, next steps, documentation map, development commands. Nothing moved: every
  removed section was already in `docs/`.
- Bundle: README is the quickstart and next steps. Install, enabling the bundle and the Symfony requirement moved to
  `docs/quick-start.md`; the autowirable services and the two design notes to `docs/configuration.md`.
