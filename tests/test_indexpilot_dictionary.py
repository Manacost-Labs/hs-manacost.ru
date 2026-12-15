"""Submit the dictionary forms against an isolated, in-memory WordPress fixture."""
from pathlib import Path
import subprocess
import unittest


class DictionaryTest(unittest.TestCase):
    def test_dictionary_forms(self):
        root = Path(__file__).resolve().parents[1]
        self.assertTrue((root / "wordpress/mu-plugins/hs-indexpilot-editorial/dictionary.php").is_file())
        result = subprocess.run(["php", "tests/fixtures/indexpilot-dictionary.php"],
                                cwd=root, capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr, "")
        self.assertEqual(result.stdout.strip(), "PASS")
