from __future__ import annotations

import hashlib
import json
import os
import runpy
import subprocess
import tempfile
import time
import unittest
from pathlib import Path


CLEANUP = Path(__file__).resolve().parents[1] / "ops/s3-offload/verified_cleanup.py"


class VerifiedCleanupTest(unittest.TestCase):
    def test_only_the_manifested_cover_pair_is_retained_locally(self):
        eligible_files = runpy.run_path(str(CLEANUP))["eligible_files"]
        name = "reno-chernoknizhnik-696x353.manacost-mobile-v1.png"
        keep = {f"2026/12/{name}", f"2026/12/{name}.webp"}
        eligible = {"2026/12/reno-chernoknizhnik-696x353.png", f"2026/11/{name}"}
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            aged = time.time() - 9 * 86400
            for relative in keep | eligible:
                file = root / relative
                file.parent.mkdir(parents=True, exist_ok=True)
                file.write_bytes(b"fixture")
                os.utime(file, (aged, aged))
            candidates = {file.relative_to(root).as_posix() for _, file in eligible_files(root, 7 * 86400)}
            self.assertEqual(candidates, eligible)

    def test_deletion_requires_both_readable_matching_copies(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / "uploads"
            image = source / "2026/09/image.png"
            image.parent.mkdir(parents=True)
            image.write_bytes(b"source image")
            aged = time.time() - 9 * 86400
            os.utime(image, (aged, aged))

            primary = root / "primary"
            backup = root / "backup"
            for remote, content in ((primary, b"source image"), (backup, b"wrong image")):
                target = remote / "2026/09/image.png"
                target.parent.mkdir(parents=True)
                target.write_bytes(content)

            rclone = root / "rclone"
            rclone.write_text(
                "#!/usr/bin/env python3\n"
                "import shutil, sys\n"
                "command, source = sys.argv[1:3]\n"
                # Require exact-object downloads instead of the slow cat path.
                "if command == 'copyto':\n"
                "    shutil.copyfile(source, sys.argv[3])\n"
                "else:\n"
                "    sys.exit(2)\n"
            )
            rclone.chmod(0o755)
            environment = os.environ.copy()
            environment.update(
                HS_S3_DELETE_LOCAL="1",
                HS_S3_RCLONE_BIN=str(rclone),
                HS_S3_UPLOADS_DIR=str(source),
                HS_S3_WEBPC_DIR=str(root / "empty-webpc"),
                HS_S3_REMOTE_UPLOADS=str(primary),
                HS_S3_BACKUP_UPLOADS=str(backup),
                # Nothing is remembered here, so every run repeats the full check.
                HS_S3_HELD_STATE=str(root / "missing/held.json"),
                HS_S3_IMAGE_STORE=str(root / "store"),
            )

            def run_cleanup():
                return subprocess.run(
                    ["python3", str(CLEANUP)], env=environment, capture_output=True, text=True, timeout=20
                )

            result = run_cleanup()
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertTrue(image.exists(), "a mismatching backup must retain the local source")

            (backup / "2026/09/image.png").write_bytes(b"source image")
            (primary / "2026/09/image.png").write_bytes(b"wrong image")
            result = run_cleanup()
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertTrue(image.exists(), "a mismatching primary must retain the local source")

            (primary / "2026/09/image.png").unlink()
            result = run_cleanup()
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertTrue(image.exists(), "an unreadable primary must retain the local source")

            (primary / "2026/09/image.png").write_bytes(b"source image")
            environment["HS_S3_DELETE_LOCAL"] = "0"
            result = run_cleanup()
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertTrue(image.exists(), "the cleanup switch must default to retaining files")

            environment["HS_S3_DELETE_LOCAL"] = "1"
            result = run_cleanup()
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertFalse(image.exists(), "a byte-exact primary and restored backup permit release")


class CleanupQueueTest(unittest.TestCase):
    """The queue must reach releasable files behind copies that are held for good."""

    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.source = self.root / "uploads"
        self.state = self.root / "state/held.json"
        self.state.parent.mkdir()
        self.calls = self.root / "calls"
        rclone = self.root / "rclone"
        rclone.write_text(
            "#!/usr/bin/env python3\n"
            "import shutil, sys\n"
            f"open({str(self.calls)!r}, 'a').write(sys.argv[2] + '\\n')\n"
            "shutil.copyfile(sys.argv[2], sys.argv[3])\n"
        )
        rclone.chmod(0o755)
        self.environment = os.environ | {
            "HS_S3_DELETE_LOCAL": "1",
            "HS_S3_RCLONE_BIN": str(rclone),
            "HS_S3_UPLOADS_DIR": str(self.source),
            "HS_S3_WEBPC_DIR": str(self.root / "uploads-webpc"),
            "HS_S3_REMOTE_UPLOADS": str(self.root / "primary"),
            "HS_S3_BACKUP_UPLOADS": str(self.root / "backup"),
            "HS_S3_REMOTE_WEBPC": str(self.root / "primary-webpc"),
            "HS_S3_BACKUP_WEBPC": str(self.root / "backup-webpc"),
            "HS_S3_HELD_STATE": str(self.state),
            "HS_S3_IMAGE_STORE": str(self.root / "store"),
            "HS_S3_CLEANUP_LIMIT": "1",
        }

    def add(self, relative, *, age_days, primary=b"image", source="uploads", suffix=""):
        """Create an aged local file with a matching backup and the given primary copy."""
        for name, content in ((source, b"image"), (f"primary{suffix}", primary), (f"backup{suffix}", b"image")):
            if content is None:
                continue
            file = self.root / name / relative
            file.parent.mkdir(parents=True, exist_ok=True)
            file.write_bytes(content)
        local = self.root / source / relative
        aged = time.time() - age_days * 86400
        os.utime(local, (aged, aged))
        return local

    def clean(self):
        self.calls.unlink(missing_ok=True)
        result = subprocess.run(
            ["python3", str(CLEANUP)], env=self.environment, capture_output=True, text=True, timeout=20
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        return self.calls.read_text().splitlines() if self.calls.exists() else []

    def store_copy(self, address):
        name = hashlib.md5(f"v1:{address}".encode()).hexdigest()
        copy = self.root / "store" / name[31] / name[29:31] / name
        copy.parent.mkdir(parents=True, exist_ok=True)
        copy.write_bytes(b"an older image or its absence")
        return copy

    def test_a_released_file_takes_its_stored_copy_along(self):
        self.environment["HS_S3_CLEANUP_LIMIT"] = "10"
        released = [self.store_copy("/wp-content/uploads/2025/05/имя 1.png.avif"),
                    self.store_copy("/wp-content/uploads-webpc/2025/05/a.webp")]
        self.add("2025/05/имя 1.png.avif", age_days=30)
        self.add("2025/05/a.webp", age_days=30, source="uploads-webpc", suffix="-webpc")
        kept = [self.store_copy("/wp-content/uploads/2025/05/other.png")]
        self.add("2025/05/held.png", age_days=30, primary=b"other")
        kept.append(self.store_copy("/wp-content/uploads/2025/05/held.png"))
        self.clean()
        self.assertEqual([copy.exists() for copy in released + kept], [False, False, True, True])

    def test_a_file_stays_local_while_its_stored_copy_cannot_be_removed(self):
        local = self.add("2025/05/a.png", age_days=30)
        copy = self.store_copy("/wp-content/uploads/2025/05/a.png")
        copy.unlink()
        copy.mkdir()
        self.clean()
        self.assertTrue(local.exists())

    def test_a_held_mismatch_does_not_block_younger_files(self):
        held = self.add("2025/05/old.png.webp", age_days=60, primary=b"other")
        releasable = self.add("2025/06/new.png", age_days=30)
        self.clean()
        self.clean()
        self.assertTrue(held.exists(), "a differing public copy keeps its local version")
        self.assertFalse(releasable.exists(), "the next run must move past the held file")
        self.assertEqual(self.clean(), [], "an unchanged held file is not downloaded on every run")

    def test_a_held_file_is_checked_again_after_it_changes(self):
        held = self.add("2025/05/old.png.webp", age_days=60, primary=b"other")
        self.clean()
        self.add("2025/05/old.png.webp", age_days=50)
        self.clean()
        self.assertFalse(held.exists())

    def test_a_held_file_is_checked_again_after_the_recheck_period(self):
        held = self.add("2025/05/old.png.webp", age_days=60, primary=b"other")
        self.clean()
        (self.root / "primary/2025/05/old.png.webp").write_bytes(b"image")
        self.clean()
        self.assertTrue(held.exists())
        entries = json.loads(self.state.read_text())
        for entry in entries.values():
            entry[2] -= 31 * 86400
        self.state.write_text(json.dumps(entries))
        self.clean()
        self.assertFalse(held.exists())

    def test_an_unreadable_copy_is_retried_the_next_day(self):
        local = self.add("2025/05/old.png", age_days=60, primary=None)
        self.clean()
        self.assertEqual(self.clean(), [], "an unreadable copy waits instead of blocking the queue")
        (self.root / "primary/2025/05/old.png").parent.mkdir(parents=True, exist_ok=True)
        (self.root / "primary/2025/05/old.png").write_bytes(b"image")
        entries = json.loads(self.state.read_text())
        for entry in entries.values():
            entry[2] -= 25 * 3600
        self.state.write_text(json.dumps(entries))
        self.clean()
        self.assertFalse(local.exists())

    def test_repeated_checks_wait_behind_files_not_seen_before(self):
        for name in ("a", "b"):
            self.add(f"2025/05/{name}.png.webp", age_days=60, primary=b"other")
            self.clean()
        entries = json.loads(self.state.read_text())
        self.assertEqual(len(entries), 2)
        for entry in entries.values():
            entry[2] -= 31 * 86400
        self.state.write_text(json.dumps(entries))
        self.assertEqual(len(self.clean()), 1, "one of the two repeated checks fits the limit")
        younger = self.add("2025/06/new.png", age_days=30)
        self.clean()
        self.assertFalse(younger.exists(), "the other repeated check still waits its turn")

    def test_damaged_or_unwritable_state_never_releases_an_unverified_file(self):
        held = self.add("2025/05/old.png.webp", age_days=60, primary=b"other")
        key = json.dumps(str(held))
        entries = ('"x"', '[1, 2, 3, ["differs"]]', f'[1, 2, 1{"0" * 400}, "differs"]')
        for damaged in ("{", "[]", "[" * 100000, *(f"{{{key}: {entry}}}" for entry in entries)):
            self.state.write_text(damaged)
            self.assertNotEqual(self.clean(), [], "a damaged list repeats the check")
            self.assertTrue(held.exists())
            self.assertEqual(len(json.loads(self.state.read_text())), 1, "a damaged list is replaced")
        self.environment["HS_S3_HELD_STATE"] = str(self.root / "missing/held.json")
        self.clean()
        self.assertTrue(held.exists())

    def test_state_forgets_files_that_are_gone(self):
        held = self.add("2025/05/old.png.webp", age_days=60, primary=b"other")
        self.clean()
        self.assertEqual(len(json.loads(self.state.read_text())), 1)
        held.unlink()
        self.clean()
        self.assertEqual(json.loads(self.state.read_text()), {})

    def test_art_that_plugins_look_up_on_disk_stays_local(self):
        art = self.add("hs-card-library/a/bc/abc.webp", age_days=60)
        loose = self.add("loose.png", age_days=60)
        library = self.add("2025/05/post.webp", age_days=30)
        legacy = self.add("uploads/2025/05/post.png.webp", age_days=20, source="uploads-webpc", suffix="-webpc")
        for _ in range(3):
            self.clean()
        self.assertTrue(art.exists(), "the card library links only pictures present on disk")
        self.assertTrue(loose.exists(), "WordPress never puts library files in the uploads root")
        self.assertFalse(library.exists())
        self.assertFalse(legacy.exists(), "legacy uploads-webpc files keep their own layout")


if __name__ == "__main__":
    unittest.main()
