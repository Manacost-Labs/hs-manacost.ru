"""An unavailable generator must not hide format checks until the transient expires."""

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
require 'wordpress/plugins/wp-manacost-decks_old/hs-deck-manager/data/class-card-catalog.php';

function absint($value) { return abs((int) $value); }
function apply_filters($hook, $value) { return $GLOBALS['argv'][1] . '/config.php'; }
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
    public function get_var($sql) { return 'cards'; }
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
$one = HS_Decks_Card_Catalog::get_generator_card_format_rows([1]);
$two = HS_Decks_Card_Catalog::get_generator_card_format_rows([2]);
echo json_encode([$one, $two, wpdb::$queries], JSON_THROW_ON_ERROR);
"""


class DeckCatalogTest(unittest.TestCase):
    def request(self, directory, source):
        result = subprocess.run(
            ['php', '-d', 'error_reporting=E_ALL', '-r', REQUEST, directory, source],
            cwd=ROOT, capture_output=True, text=True, timeout=5,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr, '')
        return json.loads(result.stdout)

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
