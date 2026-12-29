# TASK-077. keycloak-psr15-middleware 0.1.0

| | |
|---|---|
| Status | Done 2026-12-29: keycloak-psr15-middleware #1 merged by the owner; 0.1.0 released |
| Epic | [EPIC-009](../epics/EPIC-009-laravel-and-yii3-bridges.md) (milestone M7) |
| Design | [TDD-006](../../architecture/tdd/TDD-006-psr15-middleware-psr16-and-yii3.md) §4.3 (accepted 2026-12-29) |
| Repos | `keycloak-psr15-middleware`; this stand (docs) |
| Size | S |

## Goal

Any PSR-15 stack (Yii3, Mezzio, Slim) accepts Keycloak access tokens and the signed events webhook, and answers
as the Symfony bundle and the Laravel bridge do.

## Done

- **`KeycloakAuthenticationMiddleware`.**
  - It reads the `Authorization` header and calls the core's `JwtRequestAuthenticator`.
  - An accepted request goes on with the attribute `AcceptedToken::class`.
  - A refusal does not reach the next handler. It answers JSON `{"message": "Authentication failed.", "reason":
    "<code>"}` with `FailureReason::statusCode()`: 401, or 403, 429, 502 and 503 for Keycloak failures. With the
    exposure off, every refusal is 401.
  - `withIdentity($attribute, $resolve)` also sets the app's user. A resolver that returns `null` refuses the
    request with `local_user_not_found` (401).
  - It logs nothing: the core's authenticator already logs the reason and the token's fingerprint.
- **`KeycloakWebhookHandler`** on the core's `WebhookRequestHandler`.
  - It passes the three headers.
  - It reads the body in 8 KiB chunks up to one byte over the 64 KiB bound, rewinding a stream that was already
    read.
  - It answers the outcome as JSON.
- **The quality baseline of keycloak-bridge-core**: PHP-CS-Fixer and PHP_CodeSniffer, PHPStan max, Rector, the
  dependency analyser, a consumer install, a coverage floor of 97% and Infection. The mutation floor is 100%,
  which is what the suite reaches. `ci.yml` runs on manual dispatch only, as in the other repositories, so the
  push started no workflow.
- **The README** covers the answers, the identity, the webhook, and the Mezzio and Slim wiring. The CHANGELOG has
  an Unreleased section.

### As built, compared with TDD-006 §4.3.1

The constructor also takes the resolver: `resolveIdentity:` with the attribute `identity` by default.
`withIdentity()` names the attribute. The design kept the two apart and checked that they were given together.
That check had no case a caller could reach that the simpler form does not cover, and Infection showed its
condition as an equivalent mutant.

## Checks

- **Tests** use `nyholm/psr7` in dev only:
  - every failure reason, with exposed and hidden statuses;
  - the default exposure;
  - the token attribute, the identity in both forms, no local user, and a blank attribute name;
  - the webhook: dispatched, duplicate, changed body, missing signature, body that is not an envelope, a
    declared length over the bound (body not read), an undeclared long body (read only to 65,537 bytes), and a
    body already read.
- **Fitness test**: no framework and no PSR-7 implementation in `require` or in `src`.
- **Local CI** (`make test REPO=keycloak-psr15-middleware`): PHP 8.4, 8.5 and 8.6 green, 36 tests, line coverage
  98%, covered MSI 100%.
- **Not run here: a real Keycloak.** The middleware runs against the stand in TASK-078 (the Yii3 bridge) and
  TASK-079 (the stand's `yii3` app, with the outage check).

## Five-role review (product-lifecycle-5-roles, 2026-12-29)

- **Prototyper.** The spike's shortcuts are gone: the status comes from the core, not from a reason prefix, and
  the body is the other adapters'. The real-Keycloak check is still open and named above.
- **Builder.**
  - Each reason and status is tested through the real core authenticator; only the signature check is faked.
  - A resolver's exception is not caught: it is the app's error, not a refusal. The README says so.
  - Several `Authorization` headers are joined by PSR-7 and refused as `malformed_token`.
- **Sweeper.**
  - Infection removed two things: JSON flags with no effect on ASCII bodies, and the pair check (above).
  - The review also removed a `TOKEN_ATTRIBUTE` constant that only repeated `AcceptedToken::class`.
  - Three classes; `JsonResponse` is internal.
- **Grower.** A Mezzio or Slim app adds a dozen lines of wiring and gets the same answers as the Symfony and
  Laravel apps. Clients can rely on the `reason` codes across all three.
- **Maintainer.**
  - The body bound holds for chunked requests.
  - No token, body or secret is logged.
  - No framework dependency, so a framework upgrade cannot break the package.
  - The package's first release is 0.1.0, with the owner's approval.

## Next

1. ~~The owner merges keycloak-psr15-middleware #1 and approves the 0.1.0 release.~~ Done 2026-12-29. At the
   release, the repository got the `main` and `tags` rulesets and the Actions limits of the other repositories
   (selected actions only, read-only workflow token): they had not been copied when it was created.
2. TASK-078: `yii3-keycloak-bridge` 0.1.0, which starts by proving the `yiisoft/config` plugin.
