#!/usr/bin/env python3
"""Event delivery on the stand's two Keycloak nodes (TDD-004 §5, TASK-060).

Runs against `make events-up`: the keycloak-event-delivery jar in extensions/, docker-compose.events.yml layered
on, and the stand receiver (scripts/events-receiver.py). Each run creates the realm events-e2e, points its
delivery settings at the receiver, and checks:

- the operator policy refuses settings on save;
- signed events arrive, once each, from both nodes;
- retries after 503, then delivery; a dead row after 410;
- a node killed during a send: the other node sends the event after the lease expires;
- a broken or locked outbox table: logins and admin changes still succeed, and an ERROR is logged (ADR 0013);
- TLS (TASK-064): a receiver signed by the stand CA in truststore-paths is trusted, a self-signed one is not;
- per-user order (TASK-068): a user's updates through both nodes, some of them retried, arrive in the order they
  happened.
"""

import json
import os
import statistics
import subprocess
import time
import unittest
from datetime import datetime, timezone

from eventstand import (
    COMPOSE,
    DEFAULT_SECRET,
    GATEWAY,
    HOOK,
    NODES,
    ROOT,
    TAB,
    answers,
    call,
    compose,
    env,
    logs_since,
    psql,
    received,
    receiver,
    wait_until,
)

REALM = "events-e2e"


class EventDeliveryTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        e = env()
        cls.secret = e.get("EVENTS_WEBHOOK_SECRET", DEFAULT_SECRET)
        cls.admin = {"username": e["KC_BOOTSTRAP_ADMIN_USERNAME"], "password": e["KC_BOOTSTRAP_ADMIN_PASSWORD"]}
        token = cls.token(GATEWAY)
        call(GATEWAY, "DELETE", f"/admin/realms/{REALM}", token)
        status, _ = call(GATEWAY, "POST", "/admin/realms", token, {"realm": REALM, "enabled": True})
        assert status == 201, f"realm: {status}"
        cls.realm_id = call(GATEWAY, "GET", f"/admin/realms/{REALM}", token)[1]["id"]
        receiver("ok", reset=True)
        cls.component = {
            "name": "Event delivery",
            "providerId": "Event delivery",
            "providerType": TAB,
            "parentId": cls.realm_id,
            "config": {
                "enabled": ["true"],
                "transport": ["http"],
                "http.url": [HOOK],
                "http.secret": [cls.secret],
            },
        }
        status, body = call(GATEWAY, "POST", f"/admin/realms/{REALM}/components", token, cls.component)
        assert status == 201, f"component: {status} {body}"
        cls.component["id"] = body.rsplit("/", 1)[1]

    @classmethod
    def tearDownClass(cls):
        receiver("ok")
        call(GATEWAY, "DELETE", f"/admin/realms/{REALM}", cls.token(GATEWAY))

    @classmethod
    def token(cls, base):
        status, body = call(
            base,
            "POST",
            "/realms/master/protocol/openid-connect/token",
            form={"grant_type": "password", "client_id": "admin-cli", **cls.admin},
        )
        assert status == 200, f"admin token from {base}: {status}"
        return body["access_token"]

    def create_user(self, name, base=GATEWAY, token=None, password=None):
        user = {
            "username": name,
            "enabled": True,
            "email": f"{name}@example.test",
            "emailVerified": True,
            "firstName": "Event",
            "lastName": "Check",
        }
        if password:
            user["credentials"] = [{"type": "password", "value": password, "temporary": False}]
        started = time.monotonic()
        status, location = call(base, "POST", f"/admin/realms/{REALM}/users", token or self.token(base), user)
        elapsed = time.monotonic() - started
        self.assertEqual(201, status, f"create {name}")
        return location.rsplit("/", 1)[1], elapsed

    def events_for(self, user_id, kind):
        return [r for r in received() if r["userId"] == user_id and r["type"] == kind]

    def delivered(self, user_id, kind):
        return [r for r in self.events_for(user_id, kind) if r["status"] == 204 and r["answered"]]

    def test_1_policy_refuses_settings_on_save(self):
        token = self.token(GATEWAY)
        path = f"/admin/realms/{REALM}/components/{self.component['id']}"
        for field, value, expected in [
            ("http.url", "https://example.com/hook", "allowed hosts"),
            ("http.url", "ftp://events-receiver/hook", "https://"),
            ("http.secret", "short", "16 characters"),
        ]:
            changed = json.loads(json.dumps(self.component))
            changed["config"][field] = [value]
            status, body = call(GATEWAY, "PUT", path, token, changed)
            self.assertEqual(400, status, f"{field}={value}")
            self.assertIn(expected, json.dumps(body))

    def test_2_delivers_signed_events(self):
        user_id, _ = self.create_user("evd-alice")
        created = wait_until("user.created", lambda: self.delivered(user_id, "user.created"))
        self.assertEqual(1, len(created))
        self.assertTrue(created[0]["valid"])
        self.assertEqual(created[0]["id"], created[0]["bodyId"])
        self.assertEqual(REALM, created[0]["realm"])
        token = self.token(GATEWAY)
        self.assertEqual(
            204,
            call(GATEWAY, "PUT", f"/admin/realms/{REALM}/users/{user_id}", token, {"firstName": "Alice"})[0],
        )
        wait_until("user.updated", lambda: self.delivered(user_id, "user.updated"))
        self.assertEqual(204, call(GATEWAY, "DELETE", f"/admin/realms/{REALM}/users/{user_id}", token)[0])
        wait_until("user.deleted", lambda: self.delivered(user_id, "user.deleted"))

    def test_3_two_nodes_send_each_event_once(self):
        tokens = {name: self.token(base) for name, base in NODES.items()}
        ids = []
        for i in range(30):
            name = "keycloak-1" if i % 2 == 0 else "keycloak-2"
            ids.append(self.create_user(f"evd-pair-{i}", NODES[name], tokens[name])[0])
        wanted = set(ids)

        def all_delivered():
            got = [r for r in received() if r["userId"] in wanted and r["type"] == "user.created"]
            return got if {r["userId"] for r in got if r["status"] == 204} == wanted else None

        got = wait_until("30 user.created events", all_delivered, timeout=90)
        event_ids = [r["id"] for r in got]
        self.assertEqual(len(event_ids), len(set(event_ids)), "an event was sent twice")
        peers = {r["peer"] for r in got}
        print(f"\n  two nodes: {len(got)} events from {len(peers)} sender address(es)")

    def test_4_retries_after_503_then_delivers(self):
        receiver("status:503")
        try:
            user_id, _ = self.create_user("evd-retry")
            wait_until("two attempts", lambda: len(self.events_for(user_id, "user.created")) >= 2, timeout=60)
        finally:
            receiver("ok")
        wait_until("delivery after the target recovers", lambda: self.delivered(user_id, "user.created"), 120)
        attempts = self.events_for(user_id, "user.created")
        self.assertEqual(1, len({r["id"] for r in attempts}), "retries keep the event id")

    def test_5_dead_after_410(self):
        receiver("status:410")
        try:
            user_id, _ = self.create_user("evd-gone")
            first = wait_until("one attempt", lambda: self.events_for(user_id, "user.created"))
        finally:
            receiver("ok")

        def dead_row():
            row = psql(f"SELECT status, last_error FROM evd_outbox WHERE event_id = '{first[0]['id']}'").stdout.strip()
            return row if row.startswith("DEAD") else None

        row = wait_until("a dead row", dead_row)
        self.assertEqual("DEAD|HTTP 410", row)
        time.sleep(4)
        self.assertEqual(1, len(self.events_for(user_id, "user.created")), "a dead row is not sent again")

    def test_6_node_killed_during_a_send(self):
        addresses = {}
        for name in NODES:
            container = compose("ps", "-q", name).stdout.strip()
            inspect = subprocess.run(
                ["docker", "inspect", "-f", "{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}", container],
                check=True,
                capture_output=True,
                text=True,
            )
            for address in inspect.stdout.split():
                addresses[address] = name
        receiver("slow:3000")
        killed = None
        try:
            user_id, _ = self.create_user("evd-kill")
            first = wait_until("a send in flight", lambda: self.events_for(user_id, "user.created"))[0]
            killed = addresses[first["peer"]]
            compose("kill", killed)
            receiver("ok")
            again = wait_until(
                "the other node to send after the lease expired",
                lambda: [r for r in self.delivered(user_id, "user.created") if r["peer"] != first["peer"]],
                timeout=60,
            )
            self.assertEqual(first["id"], again[0]["id"])
            print(f"\n  node kill: {killed} killed; resent after {again[0]['at'] - first['at']:.1f} s")
        finally:
            receiver("ok")
            if killed:
                compose("start", killed)
                wait_until(
                    f"{killed} back",
                    lambda: answers(NODES[killed]),
                    timeout=180,
                    step=2,
                )

    def login(self, username, password):
        status, body = call(
            GATEWAY,
            "POST",
            f"/realms/{REALM}/protocol/openid-connect/token",
            form={"grant_type": "password", "client_id": "admin-cli", "username": username, "password": password},
        )
        if status != 200:
            print(f"\n  login {username}: {status} {body}")
        return status

    def test_7_broken_table_does_not_fail_logins_or_changes(self):
        password = "Evd-login-0123"
        self.create_user("evd-login-broken", password=password)
        since = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
        psql("ALTER TABLE evd_outbox RENAME TO evd_outbox_broken")
        try:
            self.assertEqual(200, self.login("evd-login-broken", password))
            self.create_user("evd-while-broken")
        finally:
            psql("ALTER TABLE evd_outbox_broken RENAME TO evd_outbox")
        wait_until("an ERROR about the lost event", lambda: "was not recorded" in logs_since(since), 30, 1)

    def test_8_locked_table_costs_at_most_the_timeout(self):
        password = "Evd-login-0123"
        self.create_user("evd-login-locked", password=password)
        token = self.token(GATEWAY)
        baseline = statistics.median(self.create_user(f"evd-base-{i}", token=token)[1] for i in range(5))
        e = env()
        since = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
        locker = subprocess.Popen(
            [
                *COMPOSE,
                "exec",
                "-T",
                "postgres",
                "psql",
                "-U",
                e["POSTGRES_USER"],
                "-d",
                e["POSTGRES_DB"],
                "-c",
                "BEGIN; LOCK TABLE evd_outbox IN ACCESS EXCLUSIVE MODE; SELECT pg_sleep(6); COMMIT;",
            ],
            cwd=ROOT,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        try:
            time.sleep(1.5)
            self.assertEqual(200, self.login("evd-login-locked", password))
            _, locked = self.create_user("evd-while-locked", token=token)
        finally:
            locker.wait(timeout=30)
        print(f"\n  locked table: admin create {locked * 1000:.0f} ms, baseline {baseline * 1000:.0f} ms")
        self.assertLess(locked, baseline + 1.0)
        wait_until("an ERROR about the lost event", lambda: "was not recorded" in logs_since(since), 30, 1)

    def test_9_truststore_paths_reach_the_transport(self):
        token = self.token(GATEWAY)
        path = f"/admin/realms/{REALM}/components/{self.component['id']}"

        def point_at(url):
            changed = json.loads(json.dumps(self.component))
            changed["config"]["http.url"] = [url]
            self.assertEqual(204, call(GATEWAY, "PUT", path, token, changed)[0], url)

        try:
            point_at(HOOK.replace("http://events-receiver:8090", "https://events-receiver:8443"))
            user_id, _ = self.create_user("evd-tls-trusted")
            created = wait_until("delivery over TLS", lambda: self.delivered(user_id, "user.created"))
            self.assertEqual(8443, created[0]["listener"])

            point_at(HOOK.replace("http://events-receiver:8090", "https://events-receiver:8444"))
            user_id, _ = self.create_user("evd-tls-untrusted")

            def refused():
                row = psql(
                    "SELECT status, last_error FROM evd_outbox o WHERE o.user_id = "
                    f"'{user_id}' AND o.type = 'user.created' AND o.attempts > 0"
                ).stdout.strip()
                return row or None

            row = wait_until("an attempt the certificate check refused", refused, 30)
            self.assertTrue(row.startswith("PENDING|"), row)
            self.assertIn("TLS failed: SSLHandshakeException", row)
            self.assertEqual([], self.events_for(user_id, "user.created"), "no request reaches an untrusted host")
        finally:
            point_at(HOOK)

    def test_9b_a_users_events_arrive_in_order(self):
        tokens = {name: self.token(base) for name, base in NODES.items()}
        user_id, _ = self.create_user("evd-order")
        wait_until("user.created", lambda: self.delivered(user_id, "user.created"))

        def update(i):
            name = "keycloak-1" if i % 2 == 0 else "keycloak-2"
            path = f"/admin/realms/{REALM}/users/{user_id}"
            self.assertEqual(204, call(NODES[name], "PUT", path, tokens[name], {"firstName": f"Order{i}"})[0])

        receiver("status:503")
        try:
            for i in range(4):
                update(i)
            # Test 9 leaves retries behind, so the realm's circuit may be paused for up to 60 s.
            wait_until("a refused attempt", lambda: self.events_for(user_id, "user.updated"), 90)
        finally:
            receiver("ok")
        for i in range(4, 10):
            update(i)

        def first_deliveries():
            ok = sorted(self.delivered(user_id, "user.updated"), key=lambda r: r["at"])
            first = {}
            for r in ok:
                first.setdefault(r["id"], r)
            return list(first.values()) if len(first) >= 10 else None

        got = wait_until("ten updates delivered", first_deliveries, 120)
        occurred = [json.loads(r["body"])["occurredAt"] for r in got]
        self.assertEqual(sorted(occurred), occurred, "a later update overtook an earlier one")
        print(f"\n  order: 10 updates through both nodes, {len(self.events_for(user_id, 'user.updated'))} attempts")


if __name__ == "__main__":
    os.chdir(ROOT)
    unittest.main(verbosity=2)
