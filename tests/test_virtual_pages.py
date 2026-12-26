"""Coexistence of the virtual page callbacks on one WordPress request."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class VirtualPagesTest(unittest.TestCase):
    def test_only_the_requested_tool_takes_over_the_main_query(self):
        result = subprocess.run(
            ["php", "tests/fixtures/virtual-pages.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertEqual(result.stderr, "")
