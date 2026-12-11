import json
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.request
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


@unittest.skipUnless(shutil.which("php"), "PHP CLI is required")
class LanternEndpointTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        root = Path(self.temp.name)
        shutil.copytree(ROOT / "html", root / "html")
        self.db = sqlite3.connect(root / "test.sqlite")
        self.db.executescript("""
            CREATE TABLE lanterns (
                id INTEGER PRIMARY KEY, mac_address TEXT UNIQUE, is_active INTEGER DEFAULT 1,
                legacy_mac_checkin INTEGER DEFAULT 0, key_download_allowed INTEGER DEFAULT 1,
                key_revoked INTEGER DEFAULT 0, key_hash TEXT, pending_key_nonce TEXT, revoked_pending_nonce TEXT,
                address TEXT DEFAULT 'Test', lantern_brightness INTEGER DEFAULT 100,
                night_brightness INTEGER DEFAULT 10, night_start INTEGER DEFAULT 22,
                night_end INTEGER DEFAULT 8, color_temperature INTEGER DEFAULT 0,
                flicker_intensity REAL DEFAULT 1, settings_update_interval INTEGER DEFAULT 15,
                settings_endpoint TEXT DEFAULT 'https://example.test/lantern_checkin.php',
                fast_update_until INTEGER DEFAULT 0, fast_update_request TEXT,
                settings_revision INTEGER DEFAULT 1, reported_revision INTEGER DEFAULT 0,
                reported_status TEXT, last_checkin TEXT, firmware_version TEXT,
                last_poll_seconds INTEGER, update_firmware INTEGER DEFAULT 0
            );
            INSERT INTO lanterns (id, mac_address) VALUES (1, 'AABBCCDDEEFF');
        """)
        self.db.commit()
        (root / "wind_lantern_db_config.php").write_text(
            "<?php return ['dsn' => 'sqlite:" + str(root / "test.sqlite")
            + "', 'username' => '', 'password' => '', 'enrollment_secret' => '" + "ab" * 32 + "'];"
        )
        (root / "prepend.php").write_text(
            "<?php $_SERVER['HTTPS'] = 'on'; require_once __DIR__ . '/html/db.php'; "
            "db()->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'), 0);"
        )
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        self.base = "http://127.0.0.1:%d" % port
        self.server = subprocess.Popen(
            ["php", "-d", "display_errors=0", "-d", "auto_prepend_file=" + str(root / "prepend.php"),
             "-S", "127.0.0.1:%d" % port, "-t", str(root / "html")],
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )
        self.addCleanup(self.cleanup)
        for _ in range(50):
            try:
                with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                    break
            except OSError:
                if self.server.poll() is not None:
                    self.fail("PHP test server exited")
                time.sleep(0.02)
        else:
            self.fail("PHP test server did not start")

    def cleanup(self):
        self.server.terminate()
        self.server.wait(timeout=5)
        self.db.close()
        self.temp.cleanup()

    def request(self, path, body=None, key=None):
        headers = {}
        data = None
        if body is not None:
            data = json.dumps(body).encode()
            headers["Content-Type"] = "application/json"
        if key is not None:
            headers["Authorization"] = "Bearer " + key
        request = urllib.request.Request(self.base + path, data=data, headers=headers)
        try:
            response = urllib.request.urlopen(request, timeout=5)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return response.status, json.loads(response.read())

    def test_new_enrollment_checkin_and_revocation(self):
        mac = "AABBCCDDEEFF"
        checkin = "/lantern_checkin.php?mac=" + mac
        self.assertEqual(self.request(checkin)[0], 403)
        status, response = self.request("/lantern_key.php", {"action": "request", "mac": mac})
        self.assertEqual(status, 200)
        key = response["key"]
        self.assertEqual(self.request(checkin, key=key)[0], 403)
        self.assertEqual(self.request("/lantern_key.php", {"action": "confirm", "mac": mac}, key)[0], 200)
        self.assertEqual(self.request("/lantern_key.php", {"action": "request", "mac": mac})[0], 403)
        self.assertEqual(self.request(checkin, key=key)[0], 200)
        self.assertEqual(self.request(checkin, {"action": "report_settings", "revision": 1, "status": "applied"}, key)[0], 200)
        self.db.execute("UPDATE lanterns SET key_revoked = 1, key_download_allowed = 1 WHERE id = 1")
        self.db.commit()
        self.assertEqual(self.request(checkin, key=key), (403, {"error": "key_revoked"}))
        self.assertEqual(
            self.request(checkin, {"action": "report_settings", "revision": 1, "status": "applied"}, key),
            (403, {"error": "key_revoked"}),
        )
        self.assertEqual(self.request(checkin)[0], 403)


if __name__ == "__main__":
    unittest.main()
