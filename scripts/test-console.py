#!/usr/bin/env python3
"""The stand console against the running stand (TDD-008 §5). Run by `make console-check`.

0. Its database role cannot read the columns that hold user data, nor the delivery secret.
1. The console answers on localhost and refuses another Host.
2. It reads every source: Keycloak and each app's database.
3. It reads the realm's push delivery: http to the Symfony app, as `make events-up` sets it.
4. Commands: refused without the page's token, from another origin, when unknown, and a flow away from the push
   target; the status command runs and its output comes on the stream.
5. An event flow started through the console in the Symfony app shows on its stream: each change from Keycloak, its
   receipt in the Symfony app, and the copy writes joined to their events.

Standard library only (the host's python3).
"""

from __future__ import annotations

import http.client
import json
import os
import re
import subprocess
import sys
import threading
import time

PORT = int(os.environ.get("CONSOLE_PORT", "8095"))
HOST = f"localhost:{PORT}"
APP_SERVICES = {"symfony": "symfony", "symfony8": "symfony8", "laravel": "laravel", "yii3": "yii3"}
WAIT_SECONDS = 45


def ok(message: str) -> None:
    print(f"{message}: OK")


def fail(message: str) -> None:
    print(f"FAIL: {message}")
    sys.exit(1)


def request(path: str, host: str = HOST) -> tuple[int, bytes]:
    conn = http.client.HTTPConnection("127.0.0.1", PORT, timeout=10)
    conn.putrequest("GET", path, skip_host=True)
    conn.putheader("Host", host)
    conn.endheaders()
    response = conn.getresponse()
    return response.status, response.read()


def post(path: str, token: str | None, origin: str = f"http://{HOST}") -> tuple[int, dict]:
    conn = http.client.HTTPConnection("127.0.0.1", PORT, timeout=10)
    conn.putrequest("POST", path, skip_host=True)
    conn.putheader("Host", HOST)
    conn.putheader("Origin", origin)
    if token is not None:
        conn.putheader("X-Console-Token", token)
    conn.putheader("Content-Length", "0")
    conn.endheaders()
    response = conn.getresponse()
    return response.status, json.loads(response.read() or b"{}")


class Stream(threading.Thread):
    """Reads the console's SSE stream and keeps the latest state of each event."""

    def __init__(self) -> None:
        super().__init__(daemon=True)
        self.events: dict[str, dict] = {}
        self.apps: list[str] = []
        self.containers: dict[str, str] = {}
        self.sources: dict[str, bool] = {}
        self.delivery: dict = {}
        self.runs: dict[int, dict] = {}
        self.output: dict[int, str] = {}
        self.lock = threading.Lock()
        self.ready = threading.Event()

    def run(self) -> None:
        conn = http.client.HTTPConnection("127.0.0.1", PORT, timeout=WAIT_SECONDS + 30)
        conn.putrequest("GET", "/events", skip_host=True)
        conn.putheader("Host", HOST)
        conn.endheaders()
        response = conn.getresponse()
        for raw in response.fp:
            line = raw.decode()
            if not line.startswith("data: "):
                continue
            message = json.loads(line[6:])
            with self.lock:
                kind = message["kind"]
                if kind == "snapshot":
                    self.events = {e["id"]: e for e in message["events"]}
                elif kind == "event":
                    self.events[message["event"]["id"]] = message["event"]
                elif kind == "apps":
                    self.apps = message["apps"]
                elif kind == "containers":
                    self.containers = {c["service"]: c["state"] for c in message["containers"]}
                    self.ready.set()
                elif kind == "sources":
                    self.sources = message["sources"]
                elif kind == "delivery":
                    self.delivery = message["delivery"]
                elif kind == "run":
                    self.runs[message["run"]["id"]] = message["run"]
                elif kind == "output":
                    self.output[message["runId"]] = self.output.get(message["runId"], "") + message["text"]

    def wait_run(self, run_id: int, seconds: float) -> tuple[dict, str]:
        deadline = time.monotonic() + seconds
        while time.monotonic() < deadline:
            with self.lock:
                run = self.runs.get(run_id)
                if run and run["state"] != "running":
                    return run, self.output.get(run_id, "")
            time.sleep(0.5)
        fail(f"run {run_id} did not end within {seconds:.0f} s")
        raise AssertionError


def wait_for_console() -> tuple[int, bytes]:
    """The published port accepts connections before the service listens, right after `make console`."""
    deadline = time.monotonic() + 20
    while True:
        try:
            return request("/")
        except (OSError, http.client.HTTPException):
            if time.monotonic() > deadline:
                fail(f"the console does not answer on port {PORT}")
            time.sleep(0.5)


