"""python3 scripts/server/test_host_watch.py"""
import importlib.util
import json
import os
import socket
import tempfile
import types
import unittest
from unittest import mock

spec = importlib.util.spec_from_file_location("host_watch", os.path.join(os.path.dirname(os.path.abspath(__file__)), "host-watch.py"))
hw = importlib.util.module_from_spec(spec)
spec.loader.exec_module(hw)
DAY = 86400


def answers(stdout, code=0):
    return lambda *a, **k: types.SimpleNamespace(stdout=stdout, stderr="", returncode=code)


def rows(*changed, without=()):
    base = {"app-1": [hw.APP_IMAGE + ":latest", "running", "Up 1 hour (healthy)"]}
    base.update({n: ["x", "running", "Up 1 hour"] for n in hw.ESSENTIAL})
    base.update({c[0]: list(c[1:]) for c in changed})
    return "\n".join("|".join([n] + v) for n, v in base.items() if n not in without)


class Decide(unittest.TestCase):
    def test_told_once_then_repeated_then_ended(self):
        p = {"a": hw.problem("a", "A", 3)}
        tell, ended, state = hw.decide(p, {}, 0)
        self.assertEqual((1, 0), (len(tell), len(ended)))
        self.assertEqual([], hw.decide(p, state, DAY)[0])
        tell, _, state = hw.decide(p, state, 3 * DAY)
        self.assertEqual(1, len(tell))
        self.assertEqual(([], ["A"], {}), hw.decide({}, state, 4 * DAY))

    def test_a_passing_problem_is_never_told(self):
        p = {"a": hw.problem("a", "A", 1, True)}
        tell, _, state = hw.decide(p, {}, 0)
        self.assertEqual([], tell)
        self.assertEqual(([], [], {}), hw.decide({}, state, 900))
        self.assertEqual(1, len(hw.decide(p, state, 900)[0]))


class Parts(unittest.TestCase):
    def keys(self, part, stdout, code=0):
        with mock.patch.object(hw, "run", answers(stdout, code)):
            return sorted(p["key"] for p in part())

    def test_containers(self):
        self.assertEqual([], self.keys(hw.containers, rows()))
        self.assertEqual(["container:db"], self.keys(hw.containers, rows(("db", "x", "exited", "Exited (1)"))))
        self.assertEqual(["container:db"], self.keys(hw.containers, rows(("db", "x", "running", "Up (unhealthy)"))))
        self.assertEqual(["container:coolify-proxy"], self.keys(hw.containers, rows(without=("coolify-proxy",))))
        self.assertEqual(["container:app"], self.keys(hw.containers, rows(without=("app-1",))))
        # a container left from the last deploy beside the new one
        self.assertEqual([], self.keys(hw.containers, rows(("app-0", hw.APP_IMAGE + ":latest", "exited", "Exited (0)"))))
        self.assertEqual(["docker"], self.keys(hw.containers, "", 1))

    def test_site_is_asked_of_this_host(self):
        def answer(status):
            ours, theirs = socket.socketpair()
            theirs.sendall(f"HTTP/1.1 {status} X\r\nContent-Length: 0\r\n\r\n".encode())
            with theirs, mock.patch.object(hw, "connect", return_value=ours):
                found = [p["key"] for p in hw.site()]
                return found, theirs.recv(999).decode()
        found, request = answer(200)
        self.assertEqual([], found)
        self.assertIn("Host: fahares.net", request)
        self.assertEqual(["site"], answer(503)[0])
        with mock.patch.object(hw.socket, "create_connection", side_effect=ConnectionRefusedError("no")) as c:
            self.assertEqual(["site"], [p["key"] for p in hw.site()])
            self.assertEqual("127.0.0.1", c.call_args.args[0][0])
            self.assertEqual({f"cert:{h}" for h, _ in hw.CERTS}, {p["key"] for p in hw.certificates()})

    def test_memory(self):
        with tempfile.NamedTemporaryFile("w") as f:
            f.write("MemTotal: 1000 kB\nMemAvailable: 50 kB\n")
            f.flush()
            self.assertEqual(1, len(list(hw.memory(f.name))))

    def test_updates(self):
        with tempfile.TemporaryDirectory() as d, mock.patch.object(hw, "run", answers("x.service loaded failed failed X\n")):
            for name in ("reboot-required", "update-success-stamp"):
                open(f"{d}/{name}", "w").close()
            self.assertEqual(["apt:unattended-upgrades-stamp", "reboot", "unit:x.service"],
                             sorted(p["key"] for p in hw.updates(d, d)))

    def test_advisories(self):
        def answer(advisories):
            def run(*command, **k):
                out = f"app-1|{hw.APP_IMAGE}:latest" if command[1] == "ps" else advisories
                return types.SimpleNamespace(stdout=out, stderr="net", returncode=1)
            with mock.patch.object(hw, "run", run):
                return [p["text"] for p in hw.advisories()]
        self.assertEqual([], answer('{"advisories": []}'))
        self.assertIn("2 هشدار امنیتی دارند (1 شدید)", answer(json.dumps({"advisories": {"a/b": [{"severity": "high"}, {"severity": "low"}]}}))[0])
        self.assertIn("انجام نشد", answer("")[0])


class Main(unittest.TestCase):
    def test_a_message_that_was_not_sent_is_told_again(self):
        with tempfile.TemporaryDirectory() as d, mock.patch.object(hw, "STATE", d + "/s/state.json"), \
                mock.patch.dict(hw.JOBS, {"check": [lambda: [hw.problem("a", "A")]]}), mock.patch("builtins.print"):
            with mock.patch.object(hw, "send", side_effect=RuntimeError):
                self.assertRaises(RuntimeError, hw.main, ["check"])
            with mock.patch.object(hw, "send") as send:
                hw.main(["check"])
                hw.main(["check"])
                send.assert_called_once()

    def test_a_broken_part_is_reported_and_the_rest_runs(self):
        def broken():
            raise ValueError("x")
        with mock.patch.dict(hw.JOBS, {"check": [broken, lambda: [hw.problem("a", "A")]]}):
            self.assertEqual({"watch:broken", "a"}, set(hw.collect("check")))


if __name__ == "__main__":
    unittest.main()
