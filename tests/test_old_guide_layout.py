"""Archive guide layout (.hsog) and 1-click deck copy button [hs_deck_copy]."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CSS = ROOT / "wordpress/mu-plugins/hs-old-guide-layout/guide.css"
JS = ROOT / "wordpress/mu-plugins/hs-old-guide-layout/copy.js"


class OldGuideLayoutTest(unittest.TestCase):
    def test_php_behavior(self):
        result = subprocess.run(
            ["php", "tests/fixtures/old_guide_layout.php"],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_styles_are_scoped(self):
        for line in CSS.read_text(encoding="utf-8").splitlines():
            rule = line.strip()
            if "{" not in rule or rule.startswith(("/*", "@")):
                continue
            for selector in rule.split("{")[0].split(","):
                self.assertIn(".hsog", selector, f"Unscoped old-guide CSS rule: {selector}")

    def test_js_syntax(self):
        result = subprocess.run(
            ["node", "--check", str(JS)],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=10,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)


if __name__ == "__main__":
    unittest.main()
