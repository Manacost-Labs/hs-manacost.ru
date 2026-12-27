"""Offline behavior of the public leaderboard."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class LeaderboardsTest(unittest.TestCase):
    def test_public_page(self):
        result = subprocess.run(["php", "tests/leaderboards/verify.php"], cwd=ROOT,
                                capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, "")
        self.assertEqual(result.stdout.strip(), "PASS")
