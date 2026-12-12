import ast
import asyncio
import io
import os
import ssl
import tempfile
import types
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

import lantern_auth
import secure_http


class LanternAuthTests(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.old_directory = os.getcwd()
        os.chdir(self.directory.name)
        with open("secrets.py", "w") as file:
            file.write('WIFI_SSID = "network"\nWIFI_PASSWORD = "password"\n')
        self.secrets = types.SimpleNamespace()
        self.auth = lantern_auth.LanternAuth(
            self.secrets, "AABBCCDDEEFF", secure_http.DEFAULT_ORIGIN + "/lantern_checkin.php"
        )

    def tearDown(self):
        os.chdir(self.old_directory)
        self.directory.cleanup()

    def saved(self):
        with open("secrets.py") as file:
            values = {}
            exec(file.read(), values)
        return values

    def test_interrupted_confirmation_is_retried_without_requesting_new_key(self):
        key = "a" * 64
        responses = [(200, {"key": key}), (500, {"error": "failed"}), (200, {"ok": True})]
        with patch.object(self.auth, "_request", side_effect=responses) as request:
            self.assertFalse(self.auth.ensure_ready())
            self.assertEqual(self.saved()["LANTERN_KEY"], key)
            self.assertTrue(self.saved()["LANTERN_KEY_PENDING"])
            self.assertTrue(self.auth.ensure_ready())
            self.assertFalse(self.saved()["LANTERN_KEY_PENDING"])
            self.assertEqual(request.call_count, 3)
            self.assertEqual(request.call_args.args[2]["action"], "confirm")
        self.assertEqual(self.saved()["WIFI_SSID"], "network")

    def test_revocation_removes_key_only_after_verified_response(self):
        self.auth._save("b" * 64, False)
        url = self.auth.endpoint + "?mac=AABBCCDDEEFF"
        with patch.object(self.auth, "_request", side_effect=[(403, {"error": "Unauthorized."}),
                                                               (403, {"error": "key_revoked"})]):
            self.auth.checkin("GET", url)
            self.assertEqual(self.saved()["LANTERN_KEY"], "b" * 64)
            self.auth.checkin("GET", url)
            self.assertIsNone(self.saved()["LANTERN_KEY"])
            self.assertFalse(self.saved()["LANTERN_KEY_PENDING"])

    def test_malformed_key_is_discarded_and_checkin_sent_without_key(self):
        self.auth._save("not-a-valid-key", False)
        url = self.auth.endpoint + "?mac=AABBCCDDEEFF"
        with patch.object(self.auth, "_request", return_value=(403, {"error": "Unauthorized."})) as request:
            self.assertEqual(self.auth.checkin("GET", url)[0], 403)
        self.assertIsNone(request.call_args.args[3])
        self.assertIsNone(self.saved()["LANTERN_KEY"])

    def test_malformed_pending_key_is_replaced_during_enrollment(self):
        self.auth._save("bad", True)
        responses = [(200, {"key": "e" * 64}), (200, {"ok": True})]
        with patch.object(self.auth, "_request", side_effect=responses):
            self.assertTrue(self.auth.ensure_ready())
        self.assertEqual(self.saved()["LANTERN_KEY"], "e" * 64)

    def test_pending_revocation_allows_new_request(self):
        self.auth._save("c" * 64, True)
        with patch.object(self.auth, "_request", return_value=(403, {"error": "key_revoked"})):
            self.assertFalse(self.auth.ensure_ready())
        self.assertIsNone(self.saved()["LANTERN_KEY"])

    def test_save_failure_never_confirms(self):
        with patch.object(self.auth, "_request", return_value=(200, {"key": "d" * 64})) as request:
            with patch("lantern_auth.os.rename", side_effect=OSError("disk full")):
                self.assertFalse(self.auth.ensure_ready())
            self.assertEqual(request.call_count, 1)
            self.assertNotIn("LANTERN_KEY", self.saved())

    def main_functions(self, *names):
        path = Path(__file__).resolve().parents[1] / "main.py"
        module = ast.parse(path.read_text())
        functions = [
            node for node in module.body
            if isinstance(node, (ast.FunctionDef, ast.AsyncFunctionDef)) and node.name in names
        ]
        namespace = {
            "LanternAuth": lambda *args: self.auth,
            "secrets": self.secrets,
            "wdt": types.SimpleNamespace(feed=lambda: None),
            "get_lantern_mac": lambda: "AABBCCDDEEFF",
            "get_settings_url": lambda: self.auth.endpoint + "?mac=AABBCCDDEEFF",
            "runtime_settings": {"settings_endpoint": self.auth.endpoint},
            "gc": types.SimpleNamespace(collect=lambda: None, mem_free=lambda: 0),
            "time": types.SimpleNamespace(sleep=Mock()),
            "sys": types.SimpleNamespace(print_exception=Mock()),
            "print": Mock(),
        }
        exec(compile(ast.Module(body=functions, type_ignores=[]), str(path), "exec"), namespace)
        return namespace

    def test_revoked_get_stops_retries_and_next_cycle_enrolls(self):
        self.auth._save("b" * 64, False)
        namespace = self.main_functions("fetch_settings")
        url = namespace["get_settings_url"]()
        with patch.object(self.auth, "_request", side_effect=[
            (403, {"error": "key_revoked"}),
            (200, {"key": "c" * 64}),
            (200, {"ok": True}),
            (200, {"address": "test"}),
        ]) as request:
            self.assertIsNone(namespace["fetch_settings"](url))
            self.assertEqual(request.call_count, 1)
            namespace["sys"].print_exception.assert_not_called()
            namespace["time"].sleep.assert_not_called()
            self.assertIsNone(self.saved()["LANTERN_KEY"])
            self.assertTrue(self.auth.ensure_ready())
            self.assertEqual(namespace["fetch_settings"](url), {"address": "test"})
            self.assertEqual(self.saved()["LANTERN_KEY"], "c" * 64)

    def test_rejected_key_stops_quietly_and_is_kept(self):
        self.auth._save("b" * 64, False)
        namespace = self.main_functions("fetch_settings")
        with patch.object(self.auth, "_request", return_value=(403, {"error": "Unauthorized."})) as request:
            self.assertIsNone(namespace["fetch_settings"](namespace["get_settings_url"]()))
            self.assertEqual(request.call_count, 1)
            namespace["sys"].print_exception.assert_not_called()
            self.assertEqual(self.saved()["LANTERN_KEY"], "b" * 64)

    def test_other_failures_still_retry(self):
        self.auth._save("b" * 64, False)
        namespace = self.main_functions("fetch_settings")
        with patch.object(self.auth, "_request", side_effect=[
            (500, {"error": "Service unavailable."}),
            (500, {"error": "Service unavailable."}),
            (200, {"address": "test"}),
        ]) as request:
            self.assertEqual(namespace["fetch_settings"](namespace["get_settings_url"]()), {"address": "test"})
            self.assertEqual(request.call_count, 3)
            self.assertEqual(namespace["sys"].print_exception.call_count, 2)
            self.assertEqual(self.saved()["LANTERN_KEY"], "b" * 64)

    def test_revoked_fast_mode_post_skips_keyless_get(self):
        self.auth._save("b" * 64, False)
        namespace = self.main_functions("post_checkin_action", "update_settings")
        namespace["fast_update"] = types.SimpleNamespace(request_id="request", request_action="activate_fast")
        namespace["fetch_settings"] = Mock(return_value=None)
        with patch.object(self.auth, "_request", return_value=(403, {"error": "key_revoked"})) as request:
            self.assertFalse(asyncio.run(namespace["update_settings"]()))
            self.assertEqual(request.call_count, 1)
            namespace["fetch_settings"].assert_not_called()
            self.assertIsNone(self.saved()["LANTERN_KEY"])

    def test_failed_fast_mode_post_still_attempts_settings(self):
        self.auth._save("b" * 64, False)
        namespace = self.main_functions("post_checkin_action", "update_settings")
        namespace["fast_update"] = types.SimpleNamespace(request_id="request", request_action="activate_fast")
        namespace["fetch_settings"] = Mock(return_value=None)
        with patch.object(self.auth, "_request", return_value=(500, {"error": "Service unavailable."})):
            self.assertFalse(asyncio.run(namespace["update_settings"]()))
            namespace["fetch_settings"].assert_called_once()
            self.assertEqual(self.saved()["LANTERN_KEY"], "b" * 64)

    def test_failure_to_save_revocation_is_reported(self):
        self.auth._save("b" * 64, False)
        namespace = self.main_functions("fetch_settings")
        with patch.object(self.auth, "_request", return_value=(403, {"error": "key_revoked"})):
            with patch("lantern_auth.os.rename", side_effect=OSError("disk full")):
                self.assertIsNone(namespace["fetch_settings"](namespace["get_settings_url"]()))
        self.assertEqual(namespace["sys"].print_exception.call_count, 3)
        self.assertEqual(self.saved()["LANTERN_KEY"], "b" * 64)


class SecureHttpTests(unittest.TestCase):
    def test_pem_ca_is_converted_to_der_for_micropython(self):
        pem = (Path(__file__).resolve().parents[1] / "lantern_ca.pem").read_bytes()
        self.assertEqual(ssl.PEM_cert_to_DER_cert(pem.decode()), secure_http._ca_data(pem, True))

    def test_rejects_untrusted_origins_and_insecure_urls(self):
        for endpoint in (
            "http://windlantern.wabitronics.com/lantern_checkin.php",
            "https://windlantern.wabitronics.com.evil.test/lantern_checkin.php",
            "https://windlantern.wabitronics.com/lantern_checkin.php?bad=1",
        ):
            with self.subTest(endpoint=endpoint), self.assertRaises(ValueError):
                secure_http.endpoint_parts(endpoint)

    def test_chunked_and_incomplete_body(self):
        self.assertEqual(b'{"ok":true}', secure_http._response_body(
            io.BytesIO(b'5\r\n{"ok"\r\n6\r\n:true}\r\n0\r\n\r\n'),
            {"transfer-encoding": "chunked"},
        ))
        with self.assertRaises(OSError):
            secure_http._response_body(io.BytesIO(b"short"), {"content-length": "10"})


if __name__ == "__main__":
    unittest.main()
