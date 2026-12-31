"""Helpers shared by the event delivery scripts of the stand (test-events.py, test-events-fitness.py,
bootstrap-events.py): the Keycloak Admin API over the gateway, compose, psql and the stand receiver."""

import http.client
import json
import secrets
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
GATEWAY = "http://localhost:8080"
NODES = {"keycloak-1": "http://localhost:8081", "keycloak-2": "http://localhost:8082"}
RECEIVER = "http://localhost:8090"
HOOK = "http://events-receiver:8090/hook"
TAB = "org.keycloak.services.ui.extend.UiTabProvider"
COMPOSE = ["docker", "compose", "-f", "docker-compose.yml", "-f", "docker-compose.events.yml"]
DEFAULT_SECRET = "stand-events-secret-not-for-production"

# Realistic people for the checks' users (as App\Stand\Person in the apps), so the consoles show people.
FIRST_NAMES = ["Anna", "Oleh", "Maria", "Liam", "Sofia", "Jonas", "Emma", "Yuki", "Lukas", "Ingrid", "Amira", "Mateo"]
LAST_NAMES = [
    "Kowalska",
    "Shevchenko",
    "Garcia",
    "Smith",
    "Rossi",
    "Weber",
    "Dubois",
    "Tanaka",
    "Novak",
    "Larsen",
    "Haddad",
    "Silva",
]


def person():
    """A realistic person: ("Anna", "Kowalska", "anna.kowalska4821"); four digits keep runs apart."""
    first, last = secrets.choice(FIRST_NAMES), secrets.choice(LAST_NAMES)
    return first, last, f"{first}.{last}".lower() + str(1000 + secrets.randbelow(9000))


def env():
    values = {}
    for line in (ROOT / ".env").read_text().splitlines():
        if "=" in line and not line.lstrip().startswith("#"):
            key, value = line.split("=", 1)
            values[key.strip()] = value.strip().strip('"')
    return values


def call(base, method, path, token=None, json_body=None, form=None):
    headers = {"Accept": "application/json"}
    data = None
    if token:
        headers["Authorization"] = "Bearer " + token
    if json_body is not None:
        headers["Content-Type"] = "application/json"
        data = json.dumps(json_body).encode()
    if form is not None:
        data = urllib.parse.urlencode(form).encode()
    request = urllib.request.Request(base + path, data=data, method=method, headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=30) as response:
            body = response.read()
            location = response.headers.get("Location")
            return response.status, json.loads(body) if body else location
    except urllib.error.HTTPError as e:
        body = e.read()
        try:
            return e.code, json.loads(body) if body else None
        except ValueError:
            return e.code, body.decode(errors="replace")


def answers(base):
    try:
        return call(base, "GET", "/realms/master")[0] == 200
    except (OSError, http.client.HTTPException):
        return False


def compose(*args, check=True):
    return subprocess.run([*COMPOSE, *args], cwd=ROOT, check=check, capture_output=True, text=True)


def psql(sql):
    e = env()
    return compose("exec", "-T", "postgres", "psql", "-U", e["POSTGRES_USER"], "-d", e["POSTGRES_DB"], "-tAc", sql)


def wait_until(what, condition, timeout=60, step=0.5):
    deadline = time.time() + timeout
    while time.time() < deadline:
        value = condition()
        if value:
            return value
        time.sleep(step)
    raise AssertionError(f"timed out after {timeout} s waiting for {what}")


def receiver(mode=None, reset=False):
    command = {"reset": reset}
    if mode:
        command["mode"] = mode
    return call(RECEIVER, "POST", "/control", json_body=command)


def received():
    return call(RECEIVER, "GET", "/received")[1]


def logs_since(since):
    out = compose("logs", "--no-color", "--since", since, "keycloak-1", "keycloak-2").stdout
    return out


def admin_token(base=GATEWAY):
    e = env()
    status, body = call(
        base,
        "POST",
        "/realms/master/protocol/openid-connect/token",
        form={
            "grant_type": "password",
            "client_id": "admin-cli",
            "username": e["KC_BOOTSTRAP_ADMIN_USERNAME"],
            "password": e["KC_BOOTSTRAP_ADMIN_PASSWORD"],
        },
    )
    assert status == 200, f"admin token from {base}: {status}"
    return body["access_token"]
