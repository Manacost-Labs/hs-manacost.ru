from __future__ import annotations

import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
FIXTURE = ROOT / "tests/fixtures/admin-newspaper-filesystem.php"
PLUGIN = ROOT / "wordpress/mu-plugins/hs-admin-newspaper-filesystem.php"


class AdminNewspaperFilesystemTest(unittest.TestCase):
    def test_only_newspaper_admin_bootstrap_uses_local_filesystem(self) -> None:
        for scenario in (
            "ftp-fallback",
            "socket-fallback",
            "frontend",
            "other-theme",
            "before-theme-load",
            "after-theme-load",
            "no-tagdiv",
            "explicit-config",
            "explicit-credentials",
            "other-context",
            "ssh",
            "direct",
            "unavailable",
        ):
            with self.subTest(scenario=scenario):
                result = subprocess.run(
                    [shutil.which("php") or "/usr/bin/php", str(FIXTURE), str(PLUGIN), scenario],
                    capture_output=True,
                    text=True,
                    timeout=10,
                    check=False,
                )
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(result.stdout.strip(), "PASS")
