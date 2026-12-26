"""Regression tests for Manacost-SEO-Fixes.md and Manacost-SEO-Top1.md deliverables."""
from __future__ import annotations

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

    def test_deck_manager_pagination_brawl_and_archetype_contracts(self) -> None:
        php = (ROOT / "wordpress/plugins/wp-manacost-decks_old/hs-deck-manager/hs-decks-manager.php").read_text(encoding="utf-8")
        js = (ROOT / "wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js").read_text(encoding="utf-8")
        # Crawlable <a href> pagination with hs_page and plain-click JS progressive enhancement.
        self.assertIn("build_feed_page_href", php)
        self.assertIn("<a class=\"hs-page-btn", php)
        self.assertIn("history.pushState", js)
        self.assertIn("popstate", js)
        # Brawl mode precedence over Standard deckstring format byte.
        self.assertIn("in_array((string) $term->slug, array('tavern', 'arena'), true)", php)
        # "Все колоды архетипа" goes to the local archetype page and can never be an outside link.
        self.assertIn("$this->get_archetype_mode_url($archetype_url, $mode_slug)", php)
        self.assertNotIn("all_external", php)
        self.assertNotIn("Статистика на HearthPulse", php)
        # Deterministic deck indexing policy synced across HTML robots and X-Robots-Tag.
        self.assertIn("function is_deck_indexable(", php)
        self.assertIn("X-Robots-Tag: noindex, follow", php)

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
