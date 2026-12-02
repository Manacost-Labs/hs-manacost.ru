"""Category pages plugin: data rules, escaped markup, assets and template hook."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-manacost-category-archive"
CLASSES = ("deathknight", "demonhunter", "druid", "hunter", "mage", "paladin", "priest", "rogue", "shaman", "warlock", "warrior")


class CategoryArchiveTest(unittest.TestCase):
    def test_data_and_markup(self):
        result = subprocess.run(
            ["php", "tests/fixtures/category-archive.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_script_parses_and_stays_on_site(self):
        script = PLUGIN / "category-archive.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertEqual(source.count("fetch("), 1)
        self.assertIn("credentials: 'same-origin'", source)
        for forbidden in ("innerHTML", "eval(", "localStorage", "http://", "https://"):
            self.assertNotIn(forbidden, source)

    def test_styles_are_scoped(self):
        css = (PLUGIN / "category-archive.css").read_text(encoding="utf-8")
        body = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        body = re.sub(r"@[^{]+\{", "", body)
        for selector in re.findall(r"([^{}@]+)\{", body):
            for part in selector.split(","):
                part = part.strip()
                if not part or part.startswith(("from", "to")) or re.match(r"^\d", part):
                    continue
                self.assertTrue(part.startswith((".hs-cat", ".hs-cat-body")), f"Unscoped rule: {part}")

    def test_template_runs_after_tagdiv_and_has_kill_switch(self):
        source = (PLUGIN / "archive.php").read_text(encoding="utf-8")
        self.assertIn("add_filter( 'template_include', array( self::class, 'template' ), 100 )", source)
        self.assertIn("HS_CATEGORY_ARCHIVE_DISABLED", source)
        self.assertIn("if ( ! self::is_request() && ! HS_Category_Archive_Hubs::is_request() )", source)
        hubs = (PLUGIN / "hubs.php").read_text(encoding="utf-8")
        self.assertIn("add_filter( 'template_include', array( self::class, 'template' ), 100 )", hubs)
        self.assertIn("DISABLE_OPTION", hubs)
        self.assertIn("set_404()", hubs)
        hub_template = (PLUGIN / "hub-template.php").read_text(encoding="utf-8")
        for call in ("get_header();", "get_sidebar();", "get_footer();"):
            self.assertIn(call, hub_template)
        template = (PLUGIN / "template.php").read_text(encoding="utf-8")
        for call in ("get_header();", "get_sidebar();", "get_footer();"):
            self.assertIn(call, template)

    def test_bundled_assets(self):
        for name in CLASSES:
            self.assertTrue((PLUGIN / "art" / f"class-{name}.webp").is_file(), name)
            self.assertTrue((PLUGIN / "crests" / f"{name}.webp").is_file(), name)
        for name in ("heroes-838", "heroes-1676", "battlegrounds-820", "battlegrounds-1640"):
            self.assertTrue((PLUGIN / "art" / f"{name}.webp").is_file(), name)
        archive = (PLUGIN / "archive.php").read_text(encoding="utf-8")
        block = archive[archive.index("public const ARTS"):archive.index(");", archive.index("public const ARTS"))]
        keys = re.findall(r"'([a-z-]+)'\s*=>\s*array", block)
        self.assertGreaterEqual(len(keys), 20)
        for key in keys:
            for size in ("700", "1400"):
                self.assertTrue((PLUGIN / "art" / f"{key}-{size}.webp").is_file(), f"{key}-{size}")
        total = sum(p.stat().st_size for p in (PLUGIN / "art").iterdir())
        self.assertLess(total, 2_600_000)


if __name__ == "__main__":
    unittest.main()
