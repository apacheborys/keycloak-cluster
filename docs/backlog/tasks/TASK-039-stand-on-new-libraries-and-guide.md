# TASK-039. Stand on client 0.5 and bundle 0.5; migration guide; epic review

| | |
|---|---|
| Status | In review — stand PR (branch `feat/task-039-stand-on-new-libraries`) |
| Epic | EPIC-005 |
| Repo | keycloak-cluster |
| Depends on | TASK-036, TASK-038 |
| Implements | ADR 0011; TDD-003 §4.7, §5 |
| Size | S |

## What

- **Both apps** (Symfony 7.4 and 8) require client `^0.5` and bundle `^0.5`, and the locks are updated.
- **The functional suite** runs one user with a plain password, then one per provider id: `php-argon2`,
  `php-bcrypt`, `symfony-message-digest`, `symfony-pbkdf2`, `md5`. `KeycloakPasswordDtoFactory` builds each DTO with
  the client's named constructors, on purpose, to show every id.
- **New `keycloak:password-export:flow`** (part of the advanced suite). The flow starts from a Symfony user: the
  stand's `security.yaml` declares hashers, and `LocalUser` carries the stored hash, its salt and its named hasher.
  `PasswordHashExporter` builds the credential, and the user logs in with the original password. Scenarios:
  - `auto`;
  - legacy `sha512` with a salt;
  - legacy `pbkdf2` with a salt;
  - `migrate_from` before the re-hash;
  - a user without a hash, which is refused.
- **Migration guide.** `docs/use-cases/01-migrating-existing-users-to-keycloak.md` is rewritten. It covers the
  provider and its admin-console check, the ids and aliases, the limits, the first-login re-hash, the exporter, the
  fallback for users without an exportable hash, and upgrading from extension 0.0.1 and client 0.4.
- **Docs:** `docs/stand/checks.md`.

## Acceptance criteria

- `make suite` and `make suite-sf8` are green on the new libraries: 6 functional scenarios and 4 export scenarios.
- `make legacy-hash` stays green.
- From a fresh clone, `make demo` and `make demo-sf8` are green.

## Tests

- Main stand: `make suite`, `make suite-sf8` and `make legacy-hash`, all green.
- A fresh clone with a separate project name passed `make demo` and `make demo-sf8` (see the review log).
