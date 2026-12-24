"""Run the approved search link fixes against an in-memory WordPress."""
from pathlib import Path
import subprocess
import tempfile
import unittest


class SearchLinks20261225Test(unittest.TestCase):
    def test_preview_apply_and_rollback(self):
        with tempfile.TemporaryDirectory() as directory:
            result = subprocess.run(
                ["php", "tests/fixtures/search-links-20261225.php", directory],
                cwd=Path(__file__).resolve().parents[1], capture_output=True,
                text=True, timeout=15,
            )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")


if __name__ == "__main__":
    unittest.main()
