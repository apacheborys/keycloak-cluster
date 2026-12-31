import threading
import unittest

from stand_console import commands
from stand_console.commands import Refused, Runner, argv


class ArgvTest(unittest.TestCase):
    def test_each_app_runs_its_own_console(self):
        self.assertEqual(["php", "bin/console", "keycloak:events:status"], argv("symfony", "status"))
        self.assertEqual(["php", "artisan", "keycloak:events:catch-up"], argv("laravel", "catch-up"))
        self.assertEqual(["./yii", "keycloak:events:flow", "--via=webhook"], argv("yii3", "flow-webhook"))

    def test_the_playground_commands_take_a_pool_name_as_their_last_argument(self):
        self.assertEqual(
            ["php", "artisan", "keycloak:pool", "create", "anna.kowalska"],
            argv("laravel", "pool-create", "anna.kowalska"),
        )
        self.assertEqual(
            ["./yii", "keycloak:pool", "delete", "oleh.shevchenko12"], argv("yii3", "pool-delete", "oleh.shevchenko12")
        )

    def test_a_name_must_be_a_pool_name_and_only_where_one_is_taken(self):
        for command, name in (
            ("pool-create", None),
            ("pool-create", "anna"),
            ("pool-update", "Anna.Kowalska"),
            ("pool-update", "pool-anna"),
            ("pool-delete", "anna.k;rm -rf /"),
            ("pool-delete", "anna." + "k" * 21),
            ("pool-delete", "anna.kowalska1234"),
            ("pool-create", "anna.kowalska\n"),
            ("status", "anna.kowalska"),
        ):
            with self.assertRaises(Refused) as caught:
                argv("symfony", command, name)
            self.assertEqual(400, caught.exception.status, (command, name))

    def test_anything_else_is_refused(self):
        for app, command in (("symfony", "rm"), ("other", "status"), ("symfony", "status; rm -rf /")):
            with self.assertRaises(Refused) as caught:
                argv(app, command)
            self.assertEqual(404, caught.exception.status)


class RunnerTest(unittest.TestCase):
    def setUp(self):
        self.messages = []
        self.release = threading.Event()
        self.done = threading.Event()
        self.calls = []

    def exec_in(self, service, cmd, on_output, timeout):
        self.calls.append((service, cmd))
        on_output(b"hello\n")
        self.release.wait(5)
        self.done.set()
        return 3

    def runner(self, target="symfony"):
        return Runner(self.exec_in, self.messages.extend, lambda: frozenset({target}), ["symfony", "laravel"])

    def test_runs_and_publishes_output_and_the_exit_code(self):
        run = self.runner().start("symfony", "status")
        self.release.set()
        self.done.wait(5)
        for _ in range(50):
            if any(m["kind"] == "run" and m["run"]["state"] == "done" for m in self.messages):
                break
            threading.Event().wait(0.02)
        self.assertEqual([("symfony", ["php", "bin/console", "keycloak:events:status"])], self.calls)
        self.assertIn({"kind": "output", "runId": run.id, "text": "hello\n"}, self.messages)
        final = [m["run"] for m in self.messages if m["kind"] == "run"][-1]
        self.assertEqual(("done", 3), (final["state"], final["exitCode"]))

    def test_a_late_page_gets_the_last_run_with_its_output(self):
        runner = self.runner()
        runner.start("symfony", "status")
        for _ in range(50):
            if runner.runs() and runner.runs()[0]["tail"]:
                break
            threading.Event().wait(0.02)
        self.assertEqual("hello\n", runner.runs()[0]["tail"])
        self.assertEqual("running", runner.runs()[0]["run"]["state"])
        self.release.set()

    def test_one_command_per_app(self):
        runner = self.runner()
        runner.start("symfony", "status")
        with self.assertRaises(Refused) as caught:
            runner.start("symfony", "copies")
        self.assertEqual(409, caught.exception.status)
        runner.start("laravel", "copies")  # another app is free
        self.release.set()

    def test_a_playground_run_names_its_user(self):
        run = self.runner().start("laravel", "pool-create", "anna.kowalska")
        self.release.set()
        self.done.wait(5)
        self.assertEqual("pool-create anna.kowalska", run.command)
        self.assertEqual(("laravel", ["php", "artisan", "keycloak:pool", "create", "anna.kowalska"]), self.calls[0])

    def test_the_flow_runs_only_where_push_delivery_goes(self):
        with self.assertRaises(Refused) as caught:
            self.runner(target="symfony").start("laravel", "flow-webhook")
        self.assertEqual(409, caught.exception.status)
        self.runner(target="symfony").start("symfony", "flow-webhook")
        self.release.set()

    def test_an_app_not_on_the_list_is_refused(self):
        with self.assertRaises(Refused):
            self.runner().start("yii3", "status")  # a known console, but not one of this console's apps

    def test_output_is_capped(self):
        original = commands.OUTPUT_CAP
        commands.OUTPUT_CAP = 10
        try:
            seen = []

            def chatty(service, cmd, on_output, timeout):
                while on_output(b"0123456789abc"):
                    pass
                seen.append(True)
                return 0

            runner = Runner(chatty, self.messages.extend, lambda: None, ["symfony"])
            runner.start("symfony", "copies")
            for _ in range(100):
                if seen:
                    break
                threading.Event().wait(0.02)
            text = "".join(m["text"] for m in self.messages if m["kind"] == "output")
            self.assertTrue(text.startswith("0123456789"))
            self.assertIn("[output cut at 1 MiB]", text)
        finally:
            commands.OUTPUT_CAP = original


if __name__ == "__main__":
    unittest.main()
