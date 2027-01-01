"""The two WordPress filters share work only within the same filename decision."""

import json
import subprocess
import tempfile
import unittest
from pathlib import Path


PLUGIN = Path(__file__).resolve().parents[1] / 'wordpress/mu-plugins/manacost-media-unique-filenames.php'


class MediaUniqueFilenamesTest(unittest.TestCase):
    def test_bulk_offloaded_and_alternate_names_use_one_fresh_query_per_upload(self):
        with tempfile.TemporaryDirectory() as uploads:
            result = subprocess.run(['php', '-r', r"""
                define('ABSPATH', '/');
                function wp_get_upload_dir() { return ['basedir' => $GLOBALS['argv'][2]]; }
                function add_filter($hook, $callback, ...$args) { $GLOBALS['filters'][$hook] = $callback; }
                $wpdb = new class {
                    public string $postmeta = 'wp_postmeta';
                    public array $paths = [];
                    public int $queries = 0;
                    function esc_like($value) { return $value; }
                    function prepare($sql, $key, $pattern) { return $pattern; }
                    function get_col($pattern) { ++$this->queries; return $this->paths; }
                };
                require $argv[1];
                $dir = $argv[2] . '/2027';
                mkdir($dir);
                $pre = $filters['pre_wp_unique_filename_file_list'];
                $final = $filters['wp_unique_filename'];
                $names = [];
                for ($i = 0; $i < 5; ++$i) {
                    $pre(null, $dir, 'a.jpg');
                    $name = $final('a.jpg', '.jpg', $dir, null, ['.webp' => 'a.webp'], '');
                    $names[] = $name;
                    $wpdb->paths[] = '2027/' . $name;
                }
                $count = $wpdb->queries;
                $wpdb->paths[] = '2027/b.webp';
                $pre(null, $dir, 'b.jpg');
                file_put_contents($dir . '/b-1.jpg', 'new upload');
                $names[] = $final('b.jpg', '.jpg', $dir, null, ['.webp' => 'b.webp'], '');
                $pre(null, $dir, 'c.jpg');
                $wpdb->paths[] = '2027/c.jpg';
                $names[] = $final('c.jpg', '.jpg', $dir, null, [], '');
                // A custom callback can bypass the first filter altogether.
                $wpdb->paths[] = '2027/d.jpg';
                $names[] = $final('d.jpg', '.jpg', $dir, 'strtolower', [], '');
                echo json_encode([$names, $count]);
            """, str(PLUGIN), uploads], check=True, capture_output=True, text=True)
        names, count = json.loads(result.stdout)
        self.assertEqual(names, ['a.jpg', 'a-1.jpg', 'a-2.jpg', 'a-3.jpg', 'a-4.jpg',
                                 'b-2.jpg', 'c-1.jpg', 'd-1.jpg'])
        self.assertEqual(count, 5)
