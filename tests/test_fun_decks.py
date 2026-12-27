import subprocess
import unittest
from pathlib import Path


class FunDecksTest(unittest.TestCase):
    def test_import_and_filters(self):
        result = subprocess.run(["php", "tests/fun-decks/verify.php"], cwd=Path(__file__).resolve().parents[1],
                                capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("PASS", result.stdout)
