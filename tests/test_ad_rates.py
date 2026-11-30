"""Advertising rates plugin: validation, public markup, scoped admin assets."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-manacost-ad-rates"


class AdRatesTest(unittest.TestCase):
    def test_model_and_markup(self):
        result = subprocess.run(
            ["php", "tests/fixtures/ad_rates.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_admin_css_is_scoped(self):
        css = (PLUGIN / "admin.css").read_text(encoding="utf-8")
        for selector in re.findall(r"([^{}]+)\{", css):
            selector = selector.strip()
            if selector.startswith("@media") or not selector:
                continue
            for part in selector.split(","):
                part = re.sub(r"/\*.*?\*/", "", part, flags=re.S).strip()
                self.assertTrue(part.startswith(".hs-ad-rates"), f"Unscoped admin rule: {part}")

    def test_admin_assets_and_writes_are_guarded(self):
        admin = (PLUGIN / "admin.php").read_text(encoding="utf-8")
        self.assertIn("self::$hook !== $hook", admin)
        save = admin.split("public static function save()", 1)[1].split("public static function page()", 1)[0]
        self.assertLess(save.index("current_user_can"), save.index("check_admin_referer"))
        self.assertLess(save.index("check_admin_referer"), save.index("HS_Ad_Rates_Model::save"))
        self.assertLess(save.index("HS_Ad_Rates_Model::save"), save.index("HS_Ad_Rates_Cache::refresh"))

    def test_frontend_loads_no_admin_code(self):
        loader = (ROOT / "wordpress/mu-plugins/hs-manacost-ad-rates.php").read_text(encoding="utf-8")
        admin_require = loader.index("admin.php")
        self.assertGreater(admin_require, loader.index("if ( is_admin() )"))


if __name__ == "__main__":
    unittest.main()
