import ast
import hashlib
import importlib.util
import io
import os
from pathlib import Path
import tempfile
import types
import unittest
from unittest.mock import Mock, patch


ROOT = Path(__file__).resolve().parents[1]


def blob(data):
    return hashlib.sha1(b"blob %d\0" % len(data) + data).hexdigest()


class DeviceOS:
    def __init__(self, root):
        self.root = Path(root)

    def path(self, name):
        return self.root / str(name).lstrip("/")

    def chdir(self, path):
        pass

    def mkdir(self, path):
        os.mkdir(self.path(path))

    def rmdir(self, path):
        os.rmdir(self.path(path))

    def remove(self, path):
        os.remove(self.path(path))

    def rename(self, old, new):
        os.rename(self.path(old), self.path(new))

    def stat(self, path):
        return os.stat(self.path(path))


class Response:
    def __init__(self, data, status=200):
        self.raw = io.BytesIO(data)
        self.status_code = status

    def close(self):
        self.raw.close()


class UGitTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.os = DeviceOS(self.temp.name)
        self.machine = types.SimpleNamespace(reset=Mock())
        self.requests = types.SimpleNamespace(get=Mock())
        spec = importlib.util.spec_from_file_location("ugit_test_module", ROOT / "ugit_candidate.py")
        self.ugit = importlib.util.module_from_spec(spec)
        with patch.dict("sys.modules", {
            "urequests": self.requests,
            "machine": self.machine,
            "network": types.ModuleType("network"),
        }):
            spec.loader.exec_module(self.ugit)
        self.ugit.os = self.os
        self.ugit.open = lambda path, *args, **kwargs: open(self.os.path(path), *args, **kwargs)
        self.ugit._load_config = lambda: {}
        self.ugit._is_usb_cdc = lambda: False
        self.ugit.time = types.SimpleNamespace(sleep=lambda _: None)
        self.ugit._build_internal_tree = self.local_tree
        self.write("main.py", b"old main")
        self.write("module.py", b"old module")
        self.write("obsolete.py", b"old obsolete")
        self.contents = {"main.py": b"new main", "module.py": b"new module"}
        self.tree = {"tree": [
            {"type": "blob", "path": name, "size": len(data), "sha": blob(data)}
            for name, data in self.contents.items()
        ]}
        self.ugit.pull_git_tree = lambda *args: self.tree
        self.requests.get.side_effect = self.response

    def write(self, name, data):
        self.os.path(name).write_bytes(data)

    def local_tree(self):
        result = {}
        for path in self.os.root.rglob("*"):
            if path.is_file():
                result["/" + str(path.relative_to(self.os.root))] = blob(path.read_bytes())
        return result

    def response(self, url, headers):
        return Response(self.contents[url.rsplit("/", 1)[-1]])

    def update(self):
        return self.ugit.pull_all(user="owner", repository="repo",
                                  isconnected=True, reset_after=True)

    def assert_old_files(self):
        self.assertEqual(self.os.path("main.py").read_bytes(), b"old main")
        self.assertEqual(self.os.path("module.py").read_bytes(), b"old module")
        self.assertEqual(self.os.path("obsolete.py").read_bytes(), b"old obsolete")
        self.machine.reset.assert_not_called()
        self.assertFalse(self.os.path(".ugit-stage").exists())

    def test_success_installs_all_files_then_deletes_obsolete_and_resets(self):
        log = self.update()
        self.assertEqual(self.os.path("main.py").read_bytes(), b"new main")
        self.assertEqual(self.os.path("module.py").read_bytes(), b"new module")
        self.assertFalse(self.os.path("obsolete.py").exists())
        self.assertFalse(self.os.path(".ugit-stage").exists())
        self.assertIn("/main.py updated", log)
        self.machine.reset.assert_called_once()

    def test_removed_candidate_is_deleted_but_recovery_copy_is_protected(self):
        self.write("ugit_candidate.py", b"candidate")
        self.os.path("lib").mkdir()
        self.write("lib/ugit_previous.py", b"previous")
        self.update()
        self.assertFalse(self.os.path("ugit_candidate.py").exists())
        self.assertEqual(self.os.path("lib/ugit_previous.py").read_bytes(), b"previous")

    def test_bad_second_download_preserves_all_live_files(self):
        for data in (b"short", b"bad module"):
            with self.subTest(data=data):
                self.contents["module.py"] = data
                with self.assertRaisesRegex(ValueError, "Download (size|hash) mismatch"):
                    self.update()
                self.assert_old_files()

    def test_http_failure_preserves_all_live_files(self):
        def response(url, headers):
            return Response(b"", 503) if url.endswith("/module.py") else self.response(url, headers)

        self.requests.get.side_effect = response
        with self.assertRaisesRegex(Exception, "HTTP 503"):
            self.update()
        self.assert_old_files()

    def test_safe_pull_failure_does_not_reset(self):
        self.contents["module.py"] = b"bad module"
        self.ugit._get_storage_info = lambda: (100000, 100000, 0)
        result = self.ugit.safe_pull_all(user="owner", repository="repo",
                                         isconnected=True, reset_after=True)
        self.assertIsNone(result)
        self.assert_old_files()
        self.assertIn("FILE:/main.py", self.os.path("ugit.backup").read_text())

    def test_install_failure_does_not_delete_obsolete_or_reset(self):
        rename = self.os.rename

        def fail_second_install(old, new):
            if old == "/.ugit-stage/1":
                raise OSError(5, "flash write error")
            return rename(old, new)

        self.os.rename = fail_second_install
        with self.assertRaisesRegex(OSError, "flash write error"):
            self.update()
        self.assertEqual(self.os.path("main.py").read_bytes(), b"new main")
        self.assertEqual(self.os.path("obsolete.py").read_bytes(), b"old obsolete")
        self.assertFalse(self.os.path(".ugit-stage").exists())
        self.machine.reset.assert_not_called()

    def test_truncated_tree_or_existing_stage_aborts_without_changes(self):
        self.tree["truncated"] = True
        with self.assertRaisesRegex(ValueError, "incomplete"):
            self.update()
        self.assert_old_files()
        self.tree["truncated"] = False
        self.os.path(".ugit-stage").mkdir()
        self.os.path(".ugit-stage/keep").write_text("keep")
        with self.assertRaisesRegex(OSError, "[Ss]tale staging"):
            self.update()
        self.assertEqual(self.os.path(".ugit-stage/keep").read_text(), "keep")
        self.assertEqual(self.os.path("main.py").read_bytes(), b"old main")
        self.machine.reset.assert_not_called()

    def test_stale_stage_does_not_replace_existing_backup(self):
        self.os.path(".ugit-stage").mkdir()
        self.write("ugit.backup", b"previous backup")
        with self.assertRaisesRegex(OSError, "[Ss]tale staging"):
            self.ugit.safe_pull_all(user="owner", repository="repo",
                                    isconnected=True, reset_after=True)
        self.assertEqual(self.os.path("ugit.backup").read_bytes(), b"previous backup")
        self.machine.reset.assert_not_called()


