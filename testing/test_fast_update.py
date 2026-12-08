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
    def load_button_wait(self, ticks, hardware, mode, acknowledgments):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        function = next(node for node in module.body if isinstance(node, ast.AsyncFunctionDef)
                        and node.name == "wait_with_watchdog")
        constants = [
            node for node in module.body if isinstance(node, ast.Assign)
            and any(isinstance(target, ast.Name) and target.id in (
                "BUTTON_LONG_PRESS_MS", "FAST_UPDATE_ACKNOWLEDGMENT_MS",
                "FAST_UPDATE_ACTIVE_ACKNOWLEDGMENT_MS", "FAST_UPDATE_LONG_PRESS_ACKNOWLEDGMENT_MS"
            ) for target in node.targets)
        ]

        class Async:
            async def sleep_ms(self, milliseconds):
                ticks.now += milliseconds

        async def acknowledge(duration_ms, color=(0, 100, 0)):
            acknowledgments.append((duration_ms, color))

        namespace = {
            "time": ticks, "asyncio": Async(), "hardware": hardware,
            "wdt": type("Watchdog", (), {"feed": lambda self: None})(),
            "fast_update": mode, "acknowledge_fast_update": acknowledge,
        }
        exec(compile(ast.Module(body=constants + [function], type_ignores=[]), str(main_path), "exec"), namespace)
        return namespace["wait_with_watchdog"]

    def test_request_survives_restart_until_server_accepts(self):
        with tempfile.TemporaryDirectory() as directory:
            path = os.path.join(directory, "request.json")
            ticks = FakeTicks()
            mode = FastUpdate(ticks, path)
            self.assertTrue(mode.request())
            request_id = mode.request_id
            self.assertEqual(mode.request_action, "activate_fast")
            self.assertFalse(mode.request())

            restarted = FastUpdate(ticks, path)
            self.assertEqual(restarted.request_id, request_id)
            self.assertEqual(restarted.request_action, "activate_fast")
            self.assertTrue(restarted.accepted())
            self.assertIsNone(FastUpdate(ticks, path).request_id)

    def test_deactivation_request_survives_restart_until_server_accepts(self):
        with tempfile.TemporaryDirectory() as directory:
            path = os.path.join(directory, "request.json")
            ticks = FakeTicks()
            mode = FastUpdate(ticks, path)
            self.assertTrue(mode.set_remote(8200, 7200))
            self.assertTrue(mode.request("deactivate_fast"))
            request_id = mode.request_id

            restarted = FastUpdate(ticks, path)
            self.assertEqual(restarted.request_id, request_id)
            self.assertEqual(restarted.request_action, "deactivate_fast")
            self.assertTrue(restarted.set_remote(0, 0))
            self.assertTrue(restarted.accepted())
            self.assertFalse(FastUpdate(ticks, path).active())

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

    def test_regular_mode_click_schedules_one_immediate_update(self):
        ticks = FakeTicks()
        presses = iter([True, False])
        acknowledgments = []

        class Hardware:
            def setup_button_pressed(self):
                return next(presses)

        class Mode:
            def active(self):
                return False

        wait = self.load_button_wait(ticks, Hardware(), Mode(), acknowledgments)
        state = {"held": False, "pressed_at": None, "long_press_handled": False}
        state, requested = asyncio.run(wait(1000, state))
        self.assertTrue(requested)
        self.assertFalse(state["held"])
        self.assertEqual(acknowledgments, [(500, (0, 100, 0))])

    def test_long_press_requests_fast_mode_with_green_feedback(self):
        ticks = FakeTicks()
        acknowledgments = []
        requests = []

        class Hardware:
            def setup_button_pressed(self):
                return True

        class Mode:
            def active(self):
                return False

            def request(self, action="activate_fast"):
                requests.append(action)
                return True

        wait = self.load_button_wait(ticks, Hardware(), Mode(), acknowledgments)
        state = {"held": False, "pressed_at": None, "long_press_handled": False}
        state, requested = asyncio.run(wait(6000, state))
        self.assertTrue(requested)
        self.assertTrue(state["long_press_handled"])
        self.assertEqual(requests, ["activate_fast"])
        self.assertEqual(acknowledgments, [(2500, (0, 100, 0))])

    def test_fast_mode_click_only_shows_short_green_feedback(self):
        ticks = FakeTicks()
        presses = iter([True, False])
        acknowledgments = []

        class Hardware:
            def setup_button_pressed(self):
                return next(presses)

        class Mode:
            def active(self):
                return True

        wait = self.load_button_wait(ticks, Hardware(), Mode(), acknowledgments)
        state = {"held": False, "pressed_at": None, "long_press_handled": False}
        state, requested = asyncio.run(wait(1000, state))
        self.assertFalse(requested)
        self.assertEqual(acknowledgments, [(200, (0, 100, 0))])

    def test_fast_mode_long_press_requests_regular_mode_with_blue_feedback(self):
        ticks = FakeTicks()
        acknowledgments = []
        requests = []

        class Hardware:
            def setup_button_pressed(self):
                return True

        class Mode:
            def active(self):
                return True

            def request(self, action="activate_fast"):
                requests.append(action)
                return True

        wait = self.load_button_wait(ticks, Hardware(), Mode(), acknowledgments)
        state = {"held": False, "pressed_at": None, "long_press_handled": False}
        state, requested = asyncio.run(wait(6000, state))
        self.assertTrue(requested)
        self.assertEqual(requests, ["deactivate_fast"])
        self.assertEqual(acknowledgments, [(2500, (0, 0, 100))])

    def test_long_hold_is_recognized_if_release_is_seen_after_a_blocking_update(self):
        ticks = FakeTicks()
        ticks.now = 6000
        acknowledgments = []
        requests = []

        class Hardware:
            def setup_button_pressed(self):
                return False

        class Mode:
            def active(self):
                return False

            def request(self, action="activate_fast"):
                requests.append(action)
                return True

        wait = self.load_button_wait(ticks, Hardware(), Mode(), acknowledgments)
        state = {"held": True, "pressed_at": 0, "long_press_handled": False}
        state, requested = asyncio.run(wait(1000, state))
        self.assertTrue(requested)
        self.assertEqual(requests, ["activate_fast"])
        self.assertEqual(acknowledgments, [(2500, (0, 100, 0))])

    def test_feedback_colors_are_displayed_for_requested_durations(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        function = next(node for node in module.body if isinstance(node, ast.AsyncFunctionDef)
                        and node.name == "acknowledge_fast_update")
        lock = threading.Lock()
        FakePin.instances = []
        FakePWM.instances = []
        hardware = LanternHardware(FakePin, FakePWM, lambda ms: None)
        sleeps = []
        blue_during_sleep = []

        class Watchdog:
            def feed(self):
                pass

        class Async:
            async def sleep_ms(self, milliseconds):
                sleeps.append(milliseconds)
                self_test.assertFalse(lock.acquire(blocking=False))
                blue_during_sleep.append((hardware.blue.value(), hardware.blue_2.value()))

        self_test = self
        namespace = {"asyncio": Async(), "hardware": hardware, "wdt": Watchdog(),
                     "candle_output_lock": lock}
        exec(compile(ast.Module(body=[function], type_ignores=[]), str(main_path), "exec"), namespace)
        acknowledge = namespace["acknowledge_fast_update"]
        asyncio.run(acknowledge(500))
        self.assertEqual(sleeps, [500])
        self.assertEqual([pwm.duty for pwm in FakePWM.instances], [65535, 0, 65535, 0])
        self.assertEqual((hardware.blue.value(), hardware.blue_2.value()), (1, 1))
        asyncio.run(acknowledge(2500, (0, 0, 100)))
        self.assertEqual(sleeps, [500, 2500])
        self.assertEqual(blue_during_sleep, [(1, 1), (0, 0)])
        self.assertEqual([pwm.duty for pwm in FakePWM.instances], [65535] * 4)
        self.assertEqual((hardware.blue.value(), hardware.blue_2.value()), (1, 1))

    def test_blue_feedback_is_cleared_if_sleep_fails(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        function = next(node for node in module.body if isinstance(node, ast.AsyncFunctionDef)
                        and node.name == "acknowledge_fast_update")
        hardware = LanternHardware(FakePin, FakePWM, lambda ms: None)
        lock = threading.Lock()

        class Async:
            async def sleep_ms(self, milliseconds):
                raise RuntimeError("interrupted")

        namespace = {"asyncio": Async(), "hardware": hardware,
                     "wdt": type("Watchdog", (), {"feed": lambda self: None})(),
                     "candle_output_lock": lock}
        exec(compile(ast.Module(body=[function], type_ignores=[]), str(main_path), "exec"), namespace)
        with self.assertRaisesRegex(RuntimeError, "interrupted"):
            asyncio.run(namespace["acknowledge_fast_update"](2500, (0, 0, 100)))
        self.assertEqual((hardware.blue.value(), hardware.blue_2.value()), (1, 1))
        self.assertTrue(lock.acquire(blocking=False))
        lock.release()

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
