from __future__ import annotations

import json
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
DECK_EVENTS = ROOT / "wordpress/plugins/wp-manacost-decks_old/includes/class-deck-events.php"
DECKS_MANAGER = ROOT / "wordpress/plugins/wp-manacost-decks_old/hs-deck-manager/hs-decks-manager.php"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


PHP_HARNESS = r"""<?php
define('ABSPATH', $argv[2] . '/');
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('ARRAY_A', 'ARRAY_A');

$scenario = $argv[3];
$GLOBALS['hs_test_state'] = array(
    'now_ts' => strtotime('2026-12-06 15:00:00 UTC'),
    'is_admin' => ($scenario === 'cron_admin' || $scenario === 'cron_ajax'),
    'doing_ajax' => ($scenario === 'cron_ajax'),
    'doing_cron' => ($scenario === 'cron_doing_cron'),
    'use_ext_cache' => true,
    'cache_l1' => array(),
    'cache_redis' => array(),
    'transients' => array(),
    'options' => array('unified_hs_deck_events_db_version' => '2'),
    'actions' => array(),
    'shortcodes' => array(),
    'scheduled' => array(),
    'dbdelta_sql' => array(),
    'taxonomies' => array('deck_archetype' => true),
);

function add_action($hook, $cb, $prio = 10) {
    $GLOBALS['hs_test_state']['actions'][] = array('hook' => $hook, 'cb' => $cb, 'prio' => $prio);
}
function add_filter($hook, $cb, $prio = 10) {
    $GLOBALS['hs_test_state']['filters'][] = array('hook' => $hook, 'cb' => $cb, 'prio' => $prio);
}
function add_shortcode($tag, $cb) {
    $GLOBALS['hs_test_state']['shortcodes'][$tag] = $cb;
}
function get_post_type($id) {
    return 'hs_deck';
}
function is_admin() {
    return !empty($GLOBALS['hs_test_state']['is_admin']);
}
function wp_doing_ajax() {
    return !empty($GLOBALS['hs_test_state']['doing_ajax']);
}
function wp_doing_cron() {
    return !empty($GLOBALS['hs_test_state']['doing_cron']);
}
function wp_next_scheduled($hook) {
    return isset($GLOBALS['hs_test_state']['scheduled'][$hook]) ? $GLOBALS['hs_test_state']['scheduled'][$hook] : false;
}
function wp_schedule_event($ts, $recurrence, $hook) {
    $GLOBALS['hs_test_state']['scheduled'][$hook] = array('ts' => $ts, 'recurrence' => $recurrence);
    return true;
}
function wp_using_ext_object_cache() {
    return !empty($GLOBALS['hs_test_state']['use_ext_cache']);
}
function wp_cache_add($key, $value, $group = '', $expire = 0) {
    $k = $group . '::' . $key;
    if (array_key_exists($k, $GLOBALS['hs_test_state']['cache_redis'])) {
        return false;
    }
    $val = is_scalar($value) ? (string) $value : $value;
    $GLOBALS['hs_test_state']['cache_redis'][$k] = $val;
    $GLOBALS['hs_test_state']['cache_l1'][$k] = $val;
    return true;
}
function wp_cache_get($key, $group = '', $force = false) {
    $k = $group . '::' . $key;
    if (!$force && array_key_exists($k, $GLOBALS['hs_test_state']['cache_l1'])) {
        return $GLOBALS['hs_test_state']['cache_l1'][$k];
    }
    if (array_key_exists($k, $GLOBALS['hs_test_state']['cache_redis'])) {
        $GLOBALS['hs_test_state']['cache_l1'][$k] = $GLOBALS['hs_test_state']['cache_redis'][$k];
        return $GLOBALS['hs_test_state']['cache_redis'][$k];
    }
    unset($GLOBALS['hs_test_state']['cache_l1'][$k]);
    return false;
}
function wp_cache_set($key, $value, $group = '', $expire = 0) {
    $k = $group . '::' . $key;
    $val = is_scalar($value) ? (string) $value : $value;
    $GLOBALS['hs_test_state']['cache_redis'][$k] = $val;
    $GLOBALS['hs_test_state']['cache_l1'][$k] = $val;
    return true;
}
function wp_cache_delete($key, $group = '') {
    $k = $group . '::' . $key;
    unset($GLOBALS['hs_test_state']['cache_redis'][$k], $GLOBALS['hs_test_state']['cache_l1'][$k]);
    return true;
}
function get_transient($key) {
    return isset($GLOBALS['hs_test_state']['transients'][$key]) ? $GLOBALS['hs_test_state']['transients'][$key] : false;
}
function set_transient($key, $value, $exp = 0) {
    $GLOBALS['hs_test_state']['transients'][$key] = $value;
    return true;
}
function delete_transient($key) {
    unset($GLOBALS['hs_test_state']['transients'][$key]);
    return true;
}
function get_option($key, $default = false) {
    return array_key_exists($key, $GLOBALS['hs_test_state']['options']) ? $GLOBALS['hs_test_state']['options'][$key] : $default;
}
function update_option($key, $value, $autoload = null) {
    $GLOBALS['hs_test_state']['options'][$key] = $value;
    return true;
}
function current_time($type) {
    if ($type === 'timestamp') {
        return $GLOBALS['hs_test_state']['now_ts'];
    }
    if ($type === 'mysql') {
        return gmdate('Y-m-d H:i:s', $GLOBALS['hs_test_state']['now_ts']);
    }
    return gmdate($type, $GLOBALS['hs_test_state']['now_ts']);
}
function sanitize_key($key) {
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
}
function sanitize_text_field($str) {
    return trim(strip_tags((string) $str));
}
function absint($val) {
    return abs((int) $val);
}
function taxonomy_exists($tax) {
    return !empty($GLOBALS['hs_test_state']['taxonomies'][$tax]);
}
function wp_unslash($v) {
    return $v;
}
function wp_json_encode($v) {
    return json_encode($v);
}
function apply_filters($tag, $value) {
    return $value;
}
function dbDelta($sql) {
    $GLOBALS['hs_test_state']['dbdelta_sql'][] = $sql;
    if (strpos($sql, 'manacost_deck_events_daily') !== false) {
        $GLOBALS['wpdb']->has_daily_table = true;
    } elseif (strpos($sql, 'manacost_deck_events') !== false) {
        $GLOBALS['wpdb']->has_raw_table = true;
    }
    return array();
}

class FakeWpdb {
    public $prefix = 'wp_ksoo_';
    public $term_relationships = 'wp_ksoo_term_relationships';
    public $term_taxonomy = 'wp_ksoo_term_taxonomy';
    public $has_raw_table = true;
    public $has_daily_table = true;
    public $raw_rows = array();
    public $daily_rows = array();
    public $archetype_posts = array();
    public $show_tables_queries = 0;
    public $fail_mode = '';
    public $tx_log = array();
    private $tx_snapshot = null;

    public function get_charset_collate() {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
    }

    public function prepare($query, ...$args) {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
        $idx = 0;
        return preg_replace_callback('/%[sd]/', function ($m) use ($args, &$idx) {
            $val = isset($args[$idx]) ? $args[$idx] : '';
            $idx++;
            if ($m[0] === '%d') {
                return (string) (int) $val;
            }
            return "'" . str_replace("'", "''", (string) $val) . "'";
        }, $query);
    }

    public function get_var($sql) {
        if (preg_match("/SHOW TABLES LIKE '([^']+)'/", $sql, $m)) {
            $this->show_tables_queries++;
            if ($m[1] === $this->prefix . 'manacost_deck_events') {
                return $this->has_raw_table ? $m[1] : null;
            }
            if ($m[1] === $this->prefix . 'manacost_deck_events_daily') {
                return $this->has_daily_table ? $m[1] : null;
            }
            return null;
        }
        if (preg_match("/SELECT MIN\(event_time\) FROM .* WHERE event_time >= '([^']+)' AND event_time < '([^']+)'/", $sql, $m)) {
            $floor = $m[1];
            $cutoff = $m[2];
            $min = null;
            foreach ($this->raw_rows as $r) {
                if ($r['event_time'] >= $floor && $r['event_time'] < $cutoff && ($min === null || $r['event_time'] < $min)) {
                    $min = $r['event_time'];
                }
            }
            return $min;
        }
        if (strpos($sql, 'SHOW INDEX FROM') !== false) {
            return null;
        }
        return null;
    }

    public function query($sql) {
        $trim = trim($sql);
        if ($trim === 'START TRANSACTION') {
            $this->tx_log[] = 'START';
            $this->tx_snapshot = array(
                'raw' => $this->raw_rows,
                'daily' => $this->daily_rows,
            );
            return true;
        }
        if ($trim === 'ROLLBACK') {
            $this->tx_log[] = 'ROLLBACK';
            if ($this->tx_snapshot !== null) {
                $this->raw_rows = $this->tx_snapshot['raw'];
                $this->daily_rows = $this->tx_snapshot['daily'];
                $this->tx_snapshot = null;
            }
            return true;
        }
        if ($trim === 'COMMIT') {
            $this->tx_log[] = 'COMMIT';
            if ($this->fail_mode === 'commit') {
                return false;
            }
            $this->tx_snapshot = null;
            if ($this->fail_mode === 'steal_lock_after_first_commit') {
                // Mutate only backing Redis (like a second PHP worker) while leaving this worker's L1 stale!
                $GLOBALS['hs_test_state']['cache_redis']['hs_decks_locks::deck_events_rollup_lock'] = 'other-worker-token';
            }
            return true;
        }
        if (strpos($trim, 'INSERT INTO ' . $this->prefix . 'manacost_deck_events (post_id, event_type') === 0) {
            if ($this->fail_mode === 'insert_raw') {
                return false;
            }
            preg_match_all("/\((\d+), '([^']+)', '([^']+)'/", $trim, $matches, PREG_SET_ORDER);
            foreach ($matches as $m) {
                $this->raw_rows[] = array(
                    'post_id' => (int) $m[1],
                    'event_type' => $m[2],
                    'event_time' => $m[3],
                );
            }
            return count($matches);
        }
        if (strpos($trim, 'INSERT INTO ' . $this->prefix . 'manacost_deck_events_daily') === 0) {
            if ($this->fail_mode === 'insert') {
                return false;
            }
            preg_match("/SELECT '(\d{4}-\d{2}-\d{2})'.*WHERE event_time >= '([^']+)' AND event_time <= '([^']+)'/s", $trim, $m);
            $day = $m[1];
            $start = $m[2];
            $end = $m[3];
            $added = 0;
            foreach ($this->raw_rows as $r) {
                if ($r['event_time'] >= $start && $r['event_time'] <= $end) {
                    $k = $day . '|' . $r['post_id'] . '|' . $r['event_type'];
                    if (!isset($this->daily_rows[$k])) {
                        $this->daily_rows[$k] = array(
                            'event_day' => $day,
                            'post_id' => $r['post_id'],
                            'event_type' => $r['event_type'],
                            'events' => 0,
                        );
                    }
                    $this->daily_rows[$k]['events']++;
                    $added++;
                }
            }
            return $added;
        }
        if (strpos($trim, 'DELETE FROM ' . $this->prefix . 'manacost_deck_events') === 0) {
            if ($this->fail_mode === 'delete') {
                return false;
            }
            if ($this->fail_mode === 'throw_delete') {
                throw new RuntimeException('simulated_mid_tx_error');
            }
            preg_match("/WHERE event_time >= '([^']+)' AND event_time <= '([^']+)'/s", $trim, $m);
            $start = $m[1];
            $end = $m[2];
            $remaining = array();
            $deleted = 0;
            foreach ($this->raw_rows as $r) {
                if ($r['event_time'] >= $start && $r['event_time'] <= $end) {
                    $deleted++;
                } else {
                    $remaining[] = $r;
                }
            }
            $this->raw_rows = $remaining;
            return $deleted;
        }
        return 0;
    }

    public function get_results($sql, $output = ARRAY_A) {
        $is_daily = strpos($sql, $this->prefix . 'manacost_deck_events_daily') !== false;
        $from = null;
        $to = null;
        $types = null;
        $term_id = null;

        if (preg_match("/event_(?:time|day) >= '([^']+)'/", $sql, $m)) {
            $from = $m[1];
        }
        if (preg_match("/event_(?:time|day) <= '([^']+)'/", $sql, $m)) {
            $to = $m[1];
        }
        if (preg_match("/event_type IN \(([^)]+)\)/", $sql, $m)) {
            preg_match_all("/'([^']+)'/", $m[1], $tm);
            $types = $tm[1];
        } elseif (preg_match("/event_type = '([^']+)'/", $sql, $m)) {
            $types = array($m[1]);
        }
        if (preg_match("/tt\.term_id (?:= |IN \()(\d+)/", $sql, $m)) {
            $term_id = (int) $m[1];
        }
        $post_gt_zero = strpos($sql, 'post_id > 0') !== false;

        $source = $is_daily ? array_values($this->daily_rows) : $this->raw_rows;
        $filtered = array();
        foreach ($source as $r) {
            if ($post_gt_zero && (int) $r['post_id'] <= 0) {
                continue;
            }
            $tval = $is_daily ? $r['event_day'] : $r['event_time'];
            if ($from !== null && $tval < $from) {
                continue;
            }
            if ($to !== null && $tval > $to) {
                continue;
            }
            if ($types !== null && !in_array($r['event_type'], $types, true)) {
                continue;
            }
            if ($term_id !== null) {
                $allowed_posts = isset($this->archetype_posts[$term_id]) ? $this->archetype_posts[$term_id] : array();
                if (!in_array((int) $r['post_id'], $allowed_posts, true)) {
                    continue;
                }
            }
            $filtered[] = $r;
        }

        $buckets = array();
        if (strpos($sql, 'SELECT post_id, event_type') !== false) {
            foreach ($filtered as $r) {
                $k = $r['post_id'] . '|' . $r['event_type'];
                if (!isset($buckets[$k])) {
                    $buckets[$k] = array('post_id' => $r['post_id'], 'event_type' => $r['event_type'], 'events' => 0);
                }
                $buckets[$k]['events'] += $is_daily ? (int) $r['events'] : 1;
            }
            return array_values($buckets);
        }
        if (strpos($sql, 'SELECT event_type,') !== false) {
            foreach ($filtered as $r) {
                $k = $r['event_type'];
                if (!isset($buckets[$k])) {
                    $buckets[$k] = array('event_type' => $r['event_type'], 'events' => 0);
                }
                $buckets[$k]['events'] += $is_daily ? (int) $r['events'] : 1;
            }
            return array_values($buckets);
        }
        if ($term_id !== null) {
            foreach ($filtered as $r) {
                $day = $is_daily ? $r['event_day'] : substr($r['event_time'], 0, 10);
                if (!isset($buckets[$day])) {
                    $buckets[$day] = array('term_id' => $term_id, 'event_day' => $day, 'events' => 0);
                }
                $buckets[$day]['events'] += $is_daily ? (int) $r['events'] : 1;
            }
            ksort($buckets);
            return array_values($buckets);
        }
        foreach ($filtered as $r) {
            $day = $is_daily ? $r['event_day'] : substr($r['event_time'], 0, 10);
            $k = $day . '|' . $r['event_type'];
            if (!isset($buckets[$k])) {
                $buckets[$k] = array('event_day' => $day, 'event_type' => $r['event_type'], 'events' => 0);
            }
            $buckets[$k]['events'] += $is_daily ? (int) $r['events'] : 1;
        }
        ksort($buckets);
        return array_values($buckets);
    }
}

$wpdb = new FakeWpdb();
$GLOBALS['wpdb'] = $wpdb;

if ($scenario === 'trends_previous') {
    class Unified_HS_Deck_Events {
        public static function daily_counts_for_archetype($id, $from, $to) {
            return [['event_day' => $from, 'events' => $id]];
        }
    }
} elseif ($scenario === 'trends_legacy') {
    class Unified_HS_Deck_Copy_Events {
        public static function daily_counts_for_archetype($id, $from, $to) {
            return [['event_day' => $from, 'copies' => $id]];
        }
    }
} else {
    require_once $argv[1];
}

function seed_sample_rows(FakeWpdb $wpdb) {
    // now = 2026-12-06; retain 30d => cutoff_day = 2026-11-06
    $wpdb->archetype_posts = array(77 => array(101, 102));
    $wpdb->raw_rows = array(
        // 45d ago (2026-10-22) -> should roll up
        array('post_id' => 101, 'event_type' => 'deck_view', 'event_time' => '2026-10-22 08:15:00'),
        array('post_id' => 101, 'event_type' => 'deck_view', 'event_time' => '2026-10-22 19:45:00'),
        array('post_id' => 101, 'event_type' => 'deck_copy', 'event_time' => '2026-10-22 20:00:00'),
        array('post_id' => 102, 'event_type' => 'like', 'event_time' => '2026-10-22 23:59:59'),
        array('post_id' => 0, 'event_type' => 'filter_apply', 'event_time' => '2026-10-22 12:00:00'),
        // 31d ago (2026-11-05) -> should roll up
        array('post_id' => 101, 'event_type' => 'deck_copy', 'event_time' => '2026-11-05 00:00:00'),
        array('post_id' => 102, 'event_type' => 'deck_copy', 'event_time' => '2026-11-05 14:10:00'),
        array('post_id' => 103, 'event_type' => 'dislike', 'event_time' => '2026-11-05 18:00:00'),
        // Exact cutoff boundary 30d ago (2026-11-06) -> MUST stay raw
        array('post_id' => 101, 'event_type' => 'deck_view', 'event_time' => '2026-11-06 00:00:00'),
        array('post_id' => 101, 'event_type' => 'deck_copy', 'event_time' => '2026-11-06 11:20:00'),
        // 6d ago (2026-11-30) -> MUST stay raw (even when retain_days = 0 -> clamped to 7)
        array('post_id' => 102, 'event_type' => 'deck_view', 'event_time' => '2026-11-30 10:00:00'),
        // Today (2026-12-06) -> MUST stay raw
        array('post_id' => 101, 'event_type' => 'deck_view', 'event_time' => '2026-12-06 14:55:00'),
    );
}

$out = array();

if (str_starts_with($scenario, 'trends')) {
    require_once dirname($argv[1]) . '/class-admin-dashboard.php';
    function esc_html($s) { return htmlspecialchars($s); }
    function esc_attr($s) { return htmlspecialchars($s); }
    function number_format_i18n($n, $decimals = 0) { return number_format($n, $decimals); }
    function get_term($id, $taxonomy) { return $id === 99 ? false : (object) ['name' => "Term $id"]; }
    function is_wp_error($item) { return false; }

    // Execute the actual joins, date bounds and grouping, including a deck with two archetypes.
    $wpdb = new class extends FakeWpdb {
        public $posts = 'posts', $postmeta = 'postmeta', $reads = 0, $db;
        public function get_var($sql) {
            if (str_starts_with($sql, 'SHOW')) return parent::get_var($sql);
            ++$this->reads;
            return $this->db->querySingle($sql);
        }
        public function get_results($sql, $output = ARRAY_A) {
            ++$this->reads;
            $result = $this->db->query($sql);
            $rows = [];
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) $rows[] = $row;
            return $rows;
        }
    };
    $wpdb->has_raw_table = $scenario !== 'trends_daily';
    $wpdb->has_daily_table = $scenario !== 'trends_raw';
    $wpdb->db = new SQLite3(':memory:');
    $wpdb->db->enableExceptions(true);
    $wpdb->db->exec("
        CREATE TABLE posts (ID INTEGER, post_status TEXT, post_type TEXT);
        CREATE TABLE postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);
        CREATE TABLE wp_ksoo_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER);
        CREATE TABLE wp_ksoo_term_taxonomy (term_taxonomy_id INTEGER, term_id INTEGER, taxonomy TEXT);
        CREATE TABLE wp_ksoo_manacost_deck_events (post_id INTEGER, event_time TEXT, event_type TEXT);
        CREATE TABLE wp_ksoo_manacost_deck_events_daily (post_id INTEGER, event_day TEXT, event_type TEXT, events INTEGER);
        INSERT INTO posts VALUES (1,'publish','hs_deck'),(2,'draft','hs_deck'),(3,'trash','hs_deck'),(4,'publish','page');
        INSERT INTO postmeta VALUES (1,'_deck_copies','17'),(2,'_deck_copies','9'),(3,'_deck_copies','45'),
                                    (4,'_deck_copies','20'),(1,'_deck_games','4');
        INSERT INTO wp_ksoo_term_relationships VALUES (1,100),(1,101),(2,101),(3,101),(4,100),(2,102);
        INSERT INTO wp_ksoo_term_taxonomy VALUES (100,7,'deck_archetype'),(101,8,'deck_archetype'),(102,7,'deck_class');
        INSERT INTO wp_ksoo_manacost_deck_events VALUES
            (1,'2026-11-05 00:00:00','deck_copy'),(2,'2026-11-07 23:59:59','deck_copy'),
            (2,'2026-11-08 00:00:00','deck_copy'),(1,'2026-11-06 22:00:00','deck_view');
        INSERT INTO wp_ksoo_manacost_deck_events_daily VALUES
            (1,'2026-11-05','deck_copy',5),(2,'2026-11-05','deck_copy',2),
            (1,'2026-11-04','deck_copy',3),(1,'2026-11-06','like',2);
    ");
    $panel = new ReflectionMethod(Unified_HS_Admin_Dashboard::class, 'render_stats_rank_panel');
    $items = [];
    foreach (array_merge(range(7, 18), [0, 99]) as $id) {
        $items[] = ['term_id' => $id, 'label' => 'Label', 'score' => 1, 'copies' => 3, 'decks' => 1, 'games' => 0];
    }
    ob_start();
    $panel->invoke(Unified_HS_Admin_Dashboard::get_instance(), 'Top', $items, 'Empty', $scenario !== 'trends_off',
        ['from' => '2026-11-05', 'to' => '2026-11-07']);
    preg_match_all('/data-trend="([^"]+)"/', ob_get_clean(), $matches);
    $out = ['reads' => $wpdb->reads, 'trends' => array_map(
        fn($data) => json_decode(html_entity_decode($data), true, 512, JSON_THROW_ON_ERROR), $matches[1])];
} elseif ($scenario === 'invariance') {
    seed_sample_rows($wpdb);
    $before = array(
        'counts_all' => Unified_HS_Deck_Events::counts_by_post('2026-10-01', '2026-12-06'),
        'counts_overlap' => Unified_HS_Deck_Events::counts_by_post('2026-11-05', '2026-11-06', array('deck_copy')),
        'summary_all' => Unified_HS_Deck_Events::summary_counts('2026-10-01', '2026-12-06'),
        'daily_all' => Unified_HS_Deck_Events::daily_counts('2026-10-01', '2026-12-06'),
        'daily_copies' => Unified_HS_Deck_Events::daily_counts('2026-10-01', '2026-12-06', 'deck_copy'),
        'archetype' => Unified_HS_Deck_Events::daily_counts_for_archetype(77, '2026-10-01', '2026-12-06', 'deck_copy'),
    );

    $res1 = Unified_HS_Deck_Events::rollup_old_days(30, 10);
    $res2 = Unified_HS_Deck_Events::rollup_old_days(30, 10);

    $after = array(
        'counts_all' => Unified_HS_Deck_Events::counts_by_post('2026-10-01', '2026-12-06'),
        'counts_overlap' => Unified_HS_Deck_Events::counts_by_post('2026-11-05', '2026-11-06', array('deck_copy')),
        'summary_all' => Unified_HS_Deck_Events::summary_counts('2026-10-01', '2026-12-06'),
        'daily_all' => Unified_HS_Deck_Events::daily_counts('2026-10-01', '2026-12-06'),
        'daily_copies' => Unified_HS_Deck_Events::daily_counts('2026-10-01', '2026-12-06', 'deck_copy'),
        'archetype' => Unified_HS_Deck_Events::daily_counts_for_archetype(77, '2026-10-01', '2026-12-06', 'deck_copy'),
    );

    // Late arrival on already rolled-up day adds cleanly without overwriting
    $wpdb->raw_rows[] = array('post_id' => 101, 'event_type' => 'deck_view', 'event_time' => '2026-10-22 10:00:00');
    $res3 = Unified_HS_Deck_Events::rollup_old_days(30, 10);
    $after_late = Unified_HS_Deck_Events::counts_by_post('2026-10-22', '2026-10-22', array('deck_view'));

    $out = array(
        'before' => $before,
        'after' => $after,
        'res1' => $res1,
        'res2' => $res2,
        'res3' => $res3,
        'raw_remaining_dates' => array_values(array_unique(array_map(function ($r) {
            return substr($r['event_time'], 0, 10);
        }, $wpdb->raw_rows))),
        'daily_count' => count($wpdb->daily_rows),
        'after_late_101_views' => $after_late[101]['deck_view'],
        'lock_released' => wp_cache_get('deck_events_rollup_lock', 'hs_decks_locks') === false,
    );
} elseif ($scenario === 'retain_floor') {
    seed_sample_rows($wpdb);
    // Passing retain_days = 0 must clamp to 7 => cutoff_day = 2026-11-29 => 2026-11-30 and 2026-12-06 stay raw
    $res = Unified_HS_Deck_Events::rollup_old_days(0, 10);
    $out = array(
        'res' => $res,
        'raw_remaining_dates' => array_values(array_unique(array_map(function ($r) {
            return substr($r['event_time'], 0, 10);
        }, $wpdb->raw_rows))),
    );
} elseif (in_array($scenario, array('fail_insert', 'fail_delete', 'fail_commit'), true)) {
    seed_sample_rows($wpdb);
    $before_raw = count($wpdb->raw_rows);
    $wpdb->fail_mode = str_replace('fail_', '', $scenario);
    $res = Unified_HS_Deck_Events::rollup_old_days(30, 10);
    $out = array(
        'res' => $res,
        'before_raw' => $before_raw,
        'after_raw' => count($wpdb->raw_rows),
        'daily_count' => count($wpdb->daily_rows),
        'tx_log' => $wpdb->tx_log,
        'lock_released' => wp_cache_get('deck_events_rollup_lock', 'hs_decks_locks') === false,
    );
} elseif ($scenario === 'locked') {
    seed_sample_rows($wpdb);
    wp_cache_add('deck_events_rollup_lock', '1', 'hs_decks_locks', 300);
    $res = Unified_HS_Deck_Events::rollup_old_days(30, 10);
    $out = array(
        'res' => $res,
        'raw_count' => count($wpdb->raw_rows),
    );
} elseif ($scenario === 'lock_lost') {
    seed_sample_rows($wpdb);
    $wpdb->fail_mode = 'steal_lock_after_first_commit';
    $res = Unified_HS_Deck_Events::rollup_old_days(30, 10);
    $out = array(
        'res' => $res,
        'lock_value_after' => wp_cache_get('deck_events_rollup_lock', 'hs_decks_locks', true),
        'raw_remaining_dates' => array_values(array_unique(array_map(function ($r) {
            return substr($r['event_time'], 0, 10);
        }, $wpdb->raw_rows))),
    );
} elseif ($scenario === 'zero_date_ignored') {
    seed_sample_rows($wpdb);
    array_unshift($wpdb->raw_rows, array('post_id' => 101, 'event_type' => 'deck_view', 'event_time' => '0000-00-00 00:00:00'));
    $res = Unified_HS_Deck_Events::rollup_old_days(30, 10);
    $out = array(
        'res' => $res,
        'raw_remaining_dates' => array_values(array_unique(array_map(function ($r) {
            return substr($r['event_time'], 0, 10);
        }, $wpdb->raw_rows))),
    );
} elseif ($scenario === 'throw_mid_tx') {
    seed_sample_rows($wpdb);
    $before_raw = count($wpdb->raw_rows);
    $wpdb->fail_mode = 'throw_delete';
    $caught = '';
    try {
        Unified_HS_Deck_Events::rollup_old_days(30, 10);
    } catch (RuntimeException $e) {
        $caught = $e->getMessage();
    }
    $out = array(
        'caught' => $caught,
        'before_raw' => $before_raw,
        'after_raw' => count($wpdb->raw_rows),
        'daily_count' => count($wpdb->daily_rows),
        'tx_log' => $wpdb->tx_log,
        'lock_released' => wp_cache_get('deck_events_rollup_lock', 'hs_decks_locks') === false,
    );
} elseif ($scenario === 'redis_cache') {
    // Pre-populate string '1' in Redis cache -> zero SHOW TABLES queries
    wp_cache_set('table_exists_wp_ksoo_manacost_deck_events', '1', 'hs_decks_schema', 3600);
    wp_cache_set('table_exists_wp_ksoo_manacost_deck_events_daily', '1', 'hs_decks_schema', 3600);
    Unified_HS_Deck_Events::summary_counts();
    $queries_on_hit = $wpdb->show_tables_queries;

    // Reset static + Redis and simulate missing daily table -> false must NOT be cached in Redis
    $GLOBALS['hs_test_state']['cache_l1'] = array();
    $GLOBALS['hs_test_state']['cache_redis'] = array();
    $wpdb->has_daily_table = false;
    $ref = new ReflectionClass('Unified_HS_Deck_Events');
    foreach (array('table_exists_cache', 'daily_table_exists_cache') as $prop_name) {
        $p = $ref->getProperty($prop_name);
        $p->setAccessible(true);
        $p->setValue(null, null);
    }
    Unified_HS_Deck_Events::summary_counts();
    $out = array(
        'queries_on_hit' => $queries_on_hit,
        'raw_cached' => wp_cache_get('table_exists_wp_ksoo_manacost_deck_events', 'hs_decks_schema'),
        'daily_cached_when_missing' => wp_cache_get('table_exists_wp_ksoo_manacost_deck_events_daily', 'hs_decks_schema'),
    );
} elseif ($scenario === 'upgrade_v2_to_v3') {
    $wpdb->has_raw_table = true;
    $wpdb->has_daily_table = false;
    $GLOBALS['hs_test_state']['options']['unified_hs_deck_events_db_version'] = '2';
    Unified_HS_Deck_Events::install();
    $out = array(
        'dbdelta_count' => count($GLOBALS['hs_test_state']['dbdelta_sql']),
        'dbdelta_sql' => $GLOBALS['hs_test_state']['dbdelta_sql'],
        'new_version' => get_option('unified_hs_deck_events_db_version'),
        'has_daily_table' => $wpdb->has_daily_table,
    );
} elseif (in_array($scenario, ['redis_view_buffer', 'redis_expire_exception'], true)) {
    class FakeRedisClient {
        public $lists = array();
        public function llen($k) { return isset($this->lists[$k]) ? count($this->lists[$k]) : 0; }
        public function rpush($k, $v) { $this->lists[$k][] = (string) $v; return count($this->lists[$k]); }
        public function lpush($k, $v) { if (!isset($this->lists[$k])) { $this->lists[$k] = array(); } array_unshift($this->lists[$k], (string) $v); return count($this->lists[$k]); }
        public function lpop($k) { return !empty($this->lists[$k]) ? array_shift($this->lists[$k]) : null; }
        public function expire($k, $ttl) {
            if ($GLOBALS['scenario'] === 'redis_expire_exception') {
                throw new RuntimeException('TTL unavailable');
            }
            return true;
        }
    }
    class FakeObjectCache {
        public $redis;
        public function __construct($r) { $this->redis = $r; }
        public function redis_instance() { return $this->redis; }
        public function build_key($k, $g) { return 'test_site:' . $g . ':' . $k; }
    }
    $fake_redis = new FakeRedisClient();
    $GLOBALS['wp_object_cache'] = new FakeObjectCache($fake_redis);

    // 1. Enqueue 2 batches of deck_view -> zero DB writes yet!
    $c1 = Unified_HS_Deck_Events::record_batch(array(101, 102), 'deck_view', array(), 'feed');
    $c2 = Unified_HS_Deck_Events::record_batch(array(103), 'deck_view', array(), 'feed');
    $raw_before_flush = count($wpdb->raw_rows);
    $buf_len_before = $fake_redis->llen('test_site:hs_decks_buffer:view_buffer');

    // 2. Simulate DB failure on flush -> items must be requeued in FIFO order without loss!
    $wpdb->fail_mode = 'insert_raw';
    $fail_res = Unified_HS_Deck_Events::flush_view_buffer(10);
    $buf_len_after_fail = $fake_redis->llen('test_site:hs_decks_buffer:view_buffer');

    // 3. Recover DB and flush -> all 3 rows land in MariaDB and Redis list empties!
    $wpdb->fail_mode = '';
    $ok_res = Unified_HS_Deck_Events::flush_view_buffer(10);
    $buf_len_after_ok = $fake_redis->llen('test_site:hs_decks_buffer:view_buffer');

    $out = array(
        'c1' => $c1,
        'c2' => $c2,
        'raw_before_flush' => $raw_before_flush,
        'buf_len_before' => $buf_len_before,
        'fail_res' => $fail_res,
        'buf_len_after_fail' => $buf_len_after_fail,
        'ok_res' => $ok_res,
        'buf_len_after_ok' => $buf_len_after_ok,
        'raw_after_flush' => count($wpdb->raw_rows),
        'flushed_ids' => array_column($wpdb->raw_rows, 'post_id'),
        'lock_released' => wp_cache_get('deck_events_view_flush_lock', 'hs_decks_locks', true) === false,
    );
} elseif ($scenario === 'redis_view_buffer_fallback') {
    class FailingPushRedisClient {
        public $push_calls = 0;
        public function llen($k) { return 0; }
        public function rpush($k, $v) { $this->push_calls++; return false; }
        public function lpush($k, $v) { return false; }
        public function lpop($k) { return false; }
        public function expire($k, $ttl) { return false; }
    }
    class StatusAwareObjectCache {
        public $redis;
        public $connected = true;
        public function __construct($r) { $this->redis = $r; }
        public function redis_status() { return $this->connected; }
        public function redis_instance() { return $this->redis; }
        public function build_key($k, $g) { return 'test_site:' . $g . ':' . $k; }
    }
    $failing_redis = new FailingPushRedisClient();
    $cache_obj = new StatusAwareObjectCache($failing_redis);
    $GLOBALS['wp_object_cache'] = $cache_obj;

    // 1. rpush() returning false must fall back to direct SQL INSERT instead of dropping views
    $c_rpush_false = Unified_HS_Deck_Events::record_batch(array(201, 202), 'deck_view', array(), 'feed');
    $rows_after_rpush_false = count($wpdb->raw_rows);
    $push_calls_after_first = $failing_redis->push_calls;

    // 2. redis_status() === false must skip Redis completely and insert directly into SQL
    $cache_obj->connected = false;
    $c_disconnected = Unified_HS_Deck_Events::record_batch(array(203), 'deck_view', array(), 'feed');
    $rows_after_disconnected = count($wpdb->raw_rows);
    $push_calls_after_second = $failing_redis->push_calls;

    $out = array(
        'c_rpush_false' => $c_rpush_false,
        'rows_after_rpush_false' => $rows_after_rpush_false,
        'push_calls_after_first' => $push_calls_after_first,
        'c_disconnected' => $c_disconnected,
        'rows_after_disconnected' => $rows_after_disconnected,
        'push_calls_after_second' => $push_calls_after_second,
    );
} elseif (in_array($scenario, array('manager_front', 'manager_admin'), true)) {
    $GLOBALS['hs_test_state']['is_admin'] = $scenario === 'manager_admin';
    require $argv[4];
    $manager = new HS_Decks_Manager();
    $state = $GLOBALS['hs_test_state'];
    $callbacks = array_merge(array_column($state['actions'], 'cb'), array_column($state['filters'], 'cb'), array_values($state['shortcodes']));
    foreach ($callbacks as $callback) {
        if (!is_callable($callback)) {
            throw new RuntimeException('Invalid deck callback');
        }
    }
    $out = array(
        'actions' => array_column($state['actions'], 'hook'),
        'filters' => array_column($state['filters'], 'hook'),
        'shortcodes' => array_map(static function ($cb) use ($manager) {
            return $cb[0] === $manager ? $cb[1] : '';
        }, $state['shortcodes']),
    );
} elseif (in_array($scenario, array('cron_front', 'cron_admin', 'cron_ajax', 'cron_doing_cron'), true)) {
    Unified_HS_Deck_Events::register_cron();
    Unified_HS_Deck_Events::maybe_schedule_rollup();
    Unified_HS_Deck_Events::maybe_schedule_rollup();
    $out = array(
        'hooks' => array_map(function ($a) {
            return $a['hook'];
        }, $GLOBALS['hs_test_state']['actions']),
        'scheduled' => $GLOBALS['hs_test_state']['scheduled'],
    );
}

echo json_encode($out);
"""


