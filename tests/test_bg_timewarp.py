"""Battlegrounds timewarp tier list: payload validation, import job, routing, markup, SEO and scoped assets."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-bg-timewarp"


class BattlegroundsTimewarpTest(unittest.TestCase):
    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/bg-timewarp.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=30,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_css_is_scoped(self):
        css = (PLUGIN / "timewarp.css").read_text(encoding="utf-8")
        css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        for block in re.findall(r"([^{}]+)\{", css):
            selector = block.strip()
            if selector.startswith(("@media", "@container")):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                part = part.strip()
                self.assertTrue(
                    part.startswith(("#hs-bg-timewarp", 'html[data-hs-theme="dark"] #hs-bg-timewarp')),
                    f"Unscoped rule: {part[:80]}",
                )

    def test_script(self):
        script = PLUGIN / "timewarp.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertNotIn("fetch(", source)
        self.assertNotIn("innerHTML", source)
        self.assertNotIn("eval(", source)
        self.assertIn("/^[A-Za-z0-9_]{1,64}$/", source)
        self.assertIn("/^https:\\/\\/art\\.hearthstonejson\\.com\\//", source)

    def test_page_never_calls_the_provider(self):
        for name in ("page.php", "render.php", "seo.php", "data.php", "template.php"):
            source = (PLUGIN / name).read_text(encoding="utf-8")
            self.assertNotIn("Manacost_Koloda_API", source, name)
            self.assertNotIn("wp_remote_", source, name)
        self.assertIn("Manacost_Koloda_API::get", (PLUGIN / "sync.php").read_text(encoding="utf-8"))


if __name__ == "__main__":
    unittest.main()
