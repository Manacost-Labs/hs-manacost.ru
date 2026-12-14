import pathlib
import subprocess
import unittest


REPO_ROOT = pathlib.Path(__file__).resolve().parents[1]


class SeoRecovery20261214MigrationTests(unittest.TestCase):
    def test_migration_dry_run_apply_idempotency_and_selective_rollback(self):
        result = subprocess.run(
            ["php", str(REPO_ROOT / "tests" / "fixtures" / "seo-recovery-20261214.php")],
            cwd=REPO_ROOT,
            capture_output=True,
            text=True,
            timeout=15,
            check=False,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")


if __name__ == "__main__":
    unittest.main()
