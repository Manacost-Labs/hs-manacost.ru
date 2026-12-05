"""Battlegrounds videos: feed parsing, import job, covers, markup, routing, SEO, scoped styles and the player script."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-bg-video"


class BattlegroundsVideoTest(unittest.TestCase):
    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/bg-video.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_css_is_scoped(self):
        css = (PLUGIN / "video.css").read_text(encoding="utf-8")
        css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        for block in re.findall(r"([^{}]+)\{", css):
            selector = block.strip()
            if selector.startswith(("@media", "@container")):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                part = part.strip()
                self.assertTrue(
                    part.startswith(("#hs-bg-video", 'html[data-hs-theme="dark"] #hs-bg-video')),
                    f"Unscoped rule: {part[:80]}",
                )
        self.assertNotRegex(css, r":is\([^)]*::", "Pseudo-elements are invalid inside :is()")

    def test_current_item_label_shows_only_on_the_current_item(self):
        css = re.sub(r"\s+", " ", (PLUGIN / "video.css").read_text(encoding="utf-8"))
        self.assertRegex(css, r"#hs-bg-video \.hs-bgv-item__now \{[^}]*display: none;")
        self.assertRegex(css, r'#hs-bg-video \.hs-bgv-item\[aria-current="true"\] \.hs-bgv-item__now \{[^}]*display: inline;')

    def test_dark_theme_backgrounds_survive_the_site_repaint(self):
        # manacost-color-scheme/toggle.js repaints opaque backgrounds lighter than luminance .45.
        css = (PLUGIN / "video.css").read_text(encoding="utf-8")
        dark = re.search(r'html\[data-hs-theme="dark"\] #hs-bg-video \{(.*?)\n\}', css, re.S).group(1)
        for token in ("--bgv-button", "--bgv-button-hover"):
            value = re.search(re.escape(token) + r":\s*([^;]+);", dark).group(1).strip()
            match = re.fullmatch(r"rgba\(\s*\d+,\s*\d+,\s*\d+,\s*([0-9.]+)\s*\)", value)
            self.assertIsNotNone(match, f"{token} must be translucent in the dark theme: {value}")
            self.assertLessEqual(float(match.group(1)), 0.5, token)
        button = re.search(r"#hs-bg-video \.hs-bgv-button \{(.*?)\n\}", css, re.S).group(1)
        self.assertIn("background: var(--bgv-button);", button)
        hover = re.search(r"#hs-bg-video \.hs-bgv-button:hover \{(.*?)\n\}", css, re.S).group(1)
        self.assertIn("background: var(--bgv-button-hover);", hover)

    def test_player_script(self):
        script = PLUGIN / "video.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertNotIn("fetch(", source)
        self.assertNotIn("innerHTML", source)
        self.assertIn("/^[A-Za-z0-9_-]{11}$/", source)
        self.assertIn("'https://www.youtube-nocookie.com/embed/'", source)
        self.assertIn("strict-origin-when-cross-origin", source)

    def test_page_never_calls_youtube(self):
        for name in ("page.php", "render.php", "seo.php", "template.php"):
            source = (PLUGIN / name).read_text(encoding="utf-8")
            self.assertNotIn("wp_remote_", source, name)
            self.assertNotIn("wp_safe_remote_", source, name)
            self.assertNotIn("HS_BG_Video_Sync::run", source, name)


if __name__ == "__main__":
    unittest.main()
