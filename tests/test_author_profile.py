"""HS Author Profile: public author card editor, validation, shortcode and frontend rendering."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
LOADER = ROOT / "wordpress/mu-plugins/hs-author-profile.php"
PLUGIN = ROOT / "wordpress/mu-plugins/hs-author-profile"


def read_text(path: Path) -> str:
    return path.read_text(encoding="utf-8")


class HsAuthorProfileTest(unittest.TestCase):
    def test_php_logic_fixture(self):
        result = subprocess.run(
            ["php", "tests/fixtures/author_profile.php"],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_admin_script_parses_and_stays_safe(self):
        js_path = PLUGIN / "admin.js"
        result = subprocess.run(
            ["node", "--check", str(js_path)],
            capture_output=True,
            text=True,
            timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        script = read_text(js_path)
        for forbidden in ("innerHTML", "outerHTML", "document.write", "eval(", "localStorage"):
            self.assertNotIn(forbidden, script)

    def test_loader_keeps_admin_classes_out_of_frontend(self):
        loader = read_text(LOADER)
        self.assertIn("class-hs-author-profile-store.php", loader)
        self.assertIn("class-hs-author-profile-render.php", loader)
        self.assertIn("if ( is_admin() )", loader)
        self.assertGreater(loader.index("class-hs-author-profile-admin.php"), loader.index("if ( is_admin() )"))

    def test_admin_write_checks_capability_and_nonce_before_save(self):
        admin = read_text(PLUGIN / "class-hs-author-profile-admin.php")
        self.assertIn("add_users_page(", admin)
        self.assertIn("'edit_posts'", admin)
        self.assertLess(admin.index("current_user_can( 'edit_posts' )"), admin.index("check_admin_referer("))
        self.assertLess(admin.index("check_admin_referer("), admin.index("HS_Author_Profile_Store::can_edit_user("))
        self.assertLess(admin.index("HS_Author_Profile_Store::can_edit_user("), admin.index("HS_Author_Profile_Store::save("))
        self.assertIn("wp_safe_redirect(", admin)

    def test_stylesheets_are_scoped_and_support_dark_mode(self):
        card_css = read_text(PLUGIN / "card.css")
        self.assertIn('html[data-hs-theme="dark"] .hs-author-card', card_css)
        self.assertIn("@media (max-width: 560px)", card_css)
        self.assertIn("@media (prefers-reduced-motion: reduce)", card_css)

        admin_css = read_text(PLUGIN / "admin.css")
        for line in admin_css.splitlines():
            rule = line.strip()
            if not rule.endswith("{") or rule.startswith(("@", "/*")):
                continue
            for selector in rule[:-1].split(","):
                self.assertTrue(
                    selector.strip().startswith(".hs-author-profile-admin"),
                    f"Unscoped admin rule: {rule}",
                )

    def test_files_under_500_lines_and_no_suppressions(self):
        for path in [LOADER, *PLUGIN.glob("*.php")]:
            text = read_text(path)
            self.assertLessEqual(len(text.splitlines()), 500, path.name)
            self.assertNotIn("phpcs:ignore", text, path.name)
            self.assertNotIn("phpcs:disable", text, path.name)
            self.assertNotIn("@phpstan-ignore", text, path.name)

    def test_render_uses_priority_25_and_shortcode(self):
        render = read_text(PLUGIN / "class-hs-author-profile-render.php")
        self.assertIn("add_filter( 'the_content', array( self::class, 'append_to_content' ), 25 );", render)
        self.assertIn("public const SHORTCODE    = 'hs_author_card';", render)
        self.assertIsNotNone(re.search(r'rel="noopener noreferrer"', render))


if __name__ == "__main__":
    unittest.main()
