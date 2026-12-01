"""Site feed page: filter rules, SQL building, escaping, scoped assets and script syntax."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-manacost-site-feed"


class SiteFeedTest(unittest.TestCase):
    def test_rules_and_markup(self):
        result = subprocess.run(
            ["php", "tests/fixtures/site-feed.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_script_parses(self):
        result = subprocess.run(
            ["node", "--check", str(PLUGIN / "feed.js")],
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_css_is_scoped(self):
        css = (PLUGIN / "feed.css").read_text(encoding="utf-8")
        css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        for block in re.findall(r"([^{}]+)\{", css):
            selector = block.strip()
            if selector.startswith(("@media", "@keyframes")) or selector in ("from", "to"):
                continue
            for part in selector.split(","):
                self.assertTrue(part.strip().startswith("#hs-site-feed"), f"Unscoped rule: {part.strip()[:80]}")

    def test_script_stays_on_the_page(self):
        script = (PLUGIN / "feed.js").read_text(encoding="utf-8")
        self.assertEqual(script.count("fetch("), 1)
        self.assertIn("url.origin !== window.location.origin", script)
        self.assertIn("document.prerendering", script)
        self.assertNotIn("innerHTML", script)
        for forbidden in ("XMLHttpRequest", "sendBeacon", "eval(", "http://", "https://"):
            self.assertNotIn(forbidden, script)

    def test_assets_and_template_only_on_the_feed_page(self):
        feed = (PLUGIN / "feed.php").read_text(encoding="utf-8")
        self.assertIn("if ( ! self::is_feed_page() )", feed)
        self.assertIn("get_option( self::DISABLE_OPTION )", feed)
        self.assertIn("self::is_feed_page() ? __DIR__ . '/hs-site-feed-page.php' : $template", feed)

    def test_crest_sprite_matches_class_order(self):
        model = (PLUGIN / "model.php").read_text(encoding="utf-8")
        css = (PLUGIN / "feed.css").read_text(encoding="utf-8")
        classes = model[model.index("public const CLASSES"):model.index("public const META_TITLE")]
        keys = re.findall(r"'([a-z]+)'\s+=> array\( '[a-z-]+', '", classes)
        self.assertEqual(len(keys), 11)
        for index, key in enumerate(keys[1:], start=1):
            self.assertIn(f".hs-sf-crest--{key} {{ background-position: {index * 10}% 0; }}", css)
        self.assertTrue((PLUGIN / "class-crests.webp").is_file())


if __name__ == "__main__":
    unittest.main()
