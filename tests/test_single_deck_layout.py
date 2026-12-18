"""Contracts between Newspaper's illustration and the deck plugin."""
from pathlib import Path
import subprocess
import unittest

PLUGIN = Path(__file__).resolve().parents[1] / 'wordpress/plugins/wp-manacost-decks_old'


class SingleDeckLayout(unittest.TestCase):
    def test_single_panel(self):
        php = (PLUGIN / 'hs-deck-manager/hs-decks-manager.php').read_text()
        panel = php.split('private function render_deck_page_panel(', 1)[1].split('\n    }', 1)[0]
        self.assertLess(panel.index('_hs_deck_archived'), panel.index('render_deck_composition'))
        self.assertLess(panel.index('render_deck_composition'), panel.index('render_related_decks'))
        self.assertEqual(panel.count('render_deck_card('), 1)
        self.assertIn("get_post_meta($post_id, '_deck_code', true)", panel)
        self.assertIn("esc_html($card['name'])", php.split('private function render_deck_composition(', 1)[1].split('\n    }', 1)[0])

    def test_image_order_scoped_to_single_deck(self):
        css = (PLUGIN / 'assets/css/hs-decks-front.css').read_text()
        self.assertRegex(css, r'body\.single-hs_deck \.td-post-content > \.td-post-featured-image \+ \.hs-deck-page-panel\s*\{\s*order: -1;')

    def test_missing_owner_and_sideboard_in_html(self):
        fixture = Path(__file__).parent / 'fixtures/single-deck-layout.php'
        html = subprocess.check_output(['php', str(fixture)], text=True)
        self.assertIn('0<span class="screen-reader-text"> маны', html)
        self.assertIn('Неизвестная карта №130677</span><span>×2', html)
        self.assertIn('Неизвестная карта №130678', html.split('<ul aria-label="Вне колоды">')[1])
        self.assertEqual(html.count('class="hs-composition-row"'), 2)
