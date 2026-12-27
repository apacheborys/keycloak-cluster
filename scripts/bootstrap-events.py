#!/usr/bin/env python3
"""Event delivery for the demo realm (TDD-004 §4.10, TASK-063). Run by `make events-bootstrap`; idempotent.

- The realm stores user and admin events (with representations), for the catch-up (ADR 0015).
- A reader client for keycloak:events:catch-up: confidential, service account with only the realm-management
  role view-events, and on Keycloak 26.8+ the default client scope kc-admin-api.
- The realm's delivery settings: the http transport to the Symfony app's webhook route, or with
  `--transport aws-sqs` the SQS queue in ElasticMQ (TASK-064) that keycloak:events:consume-sqs reads, or with
  `--transport gcp-pubsub` the Pub/Sub emulator's topic (TASK-065), with ordering, whose subscription
  keycloak:events:consume-pubsub pulls. The topic and subscription are created first (the emulator forgets them).

`--delivery off` turns delivery off (events are then neither recorded nor sent), `--delivery on` back on.
"""

import argparse
import os
import sys

from eventstand import GATEWAY, TAB, admin_token
from eventstand import call as gateway_call
from eventstand import env as stand_env

DEFAULTS = {
    "KEYCLOAK_BRIDGE_USER_REALM": "demo",
    "EVENTS_WEBHOOK_SECRET": "stand-events-secret-not-for-production",
    "KEYCLOAK_EVENTS_READER_CLIENT_ID": "events-reader",
    "KEYCLOAK_EVENTS_READER_CLIENT_SECRET": "local-events-reader-secret-not-for-production",
    "EVENTS_WEBHOOK_URL": "http://symfony:8000/keycloak/events",
    "KEYCLOAK_EVENTS_SQS_QUEUE_URL": "http://elasticmq:9324/000000000000/keycloak-events.fifo",
    "KEYCLOAK_EVENTS_SQS_REGION": "eu-west-1",
    "KEYCLOAK_EVENTS_PUBSUB_TOPIC": "projects/keycloak-stand/topics/keycloak-events",
    "KEYCLOAK_EVENTS_PUBSUB_SUBSCRIPTION": "projects/keycloak-stand/subscriptions/keycloak-events",
}
PUBSUB_HOST_URL = "http://127.0.0.1:8085"
STORED_EVENT_DAYS = 7


def env():
    """Defaults, then .env, then the shell: the order docker compose uses for the same variables."""
    return {**DEFAULTS, **stand_env(), **{k: os.environ[k] for k in DEFAULTS if k in os.environ}}


def call(method, path, token=None, body=None):
    return gateway_call(GATEWAY, method, path, token, json_body=body)


def expect(result, *statuses, what):
    status, body = result
    if status not in statuses:
        sys.exit(f"{what}: HTTP {status} {body}")
    return body


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--delivery", choices=["on", "off"], default="on")
    parser.add_argument("--transport", choices=["http", "aws-sqs", "gcp-pubsub"], default="http")
    args = parser.parse_args()
    e = env()
    realm = e["KEYCLOAK_BRIDGE_USER_REALM"]
    token = admin_token()

    representation = expect(call("GET", f"/admin/realms/{realm}", token), 200, what=f"realm {realm}")
    representation.update(
        {
            "eventsEnabled": True,
            "eventsExpiration": STORED_EVENT_DAYS * 86400,
            "adminEventsEnabled": True,
            "adminEventsDetailsEnabled": True,
        }
    )
    expect(call("PUT", f"/admin/realms/{realm}", token, representation), 204, what="realm event storage")
    print(f"{realm}: stores user and admin events for {STORED_EVENT_DAYS} days")

    reader(token, realm, e["KEYCLOAK_EVENTS_READER_CLIENT_ID"], e["KEYCLOAK_EVENTS_READER_CLIENT_SECRET"])
    if args.transport == "aws-sqs":
        target = {
            "aws-sqs.queueUrl": e["KEYCLOAK_EVENTS_SQS_QUEUE_URL"],
            "aws-sqs.region": e["KEYCLOAK_EVENTS_SQS_REGION"],
        }
    elif args.transport == "gcp-pubsub":
        pubsub_topic(e["KEYCLOAK_EVENTS_PUBSUB_TOPIC"], e["KEYCLOAK_EVENTS_PUBSUB_SUBSCRIPTION"])
        target = {"gcp-pubsub.topic": e["KEYCLOAK_EVENTS_PUBSUB_TOPIC"], "gcp-pubsub.ordering": "true"}
    else:
        target = {"http.url": e["EVENTS_WEBHOOK_URL"], "http.secret": e["EVENTS_WEBHOOK_SECRET"]}
    delivery(token, realm, args.transport, target, args.delivery == "on")


