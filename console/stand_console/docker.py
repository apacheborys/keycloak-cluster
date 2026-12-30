"""The Docker Engine API over its Unix socket, with the standard library only (TDD-008 §4.1)."""

from __future__ import annotations

import http.client
import json
import socket
import urllib.parse

API = "/v1.43"


class _UnixConnection(http.client.HTTPConnection):
    def __init__(self, path: str, timeout: float) -> None:
        super().__init__("localhost", timeout=timeout)
        self._path = path

    def connect(self) -> None:
        sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        sock.settimeout(self.timeout)
        sock.connect(self._path)
        self.sock = sock


class DockerError(Exception):
    pass


class Docker:
    def __init__(self, socket_path: str = "/var/run/docker.sock", timeout: float = 5.0) -> None:
        self._path = socket_path
        self._timeout = timeout

    def containers(self, project: str) -> list[dict]:
        """The compose project's containers: service, state, health."""
        filters = json.dumps({"label": [f"com.docker.compose.project={project}"]})
        items = self._json("GET", f"{API}/containers/json?all=1&filters={urllib.parse.quote(filters)}")
        out = []
        for item in items:
            labels = item.get("Labels") or {}
            status = item.get("Status") or ""
            health = next((h for h in ("healthy", "unhealthy", "starting") if f"({h})" in status), None)
            out.append(
                {
                    "service": labels.get("com.docker.compose.service", ""),
                    "id": item.get("Id", ""),
                    "state": item.get("State", ""),
                    "health": health,
                }
            )
        return sorted(out, key=lambda c: c["service"])

    def exec_in(self, container_id: str, argv: list[str], on_output, timeout: float) -> int:
        """Runs argv in the container, as `docker exec` does; returns its exit code.

        The output goes to on_output as it comes, stdout and stderr together. Reading stops when on_output returns
        False or after timeout seconds; the command itself then keeps running in its container.
        """
        created = self._json(
            "POST",
            f"{API}/containers/{container_id}/exec",
            {"Cmd": argv, "AttachStdout": True, "AttachStderr": True, "Tty": False},
        )
        exec_id = created["Id"]
        conn = _UnixConnection(self._path, timeout)
        try:
            conn.request(
                "POST",
                f"{API}/exec/{exec_id}/start",
                body=json.dumps({"Detach": False, "Tty": False}).encode(),
                headers={"Content-Type": "application/json"},
            )
            response = conn.getresponse()
            if response.status >= 400:
                raise DockerError(f"Docker API exec start: {response.status}")
            for chunk in _frames(response):
                if not on_output(chunk):
                    return -1
        except TimeoutError as e:
            raise DockerError(f"no output for {timeout:.0f} s; the command may still run in its container") from e
        except OSError as e:
            raise DockerError(f"Docker API: {e}") from e
        finally:
            conn.close()
        return int(self._json("GET", f"{API}/exec/{exec_id}/json").get("ExitCode") or 0)

    def _json(self, method: str, path: str, body: dict | None = None):
        conn = _UnixConnection(self._path, self._timeout)
        try:
            payload = None if body is None else json.dumps(body).encode()
            headers = {"Content-Type": "application/json"} if payload is not None else {}
            conn.request(method, path, body=payload, headers=headers)
            response = conn.getresponse()
            data = response.read()
        except OSError as e:
            raise DockerError(f"Docker API: {e}") from e
        finally:
            conn.close()
        if response.status >= 400:
            raise DockerError(f"Docker API {method} {path.split('?')[0]}: {response.status}")
        return json.loads(data) if data else None


def _frames(response):
    """The payloads of Docker's multiplexed stream: an 8-byte header (stream, 0, 0, 0, size) before each frame."""
    while True:
        header = response.read(8)
        if len(header) < 8:
            return
        size = int.from_bytes(header[4:8], "big")
        payload = response.read(size)
        if payload:
            yield payload
