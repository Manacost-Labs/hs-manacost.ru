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
        for mode in ("standart", "volnyj", "empty", "namesake"):
            for host in ("hs-manacost.ru", "hs-manacost.com"):
                with self.subTest(mode=mode, host=host):
                    self.run_scenario(mode, host)

    def test_registered_deck_filters_do_not_overwrite_later_edits(self):
        self.run_scenario("editor")

    def test_sitemap_caches_empty_selections_only_when_the_archive_query_succeeded(self):
        for scenario in ("sitemap-empty", "sitemap-error"):
            with self.subTest(scenario=scenario):
                self.run_scenario(scenario)

    def test_in_flight_requests_can_finish_after_the_plugin_files_change(self):
        # A previous bootstrap can still run out of OPcache after rsync. Exercise its
        # exact calls against the deployed files, without installing hooks or jobs.
        for plugin, calls in {
            "indexpilot": r"""
                require 'wordpress/plugins/indexpilot/indexpilot.php';
                $hooks = [];
                (new \IndexPilot\Compat\DeckArchetypes())->register();
            """,
            "decks": r"""
                require 'wordpress/plugins/wp-manacost-decks_old/includes/class-hearthpulse-archetypes.php';
                Unified_HS_Hearthpulse_Archetypes::init();
                if (Unified_HS_Hearthpulse_Archetypes::UPDATED_ACTION !==
                    'unified_hs_hearthpulse_archetypes_updated') exit(2);
            """,
        }.items():
            with self.subTest(plugin=plugin):
                result = subprocess.run(
                    ["php", "-d", "error_reporting=E_ALL", "-r", """
                        define('ABSPATH', __DIR__ . '/');
                        $hooks = [];
                        function add_action($name, ...$args) { $GLOBALS['hooks'][] = $name; }
                        function add_filter($name, ...$args) { $GLOBALS['hooks'][] = $name; }
                    """ + calls + "if ($hooks) throw new Exception(implode(', ', $hooks));"],
                    cwd=ROOT, capture_output=True, text=True, timeout=10,
                )
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertEqual(result.stdout + result.stderr, "")
