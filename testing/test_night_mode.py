import ast
import asyncio
import os
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from lantern_config import DEFAULT_SETTINGS
from night_mode import load_night_mode, save_night_mode
from runtime_schedule import RuntimeSchedule
from settings_state import LanternSettings


class FakeLanternAuth:
    def __init__(self, *args):
        pass

    def ensure_ready(self):
        return True


class FakeWatchdog:
    def feed(self):
        pass


class NightModeStoreTests(unittest.TestCase):
    def test_missing_and_invalid_state_default_to_day(self):
        with tempfile.TemporaryDirectory() as directory:
            path = os.path.join(directory, "night_mode.json")
            self.assertFalse(load_night_mode(path))
            with open(path, "w") as state_file:
                state_file.write('{"night": 1}')
            self.assertFalse(load_night_mode(path))
            with open(path, "w") as state_file:
                state_file.write("{")
            self.assertFalse(load_night_mode(path))

    def test_state_survives_reboot_and_day_transition(self):
        with tempfile.TemporaryDirectory() as directory:
            path = os.path.join(directory, "night_mode.json")
            self.assertTrue(save_night_mode(True, path))
            self.assertTrue(load_night_mode(path))
            self.assertTrue(save_night_mode(False, path))
            self.assertFalse(load_night_mode(path))

    def test_failed_replace_preserves_previous_state(self):
        with tempfile.TemporaryDirectory() as directory:
            path = os.path.join(directory, "night_mode.json")
            self.assertTrue(save_night_mode(True, path))
            with patch("night_mode.os.rename", side_effect=OSError("disk error")):
                self.assertFalse(save_night_mode(False, path))
            self.assertTrue(load_night_mode(path))


class FakeTicks:
    now = 0

    def ticks_ms(self):
        return self.now

    def ticks_diff(self, first, second):
        return first - second

    def ticks_add(self, first, second):
        return first + second

    def gmtime(self):
        return (2026, 1, 1, self.hour)


