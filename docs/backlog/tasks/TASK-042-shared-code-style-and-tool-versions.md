# TASK-042. PHP libraries: one code style, applied by a fixer; the same tool versions

| | |
|---|---|
| Status | Done 2026-12-25 — keycloak-php-client#43 and symfony-keycloak-bundle#27 merged; bundle released as 0.5.2; stand apps on `^0.5.2` (suite, suite-sf8, legacy-hash green) |
| Epic | EPIC-007, item 3 |
| Repos | keycloak-php-client, symfony-keycloak-bundle, keycloak-cluster (`scripts/ci-local.sh`) |
| Size | S |

## What

- **PHP CS Fixer, PER-CS 2.0** (the successor of PSR-12), with risky rules on, plus:
  - `declare_strict_types`;
  - ordered and unused imports;
  - `strict_comparison`;
  - a few PHPDoc rules.

  The same `.php-cs-fixer.dist.php` in both libraries, on `src` and `tests`. `composer cs:fix` applies the style, so
  nobody fixes it by hand. It was applied once: client 131 files, bundle 24, layout only. `strict_comparison` found
  no loose comparison.
- **PHP_CodeSniffer keeps only what the fixer does not check:**
  - a hard 120-character line limit, with two test-vector files exempt (hashes cannot be split);
  - PSR-1 naming and side effects;
  - forbidden debug functions (`var_dump`, `dump`, `dd`, `print_r`).

  The PSR-12 layout sniffs are gone, because they contradict PER-CS 2.0 (for example `{}` for an empty body). The
  same `phpcs.xml` is used in both libraries. The client now checks `tests` too: 15 long lines were wrapped.
- **`composer cs:check`** runs both tools. It replaces `composer phpcs` in `composer check`, in CI ("Code style") and
  in `scripts/ci-local.sh`, which falls back to `phpcs` on older branches.
- **PHP CS Fixer on PHP 8.6.** It supports syntax up to PHP 8.5. `setUnsupportedPhpVersionAllowed(true)` lets the
  8.6 lane run `check`, which never writes. `cs:fix` is meant for 8.4 or 8.5, as the config says.
- **Tool versions aligned.** The bundle moves to PHPUnit `^13.5` (from `^11`) and PHP_CodeSniffer `^4.0` (from
  `^3.10`), as the client has. Five deprecated `expectExceptionMessage()` calls in the bundle are replaced, as in
  TASK-040.

## Found on the way

- Bundle: `UnsupportedPasswordHasher` said "the password hash of hasher "App\Entity\User"" when no hasher was
  configured for the user's class. The message now names the `security.password_hashers` entry, and for an
  unconfigured class it names the user class (`forUserClass()`). Patch; the message is not an API.

## Checks

- `make test REPO=keycloak-php-client` is green on PHP 8.4, 8.5 and 8.6 (610 tests), and
  `make test REPO=symfony-keycloak-bundle` is green on 6 lanes (162 tests). Both include the code-style step on
  PHP 8.6.
- `make e2e` with the changed client: 47/47.

## Review (five roles, 2026-12-25)

| Role | Finding | Outcome |
|---|---|---|
| Prototyper | No shortcuts | — |
| Builder | Only the layout changed. No loose comparison was found, and `declare_strict_types` added the declaration only to the new config file | ✓ |
| Sweeper | Sniffs that repeated or contradicted the fixer are removed; one config per tool, the same in both libraries | ✓ |
| Grower | The bundle's export error now says what is unconfigured | Ships with the next bundle patch |
| Maintainer | The fixer runs `check` only on PHP 8.6; PHPUnit `^13.5` is a dev dependency; `ci-local` falls back to `phpcs` on older branches | ✓ |
