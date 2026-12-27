"""Offline behavior of the public cosmetics catalogue."""
import subprocess
import unittest
from pathlib import Path


class CosmeticsTest(unittest.TestCase):
    def test_gallery(self):
        result = subprocess.run(["php", "tests/cosmetics/verify.php"],
                                cwd=Path(__file__).resolve().parents[1],
                                capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, "")
        self.assertEqual(result.stdout.strip(), "PASS")
