# TASK-047. Client: clear the PHPStan test baseline

| | |
|---|---|
| Status | Done 2026-12-26 — keycloak-php-client#48 merged |
| Epic | EPIC-007, item 9 (sweeper pass) |
| Repos | keycloak-php-client |
| Size | M |

## What

- The baseline from TASK-040 is gone: 142 entries covering 208 errors (214 at TASK-040, and TASK-044 removed some).
  `phpstan-baseline.neon` and its include are deleted. PHPStan at `max` passes on `src`, `tests` and `scripts` with
  no baseline.
- Only tests change:
  - **Typed data providers:** `@param` and `@return` shapes, plus a `phpstan-type` alias for the cache policy
    arguments.
  - **Typed helpers instead of reads on `mixed`:**
    - `argOf()` reads a recorded call's argument as the expected class, through a `class-string<T>` template;
    - `jsonField()` reads one value from a JSON request body;
    - a node walker reads decoded user-profile JSON;
    - `textOf()` in the mock router.
  - **Narrowing** for the outputs of openssl functions that write through reference parameters (signature, CSR,
    PEM).
  - **Always-true type checks** are either removed or replaced by checks of behaviour:
    - the factory makes no HTTP calls;
    - login and refresh return exactly the response the client received;
    - the access token keeps its raw value;
    - the verifier does not implement the acceptance contract (`class_implements`).
  - **Other changes:**
    - `method_exists()` on a known class became `ReflectionClass::hasMethod()`;
    - `http_get_last_response_headers()` replaces the magic `$http_response_header`;
    - a stale docblock is removed;
    - `PasswordDtoTest` uses `PHP_BCRYPT`.
- **Inline ignores left: 7, each with a reason.**
  - 6 `argument.type`: tests that pass a wrong type on purpose, as an untyped caller would.
  - 1 `classConstant.deprecated`: the deprecated `HashAlgorithm::BCRYPT` alias must keep working.

## Checks

- `composer check` is green (721 tests).
- `scripts/ci-local.sh` is green on PHP 8.4, 8.5 and 8.6, coverage and mutation included.
- Client e2e: 47/47.

## Review (five roles)

- **Builder:**
  - types are proven in the tests themselves;
  - a wrong recorded argument fails an assertion instead of a fatal error;
  - no findings.
- **Sweeper:**
  - redundant checks and a `mixed` clone helper are removed;
  - no findings.
- **Grower:**
  - with no baseline, a new type error shows up on its own;
  - no findings.
- **Maintainer:**
  - the magic response-header variable is replaced by the PHP 8.4+ function;
  - the mock router's fallbacks match the old casts for the scenarios it receives;
  - no findings.
- **Deferred:** none.
