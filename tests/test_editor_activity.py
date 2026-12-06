"""HS Editor Activity: accurate wp-admin active-work tracker, users.php columns and stats screen."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
LOADER = ROOT / "wordpress/mu-plugins/hs-editor-activity.php"
PLUGIN = ROOT / "wordpress/mu-plugins/hs-editor-activity"


def read_text(path: Path) -> str:
    return path.read_text(encoding="utf-8")


class HsEditorActivityTest(unittest.TestCase):
    def test_php_logic_fixture(self):
        result = subprocess.run(
            ["php", "tests/fixtures/editor_activity.php"],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_loader_never_runs_on_public_frontend(self):
        loader = read_text(LOADER)
        self.assertIn("if ( ! is_admin() ) {\n\treturn;\n}", loader)
        self.assertLess(
            loader.index("if ( ! is_admin() )"),
            loader.index("class-hs-editor-activity-store.php"),
        )

    def test_tracker_js_parses_and_checks_real_activity(self):
        js_path = PLUGIN / "tracker.js"
        result = subprocess.run(
            ["node", "--check", str(js_path)],
            capture_output=True,
            text=True,
            timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        script = read_text(js_path)
        for required in (
            "document.visibilityState === 'visible'",
            "document.hasFocus()",
            "idleCutoffMs",
            "visibilitychange",
            "pagehide",
            "navigator.sendBeacon",
            "window.tinymce",
            "AddEditor",
            "NodeChange",
        ):
            self.assertIn(required, script)
        for forbidden in ("innerHTML", "outerHTML", "eval(", "localStorage"):
            self.assertNotIn(forbidden, script)

    def test_ajax_handler_enforces_capability_and_nonce_first(self):
        tracker = read_text(PLUGIN / "class-hs-editor-activity-tracker.php")
        self.assertIn("add_action( 'wp_ajax_' . self::AJAX_ACTION", tracker)
        self.assertNotIn("wp_ajax_nopriv_", tracker)
        self.assertLess(tracker.index("current_user_can( 'edit_posts' )"), tracker.index("check_ajax_referer("))
        self.assertLess(tracker.index("check_ajax_referer("), tracker.index("HS_Editor_Activity_Store::record_ping("))

    def test_stats_css_is_scoped_and_responsive(self):
        css = read_text(PLUGIN / "stats.css")
        self.assertIn("@media (max-width: 782px)", css)
        for line in css.splitlines():
            rule = line.strip()
            if not rule.endswith("{") or rule.startswith(("@", "/*")):
                continue
            for selector in rule[:-1].split(","):
                sel = selector.strip()
                self.assertTrue(
                    sel.startswith(".hs-editor-stats") or sel.startswith(".hs-editor-col-"),
                    f"Unscoped CSS rule: {rule}",
                )

    def test_files_under_500_lines_and_no_suppressions(self):
        for path in [LOADER, *PLUGIN.glob("*.php")]:
            text = read_text(path)
            self.assertLessEqual(len(text.splitlines()), 500, path.name)
            self.assertNotIn("phpcs:ignore", text, path.name)
            self.assertNotIn("phpcs:disable", text, path.name)
            self.assertNotIn("@phpstan-ignore", text, path.name)


if __name__ == "__main__":
    unittest.main()