def pubsub_topic(topic, subscription):
    """The emulator's topic and an ordered subscription to it; 409 means they exist already."""
    for path, body in [(topic, None), (subscription, {"topic": topic, "enableMessageOrdering": True})]:
        status, answer = gateway_call(PUBSUB_HOST_URL, "PUT", f"/v1/{path}", json_body=body or {})
        if status not in (200, 409):
            sys.exit(f"Pub/Sub {path}: HTTP {status} {answer} (is the emulator up? run make events-up)")
    print(f"Pub/Sub emulator: {topic} with ordered subscription {subscription}")


def reader(token, realm, client_id, secret):
    found = expect(call("GET", f"/admin/realms/{realm}/clients?clientId={client_id}", token), 200, what="clients")
    client = {
        "clientId": client_id,
        "enabled": True,
        "publicClient": False,
        "secret": secret,
        "serviceAccountsEnabled": True,
        "standardFlowEnabled": False,
        "directAccessGrantsEnabled": False,
        "description": "keycloak:events:catch-up: reads stored events only (TASK-063)",
    }
    if found:
        uuid = found[0]["id"]
        expect(call("PUT", f"/admin/realms/{realm}/clients/{uuid}", token, {**found[0], **client}), 204, what="reader")
    else:
        location = expect(call("POST", f"/admin/realms/{realm}/clients", token, client), 201, what="reader")
        uuid = location.rsplit("/", 1)[1]

    account = expect(call("GET", f"/admin/realms/{realm}/clients/{uuid}/service-account-user", token), 200, what="sa")
    rm = expect(call("GET", f"/admin/realms/{realm}/clients?clientId=realm-management", token), 200, what="rm")[0]
    mappings = f"/admin/realms/{realm}/users/{account['id']}/role-mappings/clients/{rm['id']}"
    assigned = expect(call("GET", mappings, token), 200, what="reader roles")
    extra = [r for r in assigned if r["name"] != "view-events"]
    if extra:
        expect(call("DELETE", mappings, token, extra), 204, what="remove reader roles")
    if not any(r["name"] == "view-events" for r in assigned):
        role = expect(
            call("GET", f"/admin/realms/{realm}/clients/{rm['id']}/roles/view-events", token), 200, what="role"
        )
        expect(call("POST", mappings, token, [role]), 204, what="grant view-events")

    # Keycloak 26.8+ puts the Admin API audience in the scope kc-admin-api; earlier versions have none.
    scopes = expect(call("GET", f"/admin/realms/{realm}/client-scopes", token), 200, what="client scopes")
    admin_api = [s for s in scopes if s["name"] == "kc-admin-api"]
    if admin_api:
        path = f"/admin/realms/{realm}/clients/{uuid}/default-client-scopes/{admin_api[0]['id']}"
        expect(call("PUT", path, token), 204, what="kc-admin-api")
    print(f"{realm}: reader client {client_id} holds only view-events")


def delivery(token, realm, transport, target, enabled):
    realm_id = expect(call("GET", f"/admin/realms/{realm}", token), 200, what="realm")["id"]
    found = expect(call("GET", f"/admin/realms/{realm}/components?type={TAB}", token), 200, what="components")
    found = [c for c in found if c.get("providerId") == "Event delivery"]
    component = {
        "name": "Event delivery",
        "providerId": "Event delivery",
        "providerType": TAB,
        "parentId": realm_id,
        "config": {
            "enabled": ["true" if enabled else "false"],
            "transport": [transport],
            **{name: [value] for name, value in target.items()},
        },
    }
    if found:
        component["id"] = found[0]["id"]
        path = f"/admin/realms/{realm}/components/{component['id']}"
        expect(call("PUT", path, token, component), 204, what="delivery settings")
    else:
        what = "delivery settings (is the extension installed? run make events-up)"
        expect(call("POST", f"/admin/realms/{realm}/components", token, component), 201, what=what)
    where = target.get("http.url") or target.get("aws-sqs.queueUrl") or target.get("gcp-pubsub.topic")
    print(f"{realm}: delivery {'on' if enabled else 'off'}, {transport} to {where}")


if __name__ == "__main__":
    main()
