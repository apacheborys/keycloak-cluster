# 0010. The stand proves each supported Symfony line with its own app

## Status

Accepted (2026-12-25, owner decision)

## Context

The bundle required Symfony `^7.4`. A new `symfony/skeleton` installs 8.2, so a new project could not install it
(found in TASK-029). The libraries' unit tests can run on both lines, but they do not show that a real application
works: a Kernel, Flex recipes, the security firewall, Doctrine, the console and the HTTP endpoints on Symfony 8.

The stand's only app (`symfony/`) is pinned to Symfony 7.4.

## Alternatives

| Option | For | Against |
|--------|-----|---------|
| A. Second app `symfony8/`, its own code | Each app can follow its line's syntax and recipes; an adopter sees a real Symfony 8 app | The flows exist twice; a change to one is not made to the other by itself |
| B. Second app shell sharing `symfony/src` | No duplicated flow code | Both apps must stay on code that both lines accept; a Symfony 8 idiom cannot be shown |
| C. Bundle CI on Symfony 8 only | Cheapest | No proof that a real application works |

## Decision

We will (owner, 2026-12-25):

- add `symfony8/`, a second Symfony app on the stand that runs the same commands and flows on Symfony 8;
- start it as a full copy of `symfony/` and let the two evolve as separate code from then on, because Symfony 8 may
  need different syntax and configuration;
- run it by a separate target, `make demo-sf8`; `make demo` stays on the Symfony 7.4 app;
- keep option C as well: the bundle CI runs every PHP version on Symfony 7.4 and on Symfony 8.

`symfony8` is a compose service in profile `sf8`, on port 8008 (`SYMFONY8_PORT`), with its own database
`symfony8`. It uses the same realm, client and callsign as the 7.4 app; the flows create uniquely named users and
clean up, so the two apps never run against each other's data.

## Consequences

- A flow change must be made in both apps, or the difference recorded. Drift is allowed only where a Symfony line
  needs it.
- `make demo-sf8` needs the main stand (Keycloak bootstrapped) and adds a container and a database.
- When Symfony 7.4 support ends, `symfony/` is removed or moved to the next line.

## Compliance

- `make demo-sf8` green before a bundle release and when a flow changes.
- Bundle CI: PHP 8.4, 8.5, 8.6 × Symfony 7.4, 8.2 (`make test REPO=symfony-keycloak-bundle`).

## Notes

- Author: Claude, for the owner
- Created: 2026-12-25
- Approved by / date: owner, 2026-12-25 (full copy, then separate code; separate target)
- Related: TASK-029 (finding), TASK-032, EPIC-004
- Last modified: 2026-12-25
