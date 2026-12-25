# TASK-041. PHP libraries: Rector quality sets on src and tests

| | |
|---|---|
| Status | Done 2026-12-25 — keycloak-php-client#42 and symfony-keycloak-bundle#26 merged |
| Epic | EPIC-007, item 2 |
| Repos | keycloak-php-client, symfony-keycloak-bundle |
| Size | S |

## What

- **The same `rector.php` in both libraries**, on `src` and `tests`:
  - the PHP sets;
  - the prepared sets `deadCode`, `codeQuality`, `typeDeclarations`, `privatization`, `codingStyle` and
    `phpunitCodeQuality`, plus `symfonyCodeQuality` in the bundle;
  - `withImportNames` (imports instead of fully qualified names, unused imports removed).

  CI already runs `rector process --dry-run`, so the sets are enforced from now on.
- **Applied once:** client 22 files, bundle 8. The changes are refactors with no behaviour change:
  - two private parameters that were never read are gone. Errors already carry the method and URI, which hold the
    realm;
  - redundant variables, `@var` and `@param` tags are gone;
  - typed closures;
  - first-class callables;
  - imports instead of fully qualified names;
  - `readonly` on test fixtures.
- **Rules skipped**, each with its reason in `rector.php`:

| Rule | Why skipped |
|---|---|
| `PreferPHPUnitThisCallRector` | It contradicts PHPStan's strict rule (TASK-040): tests call PHPUnit's static methods as `self::` |
| `ExplicitNullableObjectInstanceRector`, `FlipNegatedTernaryInstanceofRector` | `=== null` says what it means; an `instanceof` against the declared type is longer and says less |
| `StringCastAssertStringContainsStringRector` | It adds `(string)` casts in assertions, which hide the value's type |
| `NarrowWideUnionReturnTypeRector` | It narrows a PSR test stub away from the interface's return type |
| `SortCallLikeNamedArgsRector` | Named arguments are ordered for the reader |
| `NarrowObjectReturnTypeRector` (bundle) | It would narrow the public authenticator's return types and fix them in the public API |
| `RemoveEmptyClassMethodRector` on `KeycloakJwtUser` (bundle) | `eraseCredentials()` is required by `UserInterface` on Symfony 7.4 |

- `earlyReturn` and `instanceOf` are deprecated in Rector 2.9. Their rules now live in `codeQuality` and
  `codingStyle`.
- No release is needed: nothing public changed. The change ships with the next release.

## Checks

- `make test REPO=keycloak-php-client`: green on PHP 8.4, 8.5 and 8.6 (610 tests).
- `make test REPO=symfony-keycloak-bundle`: green on 6 lanes (162 tests).
- `make e2e` with the changed client: 47/47.

## Review (five roles, 2026-12-25)

| Role | Finding | Outcome |
|---|---|---|
| Prototyper | No shortcuts | — |
| Builder | Refactors only; covered by the full suites and the e2e | ✓ |
| Sweeper | Dead parameters and redundant code removed; harmful rules skipped with reasons | ✓ |
| Grower | Nothing user-visible | — |
| Maintainer | The constraint `rector/rector ^2.0` allowed versions without the sets this config uses | Raised to `^2.9` |
| Maintainer | The libraries commit no lock file, so a new Rector minor can add rules to a set and fail `--dry-run` on a fresh install | Accepted: such a failure is a prompt to apply or skip the new rule. Revisit if it becomes noisy (EPIC-007 item 6, dependency hygiene) |
