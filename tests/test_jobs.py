"""Vacancies plugin: data rules, escaping and frontend script syntax."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-manacost-jobs"


class JobsTest(unittest.TestCase):
    def test_model_and_markup(self):
        result = subprocess.run(
            ["php", "tests/fixtures/jobs.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_frontend_script_parses(self):
        result = subprocess.run(
            ["node", "--check", str(PLUGIN / "jobs.js")],
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_assets_are_scoped(self):
        css = (PLUGIN / "jobs.css").read_text(encoding="utf-8")
        for line in css.splitlines():
            rule = line.strip()
            if not rule or rule.startswith(("/*", "@", "}", "--")) or ":" in rule.split("{")[0] and "{" not in rule:
                continue
            if "{" in rule and not rule.startswith(("#mc-jobs", "body:has(#mc-jobs)", 'html[data-hs-theme="dark"] #mc-jobs', "from", "to")):
                self.fail(f"Unscoped frontend rule: {rule[:80]}")
        render = (PLUGIN / "render.php").read_text(encoding="utf-8")
        self.assertIn("if ( ! self::is_jobs_request() )", render)

    def test_script_talks_only_to_site_endpoints(self):
        script = (PLUGIN / "jobs.js").read_text(encoding="utf-8")
        self.assertEqual(script.count("fetch("), 2)
        self.assertIn("window.fetch( '/views/hit?json=1'", script)
        self.assertIn("window.fetch( form.getAttribute( 'data-endpoint' )", script)
        self.assertIn("document.prerendering", script)
        for forbidden in ("XMLHttpRequest", "localStorage", "sendBeacon", "http://", "https://"):
            self.assertNotIn(forbidden, script)

    def test_alert_mail_carries_no_applicant_data(self):
        source = (PLUGIN / "applications.php").read_text(encoding="utf-8")
        notify = source[source.index("private static function notify"):source.index("public static function hourly")]
        for field in ("$data", "name", "telegram", "email", "about", "portfolio"):
            self.assertNotIn(f"'{field}'", notify)
        self.assertNotIn("$data", notify)
        self.assertNotIn("HTTP_X_FORWARDED_FOR", source)
        self.assertNotIn("HTTP_CF_CONNECTING_IP", source)


if __name__ == "__main__":
    unittest.main()
