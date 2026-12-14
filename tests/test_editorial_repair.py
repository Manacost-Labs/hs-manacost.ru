"""Run the editorial migration against an in-memory WordPress fixture."""
from pathlib import Path
import subprocess
import tempfile
import unittest


class EditorialRepairTest(unittest.TestCase):
    def test_scoped_repair_and_recovery(self):
        with tempfile.TemporaryDirectory() as directory:
            result = subprocess.run(
                ["php", "tests/fixtures/editorial-repair.php", directory],
                cwd=Path(__file__).resolve().parents[1], capture_output=True,
                text=True, timeout=15,
            )
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertEqual(result.stdout.strip(), "PASS")


if __name__ == "__main__":
    unittest.main()
