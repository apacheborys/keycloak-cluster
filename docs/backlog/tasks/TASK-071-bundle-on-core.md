# TASK-071. The Symfony bundle on the core (0.7.0)

| | |
|---|---|
| Status | Done 2026-12-28 — bundle 0.7.0 released (symfony-keycloak-bundle #40); the stand runs on it (keycloak-cluster #75) |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Design | [TDD-005](../../architecture/tdd/TDD-005-bridge-core-and-laravel.md) §4.3, §5, §7 |
| Repos | `symfony-keycloak-bundle`, `keycloak-cluster` |
| Size | L |

## Goal

The bundle requires `apacheborys/keycloak-bridge-core` ^0.1 and keeps only the Symfony parts. An app written for
0.6 keeps working without changes, apart from Messenger handlers that name the two moved event classes (see
below).

## Done

- **The moved classes are deleted from the bundle.** These are the 15 classes listed in TDD-005 §4.2. Their tests
  live in the core now.
- **The bundle's classes delegate to the core:**
  - `KeycloakJwtAuthenticator` keeps its 0.6 constructor and builds the core's `JwtRequestAuthenticator` from
    it;
  - `KeycloakJwtAuthenticationException::fromFailure()` keeps the bundle's reasons, statuses and messages;
  - the webhook controller is a `WebhookOutcome` → `JsonResponse` shim;
  - the catch-up and reconcile commands keep their options and output, and run `EventsCatchUp` and
    `EventsReconciler`.
- **The Config tree builds the entity configs through `UserEntityConfig::fromArray()`.**
- **Compatibility until 0.8.0.** The stand found three of these gaps; the class aliases alone did not cover them.
  - `src/deprecated-aliases.php` (`autoload.files`) declares the 15 old names as soon as the autoloader loads.
    Eager loading is required because `instanceof`, `catch` and parameter types never autoload.
  - *Found by the stand.* `DeprecatedServiceIdsPass` keeps the 0.6 service ids as deprecated aliases. Without it,
    a constructor that type-hints an old name had no service to autowire: the stand's
    `KeycloakAuthenticatorFailureFlowCommand` failed this way. Symfony reports each use as a deprecation.
  - *Found by the stand.* `mapper:` given by the old `LocalEntityMapper` name still means the bundle's mapper.
    Without this, the bundle tried to autowire that mapper as a custom one.
  - *Found by the stand.* `Event\EventDispatcherSink` also dispatches `KeycloakUserReconciled` and
    `KeycloakUserMissing` under their old names, with a deprecation, when someone listens there. Symfony names an
    event after its object's class, so the stand's reconcile listener had stopped being called, without an
    error.
  - **Not covered: Messenger.** Messenger matches handlers and routing by class, and an alias is not a parent
    class. A handler that names one of the two moved events by its old name must be switched to the new name.
    The CHANGELOG says so.
- **Dependencies:**
  - added `apacheborys/keycloak-bridge-core` ^0.1 (vcs) and `symfony/event-dispatcher`;
  - `psr/cache`, `psr/event-dispatcher` and `ramsey/uuid` are no longer direct requirements, as the dependency
    analyser asked.
- **The deprecated `signature_validation_failed` reason** was announced for removal in 0.6, but 0.6 kept it. It
  now goes in 0.8.0, together with the aliases.
- **CHANGELOG** `[0.7.0]`: upgrade notes, with a table of old and new names. The docs now name the core
  classes.
- **Release commit.** The quick-start install and the upgrade notes add the core's VCS repository: Composer does
  not inherit repositories from dependencies, so `composer require` of 0.7.0 needs it until Packagist.

## Checks

- **Bundle local CI** green on PHP 8.4, 8.5 and 8.6 × Symfony 7.4 and 8.2. Numbers in the PR.
- **Stand, fresh clone** (`COMPOSE_PROJECT_NAME=kc-t71`). The bundle branch is installed as 0.7.0 through a path
  repository. The apps still use the 0.6 names, which tests the upgrade path:
  - `make demo` green;
  - `make demo-sf8` green;
  - `make events-flow` green on all five paths: webhook, catch-up, reconcile, SQS, Pub/Sub.

## Stand changes

- **#74: `scripts/ci-local.sh`.** The tar filter `[ -e "$f" ] && printf` returned 1 when the last file of a batch
  did not exist, such as a deletion not yet staged. With `pipefail`, every lane was then reported FAILED even
  though all its steps passed. The filter is now an `if`.
- **#74: TDD-005 §4.3, as built:**
  - why the aliases load eagerly;
  - PHPStan resolves the old names but reports no deprecation, so the CHANGELOG is the notice.
- **The pin PR, after the 0.7.0 release:**
  - both apps require bundle `^0.7` and add the core's VCS repository; the locks add core 0.1.0;
  - the apps import the moved classes by their core names;
  - `tests/JwtPolicy/shared-policy.php` (both apps) reads private properties of the bundle's authenticator, a
    white-box test and not API. It now reads the acceptance policy from the core authenticator inside it.
- **Checked on a fresh clone of the pin branch** (`COMPOSE_PROJECT_NAME=kc-t71b`, bundle 0.7.0 and core 0.1.0
  from their GitHub tags): `make demo`, `make demo-sf8` and `make events-flow` green, all five event paths.
  - *Stand quirk, seen in this run; not from this change.* `events-flow` after `demo-sf8` recreated the Keycloak containers for the
    events overlay, and nginx kept their old addresses (`no live upstreams`), so `make wait` timed out. Restarting
    nginx fixed it. Recorded in the roadmap review log as deferred.

## Five-role review (product-lifecycle-5-roles, 2026-12-28)

- **Prototyper.** Nothing new beyond TDD-005 §4.3. The stand was the experiment: running the 0.6 apps unchanged
  found three gaps that unit tests did not show.
- **Builder.**
  - **Found and fixed.** The `messenger_bus` path had lost its test, which moved to the core along with
    `KeycloakEventHandler`. `MessengerEventSinkTest` replaces it.
  - Each stand finding now has a test that fails without its fix. This was checked for the mapper name by
    removing the fix.
- **Sweeper.**
  - The authenticator lost its copies of the checks, the logging and the redaction: one copy now, in the core.
  - `UserEntityConfigFactory` stays a service only for its 0.6 id. Nothing in the bundle uses it now; it goes
    with the aliases in 0.8.0.
- **Grower.**
  - **Found and fixed.** `docs/keycloak-events.md` named the moved interfaces without a namespace. It now says
    where they live.
  - An app that only configures the bundle needs no change, and the CHANGELOG lists every manual step.
- **Maintainer.**
  - No breaking change without notice. The one manual step, Messenger handlers, is written down.
  - Every deprecation goes through Symfony's deprecation channel.
  - The eager aliases load 15 small core classes on every request, which costs little next to the bundle's own
    boot.
  - Logs and redaction are the core's, checked by its tests and by the stand's JWT policy and failure flows.
  - No release, tag or Packagist step is taken without the owner.

## Five-role review of the release and the pin (product-lifecycle-5-roles, 2026-12-28)

- **Prototyper.** Nothing to explore: the pin repeats the fresh-clone check of 0.7.0 on the released tags.
- **Builder.** No old class name is left in the apps' `src`, `tests` or `config`. The clone runs printed no
  deprecation. `composer audit` of both locks finds no advisory.
- **Sweeper.** The lock diff only adds the core and raises the bundle. `shared-policy.php` stays identical in both
  apps, as `check-app-drift.sh` requires.
- **Grower.**
  - **Found and fixed.** The bundle README's install lacked the core's VCS repository, so `composer require` of
    0.7.0 from the README needed a step it did not show (the quick-start got it in the release commit).
    symfony-keycloak-bundle #41 adds it. The README commands, run in an empty project, install client 0.8.0,
    core 0.1.0 and bundle 0.7.0.
  - **Found and fixed.** `docs/stack.md` still named bundle 0.6.0 and had no core row; the roadmap's M7 row now
    names the releases.
- **Maintainer.**
  - `shared-policy.php` reads private properties: a white-box check of the stand, not API, and it breaks loudly
    when the bundle changes them.
  - Deferred: nginx keeps old Keycloak addresses after the events overlay recreates the nodes (roadmap log).
