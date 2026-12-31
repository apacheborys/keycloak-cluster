"""The commands the page can start (TDD-008 §4.4): a fixed list. Nothing comes from the request but the app, the
command and, for the playground's commands (TDD-009 §4.5), a user name checked against NAME."""

from __future__ import annotations

import itertools
import re
import threading
import time
from collections.abc import Callable
from dataclasses import dataclass

# How each app's container runs its console, from its working directory (/app).
CONSOLES = {
    "symfony": ["php", "bin/console"],
    "symfony8": ["php", "bin/console"],
    "laravel": ["php", "artisan"],
    "yii3": ["./yii"],
}

COMMANDS = {
    "flow-webhook": ["keycloak:events:flow", "--via=webhook"],
    "catch-up": ["keycloak:events:catch-up"],
    "reconcile": ["keycloak:events:reconcile"],
    "status": ["keycloak:events:status"],
    "copies": ["keycloak:events:copies"],
    # The playground: the app changes a pool user with its own client (TASK-089); the name is the last argument.
    "pool-create": ["keycloak:pool", "create"],
    "pool-update": ["keycloak:pool", "update"],
    "pool-delete": ["keycloak:pool", "delete"],
}
WITH_NAME = frozenset({"pool-create", "pool-update", "pool-delete"})
NAME = re.compile(r"^[a-z]{2,20}\.[a-z]{2,20}[0-9]{0,3}$")

# The flow waits for its changes to reach this app's copy, so it runs only in an app that push delivery reaches.
NEEDS_PUSH_TARGET = frozenset({"flow-webhook"})

OUTPUT_CAP = 1024 * 1024
# What a page that opens later still gets of each app's last run.
TAIL_CHARS = 64 * 1024
TIMEOUT_SECONDS = 300


class Refused(Exception):
    def __init__(self, status: int, reason: str) -> None:
        super().__init__(reason)
        self.status = status
        self.reason = reason


def argv(app: str, command: str, name: str | None = None) -> list[str]:
    if app not in CONSOLES:
        raise Refused(404, f"unknown app {app!r}")
    if command not in COMMANDS:
        raise Refused(404, f"unknown command {command!r}")
    if command not in WITH_NAME:
        if name is not None:
            raise Refused(400, f"{command} takes no name")
        return [*CONSOLES[app], *COMMANDS[command]]
    if name is None or NAME.fullmatch(name) is None:
        raise Refused(400, "the name must be first.last (a-z), then up to 3 digits")
    return [*CONSOLES[app], *COMMANDS[command], name]


@dataclass
class Run:
    id: int
    app: str
    command: str
    started_ms: int
    state: str = "running"  # running, done, failed
    exit_code: int | None = None
    output_bytes: int = 0
    tail: str = ""

    def to_json(self) -> dict:
        return {
            "id": self.id,
            "app": self.app,
            "command": self.command,
            "startedMs": self.started_ms,
            "state": self.state,
            "exitCode": self.exit_code,
        }


Exec = Callable[[str, list[str], Callable[[bytes], bool], float], int]


class Runner:
    """Starts one command per app at a time and publishes its output.

    exec_in(service, argv, on_output, timeout) runs the command in the service's container and returns its exit
    code; on_output returns False once the output cap is reached, to stop reading.
    """

    def __init__(
        self,
        exec_in: Exec,
        publish: Callable[[list[dict]], None],
        push_targets: Callable[[], frozenset[str]],
        apps: list[str],
    ) -> None:
        self._exec = exec_in
        self._publish = publish
        self._push_targets = push_targets
        self._apps = frozenset(apps)
        self._busy: dict[str, Run] = {}
        self._last: dict[str, Run] = {}
        self._lock = threading.Lock()
        self._ids = itertools.count(1)

    def start(self, app: str, command: str, name: str | None = None) -> Run:
        cmd = argv(app, command, name)
        if app not in self._apps:
            raise Refused(404, f"unknown app {app!r}")
        if command in NEEDS_PUSH_TARGET and app not in self._push_targets():
            reached = ", ".join(sorted(self._push_targets())) or "none"
            raise Refused(409, f"{command} runs only in an app that push delivery reaches ({reached})")
        with self._lock:
            if app in self._busy:
                raise Refused(409, f"{app} is already running {self._busy[app].command}")
            label = command if name is None else f"{command} {name}"
            run = Run(next(self._ids), app, label, int(time.time() * 1000))
            self._busy[app] = run
        self._publish([{"kind": "run", "run": run.to_json()}])
        threading.Thread(target=self._work, args=(run, cmd), name=f"run-{run.id}", daemon=True).start()
        return run

    def runs(self) -> list[dict]:
        """Each app's running or last run, with the end of its output, for a page that opens now."""
        with self._lock:
            runs = {**self._last, **self._busy}.values()
            return [{"run": r.to_json(), "tail": r.tail} for r in runs]

    def _work(self, run: Run, cmd: list[str]) -> None:
        def on_output(chunk: bytes) -> bool:
            room = OUTPUT_CAP - run.output_bytes
            if room <= 0:
                return False
            chunk = chunk[:room]
            run.output_bytes += len(chunk)
            text = chunk.decode("utf-8", "replace")
            run.tail = (run.tail + text)[-TAIL_CHARS:]
            self._publish([{"kind": "output", "runId": run.id, "text": text}])
            if run.output_bytes >= OUTPUT_CAP:
                self._publish([{"kind": "output", "runId": run.id, "text": "\n[output cut at 1 MiB]\n"}])
                return False
            return True

        try:
            run.exit_code = self._exec(run.app, cmd, on_output, TIMEOUT_SECONDS)
            run.state = "done"
        except Exception as e:  # the run's failure goes to the page, not to the server
            run.state = "failed"
            self._publish([{"kind": "output", "runId": run.id, "text": f"\n[{e}]\n"}])
        finally:
            with self._lock:
                self._busy.pop(run.app, None)
                self._last[run.app] = run
            self._publish([{"kind": "run", "run": run.to_json()}])
