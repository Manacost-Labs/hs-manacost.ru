"""Run the real analytics tab against isolated WordPress boundaries."""
from pathlib import Path
import subprocess
import unittest


class AnalyticsTest(unittest.TestCase):
    def test_import_report_and_erase(self):
        result = subprocess.run(
            ["php", "tests/fixtures/indexpilot-analytics.php"],
            cwd=Path(__file__).resolve().parents[1], text=True, capture_output=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr, "")
        self.assertEqual(result.stdout.strip(), "PASS")
