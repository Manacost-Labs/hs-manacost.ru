"""Offline behavior of the trailer of the site's new features."""
import re
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / "wordpress/mu-plugins/hs-site-trailer"


class SiteTrailerTest(unittest.TestCase):
    def test_server_side(self):
        result = subprocess.run(["php", "tests/site-trailer/verify.php"], cwd=ROOT,
                                capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, "")
        self.assertEqual(result.stdout.strip(), "PASS")

    @unittest.skipUnless(shutil.which("node"), "node is not installed")
    def test_scripts_parse(self):
        for name in ("state.js", "trailer.js"):
            result = subprocess.run(["node", "--check", str(MODULE / name)], capture_output=True, text=True, timeout=15)
            self.assertEqual(result.returncode, 0, result.stderr)

    def test_first_paint_stays_light(self):
        # Printed in every page before the header.
        self.assertLess(sum((MODULE / name).stat().st_size for name in ("state.js", "strip.css")), 4_000)
        for picture in (MODULE / "img").iterdir():
            self.assertLess(picture.stat().st_size, 40_000, picture.name)

    def test_styles_use_existing_pictures(self):
        for name in re.findall(r'url\("(img/[^"]+)"\)', (MODULE / "trailer.css").read_text()):
            self.assertTrue((MODULE / name).is_file(), name)
