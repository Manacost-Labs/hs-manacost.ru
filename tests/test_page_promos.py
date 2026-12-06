"""Page promos: behaviour fixture, scoped styles that survive the dark theme, editor script and wiring."""
import json
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-page-promos"


def rules(css):
    css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
    return [(m.group(1).strip(), m.group(2)) for m in re.finditer(r"([^{}]+)\{([^{}]*)\}", css)]


class PagePromosTest(unittest.TestCase):
    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/page-promos.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_block_css_is_scoped(self):
        for selector, _ in rules((PLUGIN / "promo.css").read_text(encoding="utf-8")):
            if selector.startswith("@"):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                part = part.strip()
                self.assertTrue(
                    part.startswith((".hs-page-promo", 'html[data-hs-theme="dark"] .hs-page-promo')),
                    f"Unscoped rule: {part[:80]}",
                )

    def test_theme_hover_never_underlines_the_whole_block(self):
        # Newspaper's `.tagdiv-type a:hover {text-decoration: underline}` (0,2,1) loads after promo.css and
        # wins a tie; on the block link the line would run under every word. The link keeps its own
        # declaration for :hover and :focus, one pseudo-class above the theme.
        found = {}
        for selector, body in rules((PLUGIN / "promo.css").read_text(encoding="utf-8")):
            if re.search(r"text-decoration\s*:\s*none", body):
                for part in selector.split(","):
                    found[part.strip()] = True
        for state in ("hover", "focus"):
            self.assertIn(f".hs-page-promo a.hs-page-promo__link:{state}", found)

    def test_dialog_css_is_scoped(self):
        for selector, _ in rules((PLUGIN / "editor.css").read_text(encoding="utf-8")):
            if selector.startswith("@"):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                self.assertRegex(part.strip(), r"^(#hs-page-promos-dialog|#hs-pp-|\.hs-pp-|\.hs-page-promos-open)", part)

    def test_dark_theme_survives_the_site_repaint(self):
        # manacost-color-scheme/toggle.js repaints opaque backgrounds lighter than luminance .45
        # unless they carry a background image.
        css = (PLUGIN / "promo.css").read_text(encoding="utf-8")
        dark = re.search(r'html\[data-hs-theme="dark"\] \.hs-page-promo \{(.*?)\n\}', css, re.S).group(1)
        surface = re.search(r"--hpp-surface:\s*([^;]+);", dark).group(1)
        alpha = re.fullmatch(r"rgba\(\s*255,\s*255,\s*255,\s*([0-9.]+)\s*\)", surface.strip())
        self.assertIsNotNone(alpha, surface)
        self.assertLessEqual(float(alpha.group(1)), 0.5)
        for selector, body in rules(css):
            if re.search(r"background-color:\s*var\(--hpp-(gold|button)", body):
                self.assertRegex(body, r"background-image:\s*linear-gradient", f"{selector} needs a gradient so the repaint skips it")

    def test_buttons_stay_quiet(self):
        css = (PLUGIN / "promo.css").read_text(encoding="utf-8")
        cta = dict(rules(css))[".hs-page-promo .hs-page-promo__cta"]
        self.assertIn("border-radius: 4px;", cta)
        self.assertNotIn("box-shadow", cta)
        self.assertNotIn("999px", css, "No pill buttons or chips")
        self.assertIn("box-sizing: border-box;", css)

    def test_editor_script(self):
        script = PLUGIN / "editor.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertNotIn("fetch(", source)
        self.assertNotRegex(source, r"\.innerHTML\s*=", "Blocks come only from server templates")
        self.assertNotIn("insertAdjacentHTML", source)
        self.assertIn("source.content.cloneNode(true)", source)
        self.assertIn("skip_focus: true", source)

    def test_toolbar_test_knows_the_button(self):
        toolbar = (ROOT / "tests/editor-toolbar/browser.mjs").read_text(encoding="utf-8")
        self.assertIn("'hs-page-promos-open'", toolbar)
        self.assertIn("#hs-page-promos-dialog[open]", toolbar)

    def test_change_impact_owns_the_plugin(self):
        rules_map = json.loads((ROOT / "config/change-impact-map.json").read_text(encoding="utf-8"))
        text = json.dumps(rules_map)
        for path in ("wordpress/mu-plugins/hs-page-promos.php", "wordpress/mu-plugins/hs-page-promos/**", "tests/page-promos/**"):
            self.assertIn(path, text)

    def test_integration_is_wired(self):
        self.assertIn("bash ops/integration/page-promos.sh", (ROOT / "Makefile").read_text(encoding="utf-8"))
        workflow = (ROOT / ".github/workflows/quality.yml").read_text(encoding="utf-8")
        self.assertIn("page-promos", workflow)
        self.assertIn("bash ops/integration/page-promos.sh", workflow)


if __name__ == "__main__":
    unittest.main()
