import unittest

from stand_console.model import Book, user_of_path

USER = "5a7f0c4e-1111-4222-8333-944455556666"


def admin(event_id, time, operation="UPDATE", resource_type="USER", path=f"users/{USER}"):
    return {"id": event_id, "time": time, "operation": operation, "resource_type": resource_type, "resource_path": path}


def copy(source, updated_at, deleted=False):
    return {"keycloak_id": USER, "username": "alice", "deleted": deleted, "source": source, "updated_at": updated_at}


class UserOfPathTest(unittest.TestCase):
    def test_reads_the_user_from_nested_paths(self):
        self.assertEqual(USER, user_of_path(f"users/{USER}"))
        self.assertEqual(USER, user_of_path(f"users/{USER}/role-mappings/realm"))

    def test_other_paths_have_no_user(self):
        self.assertIsNone(user_of_path("clients/abc"))
        self.assertIsNone(user_of_path(None))
        self.assertIsNone(user_of_path("users/not-an-id"))


class BookTest(unittest.TestCase):
    def setUp(self):
        self.book = Book()

    def event(self, event_id):
        return next(e for e in self.book.snapshot()["events"] if e["id"] == event_id)

    def test_keeps_only_user_admin_events_once(self):
        rows = [admin("e1", 1000), admin("c1", 1001, resource_type="CLIENT", path="clients/x"), admin("e1", 1000)]
        out = self.book.apply_admin_events(rows)
        self.assertEqual(["e1"], [m["event"]["id"] for m in out])
        self.assertEqual("UPDATE USER", self.event("e1")["keycloakType"])
        self.assertEqual(USER, self.event("e1")["userId"])

    def test_user_events_and_logins(self):
        self.book.apply_user_events(
            [
                {"id": "u1", "time": 1000, "type": "UPDATE_PROFILE", "user_id": USER},
                {"id": "u2", "time": 1001, "type": "LOGIN", "user_id": USER},
            ]
        )
        self.assertFalse(self.event("u1")["login"])
        self.assertTrue(self.event("u2")["login"])

    def test_receipt_repeat_and_copy_join_the_event(self):
        self.book.apply_admin_events([admin("e1", 10_000)])
        self.book.apply_received("symfony", [{"event_id": "e1", "type": "user.updated", "received_count": 1}], 10_400)
        self.book.apply_copies("symfony", [copy("user.updated", 11_000)])
        self.book.apply_received("symfony", [{"event_id": "e1", "type": "user.updated", "received_count": 2}], 12_000)

        event = self.event("e1")
        self.assertEqual("user.updated", event["appType"])
        state = event["apps"]["symfony"]
        self.assertEqual(2, state["received"])
        self.assertEqual(400, state["receivedAfterMs"])  # the first sighting, not the repeat
        self.assertEqual("user.updated", state["copySource"])
        self.assertEqual(1000, state["copyAfterMs"])
        self.assertEqual("alice", event["username"])

    def test_first_read_has_no_receipt_time(self):
        self.book.apply_admin_events([admin("e1", 10_000)])
        self.book.apply_received("laravel", [{"event_id": "e1", "type": "user.updated", "received_count": 1}], None)
        self.assertIsNone(self.event("e1")["apps"]["laravel"]["receivedAfterMs"])

    def test_receipt_of_an_unknown_event_is_ignored(self):
        self.assertEqual([], self.book.apply_received("yii3", [{"event_id": "x", "type": "t", "received_count": 1}], 1))

    def test_a_reconcile_write_is_a_copy_change_only(self):
        self.book.apply_admin_events([admin("e1", 10_000)])
        self.book.apply_received("symfony", [{"event_id": "e1", "type": "user.updated", "received_count": 1}], 10_100)
        self.book.apply_copies("symfony", [copy("user.updated", 10_500)])
        out = self.book.apply_copies("symfony", [copy("reconcile", 20_000)])
        self.assertNotIn("event", [m["kind"] for m in out])
        state = self.event("e1")["apps"]["symfony"]
        self.assertEqual(("user.updated", 500), (state["copySource"], state["copyAfterMs"]))

    def test_the_first_copy_names_the_earlier_events(self):
        self.book.apply_admin_events([admin("e1", 1000, operation="CREATE")])
        self.assertIsNone(self.event("e1")["username"])
        out = self.book.apply_copies("symfony", [copy("user.created", 1000)])
        self.assertIn("alice", [m["event"]["username"] for m in out if m["kind"] == "event"])

    def test_copy_counts_leave_out_deleted_users(self):
        out = self.book.apply_copies("symfony", [copy("user.created", 1000)])
        self.assertEqual({"symfony": 1}, out[-1]["counts"])
        out = self.book.apply_copies("symfony", [copy("user.deleted", 2000, deleted=True)])
        self.assertEqual({"symfony": 0}, out[-1]["counts"])

    def test_an_unchanged_copy_sends_nothing(self):
        self.book.apply_copies("symfony", [copy("user.created", 1000)])
        self.assertEqual([], self.book.apply_copies("symfony", [copy("user.created", 1000)]))

    def test_outbox_state_follows_each_destinations_row_and_leaves_with_it(self):
        self.book.apply_admin_events([admin("e1", 1000)])
        names = {"d1": "default", "d2": "laravel"}
        rows = [
            {"event_id": "e1", "destination_id": "d1", "status": "PENDING", "attempts": 2, "last_error": "503"},
            {"event_id": "e1", "destination_id": "d2", "status": "DEAD", "attempts": 6, "last_error": "410"},
        ]
        out = self.book.apply_outbox(rows, {"d1": {"PENDING": 1}, "d2": {"DEAD": 1, "PENDING": 2}}, names)
        self.assertEqual({"event", "outbox"}, {m["kind"] for m in out})
        self.assertEqual({"PENDING": 3, "DEAD": 1}, self.book.outbox_counts)
        self.assertEqual("PENDING", self.event("e1")["outbox"]["default"]["status"])
        self.assertEqual("DEAD", self.event("e1")["outbox"]["laravel"]["status"])
        # The default destination delivered; laravel's dead row stays.
        self.book.apply_outbox(rows[1:], {"d2": {"DEAD": 1}}, names)
        self.assertEqual(["laravel"], list(self.event("e1")["outbox"]))
        self.book.apply_outbox([], {}, names)
        self.assertIsNone(self.event("e1")["outbox"])

    def test_the_author_is_the_app_whose_client_made_the_change(self):
        book = Book(clients={"backend-laravel": "laravel"})
        book.apply_admin_events(
            [admin("e1", 1000) | {"author": "backend-laravel"}, admin("e2", 2000) | {"author": "admin-cli"}]
        )
        received = [{"event_id": "e1", "type": "user.created", "received_count": 1}]
        book.apply_received("laravel", received, 1500)
        book.apply_received("symfony", received, 1500)
        events = {e["id"]: e for e in book.snapshot()["events"]}
        self.assertEqual(("backend-laravel", "laravel"), (events["e1"]["author"], events["e1"]["authorApp"]))
        self.assertTrue(events["e1"]["apps"]["laravel"]["own"])
        self.assertFalse(events["e1"]["apps"]["symfony"]["own"])
        self.assertEqual(("admin-cli", None), (events["e2"]["author"], events["e2"]["authorApp"]))

    def test_keeps_the_newest_events_in_keycloak_order(self):
        book = Book(max_events=2)
        book.apply_admin_events([admin("b", 2000), admin("c", 3000)])
        book.apply_admin_events([admin("a", 1000)])  # a late commit, older than both
        self.assertEqual(["b", "c"], [e["id"] for e in book.snapshot()["events"]])

    def test_search_by_username_and_id(self):
        self.book.apply_admin_events([admin("e1", 1000)])
        self.book.apply_copies("symfony", [copy("user.created", 1000)])
        self.book.apply_copies("laravel", [copy("user.deleted", 2000, deleted=True)])
        found = self.book.search("ALI")
        self.assertEqual(["alice"], [u["username"] for u in found["users"]])
        self.assertEqual({"symfony", "laravel"}, set(found["users"][0]["apps"]))
        self.assertTrue(found["users"][0]["apps"]["laravel"]["deleted"])
        self.assertEqual(["e1"], [e["id"] for e in found["events"]])
        self.assertEqual(1, len(self.book.search(USER[:8])["users"]))
        self.assertEqual([], self.book.search("a")["users"])


if __name__ == "__main__":
    unittest.main()
