"""About page [hs_about]: live numbers, active authors, safe links and scoped styles."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CSS = ROOT / "wordpress/mu-plugins/hs-manacost-about/about.css"


class AboutTest(unittest.TestCase):
    def test_render_and_cache(self):
        result = subprocess.run(["php", "tests/fixtures/about.php"], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_styles_are_scoped(self):
        for line in CSS.read_text(encoding="utf-8").splitlines():
            rule = line.strip()
            if "{" not in rule or rule.startswith(("/*", "@")):
                continue
            for selector in rule.split("{")[0].split(","):
                self.assertTrue(".hsab" in selector, f"Unscoped about rule: {selector}")


if __name__ == "__main__":
    unittest.main()
