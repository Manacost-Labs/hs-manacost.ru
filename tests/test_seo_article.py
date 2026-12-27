import subprocess
import unittest
from pathlib import Path


class ArticleSeoTests(unittest.TestCase):
    def test_paid_access_and_gmt_dates(self):
        fixture = Path(__file__).parent / "fixtures" / "seo-article.php"
        result = subprocess.run(["php", str(fixture)], capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_news_sitemap_excludes_paywalled_and_vip_posts(self):
        fixture = Path(__file__).parent / "fixtures" / "indexpilot-news-sitemap.php"
        result = subprocess.run(["php", str(fixture)], capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
