#!/usr/bin/env python3
"""The scheduled catch-up (TDD-007 §4.5, TASK-082). Run by `make catch-up-schedule`, `-laravel` and `-yii3`.

1. Delivery off; the app's background runner (<app>-scheduler, profile schedule) starts with a short interval.
2. `keycloak:events:flow --via=schedule` changes a user in Keycloak and runs no command: only the scheduled catch-up
   can bring the changes, and each event must arrive exactly once.
3. keycloak:events:status exits 0: a run succeeded within --max-age.
4. While keycloak:events:hold-lock holds the catch-up's lock, a catch-up started by hand is skipped (exit 0).
5. The runner stops; once --max-age has passed, keycloak:events:status exits 1 (STALE).
The runner is stopped and delivery switched back on, over http to the Symfony app, at the end, also after a failure.
"""

import argparse
import os
import subprocess
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
COMPOSE = ["docker", "compose", "-f", "docker-compose.yml", "-f", "docker-compose.events.yml"]
APPS = {
    "symfony": {"console": ["symfony", "php", "bin/console"], "hook": None},
    "laravel": {"console": ["laravel", "php", "artisan"], "hook": "http://laravel:8000/keycloak/events"},
    "yii3": {"console": ["yii3", "./yii"], "hook": "http://yii3:8000/keycloak/events"},
}
# Laravel's scheduler runs a sub-minute job every 10 s (routes/console.php); the others take the interval as it is.
INTERVAL = "5"
MAX_AGE = 20
BUSY = "another run holds the lock; skipped."


def run(*command, env=None, capture=False):
    print("+", " ".join(command), flush=True)
    result = subprocess.run(command, cwd=ROOT, check=False, env=env, capture_output=capture, text=True)
    if capture:
        print(result.stdout + result.stderr, end="", flush=True)
    return result


def console(app, *args, capture=False):
    return run(*COMPOSE, "exec", "-T", *app["console"], *args, capture=capture)


def bootstrap(delivery, hook=None):
    env = {**os.environ, "EVENTS_WEBHOOK_URL": hook} if hook else None
    command = [sys.executable, "scripts/bootstrap-events.py", "--delivery", delivery, "--transport", "http"]
    return run(*command, env=env).returncode == 0


def runner(name, action):
    env = {**os.environ, "CATCH_UP_INTERVAL": INTERVAL}
    args = ["up", "-d", "--build", name] if action == "start" else ["stop", name]
    return run(*COMPOSE, "--profile", "schedule", *args, env=env).returncode == 0


def status(app, max_age):
    return console(app, "keycloak:events:status", f"--max-age={max_age}s", capture=True)


def start_point(app):
    """The first deploy's start point (TDD-007 §4.4); a stored cursor wins over it. A run killed by an earlier stop
    of the runner may still hold Laravel's cache lock (KEYCLOAK_EVENTS_LOCK_TTL): wait for it."""
    deadline = time.time() + 90
    while True:
        result = console(app, "keycloak:events:catch-up", "--since=now", capture=True)
        if result.returncode != 0 or BUSY not in result.stdout or time.time() > deadline:
            return result.returncode == 0 and BUSY not in result.stdout
        time.sleep(5)


def scheduled_flow(app):
    return console(app, "keycloak:events:flow", "--via=schedule", "--timeout=90").returncode == 0


def recent_status(app):
    result = status(app, MAX_AGE * 3)
    return result.returncode == 0 and "OK: a run succeeded" in result.stdout


def overlap_skipped(app):
    # The hold goes through the bridge's own runner, so it takes the very lock the catch-up takes.
    hold = subprocess.Popen(
        [*COMPOSE, "exec", "-T", *app["console"], "keycloak:events:hold-lock", "--seconds=15"],
        cwd=ROOT,
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT,
        text=True,
    )
    time.sleep(5)
    result = console(app, "keycloak:events:catch-up", capture=True)
    held = hold.communicate(timeout=60)[0]
    print(held, end="")
    return result.returncode == 0 and BUSY in result.stdout and "Released." in held


def stale_after_stop(app, name):
    if not runner(name, "stop"):
        return False
    deadline = time.time() + MAX_AGE * 3
    while time.time() < deadline:
        result = status(app, MAX_AGE)
        if result.returncode == 1 and "STALE" in result.stdout:
            return True
        time.sleep(5)
    return False


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--app", choices=sorted(APPS), default="symfony")
    name = parser.parse_args().app
    app = APPS[name]
    scheduler = f"{name}-scheduler"
    results = {}
    try:
        results["runner started"] = bootstrap("off", app["hook"]) and start_point(app) and runner(scheduler, "start")
        if results["runner started"]:
            results["scheduled catch-up, each event once"] = scheduled_flow(app)
            results["status OK"] = recent_status(app)
            results["overlapping run skipped"] = overlap_skipped(app)
            results["status STALE once stopped"] = stale_after_stop(app, scheduler)
    finally:
        runner(scheduler, "stop")
        bootstrap("on")
    for check, ok in results.items():
        print(f"{check}: {'OK' if ok else 'FAILED'}")
    sys.exit(0 if results and all(results.values()) else 1)


if __name__ == "__main__":
    main()
