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
            if "{" in rule and not rule.startswith(("#mc-jobs", "body:has(#mc-jobs)", "from", "to")):
                self.fail(f"Unscoped frontend rule: {rule[:80]}")
        render = (PLUGIN / "render.php").read_text(encoding="utf-8")
        self.assertIn("if ( ! self::is_jobs_request() )", render)

    def test_form_never_claims_delivery(self):
        script = (PLUGIN / "jobs.js").read_text(encoding="utf-8")
        self.assertNotIn("fetch(", script)
        self.assertNotIn("XMLHttpRequest", script)


if __name__ == "__main__":
    unittest.main()
