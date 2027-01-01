<?php
/**
 * Anonymous frontend engagement events for deck review decisions.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Unified_HS_Deck_Events {

    const SCHEMA_VERSION = '3';
    const ROLLUP_CRON_HOOK = 'unified_hs_deck_events_rollup_daily';
    const VIEW_FLUSH_CRON_HOOK = 'unified_hs_deck_events_flush_views';
    const VIEW_BUFFER_SCHEDULE = 'hs_deck_events_every_minute';
    const VIEW_BUFFER_MAX_ITEMS = 5000;
    const DEFAULT_RETAIN_DAYS = 30;

    const EVENT_DECK_VIEW = 'deck_view';
    const EVENT_DECK_COPY = 'deck_copy';
    const EVENT_LIKE = 'like';
    const EVENT_DISLIKE = 'dislike';
    const EVENT_IMAGE_OPEN = 'image_open';
    const EVENT_PROOF_OPEN = 'proof_open';
    const EVENT_ARCHETYPE_OPEN = 'archetype_open';
    const EVENT_SOURCE_CLICK = 'source_click';
    const EVENT_FILTER_APPLY = 'filter_apply';
    const EVENT_STATS_SNAPSHOT = 'stats_snapshot';

    private static $table_exists_cache = null;
    private static $daily_table_exists_cache = null;

    public static function table_name() {
        global $wpdb;
        return $wpdb->prefix . 'manacost_deck_events';
    }

    public static function daily_table_name() {
        global $wpdb;
        return $wpdb->prefix . 'manacost_deck_events_daily';
    }

    public static function register_cron() {
        add_filter('cron_schedules', array(__CLASS__, 'add_cron_schedules'));
        add_action(self::ROLLUP_CRON_HOOK, array(__CLASS__, 'run_scheduled_rollup'));
        add_action(self::VIEW_FLUSH_CRON_HOOK, array(__CLASS__, 'run_scheduled_view_flush'));
        $is_admin_request = is_admin() && (!function_exists('wp_doing_ajax') || !wp_doing_ajax());
        if ($is_admin_request || (function_exists('wp_doing_cron') && wp_doing_cron())) {
            add_action('init', array(__CLASS__, 'maybe_schedule_rollup'), 30);
        }
    }

    public static function add_cron_schedules(array $schedules) {
        if (!isset($schedules[self::VIEW_BUFFER_SCHEDULE])) {
            $schedules[self::VIEW_BUFFER_SCHEDULE] = array(
                'interval' => 60,
                'display' => 'Every Minute (HS Deck Events)',
            );
        }
        return $schedules;
    }

    public static function maybe_schedule_rollup() {
        if (!function_exists('wp_next_scheduled') || !function_exists('wp_schedule_event')) {
            return;
        }
        if (!wp_next_scheduled(self::ROLLUP_CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::ROLLUP_CRON_HOOK);
        }
        if (!wp_next_scheduled(self::VIEW_FLUSH_CRON_HOOK)) {
            wp_schedule_event(time() + 60, self::VIEW_BUFFER_SCHEDULE, self::VIEW_FLUSH_CRON_HOOK);
        }
    }

    public static function run_scheduled_rollup() {
        self::rollup_old_days(self::DEFAULT_RETAIN_DAYS, 7);
    }

    public static function run_scheduled_view_flush() {
        self::flush_view_buffer(250);
    }

    public static function allowed_events() {
        return array(
            self::EVENT_DECK_VIEW,
            self::EVENT_DECK_COPY,
            self::EVENT_LIKE,
            self::EVENT_DISLIKE,
            self::EVENT_IMAGE_OPEN,
            self::EVENT_PROOF_OPEN,
            self::EVENT_ARCHETYPE_OPEN,
            self::EVENT_SOURCE_CLICK,
            self::EVENT_FILTER_APPLY,
            self::EVENT_STATS_SNAPSHOT,
        );
    }

    public static function install() {
        global $wpdb;

        $stored_version = get_option('unified_hs_deck_events_db_version');
        if ($stored_version === self::SCHEMA_VERSION) {
            return;
        }

        if ($stored_version !== '2' || !self::table_exists()) {
            $table = self::table_name();
            $charset_collate = $wpdb->get_charset_collate();

            $sql = "CREATE TABLE {$table} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                event_type VARCHAR(40) NOT NULL DEFAULT '',
                event_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                visitor_hash VARCHAR(64) NOT NULL DEFAULT '',
                source VARCHAR(120) NOT NULL DEFAULT '',
                context LONGTEXT NULL,
                PRIMARY KEY  (id),
                KEY event_time (event_time),
                KEY event_type_time (event_type, event_time),
                KEY post_event_time (post_id, event_type, event_time)
            ) {$charset_collate};";

            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta($sql);

            if (!self::drop_unused_indexes($table)) {
                return;
            }

            self::$table_exists_cache = null;
        }

        self::install_daily_table();
        if (!self::daily_table_exists()) {
            return;
        }

        update_option('unified_hs_deck_events_db_version', self::SCHEMA_VERSION, false);
    }

    public static function install_daily_table() {
        global $wpdb;

        $daily_table = self::daily_table_name();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$daily_table} (
            event_day DATE NOT NULL,
            post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            event_type VARCHAR(40) NOT NULL DEFAULT '',
            events INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY  (event_day, post_id, event_type),
            KEY event_type_day (event_type, event_day),
            KEY post_event_day (post_id, event_type, event_day)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        self::$daily_table_exists_cache = null;
    }

    /**
     * Atomically rolls up completed days strictly older than $retain_days into
     * manacost_deck_events_daily and deletes those rolled-up raw rows inside one
     * InnoDB transaction per day so totals remain invariant at every moment.
     */
    public static function rollup_old_days($retain_days = self::DEFAULT_RETAIN_DAYS, $max_days = 7) {
        global $wpdb;

        $result = array(
            'days_rolled' => 0,
            'rows_deleted' => 0,
            'last_day' => '',
            'error' => '',
        );

        $retain_days = max(7, (int) $retain_days);
        $max_days = max(1, min(366, (int) $max_days));

        if (!self::table_exists()) {
            return $result;
        }

        if (!self::daily_table_exists()) {
            self::install_daily_table();
            if (!self::daily_table_exists()) {
                $result['error'] = 'daily_table_missing';
                return $result;
            }
        }

        $lock_key = 'deck_events_rollup_lock';
        $lock_group = 'hs_decks_locks';
        $lock_ttl = 300;
        $lock_token = uniqid((string) getmypid() . ':', true);
        $has_ext_cache = function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache() && function_exists('wp_cache_add');
        if ($has_ext_cache) {
            if (!wp_cache_add($lock_key, $lock_token, $lock_group, $lock_ttl)) {
                $result['error'] = 'locked';
                return $result;
            }
        } elseif (function_exists('get_transient') && get_transient($lock_key)) {
            $result['error'] = 'locked';
            return $result;
        } elseif (function_exists('set_transient')) {
            set_transient($lock_key, $lock_token, $lock_ttl);
        }

        $in_tx = false;
        try {
            $raw_table = self::table_name();
            $daily_table = self::daily_table_name();
            $cutoff_day = gmdate('Y-m-d', current_time('timestamp') - ($retain_days * DAY_IN_SECONDS));
            $cutoff_dt = $cutoff_day . ' 00:00:00';

            for ($i = 0; $i < $max_days; $i++) {
                if ($i > 0) {
                    $current_owner = self::read_rollup_lock($has_ext_cache, $lock_key, $lock_group);
                    if ((string) $current_owner !== $lock_token) {
                        $result['error'] = 'lock_lost';
                        break;
                    }
                    if ($has_ext_cache) {
                        if (function_exists('wp_cache_set')) {
                            wp_cache_set($lock_key, $lock_token, $lock_group, $lock_ttl);
                        }
                    } elseif (function_exists('set_transient')) {
                        set_transient($lock_key, $lock_token, $lock_ttl);
                    }
                }

                $oldest = $wpdb->get_var($wpdb->prepare(
                    "SELECT MIN(event_time) FROM {$raw_table} WHERE event_time >= %s AND event_time < %s",
                    '1970-01-01 00:00:00',
                    $cutoff_dt
                ));
                if (!$oldest) {
                    break;
                }

                $day = self::normalize_date(substr((string) $oldest, 0, 10));
                if ($day === '' || $day >= $cutoff_day) {
                    break;
                }

                $day_start = $day . ' 00:00:00';
                $day_end = $day . ' 23:59:59';

                if ($wpdb->query('START TRANSACTION') === false) {
                    $result['error'] = 'transaction_start_failed';
                    break;
                }
                $in_tx = true;

                $inserted = $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$daily_table} (event_day, post_id, event_type, events)
                     SELECT %s, post_id, event_type, COUNT(*)
                     FROM {$raw_table}
                     WHERE event_time >= %s AND event_time <= %s
                     GROUP BY post_id, event_type
                     ON DUPLICATE KEY UPDATE events = events + VALUES(events)",
                    $day,
                    $day_start,
                    $day_end
                ));
                if ($inserted === false) {
                    $wpdb->query('ROLLBACK');
                    $in_tx = false;
                    $result['error'] = 'insert_failed';
                    break;
                }

                $deleted = $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$raw_table}
                     WHERE event_time >= %s AND event_time <= %s",
                    $day_start,
                    $day_end
                ));
                if ($deleted === false) {
                    $wpdb->query('ROLLBACK');
                    $in_tx = false;
                    $result['error'] = 'delete_failed';
                    break;
                }

                if ($wpdb->query('COMMIT') === false) {
                    $wpdb->query('ROLLBACK');
                    $in_tx = false;
                    $result['error'] = 'commit_failed';
                    break;
                }
                $in_tx = false;

                $result['days_rolled']++;
                $result['rows_deleted'] += (int) $deleted;
                $result['last_day'] = $day;
            }
        } finally {
            if ($in_tx) {
                $wpdb->query('ROLLBACK');
            }
            if ((string) self::read_rollup_lock($has_ext_cache, $lock_key, $lock_group) === $lock_token) {
                if ($has_ext_cache) {
                    if (function_exists('wp_cache_delete')) {
                        wp_cache_delete($lock_key, $lock_group);
                    }
                } elseif (function_exists('delete_transient')) {
                    delete_transient($lock_key);
                }
            }
        }

        return $result;
    }

    /**
     * Reads the current rollup lock value directly from the backing store,
     * bypassing the per-process object cache L1 map so concurrent workers'
     * lock takeovers are always observed.
     */
    private static function read_rollup_lock($has_ext_cache, $lock_key, $lock_group) {
        if ($has_ext_cache) {
            return function_exists('wp_cache_get') ? wp_cache_get($lock_key, $lock_group, true) : false;
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('_transient_' . $lock_key, 'options');
            wp_cache_delete('_transient_timeout_' . $lock_key, 'options');
        }
        return function_exists('get_transient') ? get_transient($lock_key) : false;
    }

    /**
     * dbDelta() never drops indexes. No query filters by visitor_hash, yet
     * visitor_event was the largest index and every frontend insert paid for it.
     * A failed drop leaves the version unchanged, so the next admin load retries.
     */
    private static function drop_unused_indexes($table) {
        global $wpdb;

        $exists = $wpdb->get_var($wpdb->prepare("SHOW INDEX FROM `{$table}` WHERE Key_name = %s", 'visitor_event'));
        if ($exists === null) {
            return true;
        }

        // Frontend inserts queue behind a waiting ALTER, so give up quickly.
        $lock_wait_timeout = (int) $wpdb->get_var('SELECT @@SESSION.lock_wait_timeout');
        $wpdb->query('SET SESSION lock_wait_timeout = 3');
        $dropped = $wpdb->query("ALTER TABLE `{$table}` DROP INDEX visitor_event, ALGORITHM=INPLACE, LOCK=NONE");
        $wpdb->query($wpdb->prepare('SET SESSION lock_wait_timeout = %d', $lock_wait_timeout));

        return $dropped !== false;
    }

    public static function record($post_id, $event_type, array $context = array(), $source = '') {
        global $wpdb;

        $event_type = sanitize_key((string) $event_type);
        if (!in_array($event_type, self::allowed_events(), true) || !self::table_exists()) {
            return false;
        }

        $post_id = absint($post_id);
        if ($post_id && get_post_type($post_id) !== 'hs_deck') {
            return false;
        }

        return false !== $wpdb->insert(
            self::table_name(),
            array(
                'post_id' => $post_id,
                'event_type' => $event_type,
                'event_time' => current_time('mysql'),
                'visitor_hash' => self::visitor_hash(),
                'source' => sanitize_text_field((string) $source),
                'context' => !empty($context) ? wp_json_encode(self::sanitize_context($context)) : null,
            ),
            array('%d', '%s', '%s', '%s', '%s', '%s')
        );
    }

    /**
     * Записывает несколько однотипных событий одним INSERT.
     * Возвращает число вставленных строк, 0 для пустого набора или false при
     * ошибке — вызывающий код может безопасно вернуться к record().
     */
    public static function record_batch(array $post_ids, $event_type, array $context = array(), $source = '') {
        global $wpdb;

        $event_type = sanitize_key((string) $event_type);
        if (!in_array($event_type, self::allowed_events(), true) || !self::table_exists()) {
            return false;
        }

        $unique_ids = array_values(array_filter(array_unique(array_map('absint', $post_ids))));
        if (empty($unique_ids)) {
            return 0;
        }

        if (function_exists('_prime_post_caches')) {
            _prime_post_caches($unique_ids, false, false);
        }

        $valid_ids = array();
        foreach ($unique_ids as $post_id) {
            if (get_post_type($post_id) !== 'hs_deck') {
                continue;
            }
            $valid_ids[] = $post_id;
        }

        if (empty($valid_ids)) {
            return 0;
        }

        $event_time = current_time('mysql');
        $visitor_hash = self::visitor_hash();
        $source = sanitize_text_field((string) $source);
        $context_json = !empty($context) ? wp_json_encode(self::sanitize_context($context)) : '';

        if ($event_type === self::EVENT_DECK_VIEW && $context_json === '' && self::enqueue_view_batch($valid_ids, $event_time, $visitor_hash, $source)) {
            return count($valid_ids);
        }

        $placeholders = array();
        $values = array();

        foreach ($valid_ids as $post_id) {
            $placeholders[] = "(%d, %s, %s, %s, %s, NULLIF(%s, ''))";
            $values[] = $post_id;
            $values[] = $event_type;
            $values[] = $event_time;
            $values[] = $visitor_hash;
            $values[] = $source;
            $values[] = $context_json;
        }

        $sql = 'INSERT INTO ' . self::table_name()
            . ' (post_id, event_type, event_time, visitor_hash, source, context) VALUES '
            . implode(', ', $placeholders);
        $prepared = $wpdb->prepare($sql, $values);

        return is_string($prepared) ? $wpdb->query($prepared) : false;
    }

    /**
     * Flushes Redis-buffered deck_view batches into MariaDB in bounded multi-row
     * INSERT statements to prevent frontend write contention and InnoDB deadlocks.
     */
    public static function flush_view_buffer($max_batches = 250) {
        $result = array(
            'batches_flushed' => 0,
            'rows_inserted' => 0,
            'error' => '',
        );

        $max_batches = max(1, min(1000, (int) $max_batches));
        $redis = self::redis_client();
        if (!$redis || !self::table_exists()) {
            return $result;
        }

        $lock_key = 'deck_events_view_flush_lock';
        $lock_group = 'hs_decks_locks';
        $lock_token = uniqid((string) getmypid() . ':', true);
        if (function_exists('wp_cache_add') && !wp_cache_add($lock_key, $lock_token, $lock_group, 90)) {
            $result['error'] = 'locked';
            return $result;
        }

        $key = self::view_buffer_key();
        $chunk_raw = array();
        $chunk_rows = array();
        $max_rows_per_insert = 150;

        try {
            for ($i = 0; $i < $max_batches; $i++) {
                $raw = $redis->lpop($key);
                if (!is_string($raw) || $raw === '') {
                    break;
                }

                $decoded = json_decode($raw, true);
                if (!is_array($decoded) || empty($decoded['ids']) || !is_array($decoded['ids'])) {
                    continue;
                }

                $event_time = isset($decoded['t']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $decoded['t']) === 1
                    ? (string) $decoded['t']
                    : current_time('mysql');
                $visitor_hash = isset($decoded['v']) ? substr((string) $decoded['v'], 0, 64) : '';
                $source = isset($decoded['s']) ? substr(sanitize_text_field((string) $decoded['s']), 0, 120) : 'feed';

                $batch_rows = array();
                foreach ($decoded['ids'] as $pid) {
                    $pid = absint($pid);
                    if ($pid > 0) {
                        $batch_rows[] = array($pid, $event_time, $visitor_hash, $source);
                    }
                }
                if (empty($batch_rows)) {
                    continue;
                }

                $chunk_raw[] = $raw;
                foreach ($batch_rows as $r) {
                    $chunk_rows[] = $r;
                }

                if (count($chunk_rows) >= $max_rows_per_insert) {
                    if (!self::insert_buffered_view_rows($chunk_rows)) {
                        self::requeue_view_batches($redis, $key, $chunk_raw);
                        $result['error'] = 'insert_failed';
                        return $result;
                    }
                    $result['batches_flushed'] += count($chunk_raw);
                    $result['rows_inserted'] += count($chunk_rows);
                    $chunk_raw = array();
                    $chunk_rows = array();
                }
            }

            if (!empty($chunk_rows)) {
                if (!self::insert_buffered_view_rows($chunk_rows)) {
                    self::requeue_view_batches($redis, $key, $chunk_raw);
                    $result['error'] = 'insert_failed';
                    return $result;
                }
                $result['batches_flushed'] += count($chunk_raw);
                $result['rows_inserted'] += count($chunk_rows);
            }
        } catch (\Throwable $e) {
            if (!empty($chunk_raw)) {
                self::requeue_view_batches($redis, $key, $chunk_raw);
            }
            $result['error'] = 'exception';
        } finally {
            if (function_exists('wp_cache_delete') && (string) self::read_rollup_lock(true, $lock_key, $lock_group) === $lock_token) {
                wp_cache_delete($lock_key, $lock_group);
            }
        }

        return $result;
    }

    private static function enqueue_view_batch(array $valid_ids, $event_time, $visitor_hash, $source) {
        $redis = self::redis_client();
        if (!$redis) {
            return false;
        }

        $payload = wp_json_encode(array(
            'ids' => array_values($valid_ids),
            't' => (string) $event_time,
            'v' => substr((string) $visitor_hash, 0, 64),
            's' => substr((string) $source, 0, 120),
        ));
        if (!is_string($payload) || $payload === '') {
            return false;
        }

        $key = self::view_buffer_key();
        $accepted = false;
        try {
            $len = $redis->llen($key);
            if ($len === false || (int) $len >= self::VIEW_BUFFER_MAX_ITEMS) {
                return false;
            }
            $accepted = (int) $redis->rpush($key, $payload) > 0;
            if ($accepted) {
                $redis->expire($key, DAY_IN_SECONDS);
            }
        } catch (\Throwable $e) {
            // An EXPIRE failure after a confirmed RPUSH must not trigger SQL fallback.
        }
        return $accepted;
    }

    private static function insert_buffered_view_rows(array $rows) {
        global $wpdb;

        $placeholders = array();
        $values = array();
        foreach ($rows as $row) {
            $placeholders[] = '(%d, %s, %s, %s, %s, NULL)';
            $values[] = $row[0];
            $values[] = self::EVENT_DECK_VIEW;
            $values[] = $row[1];
            $values[] = $row[2];
            $values[] = $row[3];
        }

        $sql = 'INSERT INTO ' . self::table_name()
            . ' (post_id, event_type, event_time, visitor_hash, source, context) VALUES '
            . implode(', ', $placeholders);
        $prepared = $wpdb->prepare($sql, $values);

        return is_string($prepared) && false !== $wpdb->query($prepared);
    }

    private static function requeue_view_batches($redis, $key, array $raw_items) {
        try {
            for ($idx = count($raw_items) - 1; $idx >= 0; $idx--) {
                $redis->lpush($key, $raw_items[$idx]);
            }
            $redis->expire($key, DAY_IN_SECONDS);
        } catch (\Throwable $e) {
            // Best-effort requeue; ignore secondary Redis failure.
        }
    }

    private static function redis_client() {
        global $wp_object_cache;

        if (!function_exists('wp_using_ext_object_cache') || !wp_using_ext_object_cache()) {
            return null;
        }
        if (!is_object($wp_object_cache) || !method_exists($wp_object_cache, 'redis_instance')) {
            return null;
        }
        if (method_exists($wp_object_cache, 'redis_status') && !$wp_object_cache->redis_status()) {
            return null;
        }

        try {
            $redis = $wp_object_cache->redis_instance();
        } catch (\Throwable $e) {
            return null;
        }

        if (
            !is_object($redis)
            || !is_callable(array($redis, 'rpush'))
            || !is_callable(array($redis, 'lpop'))
            || !is_callable(array($redis, 'lpush'))
            || !is_callable(array($redis, 'llen'))
            || !is_callable(array($redis, 'expire'))
        ) {
            return null;
        }

        return $redis;
    }

    private static function view_buffer_key() {
        global $wp_object_cache, $wpdb;

        if (is_object($wp_object_cache) && method_exists($wp_object_cache, 'build_key')) {
            return (string) $wp_object_cache->build_key('view_buffer', 'hs_decks_buffer');
        }

        return $wpdb->prefix . 'hs_decks_view_buffer';
    }

    public static function record_stats_snapshot($post_id, $source = 'rest') {
        $post_id = absint($post_id);
        if (!$post_id || get_post_type($post_id) !== 'hs_deck') {
            return false;
        }

        $games = absint(get_post_meta($post_id, '_deck_games', true));
        $wins = absint(get_post_meta($post_id, '_deck_wins', true));
        $losses = absint(get_post_meta($post_id, '_deck_losses', true));
        $winrate = str_replace(',', '.', (string) get_post_meta($post_id, '_deck_winrate', true));
        $winrate = is_numeric($winrate) ? (float) $winrate : 0;

        if ($games <= 0 && ($wins + $losses) > 0) {
            $games = $wins + $losses;
        }

        if ($games <= 0 && $winrate <= 0) {
            return false;
        }

        return self::record($post_id, self::EVENT_STATS_SNAPSHOT, array(
            'games' => $games,
            'wins' => $wins,
            'losses' => $losses,
            'winrate' => round(max(0, min(100, $winrate)), 2),
            'snapshot_date' => current_time('Y-m-d'),
        ), $source);
    }

    public static function counts_by_post($from = '', $to = '', array $event_types = array()) {
        global $wpdb;

        $has_raw = self::table_exists();
        $has_daily = self::daily_table_exists();
        if (!$has_raw && !$has_daily) {
            return array();
        }

        $event_types = array_values(array_intersect(array_map('sanitize_key', $event_types), self::allowed_events()));
        $counts = array();

        if ($has_raw) {
            $where = array('post_id > 0');
            $params = array();
            self::append_period_where($where, $params, $from, $to);

            if (!empty($event_types)) {
                $where[] = 'event_type IN (' . implode(',', array_fill(0, count($event_types), '%s')) . ')';
                $params = array_merge($params, $event_types);
            }

            $sql = "SELECT post_id, event_type, COUNT(*) AS events
                 FROM " . self::table_name() . "
                 WHERE " . implode(' AND ', $where) . "
                 GROUP BY post_id, event_type";

            if (!empty($params)) {
                $sql = $wpdb->prepare($sql, $params);
            }

            $rows = $wpdb->get_results($sql, ARRAY_A);
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $post_id = absint($row['post_id']);
                    $event_type = sanitize_key($row['event_type']);
                    if (!$post_id || $event_type === '') {
                        continue;
                    }
                    if (!isset($counts[$post_id])) {
                        $counts[$post_id] = array();
                    }
                    $counts[$post_id][$event_type] = (isset($counts[$post_id][$event_type]) ? $counts[$post_id][$event_type] : 0) + absint($row['events']);
                }
            }
        }

        if ($has_daily) {
            $where = array('post_id > 0');
            $params = array();
            self::append_daily_period_where($where, $params, $from, $to);

            if (!empty($event_types)) {
                $where[] = 'event_type IN (' . implode(',', array_fill(0, count($event_types), '%s')) . ')';
                $params = array_merge($params, $event_types);
            }

            $sql = "SELECT post_id, event_type, SUM(events) AS events
                 FROM " . self::daily_table_name() . "
                 WHERE " . implode(' AND ', $where) . "
                 GROUP BY post_id, event_type";

            if (!empty($params)) {
                $sql = $wpdb->prepare($sql, $params);
            }

            $rows = $wpdb->get_results($sql, ARRAY_A);
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $post_id = absint($row['post_id']);
                    $event_type = sanitize_key($row['event_type']);
                    if (!$post_id || $event_type === '') {
                        continue;
                    }
                    if (!isset($counts[$post_id])) {
                        $counts[$post_id] = array();
                    }
                    $counts[$post_id][$event_type] = (isset($counts[$post_id][$event_type]) ? $counts[$post_id][$event_type] : 0) + absint($row['events']);
                }
            }
        }

        return $counts;
    }

    public static function summary_counts($from = '', $to = '') {
        global $wpdb;

        $has_raw = self::table_exists();
        $has_daily = self::daily_table_exists();
        if (!$has_raw && !$has_daily) {
            return array();
        }

        $counts = array_fill_keys(self::allowed_events(), 0);

        if ($has_raw) {
            $where = array();
            $params = array();
            self::append_period_where($where, $params, $from, $to);

            $sql = "SELECT event_type, COUNT(*) AS events FROM " . self::table_name();
            if (!empty($where)) {
                $sql .= ' WHERE ' . implode(' AND ', $where);
            }
            $sql .= ' GROUP BY event_type';

            if (!empty($params)) {
                $sql = $wpdb->prepare($sql, $params);
            }

            $rows = $wpdb->get_results($sql, ARRAY_A);
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $type = sanitize_key($row['event_type']);
                    if (isset($counts[$type])) {
                        $counts[$type] += absint($row['events']);
                    }
                }
            }
        }

        if ($has_daily) {
            $where = array();
            $params = array();
            self::append_daily_period_where($where, $params, $from, $to);

            $sql = "SELECT event_type, SUM(events) AS events FROM " . self::daily_table_name();
            if (!empty($where)) {
                $sql .= ' WHERE ' . implode(' AND ', $where);
            }
            $sql .= ' GROUP BY event_type';

            if (!empty($params)) {
                $sql = $wpdb->prepare($sql, $params);
            }

            $rows = $wpdb->get_results($sql, ARRAY_A);
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $type = sanitize_key($row['event_type']);
                    if (isset($counts[$type])) {
                        $counts[$type] += absint($row['events']);
                    }
                }
            }
        }

        return $counts;
    }

    public static function daily_counts($from = '', $to = '', $event_type = '') {
        global $wpdb;

        $has_raw = self::table_exists();
        $has_daily = self::daily_table_exists();
        if (!$has_raw && !$has_daily) {
            return array();
        }

        $event_type = sanitize_key((string) $event_type);
        $valid_type = ($event_type !== '' && in_array($event_type, self::allowed_events(), true)) ? $event_type : '';
        $merged = array();

        if ($has_raw) {
            $where = array();
            $params = array();
            self::append_period_where($where, $params, $from, $to);
            if ($valid_type !== '') {
                $where[] = 'event_type = %s';
                $params[] = $valid_type;
            }

            $sql = "SELECT DATE(event_time) AS event_day, event_type, COUNT(*) AS events
                 FROM " . self::table_name();
            if (!empty($where)) {
                $sql .= ' WHERE ' . implode(' AND ', $where);
            }
            $sql .= ' GROUP BY DATE(event_time), event_type ORDER BY event_day ASC';

            if (!empty($params)) {
                $sql = $wpdb->prepare($sql, $params);
            }

            $rows = $wpdb->get_results($sql, ARRAY_A);
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $day = (string) $row['event_day'];
                    $type = sanitize_key($row['event_type']);
                    $key = $day . '|' . $type;
                    if (!isset($merged[$key])) {
                        $merged[$key] = array(
                            'event_day' => $day,
                            'event_type' => $type,
                            'events' => 0,
                        );
                    }
                    $merged[$key]['events'] += absint($row['events']);
                }
            }
        }

        if ($has_daily) {
            $where = array();
            $params = array();
            self::append_daily_period_where($where, $params, $from, $to);
            if ($valid_type !== '') {
                $where[] = 'event_type = %s';
                $params[] = $valid_type;
            }

            $sql = "SELECT event_day, event_type, SUM(events) AS events
                 FROM " . self::daily_table_name();
            if (!empty($where)) {
                $sql .= ' WHERE ' . implode(' AND ', $where);
            }
            $sql .= ' GROUP BY event_day, event_type ORDER BY event_day ASC';

            if (!empty($params)) {
                $sql = $wpdb->prepare($sql, $params);
            }

            $rows = $wpdb->get_results($sql, ARRAY_A);
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $day = (string) $row['event_day'];
                    $type = sanitize_key($row['event_type']);
                    $key = $day . '|' . $type;
                    if (!isset($merged[$key])) {
                        $merged[$key] = array(
                            'event_day' => $day,
                            'event_type' => $type,
                            'events' => 0,
                        );
                    }
                    $merged[$key]['events'] += absint($row['events']);
                }
            }
        }

        ksort($merged);
        return array_values($merged);
    }

    public static function daily_counts_for_archetype($term_id, $from, $to, $event_type = self::EVENT_DECK_COPY) {
        $term_id = absint($term_id);
        $counts = self::daily_counts_for_archetypes(array($term_id), $from, $to, $event_type);
        $rows = array();
        foreach ($counts[$term_id] ?? array() as $day => $events) {
            $rows[] = array('event_day' => $day, 'events' => $events);
        }
        return $rows;
    }

    /** @return array<int,array<string,int>> Event totals indexed by archetype and day. */
    public static function daily_counts_for_archetypes(array $term_ids, $from, $to, $event_type = self::EVENT_DECK_COPY): array {
        global $wpdb;

        $term_ids = array_unique(array_filter(array_map('absint', $term_ids)));
        $event_type = sanitize_key($event_type);
        $from = self::normalize_date($from);
        $to = self::normalize_date($to);
        $has_raw = self::table_exists();
        $has_daily = self::daily_table_exists();
        if (!$term_ids || $from === '' || $to === '' || !taxonomy_exists('deck_archetype') || !in_array($event_type, self::allowed_events(), true)) {
            return array();
        }

        $queries = array();
        $params = array_merge(array('deck_archetype'), $term_ids, array($event_type));
        if ($has_raw) {
            $queries[] = $wpdb->prepare(
                "SELECT tt.term_id, DATE(e.event_time) AS event_day, COUNT(*) AS events
                 FROM " . self::table_name() . " e
                 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = e.post_id
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                 WHERE tt.taxonomy = %s
                   AND tt.term_id IN (" . implode(',', array_fill(0, count($term_ids), '%d')) . ")
                   AND e.event_type = %s
                   AND e.event_time >= %s
                   AND e.event_time <= %s
                 GROUP BY tt.term_id, DATE(e.event_time)",
                array_merge($params, array($from . ' 00:00:00', $to . ' 23:59:59'))
            );
        }

        if ($has_daily) {
            $queries[] = $wpdb->prepare(
                "SELECT tt.term_id, e.event_day, SUM(e.events) AS events
                 FROM " . self::daily_table_name() . " e
                 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = e.post_id
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                 WHERE tt.taxonomy = %s
                   AND tt.term_id IN (" . implode(',', array_fill(0, count($term_ids), '%d')) . ")
                   AND e.event_type = %s
                   AND e.event_day >= %s
                   AND e.event_day <= %s
                 GROUP BY tt.term_id, e.event_day",
                array_merge($params, array($from, $to))
            );
        }

        $merged = array();
        foreach ($queries as $sql) {
            $rows = $wpdb->get_results($sql, ARRAY_A);
            foreach ((array) $rows as $row) {
                $id = (int) $row['term_id'];
                $day = (string) $row['event_day'];
                $merged[$id][$day] = ($merged[$id][$day] ?? 0) + absint($row['events']);
            }
        }
        foreach (array_keys($merged) as $id) {
            ksort($merged[$id]);
        }
        return $merged;
    }

    public static function review_score(array $events, $games = 0, $published_ts = 0) {
        $weights = apply_filters('unified_hs_review_score_weights', array(
            self::EVENT_DECK_VIEW => 0.15,
            self::EVENT_DECK_COPY => 4.0,
            self::EVENT_LIKE => 3.0,
            self::EVENT_DISLIKE => -2.0,
            self::EVENT_IMAGE_OPEN => 0.75,
            self::EVENT_PROOF_OPEN => 1.0,
            self::EVENT_SOURCE_CLICK => 1.0,
            'games' => 0.05,
            'freshness' => 3.0,
        ));

        $score = 0.0;
        foreach (self::allowed_events() as $event_type) {
            if (!isset($weights[$event_type])) {
                continue;
            }
            $score += (float) $weights[$event_type] * absint(isset($events[$event_type]) ? $events[$event_type] : 0);
        }
        $score += (float) $weights['games'] * absint($games);

        $published_ts = absint($published_ts);
        if ($published_ts > 0) {
            $age_days = max(0, floor((current_time('timestamp') - $published_ts) / DAY_IN_SECONDS));
            $score += max(0, (float) $weights['freshness'] - min((float) $weights['freshness'], $age_days * 0.15));
        }

        return round($score, 2);
    }

    public static function event_value(array $events, $event_type) {
        $event_type = sanitize_key($event_type);
        return absint(isset($events[$event_type]) ? $events[$event_type] : 0);
    }

    private static function append_period_where(array &$where, array &$params, $from, $to) {
        $from = self::normalize_date($from);
        $to = self::normalize_date($to);

        if ($from !== '') {
            $where[] = 'event_time >= %s';
            $params[] = $from . ' 00:00:00';
        }
        if ($to !== '') {
            $where[] = 'event_time <= %s';
            $params[] = $to . ' 23:59:59';
        }
    }

    private static function append_daily_period_where(array &$where, array &$params, $from, $to) {
        $from = self::normalize_date($from);
        $to = self::normalize_date($to);

        if ($from !== '') {
            $where[] = 'event_day >= %s';
            $params[] = $from;
        }
        if ($to !== '') {
            $where[] = 'event_day <= %s';
            $params[] = $to;
        }
    }

    private static function normalize_date($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        $date = DateTime::createFromFormat('Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $value : '';
    }

    private static function sanitize_context(array $context) {
        $clean = array();
        foreach ($context as $key => $value) {
            $key = sanitize_key((string) $key);
            if ($key === '') {
                continue;
            }
            if (is_array($value)) {
                $clean[$key] = array_map('sanitize_text_field', array_map('strval', $value));
            } else {
                $clean[$key] = sanitize_text_field((string) $value);
            }
        }
        return $clean;
    }

    private static function visitor_hash() {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';

        return hash('sha256', $ip . '|' . $ua);
    }

    private static function table_exists() {
        global $wpdb;

        if (self::$table_exists_cache !== null) {
            return self::$table_exists_cache;
        }

        $table = self::table_name();
        $cache_key = 'table_exists_' . $table;
        if (function_exists('wp_cache_get') && wp_cache_get($cache_key, 'hs_decks_schema') === '1') {
            self::$table_exists_cache = true;
            return true;
        }

        self::$table_exists_cache = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
        if (self::$table_exists_cache && function_exists('wp_cache_set')) {
            wp_cache_set($cache_key, '1', 'hs_decks_schema', HOUR_IN_SECONDS);
        }
        return self::$table_exists_cache;
    }

    private static function daily_table_exists() {
        global $wpdb;

        if (self::$daily_table_exists_cache !== null) {
            return self::$daily_table_exists_cache;
        }

        $table = self::daily_table_name();
        $cache_key = 'table_exists_' . $table;
        if (function_exists('wp_cache_get') && wp_cache_get($cache_key, 'hs_decks_schema') === '1') {
            self::$daily_table_exists_cache = true;
            return true;
        }

        self::$daily_table_exists_cache = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
        if (self::$daily_table_exists_cache && function_exists('wp_cache_set')) {
            wp_cache_set($cache_key, '1', 'hs_decks_schema', HOUR_IN_SECONDS);
        }
        return self::$daily_table_exists_cache;
    }
}
