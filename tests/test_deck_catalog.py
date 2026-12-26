"""A failed WordPress or generator query must not outlive the request."""

import json
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
REQUEST = r"""
define('ABSPATH', __DIR__);
define('HOUR_IN_SECONDS', 3600);
define('ARRAY_A', 'ARRAY_A');
require 'wordpress/plugins/wp-manacost-decks_old/components/data/class-card-catalog.php';

function absint($value) { return abs((int) $value); }
function apply_filters($hook, $value) {
    return $hook === 'hs_decks_kolodahs_db_config_path' ? $GLOBALS['argv'][1] . '/config.php' : $value;
}
function transient_path($key) { return $GLOBALS['argv'][1] . '/' . $key; }
function get_transient($key) {
    $file = transient_path($key);
    return is_file($file) ? json_decode(file_get_contents($file), true) : false;
}
function set_transient($key, $value, $ttl) { file_put_contents(transient_path($key), json_encode($value)); }

class wpdb {
    public static $queries = 0;
    public $last_error = '';
    public function suppress_errors($value) {}
    public function get_var($sql) {
        if (str_starts_with($sql, 'SHOW')) return $GLOBALS['argv'][2] === 'table-failure' ? null : 'cards';
        if ($GLOBALS['argv'][2] === 'sets-failure') { $this->last_error = 'unavailable'; return null; }
        return '["STANDARD"]';
    }
    public function get_results($sql, $mode) {
        ++self::$queries;
        switch ($GLOBALS['argv'][2]) {
            case 'error': $this->last_error = 'unavailable'; return [];
            case 'partial': $this->last_error = 'interrupted'; return [['dbf' => 1, 'set' => 'wild']];
            case 'missing': return null;
            case 'empty': return [];
            case 'invalid': return [['dbf' => 0]];
        }
        return [['dbf' => 1, 'set' => 'wild', 'is_core' => 0],
                ['dbf' => 2, 'set' => 'core', 'is_core' => 1]];
    }
}
"""

FORMATS = REQUEST + r"""
$one = HS_Decks_Card_Catalog::get_generator_card_format_rows([1]);
$two = HS_Decks_Card_Catalog::get_generator_card_format_rows([2]);
echo json_encode([$one, $two, wpdb::$queries], JSON_THROW_ON_ERROR);
"""

ARCHIVE = REQUEST + r"""
require 'wordpress/plugins/wp-manacost-decks_old/components/data/trait-deck-mode.php';
require 'wordpress/plugins/wp-manacost-decks_old/components/data/trait-archetypes.php';

function is_wp_error($item) { return false; }
function sanitize_title($slug) { return $slug; }
function get_the_terms(...$args) { return []; }
function get_term($id, $type) { return (object)['term_id' => $id, 'slug' => 'mage', 'name' => 'Mage', 'count' => 1]; }
function get_term_by(...$args) { return false; }
class Unified_HS_Deckstring_Helper {
    public static function decode($code) { return ['format' => 2, 'cards' => [1 => 2]]; }
}
$wpdb = new class {
    public $posts = 'posts', $term_relationships = 'tr', $term_taxonomy = 'tt', $postmeta = 'pm', $queries = 0;
    public $terms = 'terms', $last_error = '';
    public function prepare($sql, ...$args) { return $sql; }
    public function get_row(...$args) {
        ++$this->queries;
        $source = $GLOBALS['argv'][2];
        $this->last_error = in_array($source, ['wp-error', 'wp-partial'], true) ? 'interrupted' : '';
        if (in_array($source, ['wp-empty', 'wp-error'], true)) return null;
        return ['term_id' => 7, 'post_id' => 42, 'deck_code' => 'sample', 'latest_date' => '2026-01-01',
            'slug' => 'mage', 'name' => 'Mage'];
    }
    public function get_results(...$args) {
        $row = $this->get_row();
        return $row === null ? [] : [$row];
    }
};
$archive = new class {
    use HS_Decks_Archetypes, HS_Decks_Deck_Mode;
    private static function get_decks_cache_version() { return 1; }
    private function get_deck_class_icon_url(...$args) { return '/mage.webp'; }
    public function results() {
        return [
            $this->get_archetype_deck_ids_for_decoded_mode(7, 'standart'),
            $this->get_archetype_deck_ids_for_decoded_mode(7, 'volnyj'),
            $this->get_latest_archetype_mode_data(7)['slug'] ?? '',
            $this->get_archetype_index_mode_entries([get_term(7, 'deck_archetype')])[0]['mode_slug'] ?? '',
        ];
    }
    public function withClass() {
        $data = $this->results();
        $data[] = $this->get_archetype_primary_class_data(7)['slug'] ?? '';
        // A later successful query can clear last_error before the HTML is cached.
        $GLOBALS['wpdb']->last_error = '';
        self::cache_mode_result('preview', $data, 600);
        return $data;
    }
};
$result = str_starts_with($argv[2], 'wp-') ? $archive->withClass() : $archive->results();
echo json_encode([$result, $wpdb->queries], JSON_THROW_ON_ERROR);
"""


