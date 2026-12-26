import sys
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory
from threading import Barrier

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "ops/card-render"))
import rapid
import worker


class Rapid(unittest.TestCase):
    def setUp(self):
        self.book = {
            "CS2_029": {
                "id": "CS2_029",
                "name_en": "Fireball",
                "name_ru": "Огненный шар",
                "text_ru": "Наносит $6 ед. урона.",
                "tags": {"48": 4},
                "dbf": 315,
            }
        }

    def test_patch(self):
        cards = rapid.plan(self.book, [{"name_en": " fireball ", "cost": 0}])
        self.assertEqual(cards["CS2_029"]["tags"]["48"], 0)
        self.assertEqual(cards["CS2_029"]["name_ru"], "Огненный шар")
        self.assertEqual(self.book["CS2_029"]["tags"]["48"], 4)

    def test_reject_ambiguous_stale_or_invalid(self):
        self.book["CORE_CS2_029"] = dict(self.book["CS2_029"], id="CORE_CS2_029")
        for change in (
            {"name_en": "Fireball"},
            {"id": "../x"},
            {"id": "CS2_029", "cost": True},
            {"id": "CS2_029", "text_en": "Deal 9 damage."},
            {"id": "CS2_029", "name_en": "Other"},
        ):
            with self.subTest(change=change), self.assertRaises(ValueError):
                rapid.plan(self.book, [change])

    def test_concurrent_lanes(self):
        barrier = Barrier(2, timeout=3)

        def run(items):
            barrier.wait()
            return list(items)

        groups = worker.parallel(list(range(7)), 2, run)
        self.assertEqual(sorted(x for group in groups for x in group), list(range(7)))

    def test_index_preserves_other_cards(self):
        index, heights = rapid.indexes(
            {"BB": "bbbbbbbbbbbb"}, {"bbbbbbbbbbbb": 700}, {"AA": "aaaaaaaaaaaa"}
        )
        self.assertEqual(index, {"AA": "aaaaaaaaaaaa#frame404", "BB": "bbbbbbbbbbbb"})
        self.assertEqual(heights, {"aaaaaaaaaaaa": 776, "bbbbbbbbbbbb": 700})

    def test_incomplete(self):
        with TemporaryDirectory() as root, self.assertRaises(ValueError):
            rapid.verify(Path(root), self.book)

    def test_bad_zip_does_not_escape_or_commit(self):
        import zipfile

        with TemporaryDirectory() as root:
            folder = Path(root)
            with zipfile.ZipFile(folder / "batch.zip", "w") as archive:
                archive.writestr("../outside", b"bad")
            with self.assertRaises(ValueError):
                rapid.unpack(folder / "batch.zip", folder / "out", self.book, False)
            self.assertFalse((folder / "out").exists())

    def test_tooltip_alias_and_name(self):
        data = {"by_id": {}, "by_name": {}}
        rapid.tooltip(data, self.book)
        self.assertEqual(data["by_id"]["315"], data["by_name"]["огненный шар"])
        self.assertTrue(data["by_id"]["CS2_029"]["img"].endswith("/CS2_029.png"))

    def test_new_card(self):
        row = dict(self.book["CS2_029"], id="NEW_001", name_en="New card", dbf=555)
        cards = rapid.plan({}, [{"id": "NEW_001", "definition": row}])
        self.assertEqual(cards["NEW_001"]["dbf"], 555)

    def test_disconnect_resume_and_integrity(self):
        import hashlib
        from unittest.mock import call, patch

        import dispatch

        with TemporaryDirectory() as root, patch("time.sleep") as delay:
            data = b"transport"
            target = Path(root) / "out.zip"
            attempts = iter([b"partial", data])
            dispatch.receive(
                target,
                hashlib.sha256(data).hexdigest(),
                lambda p: p.write_bytes(next(attempts)),
            )
            delay.assert_called_once_with(1)
            self.assertEqual(target.read_bytes(), data)
            delay.reset_mock()
            with self.assertRaises(RuntimeError):
                dispatch.receive(target, "0" * 64, lambda p: p.write_bytes(data))
            self.assertEqual(delay.call_args_list, [call(1), call(2)])
            self.assertEqual(target.read_bytes(), data)

    def test_cache_separates_edits_and_reuses_identical_inputs(self):
        import dispatch

        a = self.book["CS2_029"]
        self.assertNotEqual(
            dispatch.cache_key(a), dispatch.cache_key(dict(a, tags={"48": 3}))
        )
        self.assertEqual(
            dispatch.cache_key(a), dispatch.cache_key(dict(reversed(list(a.items()))))
        )

    def test_a_finished_card_comes_from_the_site_and_not_from_the_gpu(self):
        import hashlib
        import io
        import json
        from unittest.mock import ANY, patch

        import dispatch

        site = {f"CS2_029/{name}": name.encode() for name in rapid.SIZES}
        sums = {name: [hashlib.sha256(data).hexdigest()] for name, data in site.items()}
        stamp = hashlib.sha1(site["CS2_029/normal.webp"]).hexdigest()[:12]

        def urlopen(address, timeout):
            name = address.removeprefix("http://127.0.0.1:18197/v1/renders/")
            if name not in site:
                raise ConnectionError
            return io.BytesIO(site[name])

        with (
            TemporaryDirectory() as tmp,
            patch.object(dispatch, "HERE", Path(tmp) / "ops/card-render"),
            patch.object(dispatch, "FULL", Path(tmp) / "full"),
            patch.object(dispatch, "ROOT", Path(tmp) / "rapid"),
            patch.object(dispatch, "catalog", return_value=self.book),
            patch.object(dispatch, "cache_key", return_value="none"),
            patch.object(dispatch, "digest", return_value=ANY),
            patch("urllib.request.urlopen", side_effect=urlopen),
        ):
            for name, content in {
                "wordpress/mu-plugins/hs-card-library/renders.json": {
                    "CS2_029": f"{stamp}#frame404"
                },
                "publish-20261220/new-files.json": sums,
            }.items():
                path = Path(tmp) / name
                path.parent.mkdir(parents=True)
                path.write_text(json.dumps(content))
            target = Path(tmp) / "files"
            self.assertEqual(dispatch.reuse(self.book, target), {"CS2_029"})
            for name, data in site.items():
                self.assertEqual((target / name).read_bytes(), data)
            changed = {"CS2_029": dict(self.book["CS2_029"], text_ru="Новый текст")}
            self.assertEqual(dispatch.reuse(changed, target), set())
            site["CS2_029/normal_256.webp"] = b"another picture"
            self.assertEqual(dispatch.reuse(self.book, target), set())
            site.clear()
            self.assertEqual(dispatch.reuse(self.book, target), set())

    def test_metadata(self):
        import release

        old = {
            "normal": {
                "key": "CS2_029",
                "v": "old",
                "sizes": {"animation": {"file": "a.webm"}},
            },
            "golden": {"key": "gold"},
        }
        updated = release.merge(
            old, {"key": "CS2_029", "v": "new", "sizes": {"full": {}}}
        )
        self.assertEqual(updated["normal"]["sizes"]["animation"], {"file": "a.webm"})
        self.assertEqual(updated["golden"], old["golden"])
        self.assertEqual(old["normal"]["v"], "old")
        with self.assertRaises(ValueError):
            release.merge(old, {"key": "OTHER", "sizes": {}})

    def test_cost_patch_cannot_overwrite_newer_text(self):
        import release

        card = self.book["CS2_029"]
        row = {
            "name_ru": card["name_ru"],
            "dbf": 315,
            "is_battlegrounds": False,
            "base": {"text": {"ru": "Уже изменено"}},
            "renders": {},
            "koloda": {},
        }
        with self.assertRaises(ValueError):
            release.metadata(row, card, {"cost": 4}, {"key": "CS2_029", "sizes": {}})

    def test_partial_retry_rejects_foreign_object(self):
        import release

        release.reconcile(
            {"old": "v2", "new": "first"}, {"old": "v1"}, {"old": "v2", "new": "first"}
        )
        with self.assertRaises(ValueError):
            release.reconcile({"new": "other"}, {}, {"new": "first"})

    def test_timeout_stops_descendants(self):
        import subprocess
        import time

        with TemporaryDirectory() as root:
            marker = Path(root) / "late"
            child = "import time,pathlib; time.sleep(.6); pathlib.Path('late').touch()"
            parent = f"import subprocess,sys,time; subprocess.Popen([sys.executable,'-c',{child!r}]); time.sleep(20)"
            with self.assertRaises(subprocess.TimeoutExpired):
                worker.supervise([sys.executable, "-c", parent], root, {}, 0.3)
            time.sleep(0.8)
            self.assertFalse(marker.exists())

    def test_new_portrait_rejects_malformed_input(self):
        new = dict(self.book["CS2_029"], id="NEW_001", portrait_png="not png")
        with self.assertRaises(ValueError):
            rapid.plan({}, [{"id": "NEW_001", "definition": new}])

    def test_transient_download_retries(self):
        import hashlib
        from subprocess import CompletedProcess
        from unittest.mock import patch

        import dispatch

        with TemporaryDirectory() as root:
            target = Path(root) / "out.zip"
            session = Path(root) / "session"
            session.write_text("hsrapid0123456789ab")

            def download(tmp):
                if not tmp.with_name("first").exists():
                    tmp.with_name("first").touch()
                    dispatch.cli("download")
                tmp.write_bytes(b"ok")

            with (
                patch.object(dispatch, "SESSION", session),
                patch("time.sleep") as delay,
                patch(
                    "subprocess.run",
                    return_value=CompletedProcess([], 1, "", "503 Service Unavailable"),
                ),
            ):
                dispatch.receive(target, hashlib.sha256(b"ok").hexdigest(), download)
            delay.assert_called_once_with(1)
            self.assertEqual(target.read_bytes(), b"ok")

    def test_inbound_transfer_prepares_user_owned_directories(self):
        from unittest.mock import patch

        import release

        with TemporaryDirectory() as root:
            folder = Path(root)
            listing = folder / "keys"
            listing.write_text("AA/normal.webp\nAA/normal_512.webp\nBB/normal.webp\n")
            target = folder / "check"
            target.mkdir()

            def run(*args, **kwargs):
                for cid in ("AA", "BB"):
                    self.assertTrue((target / cid).is_dir())
                    (target / cid / "normal.webp").touch()

            with patch("subprocess.run", side_effect=run), patch("time.sleep") as wait:
                release.transfer(release.REMOTE, target, listing)
                wait.assert_not_called()
                # An upload ends only when the storage surely shows the new files.
                release.transfer(target, release.REMOTE, listing)
                wait.assert_called_once_with(release.SETTLE)

    def test_selective_assets(self):
        index = {
            "carddef_a": [["a", "GameObject", "A"]],
            "carddef_b": [["b", "GameObject", "B"]],
            "other": [["c", "GameObject", "A"]],
        }
        from bundle_cache import definitions

        self.assertEqual(definitions(index, {"A"}), {"carddef_a"})

    def test_cold_start_avoids_full_download(self):
        from unittest.mock import patch

        import dispatch

        with (
            TemporaryDirectory() as root,
            patch.object(dispatch, "ROOT", Path(root)),
            patch.object(dispatch, "SESSION", Path(root) / "session"),
            patch.object(dispatch, "cli", return_value="FAST_INIT FAST_READY") as cli,
            patch.object(dispatch, "upload_runtime"),
        ):
            dispatch.warm()
            self.assertFalse(
                any(
                    dispatch.OB / "bootstrap.py" in c.args
                    or "/content/.hsr-access" in c.args
                    for c in cli.call_args_list
                )
            )

    def test_lost_session_reallocates_once(self):
        from unittest.mock import patch

        import dispatch

        with (
            TemporaryDirectory() as tmp,
            patch.object(dispatch, "ROOT", Path(tmp)),
            patch.object(dispatch, "SESSION", Path(tmp) / "session"),
        ):
            request = Path(tmp) / "request"
            request.write_bytes(b"job")
            dispatch.SESSION.write_text("hsrapid123456789abc")
            with (
                patch.object(
                    dispatch,
                    "submit",
                    side_effect=[
                        dispatch.SessionLost(),
                        "COMPLETE " + dispatch.digest(request) + " " + "0" * 64 + " 2",
                    ],
                ),
                patch.object(dispatch, "warm") as warm,
                patch.object(dispatch, "cli"),
                patch.object(dispatch, "receive") as receive,
            ):
                dispatch.transfer(request, Path(tmp) / "out.zip", {"A": {}})
                warm.assert_called_once_with({"A": {}})
                receive.assert_called_once()

    def test_schedule_requires_timezone_and_starts_early(self):
        from unittest.mock import patch

        import dispatch

        with patch("subprocess.run") as run:
            with self.assertRaises(ValueError):
                dispatch.schedule("2090-03-01T22:00:00")
            dispatch.schedule("2090-03-01T22:00:00+03:00")
            self.assertIn(
                "--on-calendar=2090-03-01 18:45:00 UTC", run.call_args.args[0]
            )

    def test_bundle_integrity_and_offline_reuse(self):
        import hashlib
        from unittest.mock import MagicMock, patch

        from bundle_cache import fetch

        raw = b"unity"
        name = "a.unity3d"
        entries = {name: [len(raw), hashlib.sha256(raw).hexdigest()]}
        with (
            TemporaryDirectory() as root,
            patch.dict(
                sys.modules,
                {"requests": MagicMock(), "urllib3.exceptions": MagicMock()},
            ),
            patch("requests.get") as get,
            patch("time.sleep"),
        ):
            response = MagicMock(status_code=200)
            get.return_value.__enter__.return_value = response
            response.raw.read.side_effect = [b"bogus", raw]
            fetch(Path(root), name, entries)
            fetch(Path(root), name, entries)
            self.assertEqual(get.call_count, 2)
            self.assertEqual((Path(root) / name).read_bytes(), raw)
            (Path(root) / name).unlink()
            response.status_code = 403
            with self.assertRaises(RuntimeError):
                fetch(Path(root), name, entries)
            self.assertFalse((Path(root) / name).exists())

    def test_prepared_worker_consumed_once(self):
        from unittest.mock import Mock, patch

        import hs_standby

        process = Mock()
        process.poll.return_value = None
        with patch.object(hs_standby, "ready", process):
            hs_standby.consume(Path("/content/job"), 1)
            hs_standby.consume(Path("/content/job2"), 1)
            process.communicate.assert_called_once_with(b"/content/job\n", timeout=90)

    def test_runtime_transfer_retries_only_missing_piece(self):
        import hashlib
        from unittest.mock import patch

        import dispatch

        raw = bytes(range(251)) * 31
        uploads = {}
        failed = []

        def send(action, source, target, **kwargs):
            if target.endswith(".1") and not failed:
                failed.append(target)
                raise ConnectionError
            self.assertNotIn(target, uploads)
            uploads[target] = source.read_bytes()

        with (
            TemporaryDirectory() as tmp,
            patch.object(dispatch, "cli", side_effect=send),
            patch("time.sleep"),
        ):
            path = Path(tmp) / "runtime.tar"
            path.write_bytes(raw)
            dispatch.send_runtime(path)
        self.assertEqual(len(failed), 1)
        self.assertEqual(
            uploads.pop("/content/runtime.sha256").decode(),
            hashlib.sha256(raw).hexdigest(),
        )
        self.assertEqual(b"".join(uploads[k] for k in sorted(uploads)), raw)

    def test_patch_window_does_not_close_manual_replacement(self):
        from unittest.mock import patch

        import dispatch

        with TemporaryDirectory() as tmp:
            root = Path(tmp)
            session = root / "session"

            def replace(_):
                dispatch.stop()
                session.write_text("manual")

            with (
                patch.object(dispatch, "ROOT", root),
                patch.object(dispatch, "SESSION", session),
                patch.object(
                    dispatch,
                    "warm",
                    side_effect=lambda: session.write_text("scheduled"),
                ),
                patch.object(dispatch, "cli") as cli,
                patch("time.sleep", side_effect=replace),
                patch("time.time", return_value=10),
                (root / "lock").open("a") as lock,
            ):
                dispatch.window(lock, 100)
                self.assertEqual(session.read_text(), "manual")
                cli.assert_called_once_with("stop", timeout=90)

    def test_expired_window_does_not_keep_gpu(self):
        from unittest.mock import patch

        import dispatch

        with (
            TemporaryDirectory() as tmp,
            patch.object(dispatch, "ROOT", Path(tmp)),
            patch("time.time", return_value=125),
        ):
            marker = Path(tmp) / "window"
            marker.write_text("126 scheduled")
            self.assertTrue(dispatch.in_window())
            marker.write_text("125 scheduled")
            self.assertFalse(dispatch.in_window())

    def test_colab_lost_runtime_and_missing_file_are_distinct(self):
        import subprocess
        from unittest.mock import patch

        import dispatch

        name = "hsrapid123456789abc"

        def error(text):
            return subprocess.CompletedProcess([], 1, stdout=text, stderr="")

        with (
            TemporaryDirectory() as tmp,
            patch.object(dispatch, "SESSION", Path(tmp) / "session"),
            patch("subprocess.run") as run,
        ):
            dispatch.SESSION.write_text(name)
            run.return_value = error(
                f"[colab] Session '{name}' appears to be lost (404/401). Cleaning up."
            )
            with self.assertRaises(dispatch.SessionLost):
                dispatch.cli("exec")
            failure = error(
                "[colab] Upload failed: File or directory not found: /content/file"
            )
            run.side_effect = [failure, error(f"[colab] Session '{name}' not found.")]
            with self.assertRaises(dispatch.SessionLost):
                dispatch.cli("upload")
            run.side_effect = [
                failure,
                subprocess.CompletedProcess([], 0, stdout="IDLE", stderr=""),
            ]
            with self.assertRaisesRegex(RuntimeError, "upload failed"):
                dispatch.cli("upload")
