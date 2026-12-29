"""Service and archive pages in the shared masthead: closed list, safe cleaning of old texts, scoped styles."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / "wordpress/mu-plugins/hs-text-pages"


class TextPagesTest(unittest.TestCase):
    def test_list_template_and_cleaner(self):
        result = subprocess.run(["php", "tests/fixtures/text-pages.php"], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_styles_are_scoped(self):
        css = re.sub(r"/\*.*?\*/", "", (MODULE / "text-pages.css").read_text(encoding="utf-8"), flags=re.S)
        for selector in re.findall(r"([^{}]+)\{", css):
            self.assertRegex(selector, r"^\s*@media |#hs-text|\.hs-text-", f"Unscoped rule: {selector.strip()}")

    def test_loader_waits_for_its_folder(self):
        loader = (ROOT / "wordpress/mu-plugins/hs-text-pages.php").read_text(encoding="utf-8")
        self.assertLess(loader.index("is_readable("), loader.index("require_once"))


if __name__ == "__main__":
    unittest.main()