def refused(database: str, sql: str) -> bool:
    """True if the console's role is refused the query: the grants keep user data and the secret out of reach."""
    password = os.environ.get("CONSOLE_DB_PASSWORD", "stand-console-not-for-production")
    run = subprocess.run(
        [
            "docker",
            "compose",
            "exec",
            "-T",
            "-e",
            f"PGPASSWORD={password}",
            "postgres",
            "psql",
            "-h",
            "127.0.0.1",
            "-U",
            "stand_console",
            "-d",
            database,
            "-tAc",
            sql,
        ],
        capture_output=True,
        text=True,
        check=False,
    )
    return run.returncode != 0 and "permission denied" in run.stderr


def main() -> None:
    for sql in (
        "SELECT representation FROM admin_event_entity LIMIT 1",
        "SELECT details_json FROM event_entity LIMIT 1",
        "SELECT payload FROM evd_outbox LIMIT 1",
        "SELECT value FROM component_config LIMIT 1",
    ):
        if not refused("keycloak", sql):
            fail(f"the console's role is not refused: {sql}")
    ok("the console's role cannot read representation, details_json, payload or component_config")

    status, body = wait_for_console()
    if status != 200 or b"Stand console" not in body:
        fail(f"the page answered {status}")
    ok("page on localhost")
    status, _ = request("/", host=f"evil.example:{PORT}")
    if status != 421:
        fail(f"another Host got {status}, not 421")
    ok("another Host refused")

    stream = Stream()
    stream.start()
    if not stream.ready.wait(15):
        fail("no containers on the stream within 15 s")
    time.sleep(2)  # one poll, so that every source has been read
    with stream.lock:
        running = [app for app in stream.apps if stream.containers.get(APP_SERVICES[app]) == "running"]
        down = [name for name, up in stream.sources.items() if not up]
        delivery = dict(stream.delivery)
    if "symfony" not in running:
        fail("the Symfony app is not running: start the stand with `make events-up migrate`")
    if down:
        fail(f"sources not readable: {', '.join(down)} (a table or a grant changed?)")
    ok(f"every source read; running apps: {', '.join(running)}")
    # The realm pushes to one app; `make events-up` points it at the Symfony app (scripts/bootstrap-events.py).
    if not (
        delivery.get("enabled")
        and delivery.get("transport") == "http"
        and "//symfony:" in (delivery.get("target") or "")
    ):
        fail(f"push delivery does not reach the Symfony app: {delivery or 'no settings read'}")
    ok("push delivery read: http to the Symfony app")

    match = re.search(rb'name="console-token" content="([^"]+)"', body)
    if not match:
        fail("the page carries no token")
    token = match.group(1).decode()
    if post("/commands/symfony/status", None)[0] != 403:
        fail("a command without the token was not refused")
    if post("/commands/symfony/status", token, origin="http://evil.example")[0] != 403:
        fail("a command from another origin was not refused")
    if post("/commands/symfony/rm", token)[0] != 404:
        fail("an unknown command was not refused")
    others = [app for app in running if app != "symfony"]
    if others and post(f"/commands/{others[0]}/flow-webhook", token)[0] != 409:
        fail(f"the event flow in {others[0]}, which push delivery does not reach, was not refused")
    ok("commands refused without the token, from another origin, unknown, or a flow away from the push target")

    status, answer = post("/commands/symfony/status", token)
    if status != 202:
        fail(f"status command answered {status}: {answer}")
    run, output = stream.wait_run(answer["run"]["id"], 60)
    if run["state"] != "done" or "realm" not in output:
        fail(f"status command: {run}, output {output[-500:]!r}")
    ok(f"status command run through the console (exit code {run['exitCode']}), its output on the stream")

    started = int(time.time() * 1000) - 1000
    status, answer = post("/commands/symfony/flow-webhook", token)
    if status != 202:
        fail(f"event flow answered {status}: {answer}")
    run, output = stream.wait_run(answer["run"]["id"], 180)
    if run["exitCode"] != 0:
        print(output[-2000:])
        fail("the event flow failed")
    ok("event flow run in the Symfony app through the console")

    deadline = time.monotonic() + WAIT_SECONDS
    while True:
        with stream.lock:
            changes = [e for e in stream.events.values() if e["atMs"] >= started and not e["login"] and e["appType"]]
            missing = [
                f"{e['appType']} in {app}"
                for e in changes
                for app in ["symfony"]
                if (e["apps"].get(app) or {}).get("received", 0) < 1
            ]
            copied = [e for e in changes if (e["apps"].get("symfony") or {}).get("copySource")]
        if len(changes) >= 6 and "user.deleted" in {e["appType"] for e in changes} and not missing and copied:
            break
        if time.monotonic() > deadline:
            fail(f"after {WAIT_SECONDS} s: {len(changes)} changes, not yet received: {', '.join(missing) or '—'}")
        time.sleep(1)
    types = sorted({e["appType"] for e in changes})
    ok(f"{len(changes)} changes on the stream ({', '.join(types)}), each received by the Symfony app")
    ok(f"{len(copied)} copy writes in the Symfony app joined to their events")
    print("The stand console shows the stand.")


if __name__ == "__main__":
    main()
