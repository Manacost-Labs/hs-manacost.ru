"""Deck feed «Список»: portrait CSS must survive the article tooltip stylesheet.

The feed enqueues hs-tooltip.css, which forces `.hs-card-tooltip` inline for
card names in article text. List-view portraits carry that class, so their own
rules must keep them blocks with a fixed size; otherwise each list item
collapses to zero width and only the ×2/★ badges stay visible.
"""
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DECKS_CSS = ROOT / "wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css"
TOOLTIP_CSS = ROOT / "wordpress/plugins/hs-tooltip/assets/hs-tooltip.css"


def rules(css: str):
    """Top-level and @media rule bodies by exact selector."""
    css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
    found = {}
    for selector, body in re.findall(r"([^{}@]+)\{([^{}]*)\}", css):
        for part in selector.split(","):
            found.setdefault(" ".join(part.split()), []).append(body)
    return found


def declarations(bodies):
    merged = {}
    for body in bodies:
        for name, value in re.findall(r"([\w-]+)\s*:\s*([^;]+)", body):
            merged[name.strip()] = value.strip()
    return merged


class DeckListViewCssTest(unittest.TestCase):
    def setUp(self):
        self.decks = rules(DECKS_CSS.read_text(encoding="utf-8"))
        self.tooltip = rules(TOOLTIP_CSS.read_text(encoding="utf-8"))

    def test_tooltip_stylesheet_still_forces_inline(self):
        # The precondition this guard exists for; if it changes, revisit the override.
        tooltip = declarations(self.tooltip[".hs-card-tooltip"])
        self.assertEqual(tooltip["display"], "inline !important")

    def test_portrait_stays_a_block_with_fixed_size(self):
        override = declarations(self.decks[".deck-card .deck-list-card-face.hs-card-tooltip"])
        self.assertEqual(override["display"], "block !important")

        face = declarations(self.decks[".deck-card .deck-list-card-face"])
        art = declarations(self.decks[".deck-card .deck-list-card-art"])
        for box in (face, art):
            for side in ("width", "height"):
                self.assertNotIn("%", box[side], f"{side} must not depend on the inline parent")
        sizes = [declarations([body]).get("--deck-list-size") for body in self.decks[".deck-card .deck-list-cards"]]
        self.assertEqual([size for size in sizes if size], ["40px", "36px"], "the page, then the phone")
        self.assertEqual(face["height"], "var(--deck-list-size)")
        sideboard = declarations(self.decks[".deck-card .deck-list-sideboard .deck-list-card-face"])
        self.assertEqual(sideboard["--deck-list-size"], "30px")

    def test_feed_promo_keeps_card_size_in_list_view(self):
        # The list view is one full-width column; the portrait promo must not fill it.
        promo = declarations(self.decks[".hs-decks-container-server.hs-view-list .hs-decks-ad-card"])
        self.assertEqual(promo["width"], "min(100%, 360px)")
        self.assertEqual(promo["justify-self"], "center")

    def test_feed_cards_have_no_decorative_top_stripe(self):
        stripe = declarations(self.decks.get(".deck-card:not(.deck-shortcode):not(.hs-decks-ad-card)::before", []))
        self.assertNotIn("border-left", stripe)

    def test_deck_switch_wraps_in_narrow_containers(self):
        css = DECKS_CSS.read_text(encoding="utf-8")
        group = r":is\(\.hs-decks-view-switch, \.hs-view-toggle\)"
        self.assertRegex(css, group + r"\s*\{[^{}]*flex-wrap: wrap;[^{}]*max-width: 100%")
        self.assertRegex(css, r"@media \(max-width: 480px\), \(pointer: coarse\)\s*\{\s*"
                         + group + r" \.hs-view-btn\s*\{[^{}]*min-height: 44px")
        self.assertRegex(css, r"@media \(prefers-reduced-motion: reduce\)\s*\{\s*"
                         + group + r" \.hs-view-btn\s*\{[^{}]*transition: none")

    def test_feed_leaves_card_height_to_the_common_tile(self):
        for selector in self.decks:
            if ".hs-alg-tile" in selector:
                self.assertFalse({"height", "min-height", "max-height"} & declarations(self.decks[selector]).keys(), selector)

    def test_tooltip_does_not_collapse_tile_rows(self):
        row = declarations(self.decks[".deck-image--cards .hs-arch-tiles > li.hs-card-tooltip"])
        self.assertEqual(row["display"], "block !important")
        self.assertEqual(row["min-width"], "0")

    def test_badge_paints_above_rarity_ring(self):
        art = declarations(self.decks[".deck-card .deck-list-card-art"])
        ring = declarations(self.decks[".deck-card .deck-list-card-art::before"])
        badge = declarations(self.decks[".deck-card .deck-list-card-badge"])
        self.assertEqual(art["isolation"], "isolate", "ring z-index must stay inside the art circle")
        self.assertGreater(int(badge["z-index"]), int(ring["z-index"]))


if __name__ == "__main__":
    unittest.main()
