"""English edition: the list from manacost.net, hreflang and the «Read in English» link."""
import json
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
LOADER = ROOT / "wordpress/mu-plugins/hs-english-edition.php"
MODULE = ROOT / "wordpress/mu-plugins/hs-english-edition"


class EnglishEditionTest(unittest.TestCase):
    def test_behaviour(self):
        for case in ([], ["REST_REQUEST"], ["MANACOST_GUIDE_PDF_RENDERING"], ["without-rocket"]):
            with self.subTest(case=case):
                result = subprocess.run(
                    ["php", "tests/fixtures/english-edition.php", *case], cwd=ROOT,
                    capture_output=True, text=True, timeout=60,
                )
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertEqual(result.stdout.strip(), "PASS")
                for noise in ("Warning", "Notice", "Deprecated"):
                    self.assertNotIn(noise, result.stderr)

    def test_never_clears_a_whole_cache(self):
        source = "".join(path.read_text(encoding="utf-8") for path in (LOADER, *sorted(MODULE.glob("*.php"))))
        for call in re.findall(r"\b(rocket_clean_\w+|wp_cache_flush\w*|flush_rewrite_rules|purge_\w+)\s*\(", source):
            self.assertEqual(call, "rocket_clean_files")

    def test_nothing_else_prints_hreflang(self):
        """A second hreflang printer would contradict this one; IndexPilot only reads the tags in its inspector."""
        found = set()
        for path in (ROOT / "wordpress").rglob("*.php"):
            if re.search(r"<link[^>]{0,80}hreflang", path.read_text(encoding="utf-8", errors="ignore")):
                found.add(path.relative_to(ROOT).as_posix())
        self.assertEqual(found, {"wordpress/mu-plugins/hs-english-edition/links.php"})

    def test_contract_names_the_real_address_and_limits(self):
        contract = json.loads((ROOT / "config/integrations/english-edition.json").read_text(encoding="utf-8"))
        sync = (MODULE / "sync.php").read_text(encoding="utf-8")
        self.assertIn(re.search(r"SOURCE\s+= '([^']+)'", sync).group(1), json.dumps(contract["endpoints"]))
        self.assertEqual(contract["timeout_seconds"], int(re.search(r"TIMEOUT\s+= (\d+);", sync).group(1)))


if __name__ == "__main__":
    unittest.main()
