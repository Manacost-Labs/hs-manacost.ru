"""Arena card tier list: view reading, hourly job, markup, routing, SEO, scoped styles and the filter script."""
import importlib.util
import json
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-arena-card-tiers"
SCOPE = "#hs-arena-card-tiers"


class ArenaCardTiersTest(unittest.TestCase):
    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/arena-card-tiers.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_multi_class_map(self):
        slugs = {"death-knight", "demon-hunter", "druid", "hunter", "mage", "paladin", "priest", "rogue", "shaman", "warlock", "warrior"}
        mapping = json.loads((PLUGIN / "multi-class.json").read_text(encoding="utf-8"))
        self.assertGreater(len(mapping), 100)
        for card, classes in mapping.items():
            self.assertRegex(card, r"^[A-Za-z0-9_]{1,64}$")
            self.assertGreater(len(classes), 1, card)
            self.assertEqual(classes, sorted(set(classes)), card)
            self.assertLessEqual(set(classes), slugs, card)
        view = json.loads((ROOT / "tests/fixtures/arena-card-tiers/view.json").read_text(encoding="utf-8"))
        classless = [row["id"] for row in view["view"]["cards"] if row.get("cardClass") is None]
        self.assertTrue(classless)
        # Every card without a class in the fixture is mapped; an unmapped one is left off the class
        # and neutral pages (checked in tests/fixtures/arena-card-tiers.php).
        self.assertEqual([card for card in classless if card not in mapping], [])
        for card in ("END_029", "END_025", "END_016", "END_004"):
            self.assertIn(card, mapping)

    def test_multi_class_generator(self):
        path = ROOT / "ops/arena-card-tiers/multi-class-map.py"
        spec = importlib.util.spec_from_file_location("multi_class_map", path)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        found = module.build([
            {"id": "END_029", "classes": ["SHAMAN", "PRIEST"]},
            {"id": "ONE_1", "classes": ["MAGE"]},
            {"id": "NONE_1"},
            {"id": "ODD_1", "classes": ["MAGE", "WHIZBANG"]},
            {"id": "DK_DH", "classes": ["DEMONHUNTER", "DEATHKNIGHT"]},
        ])
        self.assertEqual(found, {"DK_DH": ["death-knight", "demon-hunter"], "END_029": ["priest", "shaman"]})
        text = module.render(found)
        self.assertEqual(json.loads(text), found)

    def test_css_is_scoped(self):
        css = (PLUGIN / "card-tiers.css").read_text(encoding="utf-8")
        css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        css = css.removeprefix('@charset "UTF-8";')  # encoding declaration, not a rule
        for block in re.findall(r"([^{}]+)\{", css):
            selector = block.strip()
            if selector.startswith(("@media", "@container", "@supports")):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                part = part.strip()
                self.assertTrue(
                    part.startswith((SCOPE, f'html[data-hs-theme="dark"] {SCOPE}')),
                    f"Unscoped rule: {part[:80]}",
                )

    def test_fixed_table_layout_keeps_the_column_shares(self):
        css = (PLUGIN / "card-tiers.css").read_text(encoding="utf-8")
        block = css[css.index("@supports (width: 1cqw)"):]
        self.assertIn("table-layout: fixed;", block)
        self.assertIn("container-type: inline-size;", block)
        # A percentage inside calc() counts as no width in a fixed table: the width is a length in container units.
        self.assertIn("calc((max(100cqw, var(--ctl-min)) - var(--ctl-fixed)) * var(--ctl-share))", block)
        desktop, mobile = block.split("@media (max-width: 767px)", 1)
        for part in (desktop, mobile):
            shares = [float(value) for value in re.findall(r"--ctl-share: ([0-9.]+);", part)]
            self.assertEqual(len(shares), 8)
            self.assertAlmostEqual(sum(shares), 1.0, places=2)

    def test_dark_theme_fills_survive_the_site_repaint(self):
        # manacost-color-scheme/toggle.js repaints opaque backgrounds lighter than luminance .45.
        css = (PLUGIN / "card-tiers.css").read_text(encoding="utf-8")
        dark = re.search(r'html\[data-hs-theme="dark"\] #hs-arena-card-tiers \{(.*?)\n\}', css, re.S).group(1)
        for token in ("--ctl-soft", "--ctl-hover", "--ctl-field"):
            value = re.search(re.escape(token) + r":\s*([^;]+);", dark).group(1).strip()
            self.assertRegex(value, r"^rgba\(\s*\d+,\s*\d+,\s*\d+,\s*[0-9.]+\s*\)$", f"{token} must be translucent: {value}")
        # Sticky cells need an opaque fill: a dark one, which the repaint leaves alone.
        row = re.search(r"--ctl-row:\s*#([0-9a-f]{6});", dark).group(1)
        luminance = sum(int(row[i:i + 2], 16) for i in (0, 2, 4)) / (3 * 255)
        self.assertLess(luminance, 0.3)

    def test_no_owner_rejected_ui(self):
        css = (PLUGIN / "card-tiers.css").read_text(encoding="utf-8")
        self.assertNotRegex(css, r"border-radius:\s*(?:999|[1-9]\d)px", "No pills")
        self.assertNotIn("box-shadow: 0 1", css, "No raised cards")

    def test_filter_script(self):
        script = PLUGIN / "card-tiers.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertNotIn("fetch(", source)
        self.assertNotIn("innerHTML", source)
        self.assertNotIn("XMLHttpRequest", source)
        # The preview is the smaller size of the picture the tile itself opens.
        self.assertIn("replace('_512.webp', '_256.webp')", source)
        self.assertIn("[A-Za-z0-9_]{1,64}", source)
        self.assertIn("history.replaceState", source)

    def test_script_figures_match_the_table(self):
        render = (PLUGIN / "render.php").read_text(encoding="utf-8")
        block = render.split("public const FIGURES = array(")[1].split(");")[0]
        keys = re.findall(r"'([a-z]+)'\s*=>\s*array\(", block)
        script = (PLUGIN / "card-tiers.js").read_text(encoding="utf-8")
        listed = re.search(r"const FIGURES = \[([^\]]+)\]", script).group(1)
        self.assertEqual(keys, re.findall(r"'([a-z]+)'", listed))

    def test_page_never_calls_the_data_api(self):
        for name in ("page.php", "render.php", "blocks.php", "seo.php", "sitemap.php", "template.php", "data.php"):
            source = (PLUGIN / name).read_text(encoding="utf-8")
            self.assertNotIn("wp_remote_", source, name)
            self.assertNotIn("Manacost_Koloda_API", source, name)
            self.assertNotIn("HS_Arena_Card_Tiers_Sync::run", source, name)

    def test_no_data_source_on_the_page(self):
        for name in ("render.php", "blocks.php", "seo.php", "sitemap.php", "card-tiers.js"):
            source = (PLUGIN / name).read_text(encoding="utf-8")
            self.assertNotRegex(source, r"(?i)hearthpulse|hsreplay|firestone|heartharena|kolodahearthstone\.ru|источник", name)

    def test_assets_exist(self):
        for key in ("deathknight", "demonhunter", "druid", "hunter", "mage", "paladin", "priest", "rogue", "shaman", "warlock", "warrior"):
            self.assertTrue((ROOT / "wordpress/mu-plugins/hs-arena-legendaries/classes" / f"{key}.webp").is_file(), key)
        for tier in "sabcd":
            self.assertTrue((ROOT / "wordpress/mu-plugins/hs-arena-class-tiers/tiers" / f"tier-{tier}.webp").is_file(), tier)
        self.assertTrue((PLUGIN / "share.jpg").is_file())


if __name__ == "__main__":
    unittest.main()
