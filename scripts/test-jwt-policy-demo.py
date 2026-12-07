#!/usr/bin/env python3
"""Exercise the CLI in Docker with unusable, isolated DB/Keycloak credentials."""
import json
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
TEST_ENV = {
    "APP_ENV": "test",
    "APP_SECRET": "jwt-policy-test-only",
    "XDEBUG_MODE": "off",
    "DATABASE_URL": "postgresql://jwt_policy_test:no_access@127.0.0.1:1/jwt_policy_test?serverVersion=15",
    "KEYCLOAK_BASE_URL": "https://unused.invalid",
    "KEYCLOAK_BRIDGE_BASE_URL": "https://unused.invalid",
    "KEYCLOAK_BRIDGE_TOKEN_ISSUER": "https://unused.invalid/realms/jwt-policy-test",
    "KEYCLOAK_BRIDGE_AUDIENCE": "test-api",
    "KEYCLOAK_BRIDGE_CLIENT_REALM": "jwt-policy-test",
    "KEYCLOAK_BRIDGE_USER_REALM": "jwt-policy-test",
    "KEYCLOAK_BRIDGE_CLIENT_ID": "policy-test",
    "KEYCLOAK_BRIDGE_CLIENT_SECRET": "no-access",
    "KEYCLOAK_BRIDGE_MAPPER_REALM": "jwt-policy-test",
    "KEYCLOAK_BRIDGE_MAPPER_CLIENT_ID": "policy-test",
    "KEYCLOAK_BRIDGE_MAPPER_CLIENT_SECRET": "no-access",
}
EXEC = ["docker", "compose", "exec", "-T"]
for key, value in TEST_ENV.items():
    EXEC.extend(["-e", f"{key}={value}"])
EXEC.append("symfony")


class JwtPolicyDemoTest(unittest.TestCase):
    def run_demo(self, *args, token=None, status=0):
        process = subprocess.run(
            [*EXEC, "php", "bin/console", "keycloak:jwt-policy:demo", "--json", *args],
            input=token, text=True, capture_output=True, cwd=ROOT, timeout=60,
        )
        self.assertEqual(status, process.returncode, process.stderr or process.stdout)
        report = json.loads(process.stdout)
        if token:
            self.assertNotIn(token, process.stdout + process.stderr)
        return report

    def test_matrix_checks_real_signatures_and_policy_separately(self):
        report = self.run_demo()
        self.assertTrue(report["passed"])
        self.assertEqual(12, len(report["scenarios"]))
        wrong_audience = next(row for row in report["scenarios"] if row["scenario"] == "azp cannot replace wrong aud")
        self.assertTrue(wrong_audience["technical_valid"])
        self.assertFalse(wrong_audience["accepted"])
        tampered = next(row for row in report["scenarios"] if row["scenario"] == "edited payload breaks signature")
        self.assertFalse(tampered["technical_valid"])
        self.assertFalse(tampered["accepted"])

    def test_multiple_token_and_configuration_audiences(self):
        report = self.run_demo("--audience=account", "--audience=orders-api", "--allow-audience=billing-api", "--allow-audience=orders-api")
        row = report["scenarios"][0]
        self.assertEqual(["account", "orders-api"], row["claims"]["aud"])
        self.assertEqual(["billing-api", "orders-api"], row["allowed_audiences"])
        self.assertEqual(200, row["http"])

    def test_single_element_array_representation(self):
        report = self.run_demo("--single", "--audience-array")
        self.assertEqual(["orders-api"], report["scenarios"][0]["claims"]["aud"])

    def test_azp_does_not_replace_audience(self):
        report = self.run_demo("--audience=account", "--azp=orders-api", status=1)
        self.assertEqual("token_validation_failed", report["scenarios"][0]["reason"])

    def test_second_realm_needs_explicit_allowlist(self):
        issuer = "https://jwt-demo.invalid/realms/other"
        rejected = self.run_demo(f"--issuer={issuer}", status=1)
        self.assertEqual("unsupported_issuer", rejected["scenarios"][0]["reason"])
        accepted = self.run_demo(f"--issuer={issuer}", "--allow-issuer=https://jwt-demo.invalid/realms/trusted", f"--allow-issuer={issuer}")
        self.assertEqual(200, accepted["scenarios"][0]["http"])

    def test_blank_configuration_fails(self):
        report = self.run_demo("--allow-audience=", status=2)
        self.assertIn("non-empty", report["error"])

    def test_stdin_uses_configured_policy_not_token_claims(self):
        process = subprocess.run(
            [*EXEC, "php", "-r", 'require "vendor/autoload.php"; echo (new App\\JwtPolicy\\Demo\\SignedTokenProvider())->token();'],
            text=True, capture_output=True, cwd=ROOT, timeout=60, check=True,
        )
        report = self.run_demo("--token-file=-", token=process.stdout, status=1)
        row = report["scenarios"][0]
        self.assertEqual("real-token", report["mode"])
        self.assertEqual([TEST_ENV["KEYCLOAK_BRIDGE_TOKEN_ISSUER"]], row["allowed_issuers"])
        self.assertEqual("unsupported_issuer", row["reason"])
        self.assertIsNone(row["technical_valid"])

    def test_malformed_stdin_is_rejected_without_echoing_token(self):
        report = self.run_demo("--token-file=-", token="never-print-me.not-a-jwt.secret-test", status=1)
        self.assertEqual("malformed_token", report["scenarios"][0]["reason"])

    def test_real_token_edit_options_are_rejected(self):
        report = self.run_demo("--token-file=-", "--azp=orders-api", token="private-fixture-token", status=2)
        self.assertIn("cannot be edited", report["error"])


if __name__ == "__main__":
    unittest.main(verbosity=2)
