"""The embedded decks ask for the first picture from the HTML, in the same mode as the loader."""
import html
import json
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/plugins/wp-manacost-decks_old"
PROBE = """
define('ABSPATH', '/');
function esc_url($url) { return str_replace('&', '&#038;', $url); }
function esc_attr($text) { return htmlspecialchars($text, ENT_QUOTES); }
require $argv[1];
$decks = new class { use HS_Decks_Embeds; };
$print = new ReflectionMethod($decks, 'embed_container');
echo $print->invoke($decks, '<i>cards</i>', json_decode($argv[2], true));
"""


def container(**args) -> str:
    return subprocess.run(
        ["php", "-r", PROBE, str(PLUGIN / "components/cards/trait-embeds.php"), json.dumps({"wrap": "x", **args})],
        capture_output=True, text=True, check=True,
    ).stdout


class DeckPicturePreloadTest(unittest.TestCase):
    def test_one_preload_comes_first_and_matches_the_loader(self) -> None:
        page = container(rows=[{"title": "Без кода"}, {"code": " AAECAQcAAA+A/= "}, {"code": "AAECAQcAAAAB"}])
        links = re.findall(r'<link rel="preload"[^>]*>', page)
        self.assertEqual(len(links), 1, "one request per page: the limit is per reader")
        address = html.unescape(re.search(r'href="([^"]+)"', links[0])[1])
        self.assertEqual(address, "https://api.decks.hs-manacost.ru/render?deck_code=AAECAQcAAA%2BA%2F%3D&image_style=parchment")
        # A preload in another mode is a second request.
        for attribute in ('as="fetch"', 'crossorigin="anonymous"', 'referrerpolicy="no-referrer"'):
            self.assertIn(attribute, links[0])
        loader = (PLUGIN / "assets/js/hs-deck-picture.js").read_text(encoding="utf-8")
        self.assertIn("credentials: 'same-origin', referrerPolicy: 'no-referrer'", loader)
        self.assertIn("'/render?deck_code=' + encodeURIComponent(code) + '&image_style=parchment'", loader)
        self.assertLess(page.index(links[0]), page.index("<i>cards</i>"))
        self.assertLess(page.index("<i>cards</i>"), page.index("hsDeckPicture.start(document.currentScript.parentNode)"))
        self.assertEqual(page.count("</script>"), 2, "the loader cannot close its own element")

    def test_rows_of_a_list_only_block_ask_for_nothing(self) -> None:
        page = container(rows=[{"code": "AAECAQcAAAAB"}], view="list")
        self.assertNotIn("preload", page)
        self.assertNotIn("<script", page)


if __name__ == "__main__":
    unittest.main()
