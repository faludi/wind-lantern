import json
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


@unittest.skipUnless(shutil.which("php"), "PHP CLI is required")
class LanternEndpointTests(unittest.TestCase):
    def test_migration_initializes_settings_timestamp_for_existing_rows(self):
        migration_db = sqlite3.connect(":memory:")
        migration_db.execute(
            "CREATE TABLE lanterns (id INTEGER PRIMARY KEY, settings_update_interval INTEGER)"
        )
        migration_db.execute("INSERT INTO lanterns VALUES (1, 5)")
        migration_db.create_function("UNIX_TIMESTAMP", 0, lambda: 1234567890)

        migration = ROOT / "html/migrations/20261227_expire_short_settings_update_intervals.sql"
        migration_db.executescript(migration.read_text())

        self.assertEqual(
            1234567890,
            migration_db.execute(
                "SELECT settings_last_changed_at FROM lanterns WHERE id = 1"
            ).fetchone()[0],
        )
        migration_db.close()

    def test_expired_interval_resets_on_checkin_but_recent_changes_do_not(self):
        mac = "AABBCCDDEEFF"
        status, pending = self.request("/lantern_key.php", {"action": "request", "mac": mac})
        self.assertEqual(200, status)
        key = pending["key"]
        status, _ = self.request(
            "/lantern_key.php", {"action": "confirm", "mac": mac}, key
        )
        self.assertEqual(200, status)

        checkin = "/lantern_checkin.php?mac=" + mac
        now = int(time.time())
        old_timestamp = now - 15 * 24 * 60 * 60 - 1
        self.db.execute(
            "UPDATE lanterns SET settings_update_interval = 5, settings_last_changed_at = ?, settings_revision = 7 WHERE id = 1",
            (old_timestamp,),
        )
        self.db.commit()

        status, response = self.request(checkin, key=key)
        self.assertEqual(200, status)
        self.assertEqual(15, response["settings_update_interval"])
        self.assertEqual(8, response["settings_revision"])
        row = self.db.execute(
            "SELECT settings_update_interval, settings_last_changed_at, settings_revision FROM lanterns WHERE id = 1"
        ).fetchone()
        self.assertEqual((15, 8), (row[0], row[2]))
        self.assertGreater(row[1], old_timestamp)

        recent_timestamp = int(time.time()) - 14 * 24 * 60 * 60
        self.db.execute(
            "UPDATE lanterns SET settings_update_interval = 5, settings_last_changed_at = ?, settings_revision = 8 WHERE id = 1",
            (recent_timestamp,),
        )
        self.db.commit()
        status, response = self.request(checkin, key=key)
        self.assertEqual(200, status)
        self.assertEqual(5, response["settings_update_interval"])
        self.assertEqual(8, response["settings_revision"])
        self.assertEqual(
            recent_timestamp,
            self.db.execute(
                "SELECT settings_last_changed_at FROM lanterns WHERE id = 1"
            ).fetchone()[0],
        )

        self.db.execute(
            "UPDATE lanterns SET settings_update_interval = 30, settings_last_changed_at = ?, settings_revision = 9 WHERE id = 1",
            (old_timestamp,),
        )
        self.db.commit()
        status, response = self.request(checkin, key=key)
        self.assertEqual(200, status)
        self.assertEqual(30, response["settings_update_interval"])
        self.assertEqual(9, response["settings_revision"])

    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        root = Path(self.temp.name)
        shutil.copytree(ROOT / "html", root / "html")
        self.db = sqlite3.connect(root / "test.sqlite")
        self.db.executescript("""
            CREATE TABLE users (
                id INTEGER PRIMARY KEY, username TEXT, email TEXT, password_hash TEXT,
                is_admin INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            INSERT INTO users (id, username, is_admin) VALUES (1, 'admin', 1);
            CREATE TABLE lanterns (
                id INTEGER PRIMARY KEY, mac_address TEXT UNIQUE, is_active INTEGER DEFAULT 1,
                user_id INTEGER DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                key_download_allowed INTEGER DEFAULT 1,
                key_revoked INTEGER DEFAULT 0, key_hash TEXT, pending_key_nonce TEXT, revoked_pending_nonce TEXT,
                keyless_attempt_at TEXT,
                address TEXT DEFAULT 'Test', lantern_brightness INTEGER DEFAULT 100,
                night_brightness INTEGER DEFAULT 10, night_start INTEGER DEFAULT 22,
                night_end INTEGER DEFAULT 8, color_temperature INTEGER DEFAULT 0,
                flicker_intensity REAL DEFAULT 1, settings_update_interval INTEGER DEFAULT 15,
                settings_last_changed_at INTEGER NOT NULL DEFAULT 0,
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
        self.assertEqual(self.request(checkin, {"action": "report_settings", "revision": 1, "status": "applied"})[0], 403)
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

    def test_old_legacy_flag_no_longer_permits_keyless_checkins(self):
        self.db.execute("ALTER TABLE lanterns ADD COLUMN legacy_mac_checkin INTEGER DEFAULT 1")
        self.db.commit()
        checkin = "/lantern_checkin.php?mac=AABBCCDDEEFF"
        self.assertEqual(self.request(checkin)[0], 403)
        self.assertEqual(self.request(checkin, {"action": "report_settings", "revision": 1, "status": "applied"})[0], 403)
        status, response = self.request("/lantern_key.php", {"action": "request", "mac": "AABBCCDDEEFF"})
        self.assertEqual(status, 200)
        self.db.executescript((ROOT / "html/migrations/20261224_remove_legacy_mac_checkin.sql").read_text())
        self.assertEqual(self.request(checkin)[0], 403)
        self.assertEqual(self.request("/lantern_key.php", {"action": "confirm", "mac": "AABBCCDDEEFF"}, response["key"])[0], 200)
        self.assertEqual(self.request(checkin, key=response["key"])[0], 200)

    def test_keyless_attempts_warn_until_authenticated_checkin(self):
        mac = "AABBCCDDEEFF"
        checkin = "/lantern_checkin.php?mac=" + mac
        enrollment = "/lantern_key.php"
        request = {"action": "request", "mac": mac}
        confirm = {"action": "confirm", "mac": mac}
        warning = lambda: self.db.execute(
            "SELECT keyless_attempt_at FROM lanterns WHERE mac_address = ?", (mac,)
        ).fetchone()[0]

        self.assertEqual(self.request(checkin)[0], 403)
        self.assertIsNone(warning())
        key = self.request(enrollment, request)[1]["key"]
        self.assertEqual(self.request(enrollment, confirm, key)[0], 200)
        self.assertEqual(self.request(enrollment, request)[0], 403)
        self.assertIsNotNone(warning())
        self.assertEqual(self.request(checkin, key="0" * 64)[0], 403)
        self.assertIsNotNone(warning())
        self.assertEqual(self.request(checkin, key=key)[0], 200)
        self.assertIsNone(warning())
        self.assertEqual(self.request(checkin, key="0" * 64), (403, {"error": "Unauthorized."}))
        self.assertIsNotNone(warning())
        self.assertEqual(self.request(checkin, key=key)[0], 200)
        self.assertIsNone(warning())
        self.db.execute("UPDATE lanterns SET key_download_allowed = 1, key_revoked = 1 WHERE id = 1")
        self.db.commit()
        self.assertEqual(self.request(checkin, key="0" * 64), (403, {"error": "key_revoked"}))
        self.db.execute("UPDATE lanterns SET key_download_allowed = 0, key_revoked = 0 WHERE id = 1")
        self.db.commit()
        self.assertEqual(self.request(checkin)[0], 403)
        self.assertIsNotNone(warning())
        self.assertEqual(self.request(checkin, {"action": "report_settings", "revision": 1, "status": "applied"}, key)[0], 200)
        self.assertIsNone(warning())

    def test_admin_displays_keyless_warning(self):
        password_hash = subprocess.check_output(
            ["php", "-r", "echo password_hash('test-password', PASSWORD_DEFAULT);"], text=True
        )
        self.db.execute("UPDATE users SET password_hash = ? WHERE id = 1", (password_hash,))
        self.db.commit()

        class NoRedirect(urllib.request.HTTPRedirectHandler):
            def redirect_request(self, req, fp, code, msg, headers, newurl):
                return None

        login = urllib.request.Request(
            self.base + "/index.php",
            data=urllib.parse.urlencode({"username": "admin", "password": "test-password"}).encode(),
        )
        with self.assertRaises(urllib.error.HTTPError) as redirect:
            urllib.request.build_opener(NoRedirect).open(login, timeout=5)
        self.assertEqual(redirect.exception.code, 302)
        cookie = redirect.exception.headers["Set-Cookie"].split(";", 1)[0]

        def admin_page():
            request = urllib.request.Request(self.base + "/admin.php", headers={"Cookie": cookie})
            with urllib.request.urlopen(request, timeout=5) as response:
                return response.read().decode()

        mac = "AABBCCDDEEFF"
        self.assertIn("Awaiting key", admin_page())
        request = {"action": "request", "mac": mac}
        key = self.request("/lantern_key.php", request)[1]["key"]
        self.assertEqual(self.request("/lantern_key.php", {"action": "confirm", "mac": mac}, key)[0], 200)
        self.assertNotIn("Possible key problem", admin_page())
        self.assertEqual(self.request("/lantern_key.php", request)[0], 403)
        self.assertIn("Possible key problem", admin_page())
        self.assertEqual(self.request("/lantern_checkin.php?mac=" + mac, key=key)[0], 200)
        self.assertNotIn("Possible key problem", admin_page())


if __name__ == "__main__":
    unittest.main()
