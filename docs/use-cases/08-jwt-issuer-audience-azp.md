# JWT acceptance: iss, aud and azp

## Run the demonstration

```bash
docker compose exec -e XDEBUG_MODE=off symfony php bin/console keycloak:jwt-policy:demo
# Equivalent Composer shortcut:
docker compose exec symfony composer keycloak:jwt-policy
```

The default command runs 12 scenarios and prints a table containing the token's
`iss`, `aud`, `azp`, the application's issuer/audience allowlists, the technical
verification result, and the client acceptance / Symfony authentication status.

The demo generates an ephemeral RSA key and certificate, signs real JWTs, and
runs the actual client verifier and bundle authenticator. Discovery and JWKS are
served by an in-memory PSR-18 transport. It never connects to Keycloak or
PostgreSQL and does not change server configuration. These tokens are demo-only;
the running HTTP firewall will not trust their keys or issuer.

`VALID` in the technical column means parsing, temporal claims, discovery issuer
consistency and the RSA signature passed. It does not imply the application's
issuer/audience policy passed. A token with a valid signature can still be
rejected because it targets another API or comes from an unlisted realm.

| Scenario | Client / Symfony |
| --- | --- |
| `iss=A`, `aud="orders-api"`, `azp="frontend"` | ACCEPT / 200 |
| `aud=["account", "orders-api"]` | ACCEPT / 200 |
| `aud=["orders-api"]` | ACCEPT / 200 |
| Same issuer/audience, `azp="batch-client"` | ACCEPT / 200 |
| `aud="account"`, `azp="orders-api"` | REJECT / 401 |
| Missing `aud`, `azp="orders-api"` | REJECT / 401 |
| Same host, different realm `iss=B` | REJECT / 401 |
| Explicitly add B to `allowed_issuers` | ACCEPT / 200 |
| Configure several accepted API audiences | ACCEPT / 200 if at least one matches |
| `aud="Orders-API"` | REJECT / 401 (case matters) |
| Configured issuer has an extra trailing slash | REJECT / 401 (exact comparison) |
| Edit the JWT payload after signing | REJECT / 401 (signature fails) |

A is `https://jwt-demo.invalid/realms/trusted`; B is
`https://jwt-demo.invalid/realms/other`. Expected rejections count as successful
matrix checks. The command exits 0 only when all 12 expectations match.

## Change the token and the application policy

Use `--single`, or supply any claim/policy option. These examples sign new demo
tokens; editing a real JWT would invalidate its signature.

```bash
# Receiving API differs from requesting client: accepted.
docker compose exec -e XDEBUG_MODE=off symfony php bin/console keycloak:jwt-policy:demo \
  --single --audience=orders-api --azp=frontend --allow-audience=orders-api

# azp is the API name, but aud targets account: rejected (exit 1).
docker compose exec -e XDEBUG_MODE=off symfony php bin/console keycloak:jwt-policy:demo \
  --audience=account --azp=orders-api --allow-audience=orders-api

# Multiple token audiences and multiple allowed API audiences: accepted.
docker compose exec -e XDEBUG_MODE=off symfony php bin/console keycloak:jwt-policy:demo \
  --audience=account --audience=orders-api \
  --allow-audience=billing-api --allow-audience=orders-api

# A second realm must be explicitly trusted: accepted.
docker compose exec -e XDEBUG_MODE=off symfony php bin/console keycloak:jwt-policy:demo \
  --issuer=https://jwt-demo.invalid/realms/other \
  --allow-issuer=https://jwt-demo.invalid/realms/trusted \
  --allow-issuer=https://jwt-demo.invalid/realms/other
```

`--audience-array` forces the one-element array representation. `--no-audience`
omits the claim. `--tamper` changes the payload after signing. `--json` produces a
machine-readable report containing only these three claims, configuration and
results; it never includes the raw JWT or signing key.

Offline discovery is available only for A and B. Other issuer URLs can fail
technical discovery even when explicitly allowed; use A/B for offline policy
experiments and real-token mode for an actual Keycloak issuer.

A rejected single-token example exits 1. Invalid input/configuration exits 2.
CLI policy overrides affect only that command process, not the HTTP firewall.

## Configure a Symfony application

```yaml
# symfony/config/packages/keycloak_bridge.yaml (fragment)
parameters:
  keycloak.allowed_issuers: ['%env(KEYCLOAK_BRIDGE_TOKEN_ISSUER)%']
  keycloak.allowed_audiences: ['%env(KEYCLOAK_BRIDGE_AUDIENCE)%']

keycloak_bridge:
  security:
    allowed_issuers: '%keycloak.allowed_issuers%'
    allowed_audiences: '%keycloak.allowed_audiences%'
```

