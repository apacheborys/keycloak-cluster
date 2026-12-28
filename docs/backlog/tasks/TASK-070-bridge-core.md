# TASK-070. The bridge core (keycloak-bridge-core)

| | |
|---|---|
| Status | Done 2026-12-28 — keycloak-bridge-core #1 merged, released as 0.1.0 (tag and GitHub release; no Packagist); stand #73 |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Design | [TDD-005](../../architecture/tdd/TDD-005-bridge-core-and-laravel.md) §4.1, §4.2, §4.4, §5, §6 |
| Repos | `keycloak-bridge-core`, `keycloak-cluster` |
| Size | L |

## Goal

The framework-free code of the Symfony bundle 0.6.0 lives in `apacheborys/keycloak-bridge-core`. The two Eloquent
blockers of TASK-069 are removed, and the logic of the authenticator, the webhook controller and the event
commands exists without Symfony types. The bundle does not use the core yet (TASK-071).

## Done

- **Moved from the bundle, with namespace changes only:**
  - entity and attribute config, the config factory;
  - `LocalEntityMapper`, `CallsignedLocalUserMapper`;
  - the callsign prefixer;
  - the bootstrapper, the signing-key refresher;
  - the event classes, the cursor store.

  Their unit tests came with them. Two of these tests used `symfony/cache`'s `ArrayAdapter`; they now use a PSR-6
  pool for tests, so not even the dev dependencies include Symfony.
- **`KeycloakEventHandler` takes an `EventSinkInterface`.** `Psr14EventSink` is the PSR-14 one; the bundle will
  add its Messenger sink. The cache keys are unchanged, so ids remembered before an upgrade stay remembered.
- **`PropertyReaderInterface` and `ReflectionPropertyReader`** (TDD-005 §4.4). The default reader keeps the
  bundle's behaviour and messages. A test reader for undeclared attributes, as Eloquent has, maps `email`: the
  value the spike could not map.
- **`UserEntityConfig::fromArray()`** with the defaults and type checks of the bundle's Config tree. A test
  compares it with the full constructor call. `attributes_map` entries need only `property`, which was the
  spike's second blocker.
- **`Jwt\JwtRequestAuthenticator`**, with `AcceptedToken`, `JwtAuthenticationFailure` and `FailureReason`:
  - the checks run in the bundle's order, with the same log messages and the same redaction;
  - there are 10 reasons. The bundle's deprecated `signature_validation_failed` is not carried over;
  - the statuses are the same, and are hidden behind 401 when `exposeInfrastructureFailure` is false.
- **`Events\WebhookRequestHandler`**: the controller's 413, 401, 400, 500 and 200 answers, and its logs. The body
  is read through a closure, so a declared length over the bound is refused unread.
- **`Events\EventsCatchUp` and `Events\EventsReconciler`**: the commands' loops, returning results. Options and
  messages stay in each framework's command.
- **The quality baseline**, the same as the bundle's: `ci.yml` (manual runs only), the consumer install,
  PHP-CS-Fixer, PHPCS, PHPStan max, Rector, the dependency analyser, the coverage floor and Infection.
  - Infection runs on the whole source, not on a list of files.
  - Two fitness tests (TDD-005 §6.1): `composer.json` requires no framework, and no source file imports one.
- **README and CHANGELOG** (Unreleased).

## Checks

- **Local CI** (`make test REPO=keycloak-bridge-core`), green on PHP 8.4, 8.5 and 8.6:
  - 181 tests;
  - line coverage 98.3%, so the floor is set to 97;
  - covered-code MSI 94% on the whole source, so the floor is raised from 92 to 94.
- **What stays uncovered:** three defensive branches that no input reaches.
  - the identifier mapping is always added, so "must use property id" cannot fire;
  - `id` on a class that is not a `KeycloakUserInterface` is refused when the config is built;
  - empty role names are dropped before they are normalised.

## Notes for TASK-071

- The bundle maps `JwtAuthenticationFailure` to its exception, by reason code. The deprecated
  `signature_validation_failed` factory stays in the bundle until its removal.
- `UserEntityConfig` now refuses a blank realm. The bundle's tree already did (`cannotBeEmpty`), so only code
  that builds configs by hand can see this.
- The core keeps the bundle 0.6 cache-key prefixes `keycloak_bridge.event.` and `keycloak_bridge.catch_up.`.

## Five-role review (product-lifecycle-5-roles, 2026-12-28)

The first version of this section was written without running the review; the owner asked, and the review was
then run on the code.

- **Prototyper.**
  - Nothing is new beyond TDD-005 §4.2, and the spike's two blockers have tests.
  - `fromArray()` and the reader are proven only by unit tests. The Eloquent reader comes in TASK-072 and proves
    them against a real model.
- **Builder.**
  - **Found and fixed.** `WebhookRequestHandler` took an empty secret list or an empty secret without complaint.
    In the bundle its Config tree refuses both. Here the client's verifier threw `InvalidArgumentException` on
    every request instead, so each delivery got an uncaught 500 that the extension retries.
    - The constructor now refuses both, with a test.
    - The CHANGELOG notes it.
  - Parity with the bundle, checked line by line:
    - the webhook's length bound and answers;
    - catch-up saving the cursor per page, and the page limit;
    - the reconciler's paging and its second lookup.
  - The new tests found one misuse on the test side: `CallsignedLocalUserMapper` wraps only custom mappers,
    which is what the bundle does.
- **Sweeper.**
  - The core has no Symfony in `require` or `require-dev`.
  - Dead branches are listed above, not hidden.
  - The deprecated reason was dropped rather than moved.
  - A test stub (`AttributeBagUser`) is no longer `final`, so a test can subclass it.
- **Grower.** The README examples were checked against the code:
  - `KeycloakServiceInterface` includes the acceptance interface;
  - PSR-7's `getHeaderLine()` returns `''` for a missing header. That gives `token_not_provided` and a malformed
    signature (401), the same as a missing one.
- **Maintainer.**
  - Logs keep the bundle's redaction, and the webhook body is never logged.
  - The cache keys are unchanged.
  - Mutation testing covers all of `src`.
  - Deferred, no change from the bundle:
    - `ReflectionPropertyReader` builds the reflection on each read;
    - the reconciler keeps one id per Keycloak user in memory.

    Both are fine at the stand's sizes and are as fast as the bundle 0.6.0.
  - No release, tag or Packagist step is taken without the owner.
