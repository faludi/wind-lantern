import ast
import asyncio
import os
import tempfile
import unittest
from pathlib import Path

from fast_update import FastUpdate


class FakeTicks:
    period = 1 << 30

    def __init__(self):
        self.now = 0
        self.wall = 1000

    def ticks_ms(self):
        return self.now

    def ticks_add(self, ticks, delta):
        return (ticks + delta) % self.period

    def ticks_diff(self, first, second):
        return ((first - second + self.period // 2) % self.period) - self.period // 2

    def time(self):
        return self.wall

    def gmtime(self, value):
        return (1970, 1, 1, 0, 0, 0, 0, 0)


class FastUpdateTests(unittest.TestCase):
    def test_request_survives_restart_until_server_accepts(self):
        with tempfile.TemporaryDirectory() as directory:
            path = os.path.join(directory, "request.json")
            ticks = FakeTicks()
            mode = FastUpdate(ticks, path)
            self.assertTrue(mode.request())
            request_id = mode.request_id
            self.assertFalse(mode.request())

            restarted = FastUpdate(ticks, path)
            self.assertEqual(restarted.request_id, request_id)
            self.assertTrue(restarted.accepted())
            self.assertIsNone(FastUpdate(ticks, path).request_id)

    def test_active_window_expires_and_ignores_button(self):
        with tempfile.TemporaryDirectory() as directory:
            ticks = FakeTicks()
            ticks.now = ticks.period - 1000
            mode = FastUpdate(ticks, os.path.join(directory, "request.json"))
            mode.set_remaining(8 * 60 * 60)
            self.assertTrue(mode.active())
            self.assertFalse(mode.request())
            ticks.now = ticks.ticks_add(ticks.now, 8 * 60 * 60 * 1000)
            self.assertFalse(mode.active())
            self.assertTrue(mode.request())

    def test_button_interrupts_wait_once_per_press(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        function = next(node for node in module.body if isinstance(node, ast.AsyncFunctionDef)
                        and node.name == "wait_with_watchdog")
        ticks = FakeTicks()
        presses = iter([True, True, False, True])
        requests = []

        class Hardware:
            def setup_button_pressed(self):
                return next(presses)

        class Watchdog:
            def feed(self):
                pass

        class Async:
            async def sleep_ms(self, milliseconds):
                ticks.now += milliseconds

        class Mode:
            def request(self):
                requests.append(ticks.now)
                return True

        namespace = {"time": ticks, "asyncio": Async(), "hardware": Hardware(),
                     "wdt": Watchdog(), "fast_update": Mode()}
        exec(compile(ast.Module(body=[function], type_ignores=[]), str(main_path), "exec"), namespace)
        wait = namespace["wait_with_watchdog"]
        held, requested = asyncio.run(wait(1000, False))
        self.assertTrue(requested)
        held, requested = asyncio.run(wait(1000, held))
        self.assertTrue(requested)
        self.assertEqual(len(requests), 2)

    def test_fast_mode_survives_restart_and_expires_using_synced_time(self):
        with tempfile.TemporaryDirectory() as directory:
            request = os.path.join(directory, "request.json")
            state = os.path.join(directory, "state.json")
            ticks = FakeTicks()
            mode = FastUpdate(ticks, request, state)
            self.assertTrue(mode.set_remote(29800, 28800))
            ticks.wall += 3600
            restarted = FastUpdate(ticks, request, state)
            restarted.restore(True)
            self.assertTrue(restarted.active())
            ticks.now += 25200 * 1000
            self.assertFalse(restarted.active())
            ticks.wall = 29800
            restarted.restore(True)
            self.assertFalse(os.path.exists(state))

    def test_restart_without_clock_sync_uses_last_known_remaining(self):
        with tempfile.TemporaryDirectory() as directory:
            request = os.path.join(directory, "request.json")
            state = os.path.join(directory, "state.json")
            ticks = FakeTicks()
            mode = FastUpdate(ticks, request, state)
            self.assertTrue(mode.set_remote(29800, 28800))
            ticks.wall = 0
            restarted = FastUpdate(ticks, request, state)
            restarted.restore(False)
            self.assertTrue(restarted.active())
            ticks.wall = 29800
            restarted.restore(True)
            self.assertFalse(restarted.active())

    def test_restart_can_use_retained_clock_without_ntp(self):
        with tempfile.TemporaryDirectory() as directory:
            request = os.path.join(directory, "request.json")
            state = os.path.join(directory, "state.json")
            ticks = FakeTicks()
            mode = FastUpdate(ticks, request, state)
            self.assertTrue(mode.set_remote(29800, 28800))
            ticks.wall = 29800
            restarted = FastUpdate(ticks, request, state)
            restarted.restore(False)
            self.assertFalse(restarted.active())
            self.assertFalse(os.path.exists(state))


if __name__ == "__main__":
    unittest.main()
