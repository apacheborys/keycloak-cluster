#!/usr/bin/env python3
"""Keycloak user changes reach the Symfony app's local copy (TDD-004 §4.10, TASK-063). Run by `make events-flow`.

1. Webhook: delivery on; `keycloak:events:flow --via=webhook` changes a user and waits for each change.
2. Catch-up: delivery off (nothing is recorded or sent); the changes come from Keycloak's stored events through
   keycloak:events:catch-up, each once, also when read again (ADR 0015 compliance).
3. Reconcile: delivery off; keycloak:events:reconcile brings the copy up to date and marks a deleted user.
4. SQS (TASK-064): the aws-sqs transport sends to ElasticMQ; `--via=sqs` reads the FIFO queue and checks the
   transport's contract (eventId attribute, message group = user id).
5. Pub/Sub (TASK-065): the gcp-pubsub transport publishes to the emulator with ordering; `--via=pubsub` pulls the
   subscription and checks the eventId attribute and the ordering key (user id).
Delivery is switched back on, over http to the Symfony app, at the end, also after a failure.

`--app laravel` runs the same paths on the Laravel app (TASK-074), `--app yii3` on the Yii3 app (TASK-079): delivery
goes to the app's webhook route and the flow is its own `keycloak:events:flow`.
"""

import argparse
import importlib.util
import os
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
COMPOSE = ["docker", "compose", "-f", "docker-compose.yml", "-f", "docker-compose.events.yml"]
_spec = importlib.util.spec_from_file_location("bootstrap_destinations", ROOT / "scripts" / "bootstrap-destinations.py")
bootstrap_destinations = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(bootstrap_destinations)


APPS = {
    "symfony": {"console": ["symfony", "php", "bin/console"], "hook": None},
    "laravel": {"console": ["laravel", "php", "artisan"], "hook": "http://laravel:8000/keycloak/events"},
    "yii3": {"console": ["yii3", "./yii"], "hook": "http://yii3:8000/keycloak/events"},
}


def run(*command, env=None):
    print("+", " ".join(command), flush=True)
    return subprocess.run(command, cwd=ROOT, check=False, env=env).returncode == 0


def bootstrap(delivery, transport="http", hook=None):
    env = {**os.environ, "EVENTS_WEBHOOK_URL": hook} if hook else None
    return run(sys.executable, "scripts/bootstrap-events.py", "--delivery", delivery, "--transport", transport, env=env)


def flow(app, via):
    return run(*COMPOSE, "exec", "-T", *app["console"], "keycloak:events:flow", f"--via={via}")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--app", choices=sorted(APPS), default="symfony")
    app = APPS[parser.parse_args().app]
    hook = app["hook"]
    results = {}
    # The pool's destinations (make pool) would push to the apps too, beside the path under test.
    pool_was_on = bootstrap_destinations.apply(False, only_existing=True)
    try:
        results["webhook"] = bootstrap("on", hook=hook) and flow(app, "webhook")
        results["catch-up"] = bootstrap("off", hook=hook) and flow(app, "catch-up")
        results["reconcile"] = flow(app, "reconcile")
        results["sqs"] = bootstrap("on", "aws-sqs") and flow(app, "sqs")
        results["pubsub"] = bootstrap("on", "gcp-pubsub") and flow(app, "pubsub")
    finally:
        bootstrap("on")
        if pool_was_on:
            bootstrap_destinations.apply(True, only_existing=True)
    for via, ok in results.items():
        print(f"{via}: {'OK' if ok else 'FAILED'}")
    sys.exit(0 if results and all(results.values()) else 1)


if __name__ == "__main__":
    main()
