"""Filesystem cutover tests use only disposable artificial core trees."""
import os
from pathlib import Path
import sys
import tarfile
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "ops/ci"))
import wp_core_files as core


class CoreFilesTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.old = self.package("old")
        self.new = self.package("new")
        self.site = self.package("site", "old")
        self.uid, self.gid = os.getuid(), os.getgid()
        self.fd = os.open(self.site, core.NOFOLLOW_DIR)
        self.addCleanup(os.close, self.fd)
        self.work = self.root / "private-work"
        (self.site / "wp-content").mkdir()
        (self.site / "wp-content/test").write_bytes(b"untouched media")
        (self.site / "wp-config.php").write_bytes(b"untouched configuration")

    def package(self, name, content=None):
        root = self.root / name
        root.mkdir()
        for item in core.TOP:
            p = root / item
            if item in core.TREES:
                p.mkdir()
                p.chmod(0o755)
                p = p / "test.php"
            p.write_text(content or name)
            p.chmod(0o644)
        return root

    def owner(self, _):
        return self.uid, self.gid

    def test_exact_files_and_metadata_preserved_after_install_and_rollback(self):
        old_inode = (self.site / 'wp-admin').stat().st_ino
        core.verify(self.fd, self.old, self.owner)
        core.stage_files(self.work, self.new, self.owner)
        core.install(self.fd, self.work)
        core.verify(self.fd, self.new, self.owner)
        core.verify(self.work / 'before', self.old, self.owner, require_exact_root=True)
        core.restore(self.fd, self.work)
        core.restore(self.fd, self.work)
        core.verify(self.fd, self.old, self.owner)
        self.assertEqual((self.site / 'wp-admin').stat().st_ino, old_inode)
        self.assertEqual((self.site / "wp-content/test").read_bytes(), b"untouched media")
        self.assertEqual((self.site / "wp-config.php").read_bytes(), b"untouched configuration")

    def test_restart_after_single_completed_rename(self):
        core.stage_files(self.work, self.new, self.owner)
        name = core.TOP[0]
        os.rename(name, self.work / 'before' / name, src_dir_fd=self.fd)
        core.restore(self.fd, self.work)
        core.verify(self.fd, self.old, self.owner)

    def test_rejects_unmanaged_core_tree_and_links(self):
        rogue = self.site / 'wp-admin/untracked.php'
        rogue.write_bytes(b"unexpected")
        with self.assertRaises(ValueError):
            core.verify(self.fd, self.old, self.owner)
        rogue.unlink()
        x = self.site / 'wp-includes/test.php'
        x.unlink()
        x.symlink_to(self.old / 'wp-includes/test.php')
        with self.assertRaises(OSError):
            core.verify(self.fd, self.old, self.owner)

    def test_modified_bytes_rejected_even_with_matching_metadata(self):
        (self.site / 'wp-admin/test.php').write_bytes(b'bad')
        with self.assertRaisesRegex(ValueError, "checksum"):
            core.verify(self.fd, self.old, self.owner)

    def test_package_never_extracts_links_or_unexpected_root_paths(self):
        for member in ("wordpress/../outside", "wordpress/wp-config.php", "wordpress/wp-admin/link"):
            with self.subTest(member=member):
                archive = self.root / "download.tar.gz"
                with tarfile.open(archive, "w:gz") as tar:
                    m = tarfile.TarInfo(member)
                    m.type = tarfile.SYMTYPE
                    m.linkname = "/etc/passwd"
                    tar.addfile(m)
                with self.assertRaises(ValueError):
                    core.unpack(archive, self.site)
        self.assertEqual((self.site / "wp-config.php").read_bytes(), b"untouched configuration")