class NightModeRuntimeTests(unittest.TestCase):
    def setUp(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        functions = [
            node for node in module.body
            if isinstance(node, ast.FunctionDef)
            and node.name in ("is_night_window", "update_night_mode_state")
        ]
        self.ticks = FakeTicks()
        self.ticks.hour = 23
        self.saved = []
        self.namespace = {
            "time": self.ticks,
            "runtime_settings": {
                "lantern_brightness": 100, "night_brightness": 10,
                "night_start": 22, "night_end": 8,
            },
            "lantern_clock": self,
            "initial_time_sync_complete": False,
            "night_mode_current": 10,
            "night_mode_target": 10,
            "night_mode_fade_from": 10,
            "night_mode_fade_to": 10,
            "night_mode_fade_start": None,
            "night_mode_brightness_settings": (100, 10),
            "night_mode_next_update": 0,
            "night_mode_next_save": None,
            "NIGHT_MODE_UPDATE_INTERVAL_MS": 1000,
            "night_mode_persisted": True,
            "night_mode_active": True,
            "save_night_mode": self.save,
            "fast_update": type("Fast", (), {"active": lambda self: False})(),
        }
        exec(compile(ast.Module(body=functions, type_ignores=[]), str(main_path), "exec"), self.namespace)

    def local_hour(self, utc_hour):
        return utc_hour

    def save(self, value):
        self.saved.append(value)
        return True

    def test_restored_night_brightness_before_sync_and_until_day_fade(self):
        update = self.namespace["update_night_mode_state"]
        self.assertEqual(update(), 10)
        self.assertTrue(self.namespace["night_mode_active"])
        self.assertEqual(self.saved, [])
        self.namespace["initial_time_sync_complete"] = True
        self.assertEqual(update(), 10)
        self.ticks.hour = 8
        self.ticks.now = 1000
        self.assertEqual(update(), 10)
        self.assertEqual(self.saved, [False])
        self.assertFalse(self.namespace["night_mode_active"])
        self.ticks.now = 16000
        self.assertEqual(update(), 100)

    def test_night_transition_is_saved_even_when_brightness_values_match(self):
        self.namespace.update({
            "initial_time_sync_complete": True,
            "night_mode_persisted": False,
            "night_mode_current": 10,
            "night_mode_target": 10,
        })
        self.namespace["update_night_mode_state"]()
        self.assertEqual(self.saved, [True])
        self.ticks.now = 1000
        self.namespace["update_night_mode_state"]()
        self.assertEqual(self.saved, [True])

    def test_failed_save_is_retried_without_writing_every_flicker_frame(self):
        attempts = []
        self.namespace.update({
            "initial_time_sync_complete": True,
            "night_mode_persisted": False,
            "night_mode_active": False,
            "night_mode_current": 100,
            "night_mode_target": 100,
            "save_night_mode": lambda night: attempts.append(night) or len(attempts) > 1,
        })
        update = self.namespace["update_night_mode_state"]
        update()
        self.assertTrue(self.namespace["night_mode_active"])
        self.assertFalse(self.namespace["night_mode_persisted"])
        self.ticks.now = 100
        update()
        self.assertEqual(attempts, [True])
        self.ticks.now = 1000
        update()
        self.assertEqual(attempts, [True, True])
        self.assertTrue(self.namespace["night_mode_persisted"])

    def test_flicker_scales_both_wind_components_only_at_night(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        function = next(
            node for node in module.body
            if isinstance(node, ast.FunctionDef) and node.name == "light_candle"
        )
        multiplier = next(
            node for node in module.body
            if isinstance(node, ast.Assign)
            and any(isinstance(target, ast.Name) and target.id == "NIGHT_FLICKER_MULTIPLIER"
                    for target in node.targets)
        )

        class Wind:
            def get_wind_factor(self):
                return 10

            def get_intensity(self):
                return 0.9

        class Random:
            def uniform(self, minimum, maximum):
                return minimum

        class Hardware:
            def __init__(self):
                self.duties = []

            def set_primary_duties(self, *duties):
                self.duties.append(duties)

            def set_secondary_duties(self, *duties):
                self.duties.append(duties)
                namespace["terminateThread"] = True

        class Time:
            def sleep_ms(self, milliseconds):
                pass

        for night, expected in ((False, (23.5, 46.9)), (True, (26.96, 49.84))):
            with self.subTest(night=night):
                hardware = Hardware()
                namespace = {
                    "wind_manager": Wind(), "candle_running": False,
                    "terminateThread": False, "night_mode_active": night,
                    "runtime_settings": {"color_temperature": 0},
                    "gc": type("GC", (), {"collect": lambda self: None})(),
                    "random": Random(), "time": Time(), "hardware": hardware,
                    "update_night_mode_state": lambda: 100,
                    "scale_brightness": lambda duty, brightness: duty,
                    "rand_flicker_sleep": lambda: None,
                    "set_candle_output": lambda setter, red, green: setter(red, green),
                }
                exec(compile(ast.Module(body=[multiplier, function], type_ignores=[]), str(main_path), "exec"), namespace)
                namespace["light_candle"]()
                self.assertEqual(len(hardware.duties), 2)
                for duties in hardware.duties:
                    for actual, value in zip(duties, expected):
                        self.assertAlmostEqual(actual, value)

    def test_pre_sync_brightness_change_is_the_start_of_the_next_fade(self):
        self.namespace["runtime_settings"]["night_brightness"] = 20
        update = self.namespace["update_night_mode_state"]
        self.assertEqual(update(), 20)
        self.namespace["initial_time_sync_complete"] = True
        self.ticks.hour = 8
        self.assertEqual(update(), 20)

    def test_fast_mode_applies_active_brightness_on_next_frame(self):
        for night, key, initial in (
            (False, "lantern_brightness", 100),
            (True, "night_brightness", 10),
        ):
            with self.subTest(night=night):
                self.setUp()
                self.ticks.hour = 23 if night else 12
                self.namespace.update({
                    "initial_time_sync_complete": True,
                    "night_mode_persisted": night,
                    "night_mode_active": night,
                    "night_mode_current": initial,
                    "night_mode_target": initial,
                    "fast_update": type("Fast", (), {"active": lambda self: True})(),
                })
                update = self.namespace["update_night_mode_state"]
                self.assertEqual(update(), initial)
                self.ticks.now = 100
                self.namespace["runtime_settings"][key] = 50
                self.assertEqual(update(), 50)
                self.assertIsNone(self.namespace["night_mode_fade_start"])

    def test_fast_brightness_change_interrupts_fade_but_schedule_still_fades(self):
        self.namespace.update({
            "initial_time_sync_complete": True,
            "fast_update": type("Fast", (), {"active": lambda self: True})(),
        })
        update = self.namespace["update_night_mode_state"]
        self.assertEqual(update(), 10)
        self.ticks.hour = 8
        self.ticks.now = 1000
        self.assertEqual(update(), 10)
        self.ticks.now = 8500
        self.assertEqual(update(), 55)
        self.namespace["runtime_settings"]["lantern_brightness"] = 80
        self.assertEqual(update(), 80)
        self.ticks.now = 9000
        self.assertEqual(update(), 80)

    def test_inactive_brightness_change_does_not_cancel_fade_in_fast_mode(self):
        self.namespace.update({
            "initial_time_sync_complete": True,
            "fast_update": type("Fast", (), {"active": lambda self: True})(),
        })
        update = self.namespace["update_night_mode_state"]
        update()
        self.ticks.hour = 8
        self.ticks.now = 1000
        update()
        self.ticks.now = 8500
        self.namespace["runtime_settings"]["night_brightness"] = 30
        self.assertEqual(update(), 55)
        self.ticks.now = 16000
        self.assertEqual(update(), 100)

    def test_regular_mode_brightness_change_still_fades(self):
        self.namespace["initial_time_sync_complete"] = True
        update = self.namespace["update_night_mode_state"]
        self.assertEqual(update(), 10)
        self.namespace["runtime_settings"]["night_brightness"] = 70
        self.ticks.now = 1000
        self.assertEqual(update(), 10)
        self.ticks.now = 8500
        self.assertEqual(update(), 40)
        self.ticks.now = 16000
        self.assertEqual(update(), 70)

    def test_entering_fast_mode_does_not_cancel_existing_fade(self):
        self.namespace["initial_time_sync_complete"] = True
        update = self.namespace["update_night_mode_state"]
        update()
        self.namespace["runtime_settings"]["night_brightness"] = 70
        self.ticks.now = 1000
        self.assertEqual(update(), 10)
        self.namespace["fast_update"] = type("Fast", (), {"active": lambda self: True})()
        self.ticks.now = 8500
        self.assertEqual(update(), 40)


class NightModeStartupTests(unittest.TestCase):
    def test_timezone_refresh_follows_startup_and_successful_ntp_syncs(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        functions = [
            node for node in module.body
            if isinstance(node, ast.AsyncFunctionDef) and node.name in ("main", "update_settings")
        ]

        class Ticks(FakeTicks):
            def gmtime(self):
                return (2026, 1, 1, 8, 0, 0)

        class EndTest(Exception):
            pass

        class Watchdog:
            def feed(self):
                pass

        class Client:
            wifi_connected = True

        for sync_results, expected in (
            ((True, True), [0, 43200000]),
            ((True, False, True), [0, 44100000]),
            ((False, True), [0, 900000]),
        ):
            with self.subTest(sync_results=sync_results):
                ticks = Ticks()
                refreshes = []
                settings_updates = []
                results = iter(sync_results)

                class Clock:
                    def sync_time(self):
                        return next(results)

                    def refresh_local_offset(self):
                        refreshes.append(ticks.now)

                async def wait(milliseconds, button_held):
                    if ticks.now >= expected[-1]:
                        raise EndTest()
                    ticks.now += milliseconds
                    return button_held, False

                namespace = {
                    "wdt": Watchdog(), "lantern_clock": Clock(),
                    "runtime_settings": {"address": "", "settings_update_interval": 15, "settings_endpoint": "settings"},
                    "connect_to_wifi": lambda: True, "get_lantern_mac": lambda: "123",
                    "nature_client": Client(), "time": ticks, "RuntimeSchedule": RuntimeSchedule,
                    "PERIODIC_UPDATE_INTERVAL_MS": 900000, "TIME_SYNC_INTERVAL_MS": 43200000,
                    "initial_time_sync_complete": False, "fetch_and_display_weather_data": lambda: None,
                    "clear_reboot_backoff": lambda: None, "wait_with_watchdog": wait,
                    "fetch_settings": lambda url: settings_updates.append(ticks.now),
                    "get_settings_url": lambda: "settings", "print": lambda *args: None,
                    "fast_update": type("Fast", (), {"request_id": None, "active": lambda self: False, "restore": lambda self, synced: None})(),
                    "FAST_UPDATE_INTERVAL_MS": 5000,
                    "LanternAuth": FakeLanternAuth, "secrets": None,
                }
                exec(compile(ast.Module(body=functions, type_ignores=[]), str(main_path), "exec"), namespace)
                with self.assertRaises(EndTest):
                    asyncio.run(namespace["main"]())
                self.assertGreaterEqual(len(settings_updates), 2)
                self.assertEqual(refreshes, expected)

    def test_startup_duties_use_saved_night_brightness_before_backoff(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        startup_nodes = []
        for node in module.body:
            if isinstance(node, ast.Assign) and any(
                isinstance(target, ast.Name) and target.id in (
                    "runtime_settings", "loaded_settings", "night_mode_persisted",
                    "night_mode_active",
                    "initial_brightness", "night_mode_current", "night_mode_target",
                    "night_mode_fade_from", "night_mode_fade_to",
                ) for target in node.targets
            ):
                startup_nodes.append(node)
            elif isinstance(node, ast.If) and isinstance(node.test, ast.Compare) and (
                isinstance(node.test.left, ast.Name) and node.test.left.id == "loaded_settings"
            ):
                startup_nodes.append(node)
            elif isinstance(node, ast.If) and isinstance(node.test, ast.UnaryOp) and (
                isinstance(node.test.operand, ast.Name) and node.test.operand.id == "setup_requested"
            ):
                startup_nodes.append(node)

        class Hardware:
            duties = None

            def set_candle_duties(self, *duties):
                self.duties = duties

        for night, expected in ((True, (90.3, 93, 90.3, 93)), (False, (3, 30, 3, 30))):
            hardware = Hardware()
            observed = []
            namespace = {
                "LanternSettings": LanternSettings, "DEFAULT_SETTINGS": DEFAULT_SETTINGS,
                "load_settings": lambda: dict(DEFAULT_SETTINGS, night_brightness=10),
                "load_night_mode": lambda: night, "hardware": hardware,
                "setup_requested": False,
                "apply_reboot_backoff": lambda: observed.append(hardware.duties),
            }
            exec(compile(ast.Module(body=startup_nodes, type_ignores=[]), str(main_path), "exec"), namespace)
            self.assertEqual(observed, [expected])
            self.assertEqual(namespace["night_mode_active"], night)
            self.assertEqual(namespace["night_mode_current"], 10 if night else 100)

    def test_failed_initial_sync_keeps_saved_mode_until_retry_succeeds(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        main_node = next(node for node in module.body if isinstance(node, ast.AsyncFunctionDef) and node.name == "main")
        observed = []

        class Clock:
            results = iter((False, True))

            def sync_time(self):
                observed.append(namespace["initial_time_sync_complete"])
                return next(self.results)

            def refresh_local_offset(self):
                pass

        class Schedule:
            def __init__(self, ticks, periodic, sync, succeeded):
                observed.append(succeeded)

            def settings_due(self, now):
                return False

            def periodic_due(self, now):
                return True

            def time_sync_due(self, now):
                return True

            def schedule_time_sync(self, now):
                pass

            def schedule_periodic_update(self, now):
                pass

            def wait_ms(self, now):
                return 0

        class EndTest(Exception):
            pass

        async def stop(_, button_held):
            raise EndTest()

        class Watchdog:
            def feed(self):
                pass

        class Client:
            wifi_connected = True

        class Ticks(FakeTicks):
            def gmtime(self):
                return (2026, 1, 1, 8, 0, 0)

        namespace = {
            "wdt": Watchdog(), "lantern_clock": Clock(), "runtime_settings": {"address": ""},
            "connect_to_wifi": lambda: True, "get_lantern_mac": lambda: "123",
            "nature_client": Client(), "time": Ticks(), "RuntimeSchedule": Schedule,
            "PERIODIC_UPDATE_INTERVAL_MS": 900000, "TIME_SYNC_INTERVAL_MS": 43200000,
            "initial_time_sync_complete": False, "fetch_and_display_weather_data": lambda: None,
            "clear_reboot_backoff": lambda: None, "wait_with_watchdog": stop,
            "fast_update": type("Fast", (), {"restore": lambda self, synced: None})(),
        }
        exec(compile(ast.Module(body=[main_node], type_ignores=[]), str(main_path), "exec"), namespace)
        with self.assertRaises(EndTest):
            asyncio.run(namespace["main"]())
        self.assertEqual(observed, [False, False, False])
        self.assertTrue(namespace["initial_time_sync_complete"])


class UpdateSettingsLocationTests(unittest.TestCase):
    def run_update_settings(self, initial_address, remote_address, location):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        function = next(
            node for node in module.body
            if isinstance(node, ast.AsyncFunctionDef) and node.name == "update_settings"
        )

        class Client:
            def __init__(self, initial_location):
                self.location = initial_location
                self.location_requests = []

            def get_location(self):
                return self.location

            def set_location(self, address):
                self.location_requests.append(address)
                self.location = {"latitude": 12.5, "longitude": -45.5}
                return True

        client = Client(location)
        runtime_settings = LanternSettings(dict(DEFAULT_SETTINGS, address=initial_address))
        namespace = {
            "fetch_settings": lambda url: {"address": remote_address},
            "LanternAuth": FakeLanternAuth, "secrets": None, "wdt": FakeWatchdog(),
            "get_lantern_mac": lambda: "123",
            "get_settings_url": lambda: "settings",
            "runtime_settings": runtime_settings,
            "apply_settings": lambda values: runtime_settings.apply(values),
            "nature_client": client,
            "fetch_and_display_weather_data": lambda: None,
            "save_settings": lambda settings: None,
            "get_current_settings": runtime_settings.snapshot,
            "settings_persisted": lambda settings: True,
            "fast_update": type("Fast", (), {"request_id": None})(),
            "last_reported_revision": None,
            "update_firmware": lambda: None,
            "print": lambda *args: None,
        }
        exec(compile(ast.Module(body=[function], type_ignores=[]), str(main_path), "exec"), namespace)
        asyncio.run(namespace["update_settings"]())
        return runtime_settings, client

    def test_unchanged_address_reuses_initialized_location(self):
        location = {"latitude": 1.5, "longitude": 2.5}
        runtime_settings, client = self.run_update_settings("Same address", "Same address", location)

        self.assertEqual(client.location_requests, [])
        self.assertEqual(runtime_settings["latitude"], DEFAULT_SETTINGS["latitude"])
        self.assertEqual(runtime_settings["longitude"], DEFAULT_SETTINGS["longitude"])

    def test_changed_address_or_missing_location_triggers_resolution(self):
        for initial_address, remote_address, location in (
            ("Old address", "New address", {"latitude": 1.5, "longitude": 2.5}),
            ("Same address", "Same address", None),
        ):
            with self.subTest(initial_address=initial_address, location=location):
                runtime_settings, client = self.run_update_settings(
                    initial_address, remote_address, location
                )

                self.assertEqual(client.location_requests, [remote_address])
                self.assertEqual(runtime_settings["latitude"], 12.5)
                self.assertEqual(runtime_settings["longitude"], -45.5)

    def test_failed_location_is_reported_and_retried(self):
        main_path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(main_path.read_text())
        function = next(node for node in module.body if isinstance(node, ast.AsyncFunctionDef)
                        and node.name == "update_settings")
        runtime = LanternSettings(dict(DEFAULT_SETTINGS, address="Old"))
        reports = []

        class Client:
            succeeds = False

            def get_location(self):
                return {"latitude": 1, "longitude": 2}

            def set_location(self, address):
                return self.succeeds

        client = Client()
        namespace = {
            "last_reported_revision": None,
            "LanternAuth": FakeLanternAuth, "secrets": None, "wdt": FakeWatchdog(),
            "get_lantern_mac": lambda: "123",
            "fast_update": type("Fast", (), {"request_id": None})(),
            "fetch_settings": lambda url: {"address": "New", "settings_revision": 4},
            "get_settings_url": lambda: "settings",
            "runtime_settings": runtime,
            "apply_settings": lambda values: runtime.apply(values),
            "nature_client": client,
            "fetch_and_display_weather_data": lambda: None,
            "save_settings": lambda settings: None,
            "settings_persisted": lambda settings: True,
            "get_current_settings": runtime.snapshot,
            "post_checkin_action": lambda payload, url: reports.append(payload) or True,
            "print": lambda *args: None,
        }
        exec(compile(ast.Module(body=[function], type_ignores=[]), str(main_path), "exec"), namespace)
        asyncio.run(namespace["update_settings"]())
        self.assertEqual(runtime["address"], "Old")
        self.assertEqual(reports[-1]["status"], "failed")
        client.succeeds = True
        asyncio.run(namespace["update_settings"]())
        self.assertEqual(runtime["address"], "New")
        self.assertEqual(reports[-1]["status"], "applied")
        asyncio.run(namespace["update_settings"]())
        self.assertEqual(len(reports), 2)


if __name__ == "__main__":
    unittest.main()
