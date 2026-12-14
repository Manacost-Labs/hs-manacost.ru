"""Public matrix contract and offline behaviour."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / "wordpress/mu-plugins/hs-matchups"


class MatchupsTest(unittest.TestCase):
    def test_behaviour(self):
        result = subprocess.run(["php", "tests/fixtures/matchups.php"], cwd=ROOT,
                                capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, "")
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_offline_render(self):
        for file in MODULE.glob("*.php"):
            source = file.read_text()
            self.assertNotIn("wp_remote_", source)
            self.assertNotIn("hs_archetypes_m_", source)
            if file.name != "sync.php":
                self.assertNotIn("Manacost_Koloda_API", source)
        script = MODULE / "matchups.js"
        subprocess.run(["node", "--check", script], check=True)
        for word in ("innerHTML", "fetch(", "offsetWidth", "getBoundingClientRect"):
            self.assertNotIn(word, script.read_text())

    def test_menu(self):
        menu = (MODULE.parent / "hs-manacost-site-header/tree.php").read_text()
        self.assertIn("HS_Matchups_Page::disabled()", menu)
        self.assertIn("'/matchups/'", menu)
