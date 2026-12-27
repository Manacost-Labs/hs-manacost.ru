"""Offline behavior of the streamers catalogue, profiles and cron."""
from pathlib import Path
import subprocess
import unittest


class StreamersTest(unittest.TestCase):
    def test_virtual_pages_and_snapshots(self):
        result = subprocess.run(
            ["php", "tests/streamers/verify.php"], cwd=Path(__file__).resolve().parents[1],
            text=True, capture_output=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, "")
        self.assertEqual(result.stdout.strip(), "PASS")
