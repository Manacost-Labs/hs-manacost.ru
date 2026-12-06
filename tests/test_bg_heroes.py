"""Battlegrounds heroes tier list: payload validation, import job, routing, markup, SEO and scoped assets."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-bg-heroes"


class BattlegroundsHeroesTest(unittest.TestCase):
    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/bg-heroes.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=30,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_css_is_scoped(self):
        css = (PLUGIN / "heroes.css").read_text(encoding="utf-8")
        css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        keyframes = re.findall(r"@keyframes\s+([\w-]+)", css)
        self.assertTrue(all(name.startswith("hs-bgh-") for name in keyframes), keyframes)
        css = re.sub(r"@keyframes[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}", "", css)
        faces = re.findall(r"@font-face\s*\{[^}]*\}", css)
        self.assertTrue(all('font-family: "HS Heroes Belwe"' in face for face in faces), faces)
        css = re.sub(r"@font-face\s*\{[^}]*\}", "", css)
        for block in re.findall(r"([^{}]+)\{", css):
            selector = block.strip()
            if selector.startswith(("@media", "@container")):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                part = part.strip()
                self.assertTrue(
                    part.startswith(("#hs-bg-heroes", 'html[data-hs-theme="dark"] #hs-bg-heroes')),
                    f"Unscoped rule: {part[:80]}",
                )

    def test_assets_exist_and_stay_small(self):
        css = (PLUGIN / "heroes.css").read_text(encoding="utf-8")
        tools = (PLUGIN / "tools.php").read_text(encoding="utf-8")
        referenced = set(re.findall(r'url\("assets/([^"]+)"\)', css)) | set(re.findall(r"'(tribe-[a-z]+\.webp)'", tools))
        script = (PLUGIN / "heroes.js").read_text(encoding="utf-8")
        self.assertTrue(set(re.findall(r"'(tribe-[a-z]+\.webp)'", script)) <= referenced, "The script uses the same type icons")
        render = (PLUGIN / "render.php").read_text(encoding="utf-8")
        self.assertIn("HS_BG_Heroes_Page::asset( 'tier-' . strtolower( $tier ) . '.webp' )", render)
        referenced |= {f"tier-{tier}.webp" for tier in "sabcdf"}
        self.assertIn("HS_BG_Heroes_Page::asset( 'banner-820.webp' )", render)
        referenced |= {"banner-820.webp", "banner-1240.webp", "banner-1640.webp"}
        self.assertEqual(referenced, {path.name for path in (PLUGIN / "assets").iterdir()})
        # The banner is the LCP image: 47 KB on phones, 75 KB on ordinary screens, 103 KB only on retina.
        limits = {"banner-820.webp": 50, "banner-1240.webp": 80, "banner-1640.webp": 110, "belwe-subset.woff2": 8}
        for name in referenced:
            self.assertLess((PLUGIN / "assets" / name).stat().st_size, limits.get(name, 8) * 1024, name)
        self.assertIn("motion: reduce", css)
        # Hero portraits carry white side margins up to 24 px of 256, minion art up to 40 px.
        self.assertIn("transform: scale(1.25)", css)
        self.assertIn(".hs-bgh-minion__art img {\n\ttransform: scale(1.5);", css)

    def test_script(self):
        script = PLUGIN / "heroes.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertNotIn("fetch(", source)
        self.assertNotIn("innerHTML", source)
        self.assertNotIn("eval(", source)
        self.assertIn("/^[A-Za-z0-9_]{1,64}$/", source)
        self.assertIn("/^https:\\/\\/art\\.hearthstonejson\\.com\\/v1\\/$/", source)
        self.assertIn("showModal", source)
        self.assertNotIn("data-hs-lightbox", source)

    def test_page_never_calls_the_provider(self):
        for name in ("page.php", "render.php", "tools.php", "hero.php", "seo.php", "data.php", "template.php"):
            source = (PLUGIN / name).read_text(encoding="utf-8")
            self.assertNotIn("Manacost_Koloda_API", source, name)
            self.assertNotIn("wp_remote_", source, name)
        self.assertIn("Manacost_Koloda_API::get", (PLUGIN / "sync.php").read_text(encoding="utf-8"))


if __name__ == "__main__":
    unittest.main()
