#!/usr/bin/env python3
"""The Yii3 app on yii3-keycloak-bridge against the stand (TDD-006 §4.5, TASK-079). Run by `make suite-yii3`.

- Bootstrap: the identifier attribute stays optional, also after a second run (ADR 0003).
- Moving users: local users with bcrypt and argon2id hashes go to Keycloak with `keycloak:users:export`; each
  logs in with its old password, and the protected route answers with the local user's id (the identifier
  claim, as the Symfony app's KeycloakJwtUser).
- JWT: a token without the identifier claim, a missing, malformed, foreign-realm, wrong-audience, ID and forged
  token are refused with their reasons; the Symfony app gives the same status and reason for each (§6.3). The
  client parses a token before it checks the issuer, so a token without its required claims (an ID token has no
  `scope`, a master admin-cli token no `sub`) is `malformed_token`.
- Outage: with both Keycloak nodes stopped, a token signed with a cached key is still accepted; one with a key the
  app has not cached is refused as `token_validation_failed` (401), because the client fails closed when it cannot
  fetch a key. The bridge's HTTP timeouts bound the wait for that key; the other apps give the same answer.
- The Symfony app, and the Laravel app when it runs, give the same answers as the Yii3 app.
- Events: `make events-flow-yii3` runs `test-events-flow.py --app yii3`.
"""

import base64
import json
import time
import unittest
import urllib.error
import urllib.request
import uuid

from eventstand import GATEWAY, admin_token, answers, call, compose, env, wait_until

YII3 = "http://localhost:8010"
SYMFONY = "http://localhost:8000"
LARAVEL = "http://localhost:8009"
ROUTE = "/api/protected/me"
PREFIX = "yii3-stand-"
FOREIGN_REALM = "yii3-stand-foreign"
ATTRIBUTE = "external-user-id"
EXPORT_CLASS = "--class=App\\User\\User"


def yii(*args):
    result = compose("exec", "-T", "yii3", "./yii", *args, check=False)
    assert result.returncode == 0, f"yii {' '.join(args)}: {result.stdout}{result.stderr}"
    return result.stdout.strip()


def answering(base):
    try:
        return protected(base)[0] == 401
    except OSError:
        return False


def slow_protected(base, token):
    """The protected route with a long client timeout: during an outage the Symfony app waits 60 s for a key."""
    request = urllib.request.Request(base + ROUTE, headers={"Authorization": "Bearer " + token})
    try:
        with urllib.request.urlopen(request, timeout=120) as response:
            return response.status, json.loads(response.read())
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read())


def protected(base, token=None, route=ROUTE):
    status, body = call(base, "GET", route, token)
    return status, body if isinstance(body, dict) else {}


class Yii3StandTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        e = env()
        cls.realm = e["KEYCLOAK_BRIDGE_USER_REALM"]
        cls.client_id = e["KEYCLOAK_BRIDGE_CLIENT_ID"]
        cls.client_secret = e["KEYCLOAK_BRIDGE_CLIENT_SECRET"]
        # On a new stand the Symfony app may still be installing vendor/: test 3 compares its answers.
        wait_until("the Symfony app", lambda: answering(SYMFONY), timeout=300, step=3)
        # The Laravel app is compared too when it runs (`make up-laravel`); `make demo-yii3` does not start it.
        cls.others = [SYMFONY] + ([LARAVEL] if answering(LARAVEL) else [])
        cls.admin = admin_token()
        cls.cleanup()
        yii("stand:reset")

    @classmethod
    def tearDownClass(cls):
        cls.admin = admin_token()
        cls.cleanup()
        yii("stand:reset")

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
        local_id = yii("stand:user", email, password, f"--algo={algo}")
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
                yii("keycloak:bootstrap")
                status, profile = self.admin_call("GET", "/users/profile")
                self.assertEqual(200, status)
                attribute = next((a for a in profile["attributes"] if a["name"] == ATTRIBUTE), None)
                self.assertIsNotNone(attribute, f"{ATTRIBUTE} missing from the user profile")
                self.assertFalse(attribute.get("required"), f"{ATTRIBUTE} must stay optional: {attribute}")

    def test_2_exported_users_log_in_with_their_old_password(self):
        users = {algo: self.local_user(algo) for algo in ("bcrypt", "argon2id")}
        # The export source has only App\User\User rows; the flows' in-memory users have none to export.
        output = yii("keycloak:users:export", EXPORT_CLASS)
        self.assertIn(": 2 exported,", output)
        for algo, (email, password, local_id) in users.items():
            with self.subTest(algo=algo):
                row = json.loads(yii("stand:user:show", email))
                self.assertTrue(row["keycloak_id"], f"no keycloak_id after export: {row}")
                _, found = self.admin_call("GET", f"/users/{row['keycloak_id']}")
                self.assertEqual([f"yii3.{local_id}"], (found.get("attributes") or {}).get(ATTRIBUTE))
                token = self.login(email, password)["access_token"]
                status, body = protected(YII3, token)
                self.assertEqual(200, status, body)
                self.assertEqual(local_id, body["user_identifier"])
        self.assertIn(": 0 exported,", yii("keycloak:users:export", EXPORT_CLASS), "a second run is a no-op")
        self.__class__.exported = users["bcrypt"]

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
        client_id, secret = f"{PREFIX}audience", "yii3-stand-audience-not-a-secret"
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
        client_id, secret = f"{PREFIX}foreign", "yii3-stand-foreign-not-a-secret"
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

    def test_3_refused_tokens_have_the_same_answer_in_the_three_apps(self):
        for name, (token, status, reason) in self.refused_tokens().items():
            with self.subTest(name):
                yii3 = protected(YII3, token)
                self.assertEqual((status, reason), (yii3[0], yii3[1].get("reason")), yii3)
                for base in self.others:
                    other = protected(base, token)
                    self.assertEqual((yii3[0], yii3[1].get("reason")), (other[0], other[1].get("reason")), base)

    def test_4_a_keycloak_outage_is_answered_alike(self):
        email, password, local_id = self.exported
        token = self.login(email, password)["access_token"]
        head, payload, signature = token.split(".")
        header = json.loads(base64.urlsafe_b64decode(head + "==="))
        header["kid"] = f"{PREFIX}not-cached-{uuid.uuid4().hex[:6]}"
        uncached_head = base64.urlsafe_b64encode(json.dumps(header).encode()).decode().rstrip("=")
        uncached = f"{uncached_head}.{payload}.{signature}"
        self.assertEqual(200, protected(YII3, token)[0], "before the outage: the signing key is now cached")
        compose("stop", "keycloak-1", "keycloak-2")
        try:
            status, body = protected(YII3, token)
            self.assertEqual((200, local_id), (status, body.get("user_identifier")), "a cached key still verifies")
            started = time.monotonic()
            refused = protected(YII3, uncached)
            waited = time.monotonic() - started
            self.assertEqual((401, "token_validation_failed"), (refused[0], refused[1].get("reason")), refused)
            # The bridge's Guzzle client: connect_timeout 5 s, timeout 10 s, so the request does not hang.
            self.assertLess(waited, 15, f"the key fetch waited {waited:.1f} s")
            for base in self.others:
                other = slow_protected(base, uncached)
                self.assertEqual((refused[0], refused[1].get("reason")), (other[0], other[1].get("reason")), base)
        finally:
            compose("start", "keycloak-1", "keycloak-2")
            wait_until("Keycloak behind the gateway", lambda: answers(GATEWAY), timeout=240, step=2)
            self.__class__.admin = admin_token()


if __name__ == "__main__":
    unittest.main(verbosity=2)
