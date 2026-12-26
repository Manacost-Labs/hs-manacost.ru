"""Regression tests ensuring legacy meta-scatter and archetypes-index shortcodes stay removed."""

from __future__ import annotations

import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
GRAPHS_PLUGIN = ROOT / "wordpress/plugins/hs-parses-graphs-wp"
DECKS_PLUGIN = ROOT / "wordpress/plugins/wp-manacost-decks_old"


class LegacyShortcodesRemovedTests(unittest.TestCase):
    def test_hs_meta_scatter_and_tools_docs_are_removed_while_vs_radar_remains(self) -> None:
        self.assertFalse((GRAPHS_PLUGIN / "assets/js/meta-scatter.js").exists())

        php = (GRAPHS_PLUGIN / "hs-parses-graphs-wp.php").read_text(encoding="utf-8")
        for forbidden in (
            "hs_meta_scatter_chart",
            "hs_meta_scatter_standard",
            "hs_meta_scatter_wild",
            "hs-parses-meta-scatter",
            "meta-scatter.js",
            "hs_parses_render_meta_scatter",
            "hs-parses-graphs-documentation",
            "add_management_page",
            "hs_parses_graphs_register_tools_page",
            "hs_parses_graphs_render_tools_page",
        ):
            self.assertNotIn(forbidden, php, f"Unexpected legacy reference in hs-parses-graphs-wp.php: {forbidden}")

        for required in (
            "add_shortcode( 'hs_vs_radar_chart', 'hs_parses_render_vs_radar' );",
            "add_shortcode( 'hs_vs_radar_index', 'hs_parses_render_vs_radar_index' );",
            "'hs-parses-vs-radar'",
            "'hs-parses-graphs/v1'",
        ):
            self.assertIn(required, php, f"VS Radar functionality missing: {required}")

        css = (GRAPHS_PLUGIN / "assets/css/graphs.css").read_text(encoding="utf-8")
        self.assertNotIn(".hs-meta-scatter-", css)
        self.assertIn(".hs-vs-radar-wrapper", css)
        self.assertIn(".hs-vs-index", css)

    def test_hs_deck_archetypes_is_removed_while_other_deck_shortcodes_remain(self) -> None:
        folders = (DECKS_PLUGIN / "hs-deck-manager", DECKS_PLUGIN / "components")
        php = "\n".join(source.read_text(encoding="utf-8") for folder in folders for source in folder.rglob("*.php"))
        for forbidden in (
            "add_shortcode('hs_deck_archetypes'",
            "wp_ajax_hs_deck_archetypes_page",
            "wp_ajax_nopriv_hs_deck_archetypes_page",
            "function archetypes_shortcode(",
            "function handle_archetypes_index_ajax(",
            "'archetypesAction'",
            "hs_deck_archetypes_index_cache_ttl",
            "hs-archetypes-index",
        ):
            self.assertNotIn(forbidden, php, f"Unexpected legacy reference in hs-deck-manager: {forbidden}")

        for required in (
            "add_shortcode('hs_decks', array($this, 'decks_shortcode'));",
            "add_shortcode('hs_deck', array($this, 'single_deck_shortcode'));",
            "add_shortcode('tape-deck', array($this, 'single_deck_shortcode'));",
            "add_shortcode('hs_deck_group', array($this, 'deck_group_shortcode'));",
            "add_shortcode('hs_decks_random', array($this, 'decks_random_shortcode'));",
            "add_shortcode('hs_deck_archetype', array($this, 'archetype_shortcode'));",
        ):
            self.assertIn(required, php, f"Deck shortcode missing: {required}")

        js = (DECKS_PLUGIN / "assets/js/hs-decks-front.js").read_text(encoding="utf-8")
        for forbidden in (
            "hs_deck_archetypes_page",
            "archetypesAction",
            ".hs-archetypes-search",
            ".hs-archetypes-toolbar",
            "data-hs-archetypes",
            ".hs-archetype-pagination",
            ".hs-archetype-row-card-art",
        ):
            self.assertNotIn(forbidden, js, f"Unexpected legacy reference in hs-decks-front.js: {forbidden}")

        css = (DECKS_PLUGIN / "assets/css/hs-decks-front.css").read_text(encoding="utf-8")
        for forbidden in (
            ".hs-archetypes-index",
            ".hs-archetypes-toolbar",
            ".hs-archetype-pagination",
            ".hs-archetype-row-card",
            ".hs-archetype-rows",
        ):
            self.assertNotIn(forbidden, css, f"Unexpected legacy selector in hs-decks-front.css: {forbidden}")
        self.assertIn(".hs-archetype-page", css)
        self.assertIn(".hs-archetype-row__mode", css)

    def test_shortcode_gallery_catalog_omits_removed_tags(self) -> None:
        catalog = (ROOT / "wordpress/plugins/manacost-shortcodes/gallery/catalog.json").read_text(encoding="utf-8")
        for removed in ("hs_deck_archetypes", "hs_meta_scatter_chart", "hs_meta_scatter_standard", "hs_meta_scatter_wild"):
            self.assertNotIn(f'"{removed}"', catalog)
        self.assertIn('"hs_vs_radar_chart"', catalog)
        self.assertIn('"hs_vs_radar_index"', catalog)


if __name__ == "__main__":
    unittest.main()
