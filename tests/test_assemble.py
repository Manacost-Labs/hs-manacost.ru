"""Public card assembly flow through the real PHP plugin, offline."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class AssembleTest(unittest.TestCase):
    def test_import_and_selection(self):
        result = subprocess.run(["php", "tests/assemble/check.php"], cwd=ROOT, timeout=15, capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertEqual(result.stderr, "")

    def test_navigation(self):
        html = subprocess.check_output(["php", "tests/fixtures/site_header.php", "--render", "/"], cwd=ROOT, text=True)
        self.assertGreaterEqual(html.count('href="https://fixture.invalid/standard/assemble/"'), 2)
