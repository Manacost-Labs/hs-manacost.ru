"""Regression tests for Manacost-SEO-Fixes.md and Manacost-SEO-Top1.md deliverables."""
from __future__ import annotations

import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class SeoPlans20261214Test(unittest.TestCase):
    def test_php_contracts(self) -> None:
        result = subprocess.run(
            ["php", "tests/fixtures/seo-plans-20261214.php"],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=20,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_virtual_pages_have_their_own_graph_ids(self) -> None:
        result = subprocess.run(
            ["php", "tests/fixtures/seo-virtual-pages.php"], cwd=ROOT, capture_output=True, text=True, timeout=20
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_deck_feed_browser_history(self) -> None:
        js = (ROOT / "wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js").read_text(encoding="utf-8")
        self.assertIn("history.pushState", js)
        self.assertIn("popstate", js)

    @unittest.skipUnless(shutil.which("php-cgi"), "PHP CLI does not expose response headers")
    def test_deck_robots_http_header(self) -> None:
        for deck_id, noindex in [(701, True), (702, False)]:
            with self.subTest(deck_id=deck_id):
                response = subprocess.check_output(
                    [shutil.which("php-cgi")],
                    env={
                        "SCRIPT_FILENAME": str(ROOT / "tests/fixtures/seo-plans-20261214.php"),
                        "REQUEST_METHOD": "GET",
                        "REDIRECT_STATUS": "200",
                        "DECK_HEADER_FIXTURE": str(deck_id),
                    },
                    text=True,
                    timeout=20,
                )
                headers, body = response.split("\n\n", 1)
                self.assertEqual(body.strip(), "PASS")
                self.assertEqual("X-Robots-Tag: noindex, follow" in headers.splitlines(), noindex)

    def test_arena_feed_crawlable_pagination_and_js(self) -> None:
        php = (ROOT / "wordpress/plugins/manacost-arena-feed/manacost-arena-feed.php").read_text(encoding="utf-8")
        js = (ROOT / "wordpress/plugins/manacost-arena-feed/assets/arena-feed.js").read_text(encoding="utf-8")
        self.assertIn("build_page_href", php)
        self.assertIn("arena_page", php)
        self.assertIn("resolve_pagination_seo", php)
        self.assertIn("history.pushState", js)
        self.assertIn("popstate", js)
        check = subprocess.run(["node", "--check", str(ROOT / "wordpress/plugins/manacost-arena-feed/assets/arena-feed.js")], capture_output=True, text=True)
        self.assertEqual(check.returncode, 0, check.stderr)
        check2 = subprocess.run(["node", "--check", str(ROOT / "wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js")], capture_output=True, text=True)
        self.assertEqual(check2.returncode, 0, check2.stderr)


if __name__ == "__main__":
    unittest.main()
