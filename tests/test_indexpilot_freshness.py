"""Run the editorial queue against a local WordPress boundary."""
from pathlib import Path
import subprocess
import unittest


class IndexPilotFreshnessTest(unittest.TestCase):
    def test_patch_queue(self):
        result = subprocess.run(
            ["php", "tests/fixtures/indexpilot-freshness.php"],
            cwd=Path(__file__).resolve().parents[1], text=True,
            capture_output=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertEqual(result.stderr, "")
