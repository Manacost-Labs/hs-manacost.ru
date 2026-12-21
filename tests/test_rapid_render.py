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

        import dispatch

        with TemporaryDirectory() as root:
            data = b"transport"
            target = Path(root) / "out.zip"
            attempts = iter([b"partial", data])
            dispatch.receive(
                target,
                hashlib.sha256(data).hexdigest(),
                lambda p: p.write_bytes(next(attempts)),
            )
            self.assertEqual(target.read_bytes(), data)
            with self.assertRaises(RuntimeError):
                dispatch.receive(target, "0" * 64, lambda p: p.write_bytes(data))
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
                patch(
                    "subprocess.run",
                    return_value=CompletedProcess([], 1, "", "503 Service Unavailable"),
                ),
            ):
                dispatch.receive(target, hashlib.sha256(b"ok").hexdigest(), download)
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

            with patch("subprocess.run", side_effect=run):
                release.transfer(release.REMOTE, target, listing)
