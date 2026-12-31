"""python -m stand_console: the stand console (TDD-008). Settings come from the environment (docker-compose.yml)."""

from __future__ import annotations

import logging
import os
import secrets
import signal
import threading

from psycopg.conninfo import make_conninfo

from .commands import Refused, Runner
from .docker import Docker
from .model import Book
from .poller import Poller
from .server import Console, Hub, serve
from .sources import AppSource, Database, KeycloakSource


def conninfo(database: str) -> str:
    return make_conninfo(
        host=os.environ.get("CONSOLE_DB_HOST", "postgres"),
        port=os.environ.get("CONSOLE_DB_PORT", "5432"),
        dbname=database,
        user=os.environ.get("CONSOLE_DB_USER", "stand_console"),
        password=os.environ["CONSOLE_DB_PASSWORD"],
        application_name="stand-console",
        # A query that hangs must not stop the poller for long.
        options="-c statement_timeout=5000",
    )


def apps() -> list[tuple[str, str]]:
    """CONSOLE_APPS: "name=database,…", in the order the page shows them."""
    pairs = [item.split("=", 1) for item in os.environ.get("CONSOLE_APPS", "").split(",") if "=" in item]
    return [(name.strip(), db.strip()) for name, db in pairs]


def clients() -> dict[str, str]:
    """CONSOLE_CLIENTS: "client-id=app,…", each app's Keycloak client (TDD-009 §4.3)."""
    pairs = [item.split("=", 1) for item in os.environ.get("CONSOLE_CLIENTS", "").split(",") if "=" in item]
    return {client.strip(): app.strip() for client, app in pairs}


def main() -> None:
    logging.basicConfig(level=os.environ.get("CONSOLE_LOG_LEVEL", "INFO"), format="%(levelname)s %(name)s: %(message)s")
    realm = os.environ.get("CONSOLE_REALM", "demo")
    port = 8095
    public_port = int(os.environ.get("CONSOLE_PUBLIC_PORT", str(port)))
    hosts = frozenset(f"{name}:{public_port}" for name in ("localhost", "127.0.0.1"))

    book = Book(clients=clients())
    lock = threading.Lock()
    hub = Hub()
    keycloak = KeycloakSource(Database(conninfo(os.environ.get("CONSOLE_KEYCLOAK_DB", "keycloak")), "keycloak"), realm)
    sources = [AppSource(name, Database(conninfo(db), name), realm) for name, db in apps()]
    docker = Docker() if os.path.exists("/var/run/docker.sock") else None
    poller = Poller(book, lock, hub.publish, keycloak, sources, docker, os.environ.get("CONSOLE_PROJECT", ""))

    project = os.environ.get("CONSOLE_PROJECT", "")

    def exec_in(service: str, argv: list[str], on_output, timeout: float) -> int:
        if docker is None:
            raise Refused(503, "no Docker socket")
        found = [c for c in docker.containers(project) if c["service"] == service and c["state"] == "running"]
        if not found:
            raise Refused(409, f"{service} is not running")
        return docker.exec_in(found[0]["id"], argv, on_output, timeout)

    runner = Runner(exec_in, hub.publish, poller.push_targets, [s.name for s in sources])

    def start_command(app: str, command: str, name: str | None = None) -> dict:
        return runner.start(app, command, name).to_json()

    def snapshot() -> list[dict]:
        with lock:
            first = book.snapshot()
        runs = [
            message
            for item in runner.runs()
            for message in (
                {"kind": "run", "run": item["run"]},
                {"kind": "output", "runId": item["run"]["id"], "text": item["tail"]},
            )
        ]
        return [first, {"kind": "apps", "apps": [s.name for s in sources]}, *poller.state(), *runs]

    def search(q: str) -> dict:
        with lock:
            return book.search(q)

    console = Console(hub, snapshot, search, hosts, start_command, secrets.token_urlsafe(32))
    server = serve(console, ("0.0.0.0", port))  # published on 127.0.0.1 only (docker-compose.yml)
    threading.Thread(target=poller.run, name="poller", daemon=True).start()
    signal.signal(signal.SIGTERM, lambda *_: threading.Thread(target=server.shutdown, daemon=True).start())
    logging.getLogger("stand_console").info("listening on port %d (realm %s)", port, realm)
    server.serve_forever()
    poller.stop()


if __name__ == "__main__":
    main()
