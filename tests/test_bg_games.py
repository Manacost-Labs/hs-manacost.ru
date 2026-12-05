"""Battlegrounds games feed: replay parsing, game records, markup, routing, import job and scoped assets."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-bg-games"


class BattlegroundsGamesTest(unittest.TestCase):
    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/bg-games.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=30,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_css_is_scoped(self):
        css = (PLUGIN / "games.css").read_text(encoding="utf-8")
        css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        css = re.sub(r"@font-face\s*\{[^}]*\}", "", css)
        for block in re.findall(r"([^{}]+)\{", css):
            selector = block.strip()
            if selector.startswith(("@media", "@container")):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                part = part.strip()
                self.assertTrue(
                    part.startswith(("#hs-bg-games", 'html[data-hs-theme="dark"] #hs-bg-games', ".hs-bgg-preview", ".hs-bgg-tip")),
                    f"Unscoped rule: {part[:80]}",
                )

    def test_assets_exist_and_stay_small(self):
        css = (PLUGIN / "games.css").read_text(encoding="utf-8")
        referenced = set(re.findall(r'url\("assets/([^"]+)"\)', css))
        render = (PLUGIN / "render.php").read_text(encoding="utf-8")
        self.assertIn("HS_BG_Games_Page::asset( 'tier' . $tier . '.webp' )", render)
        referenced |= {f"tier{tier}.webp" for tier in range(1, 8)}
        self.assertIn("HS_BG_Games_Page::asset( 'masthead-820.webp' )", render)
        referenced |= {"masthead-820.webp", "masthead-1640.webp"}
        self.assertTrue(referenced)
        for name in referenced:
            asset = PLUGIN / "assets" / name
            self.assertTrue(asset.is_file(), name)
            self.assertLess(asset.stat().st_size, (80 if name.startswith("masthead") else 32) * 1024, name)
        self.assertEqual(referenced, {path.name for path in (PLUGIN / "assets").iterdir()})

    def test_preview_script(self):
        script = PLUGIN / "games.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertNotIn("fetch(", source)
        self.assertNotIn("innerHTML", source)
        self.assertIn("/^[A-Za-z0-9_]{1,64}$/", source)
        self.assertIn("https:\\/\\/art\\.hearthstonejson\\.com\\/", source)

    def test_page_never_calls_the_provider(self):
        for name in ("page.php", "render.php", "token.php", "charts.php", "filters.php", "seo.php"):
            source = (PLUGIN / name).read_text(encoding="utf-8")
            self.assertNotIn("Manacost_Koloda_API", source, name)
            self.assertNotIn("wp_remote_", source, name)


if __name__ == "__main__":
    unittest.main()
