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
require 'wordpress/plugins/wp-manacost-decks_old/components/feed/trait-query.php';

function is_wp_error($item) { return false; }
function update_meta_cache(...$args) {}
function update_object_term_cache(...$args) {}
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
    use HS_Decks_Archetypes, HS_Decks_Deck_Mode, HS_Decks_Feed_Query;
    const FEED_MIN_GAMES = 10;
    private static function get_deck_stats($id) { return ['games' => 0]; }
    private static function get_decks_cache_version() { return 1; }
    private function get_deck_class_icon_url(...$args) { return '/mage.webp'; }
    public function results() {
        return [
            $this->get_archetype_deck_ids_for_decoded_mode(7, 'standart'),
            $this->get_archetype_deck_ids_for_decoded_mode(7, 'volnyj'),
            $this->get_archetype_page_mode_data(7)['slug'] ?? '',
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


DECK_LISTS = REQUEST + r"""
require 'wordpress/plugins/wp-manacost-decks_old/components/data/trait-deck-mode.php';
require 'wordpress/plugins/wp-manacost-decks_old/components/data/trait-archetypes.php';
require 'wordpress/plugins/wp-manacost-decks_old/components/feed/trait-query.php';
require 'wordpress/plugins/wp-manacost-decks_old/components/feed/trait-archetype-archive.php';
require 'wordpress/plugins/wp-manacost-decks_old/components/seo/trait-archetype-data.php';
require 'wordpress/plugins/wp-manacost-decks_old/components/cards/trait-deck-page.php';

$wpdb = (object) ['queries' => 0, 'last_error' => ''];
function get_posts($args) {
    global $wpdb;
    if ($args['fields'] !== 'ids' || $args['post__in'] !== [42]) throw new RuntimeException('mode scope lost');
    if ($args['has_password'] !== false || $args['post_status'] !== 'publish') throw new RuntimeException('nonpublic deck');
    // WP_Query can cache an empty ID list before get_posts returns it.
    $key = 'posts-' . md5(json_encode($args));
    if (($args['cache_results'] ?? true) && is_array($ids = get_transient($key))) return $ids;
    ++$wpdb->queries;
    $state = $GLOBALS['argv'][2];
    $wpdb->last_error = in_array($state, ['error', 'partial'], true) ? 'interrupted' : '';
    $ids = in_array($state, ['error', 'empty'], true) ? [] : [42];
    if ($args['cache_results'] ?? true) set_transient($key, $ids, 0);
    return $ids;
}
function home_url() { return 'https://example.test/'; }
function sanitize_title($slug) { return $slug; }
function is_wp_error($result) { return false; }
function update_meta_cache(...$args) {}
function get_post_meta(...$args) { return 'code'; }
class Unified_HS_Deckstring_Helper {
    public static function decode($code) { return ['cards' => [1 => 2]]; }
}
class HS_Decks_Feed_Filters {
    public static function read(...$args) { return []; }
}
$manager = new class {
    use HS_Decks_Archetypes, HS_Decks_Deck_Mode, HS_Decks_Feed_Query, HS_Decks_Archetype_Archive;
    use HS_Decks_Archetype_SEO_Data, HS_Decks_Deck_Page;
    const RELATED_DECKS_LIMIT = 4;
    private static function get_decks_cache_version() { return 1; }
    private function get_archetype_deck_ids_for_decoded_mode(...$args) { return [42]; }
    private function get_tooltip_card_data($id) { return ['id' => $id]; }
    private function build_deck_feed_query_args(...$args) {
        return self::visible_deck_query_args([]) + ['post__in' => [17, 42]];
    }
    public function read() {
        return [
            $this->get_archetype_preview_cards(7, 3, 'standart'),
            $this->get_related_deck_ids(17, ['filters' => []]),
        ];
    }
};
echo json_encode([$manager->read(), $wpdb->queries], JSON_THROW_ON_ERROR);
"""


FEED = REQUEST + r"""
require 'wordpress/plugins/wp-manacost-decks_old/components/data/trait-deck-mode.php';
require 'wordpress/plugins/wp-manacost-decks_old/components/feed/trait-query.php';
require 'wordpress/plugins/wp-manacost-decks_old/includes/class-unified-hs-deck-visibility.php';
function update_meta_cache(...$args) {}
function _prime_post_caches($ids, ...$args) {
    // The full scan already returned these rows. A redundant fetch can fail.
    if ($GLOBALS['argv'][2] === 'full-rows') $GLOBALS['wpdb']->last_error = 'batch unavailable';
}
function update_post_caches(&$posts, $type = 'post', $terms = true, $meta = true) {
    foreach ($posts as $post) {
        $GLOBALS['titles'][$post->ID] = $post->post_title;
        if ($terms && $type === 'hs_deck') $GLOBALS['terms'][$post->ID] = true;
    }
    if ($GLOBALS['argv'][2] === 'terms-error') $GLOBALS['wpdb']->last_error = 'terms unavailable';
}
function wp_list_pluck($rows, $key) { return array_column($rows, $key); }
function get_post_meta(...$args) { return ''; }
$wpdb = new class {
    public $posts = 'posts', $postmeta = 'meta', $queries = 0, $last_error = '';
    public function esc_like($s) { return $s; }
    public function prepare($sql, ...$args) { return $sql; }
    public function get_col($sql) {
        ++$this->queries;
        $this->last_error = $GLOBALS['argv'][2] === ('search-' . $this->queries) ? 'interrupted' : '';
        return [$this->queries, 2, 0];
    }
};
class WP_Query {
    public $posts, $found_posts, $max_num_pages = 500;
    public function __construct($args) {
        global $wpdb;
        $test = $GLOBALS['argv'][2];
        $deep = str_contains($test, 'fallback');
        $key = 'posts-' . (int) $deep . '-' . $args['posts_per_page'] . '-' . $args['paged'];
        $cache = $args['cache_results'] ?? true;
        if ($cache && is_array($stored = get_transient($key))) {
            // A hit leaves the error from an unrelated earlier query untouched.
            [$ids, $this->found_posts] = $stored;
        } else {
            ++$wpdb->queries;
            $failed = $test === 'scan-' . $wpdb->queries
                || (in_array($test, ['fallback', 'boundary-601-38-error'], true) && $wpdb->queries === 2);
            $wpdb->last_error = $failed ? 'interrupted' : '';
            $total = str_starts_with($test, 'boundary-') ? (int) explode('-', $test)[1] : ($deep ? 1000 : 64);
            $this->found_posts = $failed ? 0 : $total;
            $this->max_num_pages = (int) ceil($this->found_posts / $args['posts_per_page']);
            $first = 1 + ($args['offset'] ?? ($args['paged'] - 1) * $args['posts_per_page']);
            $ids = $first > $this->found_posts ? [] : range($first, min($this->found_posts, $first + $args['posts_per_page'] - 1));
            // In a split query, a successful load of the posts clears the SQL error from FOUND_ROWS().
            if ($test === 'count-' . $wpdb->queries || !empty($args['no_found_rows'])) $this->found_posts = 0;
            // WordPress stores even the empty result of a failed SELECT in post-queries.
            if ($cache) set_transient($key, [$ids, $this->found_posts], 0);
        }
        $this->posts = array_map(fn($id) => (object) [
            'ID' => $id, 'post_title' => 'Deck ' . $id, 'post_type' => 'hs_deck',
            'post_status' => 'publish', 'post_password' => '',
        ], $ids);
        if ($test === 'missing-post') $this->posts[0] = null;
        if ($test === 'unrelated-post') $this->posts[0]->post_type = 'page';
        if ($test === 'protected') $this->posts[0]->post_password = 'protected';
    }
}
$reader = new class {
    use HS_Decks_Feed_Query, HS_Decks_Deck_Mode;
    private function filter_decks($ids) {
        $test = $GLOBALS['argv'][2];
        if (str_starts_with($test, 'boundary-') && !str_ends_with($test, '-skip')) return $ids;
        return array_diff($ids, [2]);
    }
    public function load($test) {
        if (str_starts_with($test, 'boundary-')) {
            $number = (int) explode('-', $test)[2];
            $page = $this->get_filtered_feed_page_data(['posts_per_page' => 16, 'paged' => $number], 16);
            self::cache_mode_result('page', $page, 600);
            return get_transient('page');
        }
        if (str_starts_with($test, 'search-')) {
            $ids = $this->get_search_post_ids('mage');
        } else {
            if ($test === 'unrelated') $GLOBALS['wpdb']->last_error = 'previous query';
            $number = str_contains($test, 'fallback') ? 400 : 1;
            $page = $this->get_filtered_feed_page_data(['posts_per_page' => 2, 'paged' => $number], 2);
            $ids = $page['post_ids'];
            if ($test === 'full-rows') {
                return array_map(fn($id) => [$GLOBALS['titles'][$id] ?? '', isset($GLOBALS['terms'][$id])], $ids);
            }
            if ($test === 'ready' && ($page['pages'] !== 32 || $page['total'] !== 63)) {
                throw new RuntimeException('count must reflect all 64 candidates except the duplicate');
            }
        }
        $GLOBALS['wpdb']->last_error = '';
        self::cache_mode_result('feed', $ids, 600);
        return [$ids, get_transient('feed')];
    }
};
echo json_encode($reader->load($argv[2]), JSON_THROW_ON_ERROR);
"""


PAGED_FEED = REQUEST + r"""
define('MINUTE_IN_SECONDS', 60);
require 'wordpress/plugins/wp-manacost-decks_old/hs-deck-manager/hs-decks-manager.php';
$wpdb = (object) ['last_error' => ''];
$version = 1;
$logged = false;
$reads = $meta = $terms = $games = 0;
$posts = [];
function is_user_logged_in() { return $GLOBALS['logged']; }
function get_option($key) { return $GLOBALS['version']; }
function home_url() { return 'https://example.test/'; }
function sanitize_key($value) { return $value; }
function sanitize_text_field($value) { return $value; }
function sanitize_title($value) { return $value; }
function sanitize_title_for_query($value) { return $value; }
function wp_unslash($value) { return $value; }
function is_wp_error($item) { return false; }
function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
function get_post_meta($id, $key) {
    if ($key === '_deck_games') {
        ++$GLOBALS['games'];
        return $id === 3 ? '9' : '10';
    }
    if ($key === '_hide_from_feed' && $id === 4) return '1';
    if ($key === '_hs_deck_archived' && $id === 5) return '1';
    return '';
}
function get_the_terms($id, $type) {
    $name = $id >= 6 && $id <= 8 ? 'mage' : "term$id";
    if ($GLOBALS['argv'][2] === 'seam' && $id >= 59 && $id <= 61) $name = 'warrior';
    return [(object) ['slug' => $name, 'name' => $name]];
}
function update_meta_cache($type, $ids) { $GLOBALS['meta'] += count($ids); }
function update_object_term_cache($ids, $type) { $GLOBALS['terms'] += count($ids); }
function update_post_caches(&$rows, $type, $terms, $meta) {
    foreach ($rows as $post) $GLOBALS['posts'][$post->ID] = $post;
    if ($terms) update_object_term_cache(array_keys($rows), $type);
    if ($meta) update_meta_cache($type, array_keys($rows));
}
class WP_Query {
    public $posts = [], $found_posts;
    public function __construct($args) {
        global $reads, $version, $logged, $argv;
        if (($args['cache_results'] ?? true) || $args['post_status'] !== 'publish' || $args['has_password'] !== false
            || $args['orderby'] !== ['date' => 'DESC', 'ID' => 'DESC']) throw new RuntimeException('query contract');
        ++$reads;
        $total = $argv[2] === 'small' ? 150 : 1000;
        $this->found_posts = empty($args['no_found_rows']) ? $total : 0;
        $start = $args['offset'] ?? ($args['paged'] - 1) * $args['posts_per_page'];
        $base = $version > 1 || $logged || isset($args['tax_query']) ? 1000 : 0;
        for ($i = $start + 1; $i <= min($total, $start + $args['posts_per_page']); ++$i) {
            $id = $base + $i;
            $title = $id === 2 ? ' deck  1 ' : "Deck $id";
            if ($argv[2] === 'sparse' && $id <= 80) $title = 'Deck 1';
            if ($argv[2] === 'seam' && $id === 62) $title = 'Deck 60';
            $this->posts[] = (object) ['ID' => $id, 'post_title' => $title, 'post_type' => 'hs_deck',
                'post_status' => 'publish', 'post_password' => ''];
        }
    }
}
$manager = (new ReflectionClass(HS_Decks_Manager::class))->newInstanceWithoutConstructor();
$count = new ReflectionMethod($manager, 'public_feed_pages');
$build = new ReflectionMethod($manager, 'build_deck_feed_query_args');
$page = new ReflectionMethod($manager, 'get_filtered_feed_page_data');
$scenario = $argv[2];
$pages = in_array($scenario, ['direct', 'deep'], true) ? null : $count->invoke($manager, '', 16);
if ($scenario === 'version') ++$version;
if ($scenario === 'login') $logged = true;
$number = ['deep' => 40, 'seam' => 4][$scenario] ?? 2;
$filters = HS_Decks_Feed_Filters::read([], ['hs_page' => $number, 'hs_class' => $scenario === 'class' ? 'mage' : '']);
$args = $build->invoke($manager, $filters, 16);
$result = $page->invoke($manager, $args, 16, $scenario === 'single');
echo json_encode(compact('result', 'pages', 'reads', 'meta', 'terms', 'games'), JSON_THROW_ON_ERROR);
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

    def test_unsplit_scan_uses_the_posts_and_terms_it_already_fetched(self):
        with tempfile.TemporaryDirectory() as directory:
            self.assertEqual(self.request(directory, 'full-rows', FEED), [['Deck 1', True], ['Deck 3', True]])

    def test_second_page_reuses_the_route_selection_and_stops_after_enough_decks(self):
        for scenario in ('large', 'direct', 'small'):
            with self.subTest(scenario=scenario), tempfile.TemporaryDirectory() as directory:
                data = self.request(directory, scenario, PAGED_FEED)
                total, pages = (145, 10) if scenario == 'small' else (1000, 63)
                self.assertEqual(data['result'], {'post_ids': list(range(22, 38)), 'total': total, 'pages': pages})
                if scenario != 'direct':
                    self.assertEqual(data['pages'], pages)
                self.assertLessEqual(data['reads'], 2 if scenario == 'small' else 1)
                for key in ('meta', 'terms', 'games'):
                    self.assertLessEqual(data[key], 150 if scenario == 'small' else 64, key)

    def test_page_reuse_respects_version_user_query_and_archetype_and_can_extend_sparse_results(self):
        for scenario in ('version', 'login', 'class', 'single', 'sparse'):
            with self.subTest(scenario=scenario), tempfile.TemporaryDirectory() as directory:
                data = self.request(directory, scenario, PAGED_FEED)
                first = {'single': 19, 'sparse': 96}.get(scenario, 1017)
                self.assertEqual(data['result']['post_ids'], list(range(first, first + 16)))
                if scenario == 'single':
                    self.assertEqual(data['result']['first'], 1)
                if scenario == 'sparse':
                    self.assertLessEqual(data['reads'], 2)

    def test_title_and_archetype_window_survive_the_second_batch(self):
        with tempfile.TemporaryDirectory() as directory:
            data = self.request(directory, 'seam', PAGED_FEED)
            self.assertEqual(data['result']['post_ids'], list(range(54, 61)) + list(range(63, 72)))

    def test_page_beyond_the_scan_cap_does_not_hydrate_the_entire_prefix(self):
        with tempfile.TemporaryDirectory() as directory:
            data = self.request(directory, 'deep', PAGED_FEED)
            self.assertEqual(data['result'], {'post_ids': list(range(625, 641)), 'total': 1000, 'pages': 63})
            self.assertLessEqual(data['terms'], 17)
            self.assertLessEqual(data['meta'], 17)

    def test_feed_cache_rejects_partially_loaded_decks(self):
        for stage in ('missing-post', 'unrelated-post', 'protected', 'terms-error'):
            with self.subTest(stage=stage), tempfile.TemporaryDirectory() as directory:
                ids, cached = self.request(directory, stage, FEED)
                self.assertIs(cached, False)
                self.assertNotIn(1, ids)
                self.assertEqual(self.request(directory, 'ready', FEED), [[1, 3], [1, 3]])

    def test_page_across_scan_limit_keeps_the_tail_without_repeating_filtered_rows(self):
        for total in (599, 600, 601, 608, 609, 620):
            for skip in ('', '-skip'):
                with self.subTest(total=total, skip=skip), tempfile.TemporaryDirectory() as directory:
                    pages = [self.request(directory, f'boundary-{total}-{number}{skip}', FEED)
                             for number in (37, 38, 39)]
                    ids = [row for page in pages for row in page['post_ids']]
                    self.assertEqual(ids, list(range(578 if skip else 577, total + 1)))
                    for page in pages:
                        self.assertLessEqual(len(page['post_ids']), 16)

    def test_missing_tail_must_not_stick_in_the_feed_cache(self):
        with tempfile.TemporaryDirectory() as directory:
            self.assertIs(self.request(directory, 'boundary-601-38-error', FEED), False)
            page = self.request(directory, 'boundary-601-38', FEED)
            self.assertEqual(page, {'post_ids': list(range(593, 602)), 'pages': 38, 'total': 601})

    def test_a_failed_count_followed_by_successful_post_reads_cannot_hide_the_last_page(self):
        for stage in ('count-1', 'count-2'):
            with self.subTest(stage=stage), tempfile.TemporaryDirectory() as directory:
                ids, cached = self.request(directory, stage, FEED)
                self.assertEqual(ids, [1, 3])
                self.assertIs(cached, False)
                self.assertEqual(self.request(directory, 'ready', FEED), [[1, 3], [1, 3]])

    def test_partial_search_and_pagination_results_do_not_enter_the_feed_cache(self):
        for stage in ('search-1', 'search-2', 'scan-1', 'scan-2', 'fallback'):
            with self.subTest(stage=stage), tempfile.TemporaryDirectory() as directory:
                self.assertEqual(self.request(directory, stage, FEED), [[], False])
                if stage == 'fallback':
                    self.assertEqual(self.request(directory, 'ready-fallback', FEED), [[799, 800], [799, 800]])
                else:
                    self.assertEqual(self.request(directory, 'ready', FEED), [[1, 3], [1, 3]])

    def test_unrelated_database_error_cannot_hide_a_previously_loaded_page(self):
        with tempfile.TemporaryDirectory() as directory:
            self.assertEqual(self.request(directory, 'ready', FEED), [[1, 3], [1, 3]])
            self.assertEqual(self.request(directory, 'unrelated', FEED), [[1, 3], [1, 3]])

    def test_title_and_metadata_search_produce_one_ordered_list_of_valid_ids(self):
        with tempfile.TemporaryDirectory() as directory:
            self.assertEqual(self.request(directory, 'search-ok', FEED), [[1, 2], [1, 2]])

    def test_archive_rechecks_the_format_after_an_outage_and_caches_the_recovery(self):
        for failure in ('error', 'table-failure', 'sets-failure', 'empty', 'partial'):
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as directory:
                (Path(directory) / 'config.php').write_text(
                    "<?php return ['dsn' => 'mysql:dbname=fixture', 'username' => 'fixture'];")
                fallback = [[42], [], 'standart', 'standart']
                corrected = [[], [42], 'volnyj', 'volnyj']
                self.assertEqual(self.request(directory, failure, ARCHIVE), [fallback, 1])
                self.assertEqual(self.request(directory, 'restored', ARCHIVE), [corrected, 1])
                self.assertEqual(self.request(directory, 'error', ARCHIVE), [corrected, 0])

    def test_failed_wordpress_queries_are_retried_but_valid_empty_results_are_cached(self):
        empty = [[], [], '', '', '']
        restored = [[42], [], 'standart', 'standart', 'mage']
        for failure in ('wp-error', 'wp-partial'):
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as directory:
                self.assertEqual(self.request(directory, failure, ARCHIVE), [empty, 2])
                self.assertEqual(list(Path(directory).iterdir()), [], 'no derived preview or index after an error')
                self.assertEqual(self.request(directory, 'wp-restored', ARCHIVE), [restored, 2])
                self.assertEqual(self.request(directory, 'wp-error', ARCHIVE), [restored, 0])
        with tempfile.TemporaryDirectory() as directory:
            self.assertEqual(self.request(directory, 'wp-empty', ARCHIVE), [empty, 2])
            self.assertEqual(self.request(directory, 'wp-restored', ARCHIVE), [empty, 0])

    def test_failed_id_reads_cannot_poison_previews_or_related_decks(self):
        empty = [[], []]
        found = [[{'id': 1, 'score': 2}], [42]]
        for state in ('error', 'partial'):
            with self.subTest(state=state), tempfile.TemporaryDirectory() as directory:
                self.assertEqual(self.request(directory, state, DECK_LISTS), [empty, 2])
                self.assertEqual(self.request(directory, 'restored', DECK_LISTS), [found, 2])
                self.assertEqual(self.request(directory, 'error', DECK_LISTS), [found, 0])
        with tempfile.TemporaryDirectory() as directory:
            self.assertEqual(self.request(directory, 'empty', DECK_LISTS), [empty, 2])
            self.assertEqual(self.request(directory, 'restored', DECK_LISTS), [empty, 0])

    def test_a_site_without_generator_configuration_can_cache_the_deck_code(self):
        with tempfile.TemporaryDirectory() as directory:
            fallback = [[42], [], 'standart', 'standart']
            self.assertEqual(self.request(directory, 'absent', ARCHIVE), [fallback, 1])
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
