"""Public SEO outputs when IndexPilot and the decks module share WordPress hooks."""
from pathlib import Path
import subprocess
import unittest


ROOT = Path(__file__).resolve().parents[1]


class DeckSeoTest(unittest.TestCase):
    def run_scenario(self, scenario, host="hs-manacost.ru"):
        result = subprocess.run(
            ["php", "-d", "error_reporting=E_ALL", "tests/fixtures/deck-seo.php", scenario, host],
            cwd=ROOT, capture_output=True, text=True, timeout=10,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, "")

    def test_manual_article_description_and_open_graph(self):
        for scenario in ("article", "without-decks"):
            with self.subTest(scenario=scenario):
                self.run_scenario(scenario)

    def test_archive_formats_and_mirror(self):
        for mode in ("standart", "volnyj"):
            for host in ("hs-manacost.ru", "hs-manacost.com"):
                with self.subTest(mode=mode, host=host):
                    self.run_scenario(mode, host)

    def test_registered_deck_filters_do_not_overwrite_later_edits(self):
        self.run_scenario("editor")
