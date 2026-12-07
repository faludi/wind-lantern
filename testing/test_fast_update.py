import ast
import asyncio
import os
import tempfile
import threading
import unittest
from pathlib import Path

from fast_update import FastUpdate
from lantern_hardware import LanternHardware
from testing.test_lantern_hardware import FakePin, FakePWM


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
            mode.set_remaining(2 * 60 * 60)
            self.assertTrue(mode.active())
            self.assertFalse(mode.request())
            ticks.now = ticks.ticks_add(ticks.now, 2 * 60 * 60 * 1000)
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
            def active(self):
                return False

            def request(self):
                requests.append(ticks.now)
                return True

        async def acknowledge(_duration_ms):
            pass

        namespace = {"time": ticks, "asyncio": Async(), "hardware": Hardware(),
                     "wdt": Watchdog(), "fast_update": Mode(),
                     "acknowledge_fast_update": acknowledge,
                     "FAST_UPDATE_ACKNOWLEDGMENT_MS": 1000}
        exec(compile(ast.Module(body=[function], type_ignores=[]), str(main_path), "exec"), namespace)
        wait = namespace["wait_with_watchdog"]
        held, requested = asyncio.run(wait(1000, False))
        self.assertTrue(requested)
        held, requested = asyncio.run(wait(1000, held))
        self.assertTrue(requested)
        self.assertEqual(len(requests), 2)

    def test_button_acknowledgment_holds_full_green_for_1000ms(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        functions = [node for node in module.body if isinstance(node, (ast.FunctionDef, ast.AsyncFunctionDef))
                     and node.name in ("acknowledge_fast_update", "wait_with_watchdog", "set_candle_output")]
        ticks = FakeTicks()
        lock = threading.Lock()
        FakePin.instances = []
        FakePWM.instances = []
        hardware = LanternHardware(FakePin, FakePWM, lambda ms: None)
        hardware.setup_button_pressed = lambda: True
        sleeps = []

        class Watchdog:
            def feed(self):
                pass

        class Async:
            async def sleep_ms(self, milliseconds):
                sleeps.append(milliseconds)
                self.assert_green()
                self.assert_locked()
                ticks.now += milliseconds

            def assert_green(self):
                self_test.assertEqual([pwm.duty for pwm in FakePWM.instances], [65535, 0, 65535, 0])
                self_test.assertEqual((hardware.blue.value(), hardware.blue_2.value()), (1, 1))

            def assert_locked(self):
                self_test.assertFalse(lock.acquire(blocking=False))

        class Mode:
            def active(self):
                return False

            def request(self):
                return True

        self_test = self
        namespace = {"time": ticks, "asyncio": Async(), "hardware": hardware, "wdt": Watchdog(),
                     "fast_update": Mode(), "candle_output_lock": lock, "FAST_UPDATE_ACKNOWLEDGMENT_MS": 1000}
        exec(compile(ast.Module(body=functions, type_ignores=[]), str(main_path), "exec"), namespace)
        held, requested = asyncio.run(namespace["wait_with_watchdog"](1000, False))
        self.assertTrue(held)
        self.assertTrue(requested)
        self.assertEqual(sleeps, [1000])
        namespace["set_candle_output"](hardware.set_primary_duties, 3, 30)
        namespace["set_candle_output"](hardware.set_secondary_duties, 3, 30)
        self.assertEqual([pwm.duty for pwm in FakePWM.instances], [1966, 19660, 1966, 19660])

    def test_active_fast_mode_button_acknowledges_for_200ms(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        function = next(node for node in module.body if isinstance(node, ast.AsyncFunctionDef)
                        and node.name == "wait_with_watchdog")
        ticks = FakeTicks()
        acknowledgments = []

        class Async:
            async def sleep_ms(self, milliseconds):
                ticks.now += milliseconds

        class Mode:
            def active(self):
                return True

            def request(self):
                return False

        async def acknowledge(duration_ms):
            acknowledgments.append(duration_ms)

        namespace = {
            "time": ticks, "asyncio": Async(),
            "hardware": type("Hardware", (), {"setup_button_pressed": lambda self: True})(),
            "wdt": type("Watchdog", (), {"feed": lambda self: None})(),
            "fast_update": Mode(),
            "acknowledge_fast_update": acknowledge,
            "FAST_UPDATE_ACTIVE_ACKNOWLEDGMENT_MS": 200,
        }
        exec(compile(ast.Module(body=[function], type_ignores=[]), str(main_path), "exec"), namespace)
        self.assertEqual(asyncio.run(namespace["wait_with_watchdog"](100, False)), (True, False))
        self.assertEqual(acknowledgments, [200])

    def test_rejected_button_request_does_not_acknowledge(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        function = next(node for node in module.body if isinstance(node, ast.AsyncFunctionDef)
                        and node.name == "wait_with_watchdog")
        ticks = FakeTicks()
        acknowledgments = []

        class Async:
            async def sleep_ms(self, milliseconds):
                ticks.now += milliseconds

        async def acknowledge(_duration_ms):
            acknowledgments.append(True)

        namespace = {
            "time": ticks, "asyncio": Async(),
            "hardware": type("Hardware", (), {"setup_button_pressed": lambda self: True})(),
            "wdt": type("Watchdog", (), {"feed": lambda self: None})(),
            "fast_update": type("Mode", (), {
                "active": lambda self: False,
                "request": lambda self: False,
            })(),
            "acknowledge_fast_update": acknowledge,
        }
        exec(compile(ast.Module(body=[function], type_ignores=[]), str(main_path), "exec"), namespace)
        self.assertEqual(asyncio.run(namespace["wait_with_watchdog"](100, False)), (True, False))
        self.assertEqual(acknowledgments, [])

    def test_fast_mode_survives_restart_and_expires_using_synced_time(self):
        with tempfile.TemporaryDirectory() as directory:
            request = os.path.join(directory, "request.json")
            state = os.path.join(directory, "state.json")
            ticks = FakeTicks()
            mode = FastUpdate(ticks, request, state)
            self.assertTrue(mode.set_remote(8200, 7200))
            ticks.wall += 3600
            restarted = FastUpdate(ticks, request, state)
            restarted.restore(True)
            self.assertTrue(restarted.active())
            ticks.now += 3600 * 1000
            self.assertFalse(restarted.active())
            ticks.wall = 8200
            restarted.restore(True)
            self.assertFalse(os.path.exists(state))

    def test_restart_without_clock_sync_uses_last_known_remaining(self):
        with tempfile.TemporaryDirectory() as directory:
            request = os.path.join(directory, "request.json")
            state = os.path.join(directory, "state.json")
            ticks = FakeTicks()
            mode = FastUpdate(ticks, request, state)
            self.assertTrue(mode.set_remote(8200, 7200))
            ticks.wall = 0
            restarted = FastUpdate(ticks, request, state)
            restarted.restore(False)
            self.assertTrue(restarted.active())
            ticks.wall = 8200
            restarted.restore(True)
            self.assertFalse(restarted.active())

    def test_restart_can_use_retained_clock_without_ntp(self):
        with tempfile.TemporaryDirectory() as directory:
            request = os.path.join(directory, "request.json")
            state = os.path.join(directory, "state.json")
            ticks = FakeTicks()
            mode = FastUpdate(ticks, request, state)
            self.assertTrue(mode.set_remote(8200, 7200))
            ticks.wall = 8200
            restarted = FastUpdate(ticks, request, state)
            restarted.restore(False)
            self.assertFalse(restarted.active())
            self.assertFalse(os.path.exists(state))


if __name__ == "__main__":
    unittest.main()
