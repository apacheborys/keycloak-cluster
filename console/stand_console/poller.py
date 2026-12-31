"""Reads the sources in a loop and hands what changed to the hub (TDD-008 §4.2)."""

from __future__ import annotations

import logging
import threading
import time
import urllib.parse
from collections.abc import Callable

from .docker import Docker, DockerError
from .model import Book
from .sources import ROW_LIMIT, WINDOW_MS, AppSource, KeycloakSource, now_ms

# The first read takes every copy, so that the search finds users written before the console started.
ALL_COPIES = 100_000

log = logging.getLogger(__name__)

# Read again behind the newest row seen: a transaction that committed late still shows.
OVERLAP_MS = 5000


class Poller:
    def __init__(
        self,
        book: Book,
        lock: threading.Lock,
        publish: Callable[[list[dict]], None],
        keycloak: KeycloakSource,
        apps: list[AppSource],
        docker: Docker | None,
        project: str,
        interval: float = 1.0,
    ) -> None:
        self._book = book
        self._lock = lock
        self._publish = publish
        self._keycloak = keycloak
        self._apps = apps
        self._docker = docker
        self._project = project
        self._interval = interval
        self._admin_since = self._user_since = now_ms() - WINDOW_MS
        self._copies_since: dict[str, int] = {app.name: 0 for app in apps}
        self._first = True
        self._containers: list[dict] | None = None
        self._delivery: list[dict] | None = None
        self._sources: dict[str, bool] = {}
        self._stop = threading.Event()

    def run(self) -> None:
        last_docker = 0.0
        while not self._stop.is_set():
            started = time.monotonic()
            try:
                self.poll_once()
                if self._docker is not None and started - last_docker >= 2:
                    last_docker = started
                    self.poll_containers()
            except Exception:  # one bad poll must not stop the console
                log.exception("poll failed")
            self._stop.wait(max(0.0, self._interval - (time.monotonic() - started)))

    def stop(self) -> None:
        self._stop.set()

    def poll_once(self) -> None:
        out: list[dict] = []
        now = now_ms()
        admin = self._keycloak.admin_events(self._admin_since)
        user = self._keycloak.user_events(self._user_since)
        outbox = self._keycloak.outbox(now - WINDOW_MS)
        destinations = self._keycloak.delivery()
        names = {d["id"]: d["name"] for d in destinations or self._delivery or []}
        with self._lock:
            out += self._book.apply_admin_events(admin)
            out += self._book.apply_user_events(user)
            if outbox is not None:
                out += self._book.apply_outbox(outbox[0], outbox[1], names)
        if admin:
            self._admin_since = max(self._admin_since, admin[-1]["time"] - OVERLAP_MS)
        if user:
            self._user_since = max(self._user_since, user[-1]["time"] - OVERLAP_MS)

        for app in self._apps:
            received = app.received(now - WINDOW_MS)
            copies = self._read_copies(app)
            with self._lock:
                out += self._book.apply_received(app.name, list(reversed(received)), None if self._first else now)
                out += self._book.apply_copies(app.name, copies)

        if destinations is not None:
            # Each destination with its waiting and dead rows.
            counts = outbox[1] if outbox is not None else {}
            delivery = [
                d
                | {
                    "waiting": sum(n for s, n in counts.get(d["id"], {}).items() if s != "DEAD"),
                    "dead": counts.get(d["id"], {}).get("DEAD", 0),
                }
                for d in destinations
            ]
            if delivery != self._delivery:
                self._delivery = delivery
                out.append({"kind": "delivery", "delivery": delivery})

        sources = {"keycloak": self._keycloak.db.up} | {app.name: app.db.up for app in self._apps}
        if sources != self._sources:
            self._sources = sources
            out.append({"kind": "sources", "sources": sources})
        self._first = False
        if out:
            self._publish(out)

    def poll_containers(self) -> None:
        try:
            containers = self._docker.containers(self._project) if self._docker else []
        except DockerError as e:
            log.warning("%s", e)
            containers = []
        # The ids are for the commands only; the page gets service, state and health.
        public = [{k: v for k, v in c.items() if k != "id"} for c in containers]
        if public != self._containers:
            self._containers = public
            self._publish([{"kind": "containers", "containers": public}])

    def push_targets(self) -> frozenset[str]:
        """The apps that push delivery reaches: an enabled http destination whose host names the app."""
        names = {app.name for app in self._apps}
        hosts = {
            urllib.parse.urlsplit(d.get("target") or "").hostname
            for d in self._delivery or []
            if d.get("enabled") and d.get("transport") == "http"
        }
        return frozenset(names & hosts)

    def state(self) -> list[dict]:
        """What a new page needs besides the book's snapshot."""
        return [
            {"kind": "containers", "containers": self._containers or []},
            {"kind": "sources", "sources": self._sources},
            *([{"kind": "delivery", "delivery": self._delivery}] if self._delivery is not None else []),
        ]

    def _read_copies(self, app: AppSource) -> list[dict]:
        """Every copy on the first read, then those written since the newest seen (with the overlap)."""
        rows = app.copies(self._copies_since[app.name], ALL_COPIES if self._first else ROW_LIMIT)
        if rows:
            self._copies_since[app.name] = max(self._copies_since[app.name], rows[-1]["updated_at"] - OVERLAP_MS)
        return rows