class DeckEventsRollupTest(unittest.TestCase):
    def run_scenario(self, scenario: str) -> dict:
        with tempfile.TemporaryDirectory() as tmpdir:
            tmp = Path(tmpdir)
            (tmp / "wp-admin/includes").mkdir(parents=True)
            (tmp / "wp-admin/includes/upgrade.php").write_text("<?php\n", encoding="utf-8")
            harness = tmp / "harness.php"
            harness.write_text(PHP_HARNESS, encoding="utf-8")
            completed = subprocess.run(
                [PHP_BINARY, str(harness), str(DECK_EVENTS), str(tmp), scenario, str(DECKS_MANAGER)],
                check=False,
                capture_output=True,
                text=True,
            )
        self.assertEqual(completed.returncode, 0, f"stderr={completed.stderr}\nstdout={completed.stdout}")
        return json.loads(completed.stdout)

    def test_trend_panel_batches_all_twelve_archetypes_without_mixing_decks_or_days(self) -> None:
        for scenario, first, second, last, reads in (
            ("trends", 6, 8, 1, 3), ("trends_raw", 1, 1, 1, 2), ("trends_daily", 5, 7, 0, 2),
        ):
            with self.subTest(scenario=scenario):
                result = self.run_scenario(scenario)
                expected = []
                for term_id in range(7, 19):
                    start = {7: first, 8: second}.get(term_id, 0)
                    end = last if term_id == 8 else 0
                    expected.append({
                        "termId": term_id, "title": f"Term {term_id}", "from": "2026-11-05", "to": "2026-11-07",
                        "total": start + end, "currentTotal": {7: 17, 8: 26}.get(term_id, 0),
                        "days": [{"day": "2026-11-05", "copies": start}, {"day": "2026-11-06", "copies": 0},
                                 {"day": "2026-11-07", "copies": end}],
                    })
                self.assertEqual(result["trends"], expected + [[]])
                self.assertLessEqual(result["reads"], reads)
        self.assertEqual(self.run_scenario("trends_off"), {"reads": 0, "trends": []})

    def test_trends_support_an_in_flight_request_with_the_previous_events_class(self) -> None:
        for scenario in ("trends_previous", "trends_legacy"):
            with self.subTest(scenario=scenario):
                rows = self.run_scenario(scenario)["trends"]
                self.assertEqual([(row["total"], row["currentTotal"]) for row in rows[:2]], [(7, 17), (8, 26)])

    def test_rollup_preserves_exact_metrics_across_all_read_methods(self) -> None:
        result = self.run_scenario("invariance")
        self.assertEqual(result["res1"]["days_rolled"], 2)
        self.assertEqual(result["res1"]["rows_deleted"], 8)
        self.assertEqual(result["res1"]["last_day"], "2026-11-05")
        self.assertEqual(result["res1"]["error"], "")
        self.assertEqual(result["res2"]["days_rolled"], 0)
        self.assertEqual(result["res2"]["rows_deleted"], 0)
        self.assertEqual(result["before"], result["after"])
        self.assertEqual(result["before"]["archetype"], [
            {"event_day": "2026-10-22", "events": 1}, {"event_day": "2026-11-05", "events": 2},
            {"event_day": "2026-11-06", "events": 1},
        ])
        self.assertEqual(result["raw_remaining_dates"], ["2026-11-06", "2026-11-30", "2026-12-06"])
        self.assertEqual(result["res3"]["days_rolled"], 1)
        self.assertEqual(result["after_late_101_views"], 3)
        self.assertTrue(result["lock_released"])

    def test_retain_days_never_drops_below_seven_day_floor(self) -> None:
        result = self.run_scenario("retain_floor")
        self.assertEqual(result["res"]["error"], "")
        self.assertEqual(result["raw_remaining_dates"], ["2026-11-30", "2026-12-06"])

    def test_transaction_rolls_back_and_releases_lock_on_any_failure(self) -> None:
        for scenario, expected_error in (
            ("fail_insert", "insert_failed"),
            ("fail_delete", "delete_failed"),
            ("fail_commit", "commit_failed"),
        ):
            with self.subTest(scenario=scenario):
                result = self.run_scenario(scenario)
                self.assertEqual(result["res"]["error"], expected_error)
                self.assertEqual(result["res"]["days_rolled"], 0)
                self.assertEqual(result["after_raw"], result["before_raw"])
                self.assertEqual(result["daily_count"], 0)
                self.assertIn("ROLLBACK", result["tx_log"])
                self.assertTrue(result["lock_released"])

    def test_rollup_skips_cleanly_when_lock_is_held(self) -> None:
        result = self.run_scenario("locked")
        self.assertEqual(result["res"]["error"], "locked")
        self.assertEqual(result["res"]["days_rolled"], 0)
        self.assertEqual(result["raw_count"], 12)

    def test_table_exists_uses_redis_string_cache_and_never_caches_missing_table(self) -> None:
        result = self.run_scenario("redis_cache")
        self.assertEqual(result["queries_on_hit"], 0)
        self.assertEqual(result["raw_cached"], "1")
        self.assertFalse(result["daily_cached_when_missing"])

    def test_upgrade_from_v2_to_v3_skips_dbdelta_on_existing_raw_table(self) -> None:
        result = self.run_scenario("upgrade_v2_to_v3")
        self.assertEqual(result["dbdelta_count"], 1)
        self.assertIn("manacost_deck_events_daily", result["dbdelta_sql"][0])
        self.assertEqual(result["new_version"], "3")
        self.assertTrue(result["has_daily_table"])

    def test_rollup_stops_and_preserves_other_worker_lock_if_ownership_is_lost(self) -> None:
        result = self.run_scenario("lock_lost")
        self.assertEqual(result["res"]["error"], "lock_lost")
        self.assertEqual(result["res"]["days_rolled"], 1)
        self.assertEqual(result["res"]["last_day"], "2026-10-22")
        self.assertEqual(result["lock_value_after"], "other-worker-token")
        self.assertIn("2026-11-05", result["raw_remaining_dates"])

    def test_corrupt_zero_date_does_not_stall_valid_old_days(self) -> None:
        result = self.run_scenario("zero_date_ignored")
        self.assertEqual(result["res"]["error"], "")
        self.assertEqual(result["res"]["days_rolled"], 2)
        self.assertEqual(result["res"]["last_day"], "2026-11-05")
        self.assertIn("0000-00-00", result["raw_remaining_dates"])
        self.assertNotIn("2026-10-22", result["raw_remaining_dates"])
        self.assertNotIn("2026-11-05", result["raw_remaining_dates"])

    def test_rollup_rolls_back_and_unlocks_when_exception_interrupts_transaction(self) -> None:
        result = self.run_scenario("throw_mid_tx")
        self.assertEqual(result["caught"], "simulated_mid_tx_error")
        self.assertEqual(result["after_raw"], result["before_raw"])
        self.assertEqual(result["daily_count"], 0)
        self.assertIn("ROLLBACK", result["tx_log"])
        self.assertTrue(result["lock_released"])

    def test_redis_view_buffer_enqueues_requeues_on_failure_and_flushes_cleanly(self) -> None:
        result = self.run_scenario("redis_view_buffer")
        self.assertEqual(result["c1"], 2)
        self.assertEqual(result["c2"], 1)
        self.assertEqual(result["raw_before_flush"], 0)
        self.assertEqual(result["buf_len_before"], 2)
        self.assertEqual(result["fail_res"]["error"], "insert_failed")
        self.assertEqual(result["buf_len_after_fail"], 2)
        self.assertEqual(result["ok_res"]["error"], "")
        self.assertEqual(result["ok_res"]["batches_flushed"], 2)
        self.assertEqual(result["ok_res"]["rows_inserted"], 3)
        self.assertEqual(result["buf_len_after_ok"], 0)
        self.assertEqual(result["raw_after_flush"], 3)
        self.assertTrue(result["lock_released"])

    def test_redis_expire_exception_does_not_duplicate_accepted_views(self) -> None:
        result = self.run_scenario("redis_expire_exception")
        self.assertEqual(result["flushed_ids"], [101, 102, 103])
        self.assertEqual(result["raw_before_flush"], 0)
        self.assertEqual(result["buf_len_before"], 2)
        self.assertEqual(result["buf_len_after_ok"], 0)

    def test_redis_view_buffer_falls_back_to_sql_when_rpush_fails_or_disconnected(self) -> None:
        result = self.run_scenario("redis_view_buffer_fallback")
        self.assertEqual(result["c_rpush_false"], 2)
        self.assertEqual(result["rows_after_rpush_false"], 2)
        self.assertEqual(result["push_calls_after_first"], 1)
        self.assertEqual(result["c_disconnected"], 1)
        self.assertEqual(result["rows_after_disconnected"], 3)
        self.assertEqual(result["push_calls_after_second"], 1)

    def test_cron_schedules_only_in_admin_or_cron_context(self) -> None:
        expected_base = ["unified_hs_deck_events_rollup_daily", "unified_hs_deck_events_flush_views"]
        front = self.run_scenario("cron_front")
        self.assertEqual(front["hooks"], expected_base)

        ajax = self.run_scenario("cron_ajax")
        self.assertEqual(ajax["hooks"], expected_base)

        admin = self.run_scenario("cron_admin")
        self.assertEqual(admin["hooks"], expected_base + ["init"])
        self.assertEqual(admin["scheduled"]["unified_hs_deck_events_rollup_daily"]["recurrence"], "daily")
        self.assertEqual(admin["scheduled"]["unified_hs_deck_events_flush_views"]["recurrence"], "hs_deck_events_every_minute")

        cron = self.run_scenario("cron_doing_cron")
        self.assertEqual(cron["hooks"], expected_base + ["init"])

    def test_standalone_manager_registers_public_callbacks_in_the_right_context(self) -> None:
        for scenario in ("manager_front", "manager_admin"):
            with self.subTest(scenario=scenario):
                hooks = self.run_scenario(scenario)
                self.assertIn("unified_hs_deck_events_rollup_daily", hooks["actions"])
                self.assertIn("unified_hs_deck_events_flush_views", hooks["actions"])
                self.assertIn("hs_archetypes_lookup_updated", hooks["actions"])
                self.assertIn("wp_ajax_hs_decks_filter", hooks["actions"])
                self.assertIn("wp_ajax_nopriv_hs_decks_filter", hooks["actions"])
                self.assertIn("hs_decks_embed", hooks["filters"])
                self.assertEqual("add_meta_boxes" in hooks["actions"], scenario == "manager_admin")
                self.assertEqual("indexpilot_description" in hooks["filters"], scenario == "manager_front")
                self.assertEqual(hooks["shortcodes"], {
                    "hs_decks": "decks_shortcode",
                    "hs_deck": "single_deck_shortcode",
                    "tape-deck": "single_deck_shortcode",
                    "hs_deck_group": "deck_group_shortcode",
                    "hs_decks_random": "decks_random_shortcode",
                    "hs_deck_archetype": "archetype_shortcode",
                })


if __name__ == "__main__":
    unittest.main()