class DeckCatalogTest(unittest.TestCase):
    def request(self, directory, source, script=FORMATS):
        result = subprocess.run(
            ['php', '-d', 'error_reporting=E_ALL', '-r', script, directory, source],
            cwd=ROOT, capture_output=True, text=True, timeout=5,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr, '')
        return json.loads(result.stdout)

    def test_archive_rechecks_the_format_after_an_outage_and_caches_the_recovery(self):
        for failure in ('error', 'table-failure', 'sets-failure', 'empty', 'partial'):
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as directory:
                (Path(directory) / 'config.php').write_text(
                    "<?php return ['dsn' => 'mysql:dbname=fixture', 'username' => 'fixture'];")
                fallback = [[42], [], 'standart', 'standart']
                corrected = [[], [42], 'volnyj', 'volnyj']
                self.assertEqual(self.request(directory, failure, ARCHIVE), [fallback, 4])
                self.assertEqual(self.request(directory, 'restored', ARCHIVE), [corrected, 4])
                self.assertEqual(self.request(directory, 'error', ARCHIVE), [corrected, 0])

    def test_failed_wordpress_queries_are_retried_but_valid_empty_results_are_cached(self):
        empty = [[], [], '', '', '']
        restored = [[42], [], 'standart', 'standart', 'mage']
        for failure in ('wp-error', 'wp-partial'):
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as directory:
                self.assertEqual(self.request(directory, failure, ARCHIVE), [empty, 5])
                self.assertEqual(list(Path(directory).iterdir()), [], 'no derived preview or index after an error')
                self.assertEqual(self.request(directory, 'wp-restored', ARCHIVE), [restored, 5])
                self.assertEqual(self.request(directory, 'wp-error', ARCHIVE), [restored, 0])
        with tempfile.TemporaryDirectory() as directory:
            self.assertEqual(self.request(directory, 'wp-empty', ARCHIVE), [empty, 5])
            self.assertEqual(self.request(directory, 'wp-restored', ARCHIVE), [empty, 0])

    def test_a_site_without_generator_configuration_can_cache_the_deck_code(self):
        with tempfile.TemporaryDirectory() as directory:
            fallback = [[42], [], 'standart', 'standart']
            self.assertEqual(self.request(directory, 'absent', ARCHIVE), [fallback, 4])
            self.assertEqual(self.request(directory, 'absent', ARCHIVE), [fallback, 0])

    def test_bad_reads_are_bounded_to_one_request_and_a_good_read_is_cached(self):
        for failure in ('error', 'partial', 'missing', 'empty', 'invalid'):
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as directory:
                (Path(directory) / 'config.php').write_text(
                    "<?php return ['dsn' => 'mysql:dbname=fixture', 'username' => 'fixture'];")
                self.assertEqual(self.request(directory, failure), [[], [], 1])
                if failure == 'empty':
                    # The old implementation cached a failed query for a day.
                    (Path(directory) / 'hs_generator_all_card_sets_v1').write_text('[]')
                one = {'1': {'set': 'WILD', 'is_core': False}}
                two = {'2': {'set': 'CORE', 'is_core': True}}
                self.assertEqual(self.request(directory, 'restored'), [one, two, 1])
                self.assertEqual(self.request(directory, 'error'), [one, two, 0])
