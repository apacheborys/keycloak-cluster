"""The page, the Server-Sent Events stream and the search (TDD-008 §4.3, §4.5)."""

from __future__ import annotations

import contextlib
import hmac
import json
import logging
import queue
import threading
import urllib.parse
from collections.abc import Callable
from http import HTTPStatus
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from .commands import Refused

log = logging.getLogger(__name__)

STATIC = Path(__file__).parent / "static"
FILES = {
    "/": ("index.html", "text/html; charset=utf-8"),
    "/static/app.js": ("app.js", "text/javascript; charset=utf-8"),
    "/static/style.css": ("style.css", "text/css; charset=utf-8"),
}
HEARTBEAT_SECONDS = 15
CLIENT_QUEUE = 2000

SECURITY_HEADERS = {
    "Content-Security-Policy": "default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
    "X-Content-Type-Options": "nosniff",
    "Referrer-Policy": "no-referrer",
    "Cache-Control": "no-store",
}


class Hub:
    """Fans the poller's messages out to every open page. A page that cannot keep up is dropped."""

    def __init__(self) -> None:
        self._clients: set[queue.Queue] = set()
        self._lock = threading.Lock()

    def subscribe(self) -> queue.Queue:
        q: queue.Queue = queue.Queue(CLIENT_QUEUE)
        with self._lock:
            self._clients.add(q)
        return q

    def unsubscribe(self, q: queue.Queue) -> None:
        with self._lock:
            self._clients.discard(q)

    def publish(self, messages: list[dict]) -> None:
        with self._lock:
            clients = list(self._clients)
        for q in clients:
            try:
                for message in messages:
                    q.put_nowait(message)
            except queue.Full:
                # Never block here: the poller and the commands publish through this. Empty the page's queue and
                # tell its stream to end; the page reconnects and gets a snapshot.
                self.unsubscribe(q)
                with contextlib.suppress(queue.Empty):
                    while True:
                        q.get_nowait()
                q.put_nowait(None)


class Console:
    """What the handler needs, so that it can be tested without a database."""

    def __init__(
        self,
        hub: Hub,
        snapshot: Callable[[], list[dict]],
        search: Callable[[str], dict],
        hosts: frozenset[str],
        start_command: Callable[[str, str, str | None], dict] | None = None,
        token: str = "",
    ) -> None:
        self.hub = hub
        self.snapshot = snapshot
        self.search = search
        self.hosts = hosts
        self.start_command = start_command
        self.token = token
        # A browser sends Origin with every POST; a page of another site sends its own.
        self.origins = frozenset(f"http://{host}" for host in hosts)


def make_handler(console: Console) -> type[BaseHTTPRequestHandler]:
    class Handler(BaseHTTPRequestHandler):
        server_version = "stand-console"
        sys_version = ""

        def log_message(self, fmt: str, *args) -> None:
            log.debug("%s %s", self.address_string(), fmt % args)

        def do_GET(self) -> None:
            if not self._host_allowed():
                return
            url = urllib.parse.urlsplit(self.path)
            if url.path in FILES:
                name, content_type = FILES[url.path]
                body = (STATIC / name).read_bytes()
                if name == "index.html":
                    # Read by the page's script: only a page of this origin can read it (no CORS).
                    body = body.replace(b"{{token}}", console.token.encode())
                self._send(HTTPStatus.OK, body, content_type)
            elif url.path == "/events":
                self._stream()
            elif url.path == "/users":
                q = urllib.parse.parse_qs(url.query).get("q", [""])[0][:100]
                self._json(HTTPStatus.OK, console.search(q))
            else:
                self._json(HTTPStatus.NOT_FOUND, {"error": "not found"})

        def do_POST(self) -> None:
            if not self._host_allowed():
                return
            parts = [urllib.parse.unquote(p) for p in urllib.parse.urlsplit(self.path).path.strip("/").split("/")]
            if len(parts) not in (3, 4) or parts[0] != "commands" or console.start_command is None:
                self._json(HTTPStatus.NOT_FOUND, {"error": "not found"})
                return
            # Against requests from another site in the same browser: the Origin and the page's token.
            if self.headers.get("Origin", "") not in console.origins:
                self._json(HTTPStatus.FORBIDDEN, {"error": "origin not allowed"})
                return
            if not console.token or not hmac.compare_digest(self.headers.get("X-Console-Token", ""), console.token):
                self._json(HTTPStatus.FORBIDDEN, {"error": "missing or wrong token"})
                return
            try:
                # /commands/<app>/<command>[/<name>]: the playground's commands take a user name.
                run = console.start_command(parts[1], parts[2], parts[3] if len(parts) == 4 else None)
            except Refused as e:
                self._json(HTTPStatus(e.status), {"error": e.reason})
                return
            self._json(HTTPStatus.ACCEPTED, {"run": run})

        def _host_allowed(self) -> bool:
            # Against DNS rebinding: a page from another site that resolves its name to 127.0.0.1 sends its own Host.
            if self.headers.get("Host", "") in console.hosts:
                return True
            self._json(HTTPStatus.MISDIRECTED_REQUEST, {"error": "unknown host"})
            return False

        def _stream(self) -> None:
            q = console.hub.subscribe()
            try:
                self.send_response(HTTPStatus.OK)
                self.send_header("Content-Type", "text/event-stream")
                for name, value in SECURITY_HEADERS.items():
                    self.send_header(name, value)
                self.end_headers()
                for message in console.snapshot():
                    self._event(message)
                while True:
                    try:
                        message = q.get(timeout=HEARTBEAT_SECONDS)
                    except queue.Empty:
                        self.wfile.write(b": heartbeat\n\n")
                        self.wfile.flush()
                        continue
                    if message is None:
                        return
                    self._event(message)
            except (BrokenPipeError, ConnectionResetError, TimeoutError):
                return
            finally:
                console.hub.unsubscribe(q)

        def _event(self, message: dict) -> None:
            self.wfile.write(b"data: " + json.dumps(message, separators=(",", ":")).encode() + b"\n\n")
            self.wfile.flush()

        def _json(self, status: HTTPStatus, body: dict) -> None:
            self._send(status, json.dumps(body).encode(), "application/json")

        def _send(self, status: HTTPStatus, body: bytes, content_type: str) -> None:
            self.send_response(status)
            self.send_header("Content-Type", content_type)
            self.send_header("Content-Length", str(len(body)))
            for name, value in SECURITY_HEADERS.items():
                self.send_header(name, value)
            self.end_headers()
            self.wfile.write(body)

    return Handler


def serve(console: Console, address: tuple[str, int]) -> ThreadingHTTPServer:
    server = ThreadingHTTPServer(address, make_handler(console))
    server.daemon_threads = True
    return server
