<?php
/**
 * Чтение каталога генератора. Одна база и общий кэш маны, наборов и форматов карт.
 */

defined('ABSPATH') || exit;

final class HS_Decks_Card_Catalog {
    /** A failed generator query makes the fallback format valid only for this request. */
    private static bool $format_query_failed = false;

    public static function can_cache_formats(): bool {
        return !self::$format_query_failed;
    }

    /**
     * Стоимость маны карт по dbfId из базы карт генератора (кэш на сутки).
     *
     * @return array<int, int>
     */
    public static function get_card_mana_map() {
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        $cached = get_transient('hs_decks_card_mana_v1');
        if (is_array($cached)) {
            $map = $cached;
            return $map;
        }

        $map = array();
        $db = self::get_kolodahs_generator_db();
        $rows = $db ? $db->get_results('SELECT dbf, mana FROM cards', ARRAY_A) : array();
        foreach ((array) $rows as $row) {
            $dbf = isset($row['dbf']) ? absint($row['dbf']) : 0;
            $mana = isset($row['mana']) ? trim((string) $row['mana']) : '';
            if ($dbf && $mana !== '' && ctype_digit($mana)) {
                $map[$dbf] = (int) $mana;
            }
        }
        if (empty($map)) {
            // Нет базы карт — без кривой маны; повторим в следующем запросе.
            $map = null;
            return array();
        }
        set_transient('hs_decks_card_mana_v1', $map, DAY_IN_SECONDS);

        return $map;
    }

    private static function get_kolodahs_generator_db() {
        static $db = null;
        static $checked = false;

        if ($checked) {
            return $db;
        }
        $checked = true;

        if (!class_exists('wpdb')) {
            return null;
        }

        $config_path = (string) apply_filters(
            'hs_decks_kolodahs_db_config_path',
            '/var/www/koloda/data/www/kolodahs.ru/config/db.php'
        );
        if ($config_path === '' || !is_readable($config_path)) {
            return null;
        }

        $config = include $config_path;
        if (!is_array($config) || empty($config['dsn']) || empty($config['username'])) {
            return null;
        }

        $dsn = (string) $config['dsn'];
        $host = 'localhost';
        $dbname = 'generator';
        if (preg_match('/(?:^|;)host=([^;]+)/', $dsn, $host_match)) {
            $host = $host_match[1];
        }
        if (preg_match('/(?:^|;)dbname=([^;]+)/', $dsn, $db_match)) {
            $dbname = $db_match[1];
        }

        $candidate = new wpdb(
            (string) $config['username'],
            isset($config['password']) ? (string) $config['password'] : '',
            $dbname,
            $host
        );
        $candidate->suppress_errors(true);
        $has_cards = $candidate->get_var("SHOW TABLES LIKE 'cards'");
        if ($has_cards !== 'cards') {
            self::$format_query_failed = true;
            return null;
        }

        $db = $candidate;
        return $db;
    }

    public static function get_standard_deck_set_map() {
        static $set_map = null;
        if (is_array($set_map)) {
            return $set_map;
        }

        $sets = array();
        $db = self::get_kolodahs_generator_db();
        if ($db) {
            $raw_sets = (string) $db->get_var(
                "SELECT option_value FROM options WHERE option_name IN ('hs_standard_sets', 'standard_sets', 'current_standard_sets') ORDER BY FIELD(option_name, 'hs_standard_sets', 'standard_sets', 'current_standard_sets') LIMIT 1"
            );
            if (!empty($db->last_error)) {
                self::$format_query_failed = true;
            } elseif ($raw_sets !== '') {
                $decoded = json_decode($raw_sets, true);
                if (is_array($decoded)) {
                    $sets = $decoded;
                } else {
                    $sets = preg_split('/[\s,;|]+/', $raw_sets);
                }
            }
        }

        $sets = (array) apply_filters('hs_decks_standard_sets', $sets);
        $set_map = array();
        foreach ($sets as $set) {
            $key = strtoupper(trim((string) $set));
            if ($key !== '') {
                $set_map[$key] = true;
            }
        }

        return $set_map;
    }

    private static function get_generator_all_card_format_rows() {
        if (self::$format_query_failed) {
            return array();
        }

        $cache_key = 'hs_generator_all_card_sets_v1';
        $cached = get_transient($cache_key);
        if (is_array($cached) && $cached) {
            return $cached;
        }

        $db = self::get_kolodahs_generator_db();
        if (!$db) {
            return array();
        }

        $rows = $db->get_results(
            "SELECT c.dbf, c.`set`, CASE WHEN cc.dbf IS NULL THEN 0 ELSE 1 END AS is_core
             FROM cards c
             LEFT JOIN corecard cc ON cc.dbf = c.dbf",
            ARRAY_A
        );
        $map = array();
        foreach ((array) $rows as $row) {
            $dbf = isset($row['dbf']) ? absint($row['dbf']) : 0;
            if (!$dbf) {
                continue;
            }
            $map[$dbf] = array(
                'set' => isset($row['set']) ? strtoupper(trim((string) $row['set'])) : '',
                'is_core' => !empty($row['is_core']),
            );
        }

        // Не повторяем сбой на каждой колоде страницы. Следующий запрос попробует снова.
        if (!$map || !empty($db->last_error)) {
            self::$format_query_failed = true;
            return array();
        }
        set_transient($cache_key, $map, 24 * HOUR_IN_SECONDS);
        return $map;
    }

    public static function get_generator_card_format_rows(array $dbf_ids) {
        $dbf_ids = array_values(array_unique(array_filter(array_map('absint', $dbf_ids))));
        if (empty($dbf_ids)) {
            return array();
        }

        $all_rows = self::get_generator_all_card_format_rows();
        if (empty($all_rows)) {
            return array();
        }

        $rows = array();
        foreach ($dbf_ids as $dbf_id) {
            if (isset($all_rows[$dbf_id])) {
                $rows[$dbf_id] = $all_rows[$dbf_id];
            }
        }

        return $rows;
    }

    /** @return array<int, array<string, string>> Свойства карт основной колоды по dbfId. */
    public static function get_deck_style_cards(array $ids) {
        $ids = array_unique(array_filter(array_map('absint', $ids)));
        if (!$ids || count($ids) > 40) {
            return array();
        }
        $db = self::get_kolodahs_generator_db();
        if (!$db) {
            return array();
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $db->get_results($db->prepare(
            "SELECT dbf, card_id, mana, type, mechanics, description FROM cards WHERE dbf IN ($placeholders) ORDER BY id LIMIT 200",
            array_values($ids)
        ), ARRAY_A);
        return array_column((array) $rows, null, 'dbf');
    }
}
