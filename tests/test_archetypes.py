"""Archetype statistics pages: import job, routing, markup, SEO, links and scoped assets."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-archetypes"
SOURCE_TERMS = re.compile(r"hearthpulse|hsguru|hsreplay|firestone|vicious|d0nkey", re.I)


class ArchetypesTest(unittest.TestCase):
    def test_distinct_mage_names(self):
        result = subprocess.run(
            ["php", "tests/audit-identity.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "Mage identity OK")
        self.assertEqual(result.stderr, "")

    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/archetypes.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_css_is_scoped(self):
        css = (PLUGIN / "archetypes.css").read_text(encoding="utf-8")
        css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        css = css.removeprefix('@charset "UTF-8";')  # encoding declaration, not a rule
        self.assertNotIn("@keyframes", css)
        self.assertNotIn("@font-face", css)
        for block in re.findall(r"([^{}]+)\{", css):
            selector = block.strip()
            if selector.startswith(("@media", "@container", "@supports")):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                part = part.strip()
                self.assertTrue(
                    part.startswith(("#hs-archetypes", 'html[data-hs-theme="dark"] #hs-archetypes')),
                    f"Unscoped rule: {part[:80]}",
                )
        self.assertIn("prefers-reduced-motion", css)
        # The owner's design rules: no pills or glossy gradients.
        self.assertNotIn("999px", css)
        # Gradients only draw the hard-stop gold and navy rule.
        for gradient in re.findall(r"linear-gradient\(([^;]*)\)", css):
            self.assertIn("var(--arch-gold) 0 56px, var(--arch-rule) 56px", gradient)
        self.assertNotIn("radial-gradient", css)

    def test_script(self):
        script = PLUGIN / "archetypes.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        # Markup comes only from this site's own list pages, parsed by DOMParser: no string HTML injection.
        for banned in ("XMLHttpRequest", "innerHTML", "outerHTML", "insertAdjacentHTML", "document.write", "eval("):
            self.assertNotIn(banned, source)
        self.assertEqual(source.count("window.fetch("), 1)
        self.assertIn("credentials: 'same-origin'", source)
        self.assertIn("url.origin === window.location.origin && LIST_PATH.test(url.pathname)", source)

    def test_page_never_calls_the_provider(self):
        # The hourly job (sync.php, assets.php, matchups.php) reads the Data API; only assets.php downloads card art,
        # once per card, from the HearthstoneJSON CDN with wp_safe_remote_get. Pages only read options.
        for path in PLUGIN.glob("*.php"):
            source = path.read_text(encoding="utf-8")
            if path.name == "assets.php":
                self.assertEqual(re.findall(r"wp_(?:safe_)?remote_(?:get|post|request|head)\(", source), ["wp_safe_remote_get("])
                self.assertIn("ART_SOURCE = 'https://art.hearthstonejson.com/v1/512x/'", source)
                self.assertIn("self::ART_SOURCE . rawurlencode( $id ) . '.jpg'", source)
            elif path.name == "morph-sync.php":
                self.assertEqual(source.count("wp_safe_remote_get("), 1)
            else:
                self.assertNotIn("wp_safe_remote_get(", source, path.name)
                self.assertNotIn("wp_remote_", source, path.name)
            if path.name not in ("sync.php", "assets.php", "matchups.php"):
                self.assertNotIn("Manacost_Koloda_API", source, path.name)
        self.assertIn("Manacost_Koloda_API::get", (PLUGIN / "sync.php").read_text(encoding="utf-8"))
        # Art goes nowhere near the rate-limited image proxy.
        for path in PLUGIN.glob("*.php"):
            self.assertNotIn("hs_smart_tooltip_image_proxy_url", path.read_text(encoding="utf-8"), path.name)

    def test_no_source_names_on_the_page(self):
        for name in ("render.php", "seo.php", "links.php", "archetypes.js", "archetypes.css"):
            text = (PLUGIN / name).read_text(encoding="utf-8")
            # Code comments may describe the port; visible strings may not name a source.
            strings = re.findall(r"'((?:[^'\\]|\\.)*)'", text) if name.endswith(".php") else [text]
            for value in strings:
                self.assertIsNone(SOURCE_TERMS.search(value), f"{name}: {value[:80]}")

    def test_menu_entry_follows_the_switch(self):
        tree = (ROOT / "wordpress/mu-plugins/hs-manacost-site-header/tree.php").read_text(encoding="utf-8")
        self.assertIn("HS_Archetypes_Page::disabled()", tree)
        self.assertIn("'url'   => '/archetypes/'", tree)

    def test_deck_archetype_template_only_gains_a_hook(self):
        template = (ROOT / "wordpress/plugins/wp-manacost-decks_old/templates/taxonomy-deck-archetype.php").read_text(encoding="utf-8")
        self.assertIn("do_action('hs_deck_archetype_before_list', $term);", template)


if __name__ == "__main__":
    unittest.main()