For this stand, set the following in the root `.env`, then recreate Symfony:

```dotenv
KEYCLOAK_BRIDGE_TOKEN_ISSUER=http://localhost:8080/realms/master
KEYCLOAK_BRIDGE_AUDIENCE=orders-api
```

```bash
docker compose up -d symfony
```

The default audience remains `account` to support the stand's existing sample
flows. `account` identifies Keycloak's account API; a real application should
configure its own resource audience and arrange for Keycloak to issue it.
The offline matrix intentionally uses `orders-api` independently of this default.

Edit the two `keycloak.allowed_*` parameters in this file when configuring
several allowed values. The firewall, debug endpoints and CLI all receive these
same lists; the command also preserves the configured infrastructure-failure
status policy. Both lists must contain at least one
non-blank string. They come from trusted application configuration, never from
the JWT being checked. `base_url` and `client_id` configure connections and
client credentials; they do not establish which JWT issuers/audiences to accept.

The underlying client call is:

```php
$accepted = $keycloak->verifyJwt(
    jwt: $rawJwt,
    allowedIssuers: ['http://localhost:8080/realms/master'],
    allowedAudiences: ['orders-api'],
);
```

There is no `allowed_azp` setting in these libraries. `azp` identifies the
requesting client. It neither satisfies nor overrides the `aud` check. If an API
must restrict which clients may call it, that requires a separate explicit
application rule in addition to JWT acceptance.

## Issue the audience in Keycloak

In the relevant realm, create the resource client `orders-api`. Configure an
**Audience** mapper on a client scope with **Included Client Audience** set to
`orders-api` and **Add to access token** enabled. Attach that scope to the
requesting client (for example `frontend`) as a default scope, or as an optional
scope requested during token acquisition. **Included Custom Audience** can be
used for an audience value that is not a Keycloak client ID. Several audience
mappers may produce several values in `aud`.

Request a fresh access token after changing mappers. The requesting client can
remain `frontend` (`azp`), while `aud` includes `orders-api`. This is the intended
separation between the caller and the receiving resource.

See the [Keycloak audience documentation](https://www.keycloak.org/docs/26.2.5/server_admin/index.html#_audience)
for hardcoded audiences and the separate role-based Audience Resolve mapper.

## Check your real token

Save only the raw access token to a file, or pipe it through stdin. Avoid putting
it in command-line arguments. Only the `iss`/`aud`/`azp` excerpt is printed.
Non-string values (except string arrays in `aud`) are omitted and described in
`invalid_claim_types`; arbitrary nested data is never echoed. `--token-file`
accepts regular local files or stdin, with a 1 MiB limit, and rejects URL/stream wrappers.

```bash
cat /tmp/access-token.jwt | docker compose exec -T -e XDEBUG_MODE=off symfony \
  php bin/console keycloak:jwt-policy:demo --token-file=-

# Try a different receiving API policy without changing the running firewall:
cat /tmp/access-token.jwt | docker compose exec -T -e XDEBUG_MODE=off symfony \
  php bin/console keycloak:jwt-policy:demo --token-file=- \
  --allow-issuer=http://localhost:8080/realms/master --allow-audience=orders-api
```

Real-token mode uses the configured Keycloak discovery/JWKS and real application
identifier mappings. It does not mint tokens, log in users, or alter any realm.
Technical verification is not called separately in this mode: application policy
rejection is allowed to stop verification before network access. The client
still performs technical verification for accepted issuer/audience claims.

A token accepted by the client can still receive a Symfony 401 if the configured
local identifier claim (normally `external_user_id`) is absent. The table shows
both results; read the printed reason to distinguish this from JWT rejection.

The existing `/api/keycloak/verify` and `/api/keycloak/me` routes now apply the
same configured issuer/audience policy. Existing functional flows no longer
retry with an issuer derived from the token after a trust failure.

## Regression checks

```bash
python3 scripts/test-jwt-policy-demo.py
```

The fifteen checks run in Docker with dedicated unusable database credentials
(`jwt_policy_test` on `127.0.0.1:1`), a Keycloak URL under `unused.invalid`, and
no-access test client credentials. An accidental database or live-Keycloak call
therefore cannot touch the development stand. These checks cover the signed
matrix, CLI policy overrides, one/multiple audiences, issuer restrictions,
malformed stdin, real-token policy selection, shared container configuration,
unsafe-database refusal and safe token handling.
