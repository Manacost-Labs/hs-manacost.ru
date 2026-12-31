"""Arena class tier list: reading, hourly job with daily history, markup, charts, routing, SEO, scoped styles and the order script."""
import json
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-arena-class-tiers"
SCOPE = "#hs-arena-class-tiers"


class ArenaClassTiersTest(unittest.TestCase):
    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/arena-class-tiers.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_css_is_scoped(self):
        css = (PLUGIN / "tiers.css").read_text(encoding="utf-8")
        css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        css = css.removeprefix('@charset "UTF-8";')  # encoding declaration, not a rule
        for block in re.findall(r"([^{}]+)\{", css):
            selector = block.strip()
            if selector.startswith(("@media", "@container")):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                part = part.strip()
                self.assertTrue(
                    part.startswith((SCOPE, f'html[data-hs-theme="dark"] {SCOPE}')),
                    f"Unscoped rule: {part[:80]}",
                )
        self.assertNotRegex(css, r":is\([^)]*::", "Pseudo-elements are invalid inside :is()")

    def test_order_script(self):
        script = PLUGIN / "tiers.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        # The script moves rows the server printed; it neither requests nor builds content.
        for banned in ("fetch(", "innerHTML", "insertAdjacentHTML", "XMLHttpRequest", "eval(", "document.write", "createElement", "textContent"):
            self.assertNotIn(banned, source)

    def test_page_never_calls_the_data_api(self):
        for name in ("page.php", "render.php", "list.php", "charts.php", "seo.php", "template.php", "data.php", "format.php"):
            source = (PLUGIN / name).read_text(encoding="utf-8")
            self.assertNotIn("wp_remote_", source, name)
            self.assertNotIn("wp_safe_remote_", source, name)
            self.assertNotIn("Manacost_Koloda_API", source, name)
            self.assertNotIn("HS_Arena_Class_Tiers_Sync::run", source, name)

    def test_assets_exist(self):
        data = (PLUGIN / "data.php").read_text(encoding="utf-8")
        classes = re.findall(r"'([a-z]+)'\s*=>\s*array\(\s*\d+,", data)
        self.assertEqual(len(classes), 11)
        for key in classes:
            self.assertTrue((ROOT / "wordpress/mu-plugins/hs-manacost-category-archive/art" / f"card-{key}.webp").is_file(), key)
        for tier in "sabcd":
            self.assertTrue((PLUGIN / "tiers" / f"tier-{tier}.webp").is_file(), tier)

    def test_hub_library(self):
        library = json.loads((PLUGIN / 'library-20261213.json').read_text(encoding='utf-8'))
        decks = library['decks']
        self.assertEqual(len(decks), 33)
        self.assertEqual(len(set(deck['key'] for deck in decks.values())), 11)
        for digest, deck in decks.items():
            self.assertRegex(digest, r'^[0-9a-f]{32}$')
            self.assertIn(deck['cols'], [7, 8])
            self.assertLessEqual(len(deck['cards']), 4 * deck['cols'])
            self.assertEqual(sum(n for mana, n in deck['cards']), 30)
            self.assertTrue(all(0 <= mana <= 20 and 0 <= n <= 30 for mana, n in deck['cards']))
        self.assertEqual(len(library['texts']), 470)
        for card, (mana, text, attack, health) in library['texts'].items():
            self.assertRegex(card, r'^[a-zA-Z0-9_]+$')
            self.assertTrue(text)
        for file in ('hub.js', 'hub-decks.js', 'hub-groups.js'):
            path = PLUGIN / file
            subprocess.run(['node', '--check', str(path)], check=True)
            self.assertNotIn('innerHTML', path.read_text(encoding='utf-8'))

    def test_files_stay_small(self):
        for path in PLUGIN.glob("*.php"):
            self.assertLessEqual(len(path.read_text(encoding="utf-8").splitlines()), 500, path.name)


if __name__ == "__main__":
    unittest.main()
