"""Authors page: the card of a tag is validated, the markup is escaped, the styles stay on the page."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / "wordpress/mu-plugins/hs-authors"


class AuthorsTest(unittest.TestCase):
    def test_card_and_markup(self):
        result = subprocess.run(["php", "tests/fixtures/authors.php"], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_styles_are_scoped(self):
        for line in (MODULE / "authors.css").read_text(encoding="utf-8").splitlines():
            rule = line.strip()
            if "{" not in rule or rule.startswith(("/*", "@")):
                continue
            self.assertRegex(rule, r"^(html\[data-hs-theme=\"dark\"\] )?(#hs-authors|\.hs-authors-page)\b", rule)


if __name__ == "__main__":
    unittest.main()
