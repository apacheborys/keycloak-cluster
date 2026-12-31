#!/usr/bin/env python3
"""The pool's event destinations in the demo realm (TDD-009 §4.3, TASK-089).

keycloak-event-delivery 0.3 sends a realm's events to each of its destinations on its own. The Symfony app is the
realm's 0.2 tab, the destination `default`, which scripts/bootstrap-events.py sets (and the events suites switch
between http, SQS and Pub/Sub). This script adds one http destination per other app: symfony8, laravel and yii3,
each to the app's webhook route. Then a change made by any app reaches all four.

    python3 scripts/bootstrap-destinations.py          # on (create or update)
    python3 scripts/bootstrap-destinations.py --off    # kept, but disabled: their apps get no pushes

scripts/test-events-flow.py turns them off while it runs, since it checks one path of delivery at a time, and turns
them back on afterwards if they were on.

All four apps accept the stand's one webhook secret (EVENTS_WEBHOOK_SECRET), so the destinations use it too.
"""

import argparse
import sys

from eventstand import GATEWAY, admin_token
from eventstand import call as gateway_call
from eventstand import env as stand_env

PAGE = "org.keycloak.services.ui.extend.UiPageProvider"
PROVIDER = "Event destinations"
APPS = {
    "symfony8": "http://symfony8:8000/keycloak/events",
    "laravel": "http://laravel:8000/keycloak/events",
    "yii3": "http://yii3:8000/keycloak/events",
}


def call(method, path, token, body=None):
    return gateway_call(GATEWAY, method, path, token, json_body=body)


def expect(result, *statuses, what):
    status, body = result
    if status not in statuses:
        sys.exit(f"{what}: HTTP {status} {body}")
    return body


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--off", action="store_true", help="disable the destinations instead")
    apply(not parser.parse_args().off)


def apply(enabled, only_existing=False):
    """Creates or updates the destinations; returns whether any of them was on before."""
    e = stand_env()
    realm = e.get("KEYCLOAK_BRIDGE_USER_REALM", "demo")
    secret = e.get("EVENTS_WEBHOOK_SECRET", "stand-events-secret-not-for-production")
    token = admin_token()
    realm_id = expect(call("GET", f"/admin/realms/{realm}", token), 200, what="realm")["id"]
    found = expect(call("GET", f"/admin/realms/{realm}/components?type={PAGE}", token), 200, what="components")
    ours = [c for c in found if c.get("providerId") == PROVIDER and c["name"] in APPS]
    existing = {c["name"]: c["id"] for c in ours}
    was_on = any(c.get("config", {}).get("enabled") == ["true"] for c in ours)
    for name, url in APPS.items():
        if only_existing and name not in existing:
            continue
        component = {
            "name": name,
            "providerId": PROVIDER,
            "providerType": PAGE,
            "parentId": realm_id,
            "config": {
                "name": [name],
                "enabled": ["true" if enabled else "false"],
                "transport": ["http"],
                "http.url": [url],
                "http.secret": [secret],
            },
        }
        if name in existing:
            component["id"] = existing[name]
            path = f"/admin/realms/{realm}/components/{existing[name]}"
            expect(call("PUT", path, token, component), 204, what=f"destination {name}")
        else:
            what = f"destination {name} (keycloak-event-delivery 0.3 or later? run make events-up)"
            expect(call("POST", f"/admin/realms/{realm}/components", token, component), 201, what=what)
        print(f"{realm}: destination {name} {'on' if enabled else 'off'}, http to {url}")
    return was_on


if __name__ == "__main__":
    main()
