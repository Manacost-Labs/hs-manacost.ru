import subprocess
import unittest
from pathlib import Path


class VipSitemapTests(unittest.TestCase):
    def test_batch_is_pinned_and_reversible(self):
        fixture = Path(__file__).parent / "fixtures" / "vip-sitemap.php"
        result = subprocess.run(["php", str(fixture)], capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
