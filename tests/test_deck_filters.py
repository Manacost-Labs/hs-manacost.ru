"""Guard the feed's shared GET, shortcode and AJAX filter parser against malformed input."""

import json
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
PROBE = r"""
define('ABSPATH', __DIR__);
require 'wordpress/plugins/wp-manacost-decks_old/hs-deck-manager/hs-decks-manager.php';
function apply_filters($name, $value) { return $name === 'hs_decks_route_class' ? 'mag' : $value; }
function wp_unslash($value) { return stripslashes($value); }
function sanitize_text_field($value) { return trim($value); }
function sanitize_title($value) { return strtolower($value); }
function sanitize_title_for_query($value) { return sanitize_title($value); }
function sanitize_key($value) { return strtolower($value); }
function taxonomy_exists($taxonomy) { return false; }
function absint($value) { return abs((int) $value); }
$_GET = json_decode($argv[1], true);
echo json_encode([
    HS_Decks_Feed_Filters::read(),
    HS_Decks_Feed_Filters::read(['class' => 'voin']),
    HS_Decks_Feed_Filters::read([], $_GET),
    HS_Decks_Feed_Filters::read(inherit_route: false),
], JSON_THROW_ON_ERROR);
"""


class DeckFiltersTest(unittest.TestCase):
    def read(self, **args):
        result = subprocess.run(
            ['php', '-d', 'error_reporting=E_ALL', '-r', PROBE, json.dumps(args)],
            cwd=ROOT, capture_output=True, text=True, timeout=5,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr, "")
        return json.loads(result.stdout)

    def test_only_a_native_request_inherits_the_class_landing(self):
        page, shortcode, other, archive = self.read(hs_page="2")
        self.assertEqual([page["class"], shortcode["class"], other["class"]], ["mag", "voin", ""])
        self.assertEqual(archive, other)
        self.assertEqual(self.read(hs_class="druid")[-1]["class"], "druid")
        for request in self.read(hs_class=""):
            self.assertEqual(request["class"], "")

    def test_only_tags_accept_lists_and_nested_values_are_ignored(self):
        empty = self.read()
        bad = {name: ["invalid"] for name in (
            "hs_page", "hs_rank", "hs_games_min", "hs_winrate_min", "hs_period", "hs_dust_max", "hs_sort",
            "hs_class", "hs_mode", "hs_source", "hs_archetype", "hs_streamer", "hs_search", "hs_tags_mode",
        )}
        self.assertEqual(self.read(**bad), empty)
        for request in self.read(hs_tags=["aggro", ["not-a-slug"], "control", "aggro"], hs_winrate_min="54,5"):
            self.assertEqual(request["tags"], ["aggro", "control"])
            self.assertEqual(request["winrate_min"], 54.5)

    def test_only_the_listed_places_in_legend_narrow_the_feed(self):
        for value, expected in (("100", 100), ("1000", 1000), ("0", 0), ("250", 0), ("-100", 100), ("top", 0)):
            for request in self.read(hs_rank=value):
                self.assertEqual(request["rank_max"], expected, value)
        for request in self.read(hs_sort="rank"):
            self.assertEqual(request["sort"], "rank")
