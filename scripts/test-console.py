#!/usr/bin/env python3
"""The stand console against the running stand (TDD-008 §5). Run by `make console-check`.

0. Its database role cannot read the columns that hold user data, nor the delivery secret.
1. The console answers on localhost and refuses another Host.
2. It reads every source: Keycloak and each app's database.
3. It reads the realm's destinations: `default` is http to the Symfony app, as `make events-up` sets it.
4. Commands: refused without the page's token, from another origin, when unknown, with a name that is not a pool
   name, and a flow away from the push targets; the status command runs and its output comes on the stream.
5. An event flow started through the console in the Symfony app shows on its stream: each change from Keycloak, its
   receipt in the Symfony app, and the copy writes joined to their events.
6. With `make pool` (TDD-009 §4.5): the playground through the console. Laravel creates a user, Yii3 changes it,
   Symfony 8 deletes it. Each change names the app that made it, reaches all four apps, which write their copies,
   and the author's receipt is marked as its own.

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
        self.delivery: list[dict] = []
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
        "SELECT secret FROM client LIMIT 1",
    ):
        if not refused("keycloak", sql):
            fail(f"the console's role is not refused: {sql}")
    ok("the console's role cannot read representation, details_json, payload, component_config or client secrets")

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
        delivery = list(stream.delivery)
    if "symfony" not in running:
        fail("the Symfony app is not running: start the stand with `make events-up migrate`")
    if down:
        fail(f"sources not readable: {', '.join(down)} (a table or a grant changed?)")
    ok(f"every source read; running apps: {', '.join(running)}")
    # `make events-up` points the realm's tab, the destination `default`, at the Symfony app
    # (scripts/bootstrap-events.py); `make pool` adds one destination per other app.
    default = next((d for d in delivery if d["name"] == "default"), {})
    if not (
        default.get("enabled") and default.get("transport") == "http" and "//symfony:" in (default.get("target") or "")
    ):
        fail(f"the destination default does not push to the Symfony app: {delivery or 'no destinations read'}")
    reached = {
        app
        for d in delivery
        if d.get("enabled") and d.get("transport") == "http"
        for app in APP_SERVICES
        if f"//{app}:" in (d.get("target") or "")
    }
    ok(f"destinations read: {', '.join(d['name'] for d in delivery)}; push reaches {', '.join(sorted(reached))}")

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
    for name in ("anna", "Anna.Kowalska", "anna.k%3Brm", "anna." + "k" * 21):
        if post(f"/commands/laravel/pool-create/{name}", token)[0] != 400:
            fail(f"a playground command with the name {name!r} was not refused")
    unreached = [app for app in running if app not in reached]
    if unreached and post(f"/commands/{unreached[0]}/flow-webhook", token)[0] != 409:
        fail(f"the event flow in {unreached[0]}, which push delivery does not reach, was not refused")
    ok("commands refused without the token, from another origin, unknown, with a bad name, or away from push")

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

    if set(APP_SERVICES) <= set(running) and set(APP_SERVICES) <= reached:
        playground(stream, token)
    else:
        print("Playground: skipped (needs the four apps and their destinations: make pool)")
    print("The stand console shows the stand.")


def playground(stream: Stream, token: str) -> None:
    # A realistic name (TASK-089 follow-up), with digits so that runs do not meet.
    name = f"sofia.rossi{int.from_bytes(os.urandom(2), 'big') % 1000}"
    for app, command, app_type in (
        ("laravel", "pool-create", "user.created"),
        ("yii3", "pool-update", "user.updated"),
        ("symfony8", "pool-delete", "user.deleted"),
    ):
        started = int(time.time() * 1000) - 1000
        status, answer = post(f"/commands/{app}/{command}/{name}", token)
        if status != 202:
            fail(f"playground {command} in {app} answered {status}: {answer}")
        run, output = stream.wait_run(answer["run"]["id"], 60)
        if run["exitCode"] != 0:
            fail(f"playground {command} in {app}: {output[-500:]!r}")
        deadline = time.monotonic() + WAIT_SECONDS
        while True:
            with stream.lock:
                event = next(
                    (
                        e
                        for e in stream.events.values()
                        if e["atMs"] >= started and e["appType"] == app_type and e["origin"] == "admin"
                    ),
                    None,
                )
            if event is not None:
                states = {a: event["apps"].get(a) or {} for a in APP_SERVICES}
                waiting = [a for a, s in states.items() if s.get("received", 0) < 1 or not s.get("copySource")]
                if not waiting:
                    break
            if time.monotonic() > deadline:
                missing = "no event" if event is None else "not yet received or copied in " + ", ".join(waiting)
                fail(f"{app_type} by {app}: {missing}")
            time.sleep(1)
        if event["authorApp"] != app:
            fail(f"{app_type} by {app} names {event['authorApp'] or event['author']} as its author")
        own = [a for a, s in states.items() if s.get("own")]
        if own != [app]:
            fail(f"{app_type} by {app}: its own receipt is marked in {own}")
        # The console reads the apps once a second, so this is when it saw the last receipt, not each app's own time.
        seen = max(s.get("receivedAfterMs") or 0 for s in states.values())
        ok(f"playground: {app_type} by {app}, received and copied in all four apps (seen within {seen} ms)")


if __name__ == "__main__":
    main()
