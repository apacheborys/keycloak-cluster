#!/usr/bin/env python3
"""Webhook receiver for the event delivery checks (TASK-060). Stand only, never for production.

POST /hook checks X-Keycloak-Signature against EVENTS_WEBHOOK_SECRET (300 s window) and records the event.
How it answers is set over its control API, from the host:

- POST /control {"mode": "ok" | "status:<code>" | "slow:<ms>", "reset": true|false}
- GET /received: every request so far, with the sender's address, the listener and whether it was answered.

With certificates in /tls (scripts/events-tls.sh) it also serves /hook over TLS (TASK-064): on 8443 with a
certificate of the stand CA that Keycloak trusts, on 8444 with a self-signed one that Keycloak must refuse.

The Symfony app's own webhook route (TASK-062) replaces this receiver in the event flow (TASK-063); the fitness
runs (`make events-fitness`) still use it, since they control how it answers.
"""

import hashlib
import hmac
import json
import os
import ssl
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

SECRET = os.environ["EVENTS_WEBHOOK_SECRET"].encode()
WINDOW_SECONDS = 300
MAX_BODY = 64 * 1024

lock = threading.Lock()
state = {"mode": "ok", "received": []}


def signature_valid(header, body, now):
    parts = dict(p.split("=", 1) for p in header.split(",") if "=" in p)
    try:
        timestamp = int(parts["t"])
    except (KeyError, ValueError):
        return False
    if abs(now - timestamp) > WINDOW_SECONDS:
        return False
    expected = hmac.new(SECRET, f"{timestamp}.".encode() + body, hashlib.sha256).hexdigest()
    return hmac.compare_digest(expected, parts.get("v1", ""))


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, format, *args):
        pass

    def reply(self, status, payload=None):
        body = b"" if payload is None else json.dumps(payload).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def read_body(self):
        length = int(self.headers.get("Content-Length", "0"))
        return self.rfile.read(min(length, MAX_BODY))

    def do_GET(self):
        if self.path != "/received":
            self.reply(404)
            return
        with lock:
            self.reply(200, list(state["received"]))

    def do_POST(self):
        body = self.read_body()
        if self.path == "/control":
            command = json.loads(body or b"{}")
            with lock:
                state["mode"] = command.get("mode", state["mode"])
                if command.get("reset"):
                    state["received"].clear()
            self.reply(200, {"mode": state["mode"]})
            return
        if self.path != "/hook":
            self.reply(404)
            return
        valid = signature_valid(self.headers.get("X-Keycloak-Signature", ""), body, int(time.time()))
        try:
            event = json.loads(body)
        except ValueError:
            event = {}
        entry = {
            "id": self.headers.get("X-Keycloak-Event-Id"),
            "type": event.get("type"),
            "realm": event.get("realm"),
            "userId": event.get("userId"),
            "bodyId": event.get("id"),
            "peer": self.client_address[0],
            "listener": self.server.server_port,
            "valid": valid,
            "status": None,
            "answered": False,
            "at": time.time(),
            # The raw body, for the payload check of the fitness runs (TDD-004 §6.4).
            "body": body.decode(errors="replace"),
        }
        with lock:
            state["received"].append(entry)
            mode = state["mode"]
        status = 204
        if not valid:
            status = 401
        elif mode.startswith("status:"):
            status = int(mode.split(":", 1)[1])
        elif mode.startswith("slow:"):
            time.sleep(int(mode.split(":", 1)[1]) / 1000)
        with lock:
            entry["status"] = status
        self.reply(status)
        with lock:
            entry["answered"] = True


def serve_tls(port, certificate, key):
    server = ThreadingHTTPServer(("0.0.0.0", port), Handler)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(certificate, key)
    server.socket = context.wrap_socket(server.socket, server_side=True)
    threading.Thread(target=server.serve_forever, daemon=True).start()


if __name__ == "__main__":
    if os.path.exists("/tls/receiver.pem"):
        serve_tls(8443, "/tls/receiver.pem", "/tls/receiver.key")
        serve_tls(8444, "/tls/untrusted.pem", "/tls/untrusted.key")
    ThreadingHTTPServer(("0.0.0.0", 8090), Handler).serve_forever()