class FirmwareUpdateTests(unittest.TestCase):
    def test_returning_failure_restarts_candle_without_reset(self):
        path = ROOT / "main.py"
        module = ast.parse(path.read_text())
        function = next(node for node in module.body
                        if isinstance(node, ast.FunctionDef) and node.name == "update_firmware")
        thread = types.SimpleNamespace(start_new_thread=Mock())
        watchdog = types.SimpleNamespace(feed=Mock())
        feeder = types.SimpleNamespace(deinit=Mock())
        reset = Mock()
        namespace = {
            "_fw_deadline": 0, "terminateThread": False, "candle_running": False,
            "wdt": watchdog, "time": types.SimpleNamespace(ticks_ms=lambda: 0,
                                                            ticks_add=lambda a, b: a + b),
            "hardware": types.SimpleNamespace(set_candle_duties=Mock()),
            "gc": types.SimpleNamespace(collect=Mock()), "_start_feeder": lambda: feeder,
            "ugit": types.SimpleNamespace(safe_pull_all=lambda **kwargs: None),
            "nature_client": types.SimpleNamespace(ssid="ssid", password="password"),
            "_thread": thread, "light_candle": lambda: None, "reset": reset,
        }
        exec(compile(ast.Module(body=[function], type_ignores=[]), str(path), "exec"), namespace)
        for result in (None, MemoryError("out of memory")):
            with self.subTest(result=result):
                def safe_pull_all(**kwargs):
                    if isinstance(result, Exception):
                        raise result
                    return result

                namespace["ugit"].safe_pull_all = safe_pull_all
                thread.start_new_thread.reset_mock()
                feeder.deinit.reset_mock()
                namespace["update_firmware"]()
                self.assertFalse(namespace["terminateThread"])
                thread.start_new_thread.assert_called_once()
                feeder.deinit.assert_called_once()
                reset.assert_not_called()


class UpdaterSelectionTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.os = DeviceOS(self.temp.name)
        self.sys = types.SimpleNamespace(modules={})
        module = ast.parse((ROOT / "main.py").read_text())
        functions = [node for node in module.body if isinstance(node, ast.FunctionDef)
                     and node.name in ("_file_exists", "_same_file", "load_updater")]
        namespace = {
            "sys": self.sys, "os": self.os,
            "open": lambda path, *args: open(self.os.path(path), *args),
        }
        exec(compile(ast.Module(body=functions, type_ignores=[]), "main.py", "exec"), namespace)
        self.load = namespace["load_updater"]
        self.old = b"def safe_pull_all(): return 'old'\n"
        self.new = b"def safe_pull_all(): return 'new'\n"
        self.os.path("ugit.py").write_bytes(self.old)

    def select(self):
        import builtins
        real_import = builtins.__import__

        def importing(name, *args, **kwargs):
            if name == "ugit":
                namespace = {}
                exec(compile(self.os.path("ugit.py").read_bytes(), "ugit.py", "exec"), namespace)
                return types.SimpleNamespace(**namespace)
            return real_import(name, *args, **kwargs)

        with patch("builtins.__import__", side_effect=importing):
            return self.load().safe_pull_all()

    def test_installs_changed_candidate_and_keeps_backup_and_candidate(self):
        self.os.path("ugit_candidate.py").write_bytes(self.new)
        self.assertEqual(self.select(), "new")
        self.assertEqual(self.os.path("ugit.py").read_bytes(), self.new)
        self.assertEqual(self.os.path("ugit_candidate.py").read_bytes(), self.new)
        self.assertEqual(self.os.path("lib/ugit_previous.py").read_bytes(), self.old)
        self.assertEqual(self.select(), "new")
        self.assertEqual(self.os.path("lib/ugit_previous.py").read_bytes(), self.old)
        self.os.remove("/ugit_candidate.py")
        self.assertEqual(self.select(), "new")
        self.assertEqual(self.os.path("ugit.py").read_bytes(), self.new)

    def test_missing_candidate_leaves_installed_updater_unchanged(self):
        self.assertEqual(self.select(), "old")
        self.assertFalse(self.os.path("lib").exists())

    def test_interrupted_install_recovers_then_installs_candidate(self):
        self.os.path("lib").mkdir()
        self.os.rename("/ugit.py", "/lib/ugit_previous.py")
        self.os.path("ugit_candidate.py").write_bytes(self.new)
        self.assertEqual(self.select(), "new")
        self.assertEqual(self.os.path("lib/ugit_previous.py").read_bytes(), self.old)

    def test_failed_install_restores_previous_updater(self):
        self.os.path("ugit_candidate.py").write_bytes(self.new)
        rename = self.os.rename

        def fail_install(old, new):
            if old == "/lib/ugit_next.tmp":
                raise OSError(5, "write failure")
            return rename(old, new)

        self.os.rename = fail_install
        self.assertEqual(self.select(), "old")
        self.assertEqual(self.os.path("ugit.py").read_bytes(), self.old)
        self.assertEqual(self.os.path("ugit_candidate.py").read_bytes(), self.new)

    def test_broken_candidate_restores_previous_updater(self):
        self.os.path("ugit_candidate.py").write_bytes(b"def broken(:\n")
        self.assertEqual(self.select(), "old")
        self.assertEqual(self.os.path("ugit.py").read_bytes(), self.old)

    def test_candidate_is_same_as_modified_updater(self):
        self.assertEqual((ROOT / "ugit_candidate.py").read_bytes(), (ROOT / "ugit.py").read_bytes())


if __name__ == "__main__":
    unittest.main()
