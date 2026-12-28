"""Offline behavior of the new home page and of the switch between home pages."""
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / "wordpress/mu-plugins/hs-new-home"


class NewHomeTest(unittest.TestCase):
    def test_page_and_switch(self):
        result = subprocess.run(["php", "tests/new-home/verify.php"], cwd=ROOT,
                                capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, "")
        self.assertEqual(result.stdout.strip(), "PASS")

    @unittest.skipUnless(shutil.which("node"), "node is not installed")
    def test_scripts_parse(self):
        for name in ("home.js", "switch.js"):
            result = subprocess.run(["node", "--check", str(MODULE / name)], capture_output=True, text=True, timeout=15)
            self.assertEqual(result.returncode, 0, result.stderr)

    def test_pictures_stay_light(self):
        for picture in (MODULE / "img").iterdir():
            self.assertEqual(picture.suffix, ".webp")
            self.assertLess(picture.stat().st_size, 130_000, picture.name)
