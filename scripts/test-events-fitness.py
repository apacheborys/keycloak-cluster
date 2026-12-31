#!/usr/bin/env python3
"""Fitness functions of event delivery (TDD-004 §6, TASK-063). Run by `make events-fitness` on the events overlay.

Each run creates the realm events-fitness with delivery to the stand receiver, and checks:

1. Latency: password logins and admin user updates (which record an event), p50 and p95 over many requests, with
   the target down and with the target answering after 30 s, stay within the baseline (delivery off) plus 10 %.
   The modes take turns over FITNESS_ROUNDS rounds and their samples are pooled.
2. Restart: events recorded before both Keycloak nodes stop are delivered after they start, none lost, ids stable.
3. One sender and 6. a broken or locked outbox are checked by `make events-e2e` (tests 3, 7 and 8).
4. Payloads: no envelope received in this run carries an email address, a credential key or a value of the
   user's representation.
5. Bound: past max-rows-per-realm (100 000) pending rows, housekeeping drops the oldest and logs an ERROR; while
   those rows wait (due, in a paused realm), an event of another realm is still delivered within seconds.
Also measured, not asserted: delivery throughput with one connection per event (no keep-alive).
"""

import os
import time
import unittest
from datetime import datetime, timezone

from eventstand import (
    DEFAULT_SECRET,
    GATEWAY,
    HOOK,
    NODES,
    ROOT,
    TAB,
    admin_token,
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

REALM = "events-fitness"
OTHER = "events-fitness-other"
DOWN = "http://events-receiver:8099/hook"  # an allowed host where nothing listens
PASSWORD = "Fitness-login-0123"
LOGINS = int(os.environ.get("FITNESS_LOGINS", "500"))
UPDATES = int(os.environ.get("FITNESS_UPDATES", "200"))
WARM_UP = 30
# The three modes take turns, ROUNDS times, and each mode's samples are pooled: drift of the machine during the run
# (another container, the JIT, the page cache) then falls on every mode alike instead of on the one measured last.
ROUNDS = max(1, int(os.environ.get("FITNESS_ROUNDS", "4")))
BOUND = 100_000
# The criterion is 10 %; on a laptop a few milliseconds of jitter exceed 10 % of a 20 ms request, so the
# stand also accepts a fixed slack. Real environments compare with their own baseline.
SLACK_MS = float(os.environ.get("FITNESS_SLACK_MS", "5"))


def percentile(values, share):
    ordered = sorted(values)
    return ordered[min(len(ordered) - 1, round(share * (len(ordered) - 1)))]


def receiver_ready():
    try:
        return receiver("ok", reset=True)[0] == 200
    except OSError:
        return False


def timed(action):
    started = time.perf_counter()
    action()
    return (time.perf_counter() - started) * 1000


class EventDeliveryFitness(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        e = env()
        cls.secret = e.get("EVENTS_WEBHOOK_SECRET", DEFAULT_SECRET)
        compose("restart", "events-receiver")
        wait_until("the receiver", receiver_ready, 30, 1)
        cls.token = admin_token()
        cls.realm_id, cls.component = cls.create_realm(REALM)
        cls.user_id = cls.create_user("fit-user", password=PASSWORD)

    @classmethod
    def tearDownClass(cls):
        receiver("ok")
        psql("DELETE FROM evd_outbox WHERE id LIKE 'fitness-%'")
        token = admin_token()
        for realm in (REALM, OTHER):
            call(GATEWAY, "DELETE", f"/admin/realms/{realm}", token)

    @classmethod
    def create_realm(cls, realm):
        call(GATEWAY, "DELETE", f"/admin/realms/{realm}", cls.token)
        status, _ = call(GATEWAY, "POST", "/admin/realms", cls.token, {"realm": realm, "enabled": True})
        assert status == 201, f"realm {realm}: {status}"
        realm_id = call(GATEWAY, "GET", f"/admin/realms/{realm}", cls.token)[1]["id"]
        component = {
            "name": "Event delivery",
            "providerId": "Event delivery",
            "providerType": TAB,
            "parentId": realm_id,
            "config": {"enabled": ["true"], "transport": ["http"], "http.url": [HOOK], "http.secret": [cls.secret]},
        }
        status, location = call(GATEWAY, "POST", f"/admin/realms/{realm}/components", cls.token, component)
        assert status == 201, f"component {realm}: {status} {location}"
        component["id"] = location.rsplit("/", 1)[1]
        return realm_id, component

    @classmethod
    def create_user(cls, name, realm=REALM, password=None):
        user = {
            "username": name,
            "enabled": True,
            "email": f"{name}@example.test",
            "emailVerified": True,
            "firstName": "Fitness",
            "lastName": "Check",
        }
        if password:
            user["credentials"] = [{"type": "password", "value": password, "temporary": False}]
        status, location = call(GATEWAY, "POST", f"/admin/realms/{realm}/users", admin_token(), user)
        assert status == 201, f"user {name}: {status}"
        return location.rsplit("/", 1)[1]

    def delivery(self, enabled=True, url=HOOK):
        self.component["config"]["enabled"] = ["true" if enabled else "false"]
        self.component["config"]["http.url"] = [url]
        path = f"/admin/realms/{REALM}/components/{self.component['id']}"
        status, body = call(GATEWAY, "PUT", path, admin_token(), self.component)
        self.assertEqual(204, status, body)

    def login(self):
        status, _ = call(
            GATEWAY,
            "POST",
            f"/realms/{REALM}/protocol/openid-connect/token",
            form={"grant_type": "password", "client_id": "admin-cli", "username": "fit-user", "password": PASSWORD},
        )
        self.assertEqual(200, status)

    def update(self, token, i):
        body = {"firstName": f"Fitness{i % 2}"}
        status, _ = call(GATEWAY, "PUT", f"/admin/realms/{REALM}/users/{self.user_id}", token, body)
        self.assertEqual(204, status)

    def sample(self, samples):
        token = admin_token()
        for i in range(WARM_UP):
            self.login()
            self.update(token, i)
        samples["logins"] += [timed(self.login) for _ in range(LOGINS // ROUNDS)]
        samples["updates"] += [timed(lambda i=i: self.update(token, i)) for i in range(UPDATES // ROUNDS)]

    def test_1_latency_with_the_target_down_or_slow(self):
        modes = {
            "baseline": {"logins": [], "updates": []},
            "down": {"logins": [], "updates": []},
            "slow": {"logins": [], "updates": []},
        }
        try:
            for _ in range(ROUNDS):
                # Rows left by the previous round would be sent while the next one is measured.
                psql(f"DELETE FROM evd_outbox WHERE realm_id = '{self.realm_id}'")
                self.delivery(enabled=False)
                self.sample(modes["baseline"])
                self.delivery(url=DOWN)
                self.sample(modes["down"])
                self.delivery()
                receiver("slow:30000")
                self.sample(modes["slow"])
                receiver("ok")
        finally:
            receiver("ok")
        stats = {
            mode: {name: (percentile(v, 0.5), percentile(v, 0.95)) for name, v in samples.items()}
            for mode, samples in modes.items()
        }
        print()
        for name in ("logins", "updates"):
            base_p50, base_p95 = stats["baseline"][name]
            print(f"  {name:8} p50/p95 ms: baseline {base_p50:.1f}/{base_p95:.1f}", end="")
            for label in ("down", "slow"):
                p50, p95 = stats[label][name]
                print(f", {label} {p50:.1f}/{p95:.1f}", end="")
                for share, value, limit in (("p50", p50, base_p50), ("p95", p95, base_p95)):
                    allowed = max(limit * 1.1, limit + SLACK_MS)
                    self.assertLessEqual(value, allowed, f"{name} {share} with the target {label}")
            print()

    def test_2_no_event_lost_across_a_restart(self):
        self.delivery()
        receiver("status:503")
        names = [f"fit-restart-{i}" for i in range(20)]
        ids = {self.create_user(name) for name in names}
        compose("stop", "keycloak-1", "keycloak-2")
        receiver("ok")
        compose("start", "keycloak-1", "keycloak-2")
        wait_until("both nodes", lambda: all(answers(base) for base in NODES.values()), 180, 2)

        def delivered():
            done = {r["userId"] for r in received() if r["type"] == "user.created" and r["status"] == 204}
            return ids <= done

        wait_until("every user.created delivered after the restart", delivered, 180, 2)
        by_user = {}
        for r in received():
            if r["type"] == "user.created" and r["userId"] in ids:
                by_user.setdefault(r["userId"], set()).add(r["id"])
        self.assertEqual(ids, set(by_user), "an event was lost")
        self.assertTrue(all(len(event_ids) == 1 for event_ids in by_user.values()), "a retry changed the event id")
        dead = psql(f"SELECT count(*) FROM evd_outbox WHERE realm_id = '{self.realm_id}' AND status = 'DEAD'")
        self.assertEqual("0", dead.stdout.strip())
        self.__class__.token = admin_token()

    def test_3_throughput_one_connection_per_event(self):
        self.delivery()
        receiver("ok")
        count = 200
        wall = time.time()
        started = time.monotonic()
        for i in range(count):
            self.update(admin_token() if i % 100 == 0 else self.token, i)

        def all_sent():
            sent = [r for r in received() if r["type"] == "user.updated" and r["status"] == 204 and r["at"] >= wall]
            return len(sent) >= count

        wait_until("every update delivered", all_sent, 120, 0.5)
        elapsed = time.monotonic() - started
        print(f"\n  {count} events recorded and delivered in {elapsed:.1f} s ({count / elapsed:.0f}/s)")

    def test_4_payloads_carry_no_personal_data_or_credentials(self):
        bodies = [r["body"] for r in received() if r.get("body")]
        self.assertTrue(bodies, "no envelopes received in this run")
        forbidden = [
            "@",
            '"password"',
            '"credentials"',
            '"secret"',
            '"value"',
            "Fitness",
            "Check",
            "fit-user",
            "example.test",
        ]
        for body in bodies:
            for needle in forbidden:
                self.assertNotIn(needle, body, f"envelope carries {needle!r}")
        print(f"\n  {len(bodies)} envelopes checked")

    def test_5_bound_drops_the_oldest_and_others_still_flow(self):
        # Due rows of a paused realm are not claimed, but each tick still lists the realms with due rows
        # (TASK-059): this measures that cost at the bound.
        self.delivery(enabled=False)
        now = int(time.time() * 1000)
        psql(
            "INSERT INTO evd_outbox (id, event_id, destination_id, realm_id, user_id, type, payload, status, attempts,"
            " next_attempt_at, created_at) SELECT 'fitness-' || g, 'fitness-' || g,"
            f" (SELECT id FROM component WHERE parent_id = '{self.realm_id}' AND provider_id = 'Event delivery'),"
            f" '{self.realm_id}', NULL, 'user.updated', '{{}}', 'PENDING', 0, {now}, {now} + g"
            f" FROM generate_series(1, {BOUND + 500}) AS g"
        )
        since = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
        other_id, _ = self.create_realm(OTHER)
        receiver("ok", reset=True)
        started = time.monotonic()
        user = self.create_user("fit-other", realm=OTHER)
        wait_until(
            "an event of another realm",
            lambda: any(r["userId"] == user and r["status"] == 204 for r in received()),
            30,
            0.2,
        )
        elapsed = time.monotonic() - started
        print(f"\n  with {BOUND + 500} rows due in a paused realm, an event was delivered in {elapsed:.1f} s")
        wait_until(
            "housekeeping to drop the oldest rows",
            lambda: any("ERROR" in line and "dropped the" in line for line in logs_since(since).splitlines()),
            150,
            5,
        )
        depth = psql(f"SELECT count(*) FROM evd_outbox WHERE realm_id = '{self.realm_id}' AND status = 'PENDING'")
        self.assertLessEqual(int(depth.stdout.strip()), BOUND)
        oldest = psql("SELECT count(*) FROM evd_outbox WHERE id IN ('fitness-1', 'fitness-500')")
        self.assertEqual("0", oldest.stdout.strip(), "the oldest rows should go first")
        self.assertTrue(other_id)


if __name__ == "__main__":
    os.chdir(ROOT)
    unittest.main(verbosity=2)
