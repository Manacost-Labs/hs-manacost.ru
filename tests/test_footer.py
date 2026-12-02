"""Site footer: columns replace the flat footer menu, links stay on the site, the copyright year is current."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CSS = ROOT / "wordpress/mu-plugins/hs-manacost-footer/footer.css"


class FooterTest(unittest.TestCase):
    def test_columns_and_copyright(self):
        result = subprocess.run(["php", "tests/fixtures/footer.php"], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_styles_are_scoped(self):
        for line in CSS.read_text(encoding="utf-8").splitlines():
            rule = line.strip()
            if "{" not in rule or rule.startswith(("/*", "@")):
                continue
            selectors = rule.split("{")[0].split(",")
            for selector in selectors:
                self.assertTrue(".hs-footer" in selector or ":has(.hs-footer)" in selector, f"Unscoped footer rule: {selector}")


if __name__ == "__main__":
    unittest.main()
