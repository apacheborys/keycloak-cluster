#!/usr/bin/env python3
"""The Laravel app on laravel-keycloak-bridge against the stand (TDD-005 §4.6, TASK-073). Run by `make suite-laravel`.

- Bootstrap: the identifier attribute stays optional, also after a second run (ADR 0003).
- Moving users: local users with bcrypt and argon2id hashes go to Keycloak with `keycloak:users:export`; each
  logs in with its old password, and the protected route answers with the local user's id.
- JWT: a token without the identifier claim, a missing, malformed, foreign-realm, wrong-audience, ID and forged
  token are refused with their reasons; the Symfony app gives the same status and reason for each (§6.3). The
  client parses a token before it checks the issuer, so a token without its required claims (an ID token has no
  `scope`, a master admin-cli token no `sub`) is `malformed_token`.
- With `--events` (the events overlay, `make events-flow-laravel`): webhook, catch-up and reconcile reach the app.
"""

import base64
import json
import os
import subprocess
import sys
import time
import unittest
import uuid

from eventstand import GATEWAY, ROOT, admin_token, call, compose, env, wait_until

LARAVEL = "http://localhost:8009"
SYMFONY = "http://localhost:8000"
ROUTE = "/api/protected/me"
LARAVEL_HOOK = "http://laravel:8000/keycloak/events"
PREFIX = "laravel-stand-"
FOREIGN_REALM = "laravel-stand-foreign"
ATTRIBUTE = "external-user-id"
EVENTS = "--events" in sys.argv


def artisan(*args):
    result = compose("exec", "-T", "laravel", "php", "artisan", *args, check=False)
    assert result.returncode == 0, f"artisan {' '.join(args)}: {result.stdout}{result.stderr}"
    return result.stdout.strip()


def answering(base):
    try:
        return protected(base)[0] == 401
    except OSError:
        return False


def protected(base, token=None):
    status, body = call(base, "GET", ROUTE, token)
    return status, body if isinstance(body, dict) else {}


class LaravelStandTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        e = env()
        cls.realm = e["KEYCLOAK_BRIDGE_USER_REALM"]
        cls.client_id = e["KEYCLOAK_BRIDGE_CLIENT_ID"]
        cls.client_secret = e["KEYCLOAK_BRIDGE_CLIENT_SECRET"]
        # On a new stand the Symfony app may still be installing vendor/: test 3 compares its answers.
        wait_until("the Symfony app", lambda: answering(SYMFONY), timeout=300, step=3)
        cls.admin = admin_token()
        cls.cleanup()
        artisan("stand:reset")

    @classmethod
    def tearDownClass(cls):
        cls.admin = admin_token()
        cls.cleanup()
        artisan("stand:reset")

    @classmethod
    def admin_call(cls, method, path, body=None):
        return call(GATEWAY, method, f"/admin/realms/{cls.realm}{path}", cls.admin, json_body=body)

    @classmethod
    def cleanup(cls):
        _, users = cls.admin_call("GET", f"/users?search={PREFIX}&max=500")
        for user in users or []:
            if user["username"].startswith(PREFIX) or (user.get("email") or "").startswith(PREFIX):
                cls.admin_call("DELETE", f"/users/{user['id']}")
        _, clients = cls.admin_call("GET", f"/clients?clientId={PREFIX}audience")
        for client in clients or []:
            cls.admin_call("DELETE", f"/clients/{client['id']}")
        call(GATEWAY, "DELETE", f"/admin/realms/{FOREIGN_REALM}", cls.admin)

    def login(self, username, password, scope="profile email", client_id=None, client_secret=None, realm=None):
        status, body = call(
            GATEWAY,
            "POST",
            f"/realms/{realm or self.realm}/protocol/openid-connect/token",
            form={
                "grant_type": "password",
                "client_id": client_id or self.client_id,
                "client_secret": client_secret or self.client_secret,
                "username": username,
                "password": password,
                "scope": scope,
            },
        )
        self.assertEqual(200, status, f"login {username}: {body}")
        return body

    def local_user(self, algo):
        email = f"{PREFIX}{algo}-{uuid.uuid4().hex[:8]}@example.test"
        password = f"Old-{algo}-{uuid.uuid4().hex[:6]}"
        local_id = artisan("stand:user", email, password, f"--algo={algo}")
        return email, password, local_id

    def keycloak_user(self, email, password):
        """A Keycloak user with no identifier attribute: one the app never exported."""
        status, _ = self.admin_call(
            "POST",
            "/users",
            {
                "username": email,
                "email": email,
                "firstName": "No",
                "lastName": "Identifier",
                "enabled": True,
                "emailVerified": True,
                "credentials": [{"type": "password", "value": password, "temporary": False}],
            },
        )
        self.assertEqual(201, status)

    def test_1_identifier_attribute_stays_optional_after_bootstrap(self):
        for run in (1, 2):
            with self.subTest(run=run):
                artisan("keycloak:bootstrap")
                status, profile = self.admin_call("GET", "/users/profile")
                self.assertEqual(200, status)
                attribute = next((a for a in profile["attributes"] if a["name"] == ATTRIBUTE), None)
                self.assertIsNotNone(attribute, f"{ATTRIBUTE} missing from the user profile")
                self.assertFalse(attribute.get("required"), f"{ATTRIBUTE} must stay optional: {attribute}")

    def test_2_exported_users_log_in_with_their_old_password(self):
        users = {algo: self.local_user(algo) for algo in ("bcrypt", "argon2id")}
        output = artisan("keycloak:users:export")
        self.assertIn("2 exported", output.replace("users ", ""), output)
        for algo, (email, password, local_id) in users.items():
            with self.subTest(algo=algo):
                row = json.loads(artisan("stand:user:show", email))
                self.assertTrue(row["keycloak_id"], f"no keycloak_id after export: {row}")
                _, found = self.admin_call("GET", f"/users/{row['keycloak_id']}")
                self.assertEqual([f"laravel.{local_id}"], (found.get("attributes") or {}).get(ATTRIBUTE))
                token = self.login(email, password)["access_token"]
                status, body = protected(LARAVEL, token)
                self.assertEqual(200, status, body)
                self.assertEqual(local_id, body["user_identifier"])
        self.assertIn("0 exported", artisan("keycloak:users:export").replace("users ", ""), "a second run is a no-op")

    def refused_tokens(self):
        """Each token the apps must refuse, with the status and reason both give."""
        email, password = f"{PREFIX}noid-{uuid.uuid4().hex[:8]}@example.test", "No-identifier-1"
        self.keycloak_user(email, password)
        tokens = self.login(email, password, scope="openid profile email")
        access = tokens["access_token"]
        head, payload, signature = access.split(".")
        forged = f"{head}.{payload}.{'A' if signature[0] != 'A' else 'B'}{signature[1:]}"
        status, master = call(
            GATEWAY,
            "POST",
            "/realms/master/protocol/openid-connect/token",
            form={
                "grant_type": "password",
                "client_id": "admin-cli",
                "username": env()["KC_BOOTSTRAP_ADMIN_USERNAME"],
                "password": env()["KC_BOOTSTRAP_ADMIN_PASSWORD"],
            },
        )
        self.assertEqual(200, status)
        return {
            "missing": (None, 401, None),
            "malformed": ("not-a-jwt", 401, "malformed_token"),
            "master admin-cli token": (master["access_token"], 401, "malformed_token"),
            "foreign realm": (self.foreign_realm_token(), 401, "unsupported_issuer"),
            "wrong audience": (self.wrong_audience_token(email, password), 401, "token_validation_failed"),
            "ID token": (tokens["id_token"], 401, "malformed_token"),
            "forged signature": (forged, 401, "token_validation_failed"),
            "identifier claim missing": (access, 401, "identifier_claim_missing"),
        }

    def wrong_audience_token(self, username, password):
        """A token from a client whose scope gives no `account` audience."""
        client_id, secret = f"{PREFIX}audience", "laravel-stand-audience-not-a-secret"
        status, _ = self.admin_call(
            "POST",
            "/clients",
            {
                "clientId": client_id,
                "secret": secret,
                "publicClient": False,
                "directAccessGrantsEnabled": True,
                "standardFlowEnabled": False,
                "fullScopeAllowed": False,
                "protocolMappers": [
                    {
                        "name": "other audience",
                        "protocol": "openid-connect",
                        "protocolMapper": "oidc-audience-mapper",
                        "config": {"included.custom.audience": "other-api", "access.token.claim": "true"},
                    }
                ],
            },
        )
        self.assertEqual(201, status)
        token = self.login(username, password, client_id=client_id, client_secret=secret)["access_token"]
        claims = json.loads(base64.urlsafe_b64decode(token.split(".")[1] + "==="))
        audience = claims.get("aud")
        self.assertNotIn("account", audience if isinstance(audience, list) else [audience], audience)
        return token

    def foreign_realm_token(self):
        """A well-formed access token from another realm of the same Keycloak."""
        client_id, secret = f"{PREFIX}foreign", "laravel-stand-foreign-not-a-secret"
        username, password = f"{PREFIX}foreign", "Foreign-realm-1"
        status, _ = call(
            GATEWAY,
            "POST",
            "/admin/realms",
            self.admin,
            json_body={
                "realm": FOREIGN_REALM,
                "enabled": True,
                "clients": [
                    {
                        "clientId": client_id,
                        "secret": secret,
                        "publicClient": False,
                        "directAccessGrantsEnabled": True,
                        "standardFlowEnabled": False,
                        # The apps' audience: only the issuer differs (a new realm's tokens carry no `aud` otherwise).
                        "protocolMappers": [
                            {
                                "name": "account audience",
                                "protocol": "openid-connect",
                                "protocolMapper": "oidc-audience-mapper",
                                "config": {"included.custom.audience": "account", "access.token.claim": "true"},
                            }
                        ],
                    }
                ],
                "users": [
                    {
                        "username": username,
                        "email": f"{username}@example.test",
                        "firstName": "Foreign",
                        "lastName": "Realm",
                        "enabled": True,
                        "emailVerified": True,
                        "credentials": [{"type": "password", "value": password, "temporary": False}],
                    }
                ],
            },
        )
        self.assertEqual(201, status)
        return self.login(username, password, client_id=client_id, client_secret=secret, realm=FOREIGN_REALM)[
            "access_token"
        ]

    def test_3_refused_tokens_have_the_same_answer_in_both_apps(self):
        for name, (token, status, reason) in self.refused_tokens().items():
            with self.subTest(name):
                laravel = protected(LARAVEL, token)
                self.assertEqual((status, reason), (laravel[0], laravel[1].get("reason")), laravel)
                symfony = protected(SYMFONY, token)
                self.assertEqual((laravel[0], laravel[1].get("reason")), (symfony[0], symfony[1].get("reason")))

    @unittest.skipUnless(EVENTS, "needs the events overlay: make events-flow-laravel")
    def test_4_events_reach_the_app(self):
        email, _, _ = self.local_user("argon2id")
        artisan("keycloak:users:export")
        keycloak_id = json.loads(artisan("stand:user:show", email))["keycloak_id"]

        def received(event, after):
            rows = json.loads(artisan("stand:events", f"--after={after}"))
            return [r for r in rows if r["event"] == event and r["keycloak_user_id"] == keycloak_id]

        def last_id():
            rows = json.loads(artisan("stand:events"))
            return rows[-1]["id"] if rows else 0

        def rename(first_name):
            status, user = self.admin_call("GET", f"/users/{keycloak_id}")
            self.assertEqual(200, status)
            status, _ = self.admin_call("PUT", f"/users/{keycloak_id}", {**user, "firstName": first_name})
            self.assertEqual(204, status)

        # The realm delivers to this app while the test runs, then to the Symfony app again (bootstrap-events.py).
        events_bootstrap("on", LARAVEL_HOOK)
        try:
            artisan("keycloak:events:catch-up", "--since=now")
            with self.subTest("webhook"):
                after = last_id()
                rename("Webhook")
                wait_until("the webhook's user.updated", lambda: received("user.updated", after), timeout=30)
            with self.subTest("catch-up"):
                artisan("keycloak:events:catch-up")
                after = last_id()
                events_bootstrap("off", LARAVEL_HOOK)
                rename("CatchUp")
                time.sleep(1)
                self.assertFalse(received("user.updated", after), "delivery is off")
                artisan("keycloak:events:catch-up")
                self.assertEqual(1, len(received("user.updated", after)), "one event from the store")
                artisan("keycloak:events:catch-up")
                self.assertEqual(1, len(received("user.updated", after)), "read again, dispatched once")
            with self.subTest("reconcile"):
                after = last_id()
                artisan("keycloak:events:reconcile")
                self.assertTrue(received("KeycloakUserReconciled", after))
        finally:
            events_bootstrap("on")


def events_bootstrap(delivery, webhook_url=None):
    extra = {"EVENTS_WEBHOOK_URL": webhook_url} if webhook_url else {}
    result = subprocess.run(
        [sys.executable, "scripts/bootstrap-events.py", "--delivery", delivery],
        cwd=ROOT,
        check=False,
        capture_output=True,
        text=True,
        env={**os.environ, **extra},
    )
    assert result.returncode == 0, f"bootstrap-events.py --delivery {delivery}: {result.stdout}{result.stderr}"


if __name__ == "__main__":
    unittest.main(argv=[a for a in sys.argv if a != "--events"], verbosity=2)
