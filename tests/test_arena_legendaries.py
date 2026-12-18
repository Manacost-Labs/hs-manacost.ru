"""Arena legendary groups: dataset reading, hourly job, markup, routing, SEO, scoped styles and the filter script."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-arena-legendaries"
SCOPE = "#hs-arena-legendaries"


class ArenaLegendariesTest(unittest.TestCase):
    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/arena-legendaries.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_css_is_scoped(self):
        css = (PLUGIN / "legendaries.css").read_text(encoding="utf-8")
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

    def test_dark_theme_fills_survive_the_site_repaint(self):
        # manacost-color-scheme/toggle.js repaints opaque backgrounds lighter than luminance .45.
        css = (PLUGIN / "legendaries.css").read_text(encoding="utf-8")
        dark = re.search(r'html\[data-hs-theme="dark"\] #hs-arena-legendaries \{(.*?)\n\}', css, re.S).group(1)
        for token in ("--alg-soft", "--alg-panel", "--alg-field", "--alg-pressed"):
            value = re.search(re.escape(token) + r":\s*([^;]+);", dark).group(1).strip()
            match = re.fullmatch(r"rgba\(\s*\d+,\s*\d+,\s*\d+,\s*([0-9.]+)\s*\)", value)
            self.assertIsNotNone(match, f"{token} must be translucent in the dark theme: {value}")

    def test_filter_script(self):
        script = PLUGIN / "legendaries.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertNotIn("fetch(", source)
        self.assertNotIn("innerHTML", source)
        self.assertNotIn("XMLHttpRequest", source)
        # The preview image is built only from a checked id on the fixed art host.
        self.assertIn("/^[A-Za-z0-9_]{1,64}$/", source)
        self.assertIn("/^https:\\/\\/art\\.hearthstonejson\\.com\\//", source)
        self.assertIn("history.replaceState", source)

    def test_page_never_calls_the_data_api(self):
        for name in ("page.php", "render.php", "seo.php", "template.php", "data.php"):
            source = (PLUGIN / name).read_text(encoding="utf-8")
            self.assertNotIn("wp_remote_", source, name)
            self.assertNotIn("wp_safe_remote_", source, name)
            self.assertNotIn("Manacost_Koloda_API", source, name)
            self.assertNotIn("HS_Arena_Legendaries_Sync::run", source, name)

    def test_class_icons_exist(self):
        render = (PLUGIN / "data.php").read_text(encoding="utf-8")
        for key in re.findall(r"'([a-z-]+)'\s*=>\s*'[^']+',", render.split("CLASSES = array(")[1].split(");")[0]):
            self.assertTrue((PLUGIN / "classes" / f"{key.replace('-', '')}.webp").is_file(), key)


if __name__ == "__main__":
    unittest.main()
