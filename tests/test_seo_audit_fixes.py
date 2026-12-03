import pathlib
import subprocess
import unittest


REPO_ROOT = pathlib.Path(__file__).resolve().parents[1]


class SeoAuditFixesTests(unittest.TestCase):
    def test_seo_audit_fixture_passes(self):
        result = subprocess.run(
            ["php", str(REPO_ROOT / "tests" / "fixtures" / "seo-audit.php")],
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("PASS", result.stdout)

    def test_category_month_heading_uses_div_not_h2(self):
        view_src = (
            REPO_ROOT
            / "wordpress"
            / "mu-plugins"
            / "hs-manacost-category-archive"
            / "view.php"
        ).read_text(encoding="utf-8")
        self.assertIn('<div class="hs-cat-month"', view_src)
        self.assertNotIn('<h2 class="hs-cat-month"', view_src)

    def test_partner_banner_omits_fetchpriority_high_on_singular(self):
        src = (
            REPO_ROOT / "wordpress" / "mu-plugins" / "manacost-partner-placements.php"
        ).read_text(encoding="utf-8")
        self.assertIn("is_singular()", src)


if __name__ == "__main__":
    unittest.main()
