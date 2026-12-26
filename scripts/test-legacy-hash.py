#!/usr/bin/env python3
"""Legacy password hashes in the stand's Keycloak (ADR 0011, TDD-003 §4.8).

For every case in legacy-hash-cases.json: create a user in the demo realm with the imported credential, log in
with the password grant, and check the outcome. A legacy credential that verifies must be re-hashed by Keycloak
into its own algorithm, and the new credential must log in again. A rejected one must stay as it was. The script
also checks that the admin console reports every provider id with a passing self-test (Server info, Provider info).

Needs the stand running with the extension in extensions/ (`make extension` or `make extension-local`).

legacy-hash-cases.json is a copy from the extension: every positive vector of src/test/resources/vectors.json plus
a sample of rejections. Refresh it with scripts/refresh-legacy-hash-cases.sh.
"""

import json
import unittest
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BASE = "http://localhost:8080"
PREFIX = "legacy-hash-check-"
IDS = {
    "php-argon2": None,
    "php-bcrypt": None,
    "symfony-message-digest": None,
    "symfony-pbkdf2": None,
    "md5": None,
    "argon": "php-argon2",
    "argon2i": "php-argon2",
    "argon2id": "php-argon2",
    "bcrypt": "php-bcrypt",
}
KEYCLOAK_DEFAULT_ALGORITHM = "argon2"


def env():
    values = {}
    for line in (ROOT / ".env").read_text().splitlines():
        if "=" in line and not line.lstrip().startswith("#"):
            key, value = line.split("=", 1)
            values[key.strip()] = value.strip().strip('"')
    return values


def call(method, path, token=None, json_body=None, form=None):
    headers = {}
    data = None
    if token:
        headers["Authorization"] = "Bearer " + token
    if json_body is not None:
        headers["Content-Type"] = "application/json"
        data = json.dumps(json_body).encode()
    if form is not None:
        data = urllib.parse.urlencode(form).encode()
    request = urllib.request.Request(BASE + path, data=data, method=method, headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=30) as response:
            body = response.read()
            return response.status, json.loads(body) if body else None
    except urllib.error.HTTPError as e:
        body = e.read()
        try:
            return e.code, json.loads(body) if body else None
        except ValueError:
            return e.code, None


class LegacyHashTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        e = env()
        cls.realm = e["KEYCLOAK_BRIDGE_MAPPER_REALM"]
        cls.client_id = e["KEYCLOAK_BRIDGE_MAPPER_CLIENT_ID"]
        cls.client_secret = e["KEYCLOAK_BRIDGE_MAPPER_CLIENT_SECRET"]
        status, body = call(
            "POST",
            "/realms/master/protocol/openid-connect/token",
            form={
                "grant_type": "password",
                "client_id": "admin-cli",
                "username": e["KC_BOOTSTRAP_ADMIN_USERNAME"],
                "password": e["KC_BOOTSTRAP_ADMIN_PASSWORD"],
            },
        )
        assert status == 200, f"admin login failed: {status}"
        cls.admin = body["access_token"]
        cls.cases = json.loads((ROOT / "scripts" / "legacy-hash-cases.json").read_text())["cases"]
        cls.cleanup()

    @classmethod
    def tearDownClass(cls):
        cls.cleanup()

    @classmethod
    def cleanup(cls):
        _, users = call("GET", f"/admin/realms/{cls.realm}/users?search={PREFIX}&max=500", cls.admin)
        for user in users or []:
            if user["username"].startswith(PREFIX):
                call("DELETE", f"/admin/realms/{cls.realm}/users/{user['id']}", cls.admin)

    def login(self, username, password):
        return call(
            "POST",
            f"/realms/{self.realm}/protocol/openid-connect/token",
            form={
                "grant_type": "password",
                "client_id": self.client_id,
                "client_secret": self.client_secret,
                "username": username,
                "password": password,
                "scope": "openid",
            },
        )

    def stored_algorithm(self, user_id):
        _, credentials = call("GET", f"/admin/realms/{self.realm}/users/{user_id}/credentials", self.admin)
        passwords = [c for c in credentials if c["type"] == "password"]
        self.assertEqual(1, len(passwords))
        return json.loads(passwords[0]["credentialData"])["algorithm"]

    def test_admin_console_reports_every_id_with_a_passing_self_test(self):
        status, info = call("GET", "/admin/serverinfo", self.admin)
        self.assertEqual(200, status)
        providers = info["providers"]["password-hashing"]["providers"]
        for provider_id, canonical in IDS.items():
            with self.subTest(provider_id):
                self.assertIn(provider_id, providers, "extension not installed? run make extension")
                operational = providers[provider_id].get("operationalInfo") or {}
                self.assertEqual("OK", operational.get("self-test"), operational)
                self.assertTrue(operational.get("version"))
                self.assertEqual(canonical, operational.get("alias-of"))

    def test_cases(self):
        self.assertEqual(set(IDS), {c["id"] for c in self.cases if c["expected"]}, "a positive case per id and alias")
        for n, case in enumerate(self.cases, 1):
            with self.subTest(case["name"]):
                username = f"{PREFIX}{n}"
                status, _ = call(
                    "POST",
                    f"/admin/realms/{self.realm}/users",
                    self.admin,
                    {
                        "username": username,
                        "email": f"{username}@example.test",
                        "firstName": "Legacy",
                        "lastName": "Hash",
                        "enabled": True,
                        "emailVerified": True,
                        "credentials": [
                            {
                                "type": "password",
                                "credentialData": json.dumps(case["credentialData"]),
                                "secretData": json.dumps(case["secretData"]),
                            }
                        ],
                    },
                )
                self.assertEqual(201, status, "create user")
                _, found = call("GET", f"/admin/realms/{self.realm}/users?username={username}&exact=true", self.admin)
                user_id = found[0]["id"]

                status, body = self.login(username, case["password"])
                if case["expected"]:
                    self.assertEqual(200, status, body)
                    self.assertEqual(KEYCLOAK_DEFAULT_ALGORITHM, self.stored_algorithm(user_id), "re-hashed")
                    status, body = self.login(username, case["password"])
                    self.assertEqual(200, status, f"login after re-hash: {body}")
                else:
                    # Keycloak 26.8 answers 400, 26.0 answers 401; the error is the same.
                    self.assertEqual("invalid_grant", (body or {}).get("error"), f"{status} {body}")
                    self.assertEqual(case["id"], self.stored_algorithm(user_id), "a rejected credential stays")
                call("DELETE", f"/admin/realms/{self.realm}/users/{user_id}", self.admin)


if __name__ == "__main__":
    unittest.main(verbosity=2)
