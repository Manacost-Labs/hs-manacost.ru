import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class FunDecksTest(unittest.TestCase):
    def test_import_and_filters(self):
        result = subprocess.run(
            ["php", "tests/fun-decks/verify.php"],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("PASS", result.stdout)

    def test_page_script_syntax(self):
        result = subprocess.run(
            ["node", "--check", "wordpress/mu-plugins/hs-fun-decks/page.js"],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=10,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
