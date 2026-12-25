# TASK-040. PHP libraries: PHPStan at `max` with strict rules, src and tests

| | |
|---|---|
| Status | Done 2026-12-25 — keycloak-php-client#41 and symfony-keycloak-bundle#25 merged; both released as 0.5.1; the stand runs 0.5.1 |
| Epic | EPIC-007, item 1 |
| Repos | keycloak-php-client, symfony-keycloak-bundle |
| Size | M |

## What

- **Both libraries.** PHPStan `level: max` on `src` and `tests`, with `phpstan-strict-rules`,
  `phpstan-deprecation-rules` and `phpstan-phpunit`, loaded by `phpstan/extension-installer`.
- **Client.**
  - `phpstan-beberlei-assert` lets PHPStan see the `Assert::that()` checks. Without it, every checked value
    still looked `mixed`, and the code carried `@var` casts and `@phpstan-ignore` lines to cover that up.
  - Removed:
    - the global ignore `missingType.iterableValue`;
    - 3 inline ignores;
    - about 30 `@var` tags that the checks make redundant;
    - useless casts.
  - The errors that remain in tests (214, all about reading decoded JSON in assertions) are listed in
    `phpstan-baseline.neon`. The baseline may only shrink: PHPStan fails on an entry that no longer matches.
    Clearing it is EPIC-007, item 9.
- **Bundle.** No baseline. One scoped ignore with a reason: Symfony 8.1 deprecates HttpKernel's
  `BundleInterface` in `registerBundles()`, and its replacement does not exist on Symfony 7.4.

## Findings fixed on the way (behaviour)

| Repo | Finding | Fix |
|---|---|---|
| client | The PHPDoc of `JwtPayload::$resourceAccess` described a `backend` client that no token has. Roles in `realm_access` and `resource_access` were not checked to be strings, and clients other than `account` were not checked at all | Every client entry is checked: string id, `roles` a list of strings. The type is now `array<string, array{roles: list<string>}>` |
| client | `clientHost`, `clientAddress` and `client_id` reached typed properties unchecked; a non-string `sub` or realm `id` reached `Uuid::isValid()` | Each one is checked first. A malformed token gets the usual assertion error instead of a `TypeError` |
| client | Endpoints returning an object passed `array<mixed>` to mappers that need string keys | `KeycloakHttpCore::mapJsonObjectResponse()` rejects a non-object body as `KeycloakInvalidResponseException` |
| bundle | `KeycloakJwtAuthenticationException::__unserialize()` trusted its input's shape | It checks the shape and throws `UnexpectedValueException` on malformed data |
| client | PHPUnit 13.5 deprecates `expectExceptionMessage()` | `expectExceptionMessageIs()`, or `…IsOrContains()` where a test checks only part of the message; `phpunit/phpunit ^13.5` |

## Seen, not changed here

- `JwtPayload` rejects a token without `resource_access.account`. Keycloak adds it through the default roles, but a
  realm can remove them. This is an existing behaviour, recorded for EPIC-007 item 9.
- The bundle uses PHPUnit `^11` and PHP_CodeSniffer `^3.10`; the client uses `^13.5` and `^4.0`. Aligning them is
  EPIC-007 item 3.

## Checks

- `make test REPO=keycloak-php-client` is green on PHP 8.4, 8.5 and 8.6 (610 tests).
- `make test REPO=symfony-keycloak-bundle` is green on 6 lanes (162 tests).
- Stand on 0.5.1 (both apps, `^0.5.1`): `make suite`, `make suite-sf8` and `make legacy-hash` are green.
- `make e2e` with the changed client: 47/47 on the stand. It caught two more partial-message assertions, which are
  now fixed.

## Review (five roles, 2026-12-25)

| Role | Finding | Outcome |
|---|---|---|
| Prototyper | The test baseline is a shortcut | Shrink-only, tracked in EPIC-007 item 9 |
| Builder | Token and response values were used before they were checked | Fixed; covered by tests (7 malformed-claim cases, object and list bodies, the exception round trip) |
| Sweeper | The bundle's `is_string` role checks now repeat the client's checks | They stay while the bundle accepts client 0.5.0; remove them when it requires 0.5.1 (EPIC-007 item 9) |
| Grower | No user-visible change: the authenticator already catches `Throwable`, so a bad token still gets 401 | — |
| Maintainer | Compatibility | Patch releases 0.5.1. The only tokens now rejected are ones Keycloak never issues. Neither repository commits its lock file |
