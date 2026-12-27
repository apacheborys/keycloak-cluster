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
Delivery is switched back on, over http, at the end, also after a failure.
"""

import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
COMPOSE = ["docker", "compose", "-f", "docker-compose.yml", "-f", "docker-compose.events.yml"]


def run(*command):
    print("+", " ".join(command), flush=True)
    return subprocess.run(command, cwd=ROOT, check=False).returncode == 0


def bootstrap(delivery, transport="http"):
    return run(sys.executable, "scripts/bootstrap-events.py", "--delivery", delivery, "--transport", transport)


def flow(via):
    return run(*COMPOSE, "exec", "-T", "symfony", "php", "bin/console", "keycloak:events:flow", f"--via={via}")


def main():
    results = {}
    try:
        results["webhook"] = bootstrap("on") and flow("webhook")
        results["catch-up"] = bootstrap("off") and flow("catch-up")
        results["reconcile"] = flow("reconcile")
        results["sqs"] = bootstrap("on", "aws-sqs") and flow("sqs")
        results["pubsub"] = bootstrap("on", "gcp-pubsub") and flow("pubsub")
    finally:
        bootstrap("on")
    for via, ok in results.items():
        print(f"{via}: {'OK' if ok else 'FAILED'}")
    sys.exit(0 if results and all(results.values()) else 1)


if __name__ == "__main__":
    main()
