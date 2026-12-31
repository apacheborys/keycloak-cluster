import http.client
import json
import threading
import unittest

from stand_console import server as server_module
from stand_console.commands import Refused
from stand_console.server import Console, Hub, serve


class ServerTest(unittest.TestCase):
    def setUp(self):
        self.hub = Hub()
        self.started = []
        console = Console(
            self.hub,
            lambda: [{"kind": "snapshot", "events": [], "outbox": {}}],
            lambda q: {"users": [], "events": [], "q": q},
            frozenset({"localhost:8095"}),
            self.start,
            "the-token",
        )
        self.server = serve(console, ("127.0.0.1", 0))
        self.port = self.server.server_address[1]
        threading.Thread(target=self.server.serve_forever, daemon=True).start()

    def start(self, app, command, name=None):
        if command == "busy":
            raise Refused(409, "busy")
        self.started.append((app, command) if name is None else (app, command, name))
        return {"id": 1, "app": app, "command": command}

    def post(self, path, origin="http://localhost:8095", token="the-token"):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=5)
        conn.putrequest("POST", path, skip_host=True)
        conn.putheader("Host", "localhost:8095")
        if origin is not None:
            conn.putheader("Origin", origin)
        if token is not None:
            conn.putheader("X-Console-Token", token)
        conn.putheader("Content-Length", "0")
        conn.endheaders()
        response = conn.getresponse()
        return response.status, json.loads(response.read() or b"{}")

    def test_the_page_carries_the_token(self):
        _, body = self.request("GET", "/")
        self.assertIn(b'content="the-token"', body)

    def test_a_command_starts_with_origin_and_token(self):
        status, body = self.post("/commands/symfony/status")
        self.assertEqual(202, status)
        self.assertEqual([("symfony", "status")], self.started)
        self.assertEqual("status", body["run"]["command"])

    def test_a_playground_command_carries_its_name(self):
        status, _ = self.post("/commands/laravel/pool-create/anna.kowalska")
        self.assertEqual(202, status)
        self.assertEqual([("laravel", "pool-create", "anna.kowalska")], self.started)
        status, _ = self.post("/commands/laravel/pool-create/anna.kowalska/more")
        self.assertEqual(404, status)

    def test_a_command_from_another_site_or_without_the_token_is_refused(self):
        for origin, token in (
            ("http://evil.example", "the-token"),
            (None, "the-token"),
            ("http://localhost:8095", None),
            ("http://localhost:8095", "wrong"),
        ):
            status, _ = self.post("/commands/symfony/status", origin, token)
            self.assertEqual(403, status, (origin, token))
        self.assertEqual([], self.started)

    def test_refusals_from_the_runner_keep_their_status(self):
        status, body = self.post("/commands/symfony/busy")
        self.assertEqual((409, "busy"), (status, body["error"]))

    def test_other_post_paths_are_not_found(self):
        for path in ("/commands/symfony", "/commands/a/b/c/d", "/other/a/b"):
            status, _ = self.post(path)
            self.assertEqual(404, status, path)

    def tearDown(self):
        self.server.shutdown()
        self.server.server_close()

    def request(self, method, path, host="localhost:8095"):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=5)
        conn.putrequest(method, path, skip_host=True)
        conn.putheader("Host", host)
        conn.endheaders()
        response = conn.getresponse()
        return response, response.read() if path != "/events" else b""

    def test_serves_the_page_with_security_headers(self):
        response, body = self.request("GET", "/")
        self.assertEqual(200, response.status)
        self.assertIn(b"Stand console", body)
        self.assertIn("default-src 'self'", response.getheader("Content-Security-Policy"))
        self.assertEqual("nosniff", response.getheader("X-Content-Type-Options"))

    def test_refuses_another_host(self):
        for host in ("evil.example:8095", "localhost:9999", ""):
            response, _ = self.request("GET", "/", host)
            self.assertEqual(421, response.status, host)
            response, _ = self.request("POST", "/commands/catch-up", host)
            self.assertEqual(421, response.status, host)

    def test_unknown_paths_and_files_are_not_found(self):
        for path in ("/nope", "/static/../server.py", "/static/index.html"):
            response, _ = self.request("GET", path)
            self.assertEqual(404, response.status, path)

    def test_search_passes_the_query(self):
        response, body = self.request("GET", "/users?q=alice")
        self.assertEqual(200, response.status)
        self.assertEqual("alice", json.loads(body)["q"])

    def test_stream_sends_the_snapshot_then_published_messages(self):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=5)
        conn.putrequest("GET", "/events", skip_host=True)
        conn.putheader("Host", "localhost:8095")
        conn.endheaders()
        response = conn.getresponse()
        self.assertEqual("text/event-stream", response.getheader("Content-Type"))
        self.assertEqual("snapshot", json.loads(response.fp.readline()[6:])["kind"])
        response.fp.readline()
        self.hub.publish([{"kind": "event", "event": {"id": "e1"}}])
        self.assertEqual("e1", json.loads(response.fp.readline()[6:])["event"]["id"])
        conn.close()


class HubTest(unittest.TestCase):
    def test_a_page_that_cannot_keep_up_is_dropped_without_blocking(self):
        original = server_module.CLIENT_QUEUE
        server_module.CLIENT_QUEUE = 2
        try:
            hub = Hub()
            slow = hub.subscribe()
            publisher = threading.Thread(target=hub.publish, args=([{"n": 1}, {"n": 2}, {"n": 3}],), daemon=True)
            publisher.start()
            publisher.join(2)
            self.assertFalse(publisher.is_alive(), "publish blocked on a full page queue")
            self.assertIsNone(slow.get_nowait())  # the stream's end marker, after the queue was emptied
            hub.publish([{"n": 4}])  # the dropped page gets nothing more
            self.assertTrue(slow.empty())
        finally:
            server_module.CLIENT_QUEUE = original


if __name__ == "__main__":
    unittest.main()
