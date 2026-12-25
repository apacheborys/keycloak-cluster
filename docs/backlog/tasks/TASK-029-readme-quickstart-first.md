# TASK-029. README: quickstart first

| | |
|---|---|
| Status | In progress |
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
  repository first.

## Acceptance

1. Each of the three READMEs starts, after the title and at most two sentences, with a quickstart of at most 15
   lines.
2. Each quickstart is run as written: the stand's from a fresh `git clone` in a separate compose project, the
   client's and the bundle's in an empty project against the stand.
3. No link in the changed files is broken.

## Checks

| Quickstart | Run | Result |
|---|---|---|

## Result
