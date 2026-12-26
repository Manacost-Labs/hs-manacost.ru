"""Feedback plugin: upload sanitizing, field rules, scoped assets and private file handling."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-manacost-feedback"


class FeedbackTest(unittest.TestCase):
    def test_upload_and_field_rules(self):
        result = subprocess.run(
            ["php", "tests/fixtures/feedback.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_frontend_script_parses(self):
        result = subprocess.run(
            ["node", "--check", str(PLUGIN / "feedback.js")],
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_assets_are_scoped(self):
        css = (PLUGIN / "feedback.css").read_text(encoding="utf-8")
        for line in css.splitlines():
            rule = line.strip()
            if "{" not in rule or rule.startswith(("/*", "@", "}", "--", "from", "to")):
                continue
            self.assertTrue(rule.startswith(("#mc-feedback", "body:has(#mc-feedback)", 'html[data-hs-theme="dark"] #mc-feedback')), f"Unscoped frontend rule: {rule[:80]}")
        render = (PLUGIN / "render.php").read_text(encoding="utf-8")
        self.assertIn("if ( ! self::is_feedback_request() )", render)

    def test_script_talks_only_to_the_endpoint(self):
        script = (PLUGIN / "feedback.js").read_text(encoding="utf-8")
        self.assertEqual(script.count(".open( 'POST'"), 1)
        self.assertIn("xhr.open( 'POST', form.getAttribute( 'data-endpoint' ) )", script)
        for forbidden in ("fetch(", "localStorage", "sendBeacon", "innerHTML", "'http://", "'https://", "'//"):
            self.assertNotIn(forbidden, script)

    def test_files_never_reach_the_media_library_or_public_paths(self):
        source = "\n".join(p.read_text(encoding="utf-8") for p in PLUGIN.glob("*.php"))
        for forbidden in ("wp_handle_upload", "media_handle_upload", "wp_upload_dir", "wp_insert_attachment", "move_uploaded_file", "WP_CONTENT_DIR"):
            self.assertNotIn(forbidden, source)
        send = (PLUGIN / "delivery.php").read_text(encoding="utf-8")
        for header in ("X-Content-Type-Options: nosniff", "sandbox", "Cross-Origin-Resource-Policy: same-origin", "nocache_headers()"):
            self.assertIn(header, send)
        admin = (PLUGIN / "admin.php").read_text(encoding="utf-8")
        handler = admin[admin.index("public static function file()"):admin.index("public static function save_message")]
        self.assertLess(handler.index("check_admin_referer"), handler.index("HS_Feedback_Delivery::send"))
        self.assertLess(handler.index("current_user_can( HS_Feedback::CAP )"), handler.index("HS_Feedback_Delivery::send"))

    def test_alert_mail_carries_no_visitor_data(self):
        source = (PLUGIN / "store.php").read_text(encoding="utf-8")
        notify = source[source.index("private static function notify"):]
        for field in ("title", "body", "telegram", "page_url", "client", "$data"):
            self.assertNotIn(field, notify)
        self.assertNotIn("HTTP_X_FORWARDED_FOR", source)
        self.assertNotIn("HTTP_CF_CONNECTING_IP", source)

    def test_admin_writes_check_nonce_and_capability(self):
        admin = (PLUGIN / "admin.php").read_text(encoding="utf-8")
        for handler in re.findall(r"public static function (save_message|delete_message|save_notify|file)\(\): void \{(.*?)\n\t\}", admin, re.S):
            body = handler[1]
            self.assertIn("check_admin_referer", body, handler[0])
            self.assertIn("current_user_can( HS_Feedback::CAP )", body, handler[0])


if __name__ == "__main__":
    unittest.main()
