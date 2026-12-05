<?php
/**
 * Ссылка на Twitch-канал стримера в карточке колоды.
 *
 * Логин берётся только из проверенных данных, а не угадывается по имени:
 *  1. мета `_deck_twitch_login`, которую импорт (Deckview) передаёт для колод
 *     стримеров HSReplay;
 *  2. справочник стримеров HSGuru из публичного Data API
 *     (`api.kolodahearthstone.com/v1/hsguru/streamers`): имя на сайте →
 *     Twitch-логин. Справочник обновляется по WP-cron и хранится в
 *     неавтозагружаемой опции; рендер карточки в сеть не ходит.
 * Нет логина — имя остаётся обычным текстом.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Unified_HS_Twitch_Directory {
    const CRON_HOOK = 'unified_hs_refresh_twitch_directory';
    const OPTION = 'hs_decks_twitch_directory';
    const UPDATED_ACTION = 'unified_hs_twitch_directory_updated';
    const META_KEY = '_deck_twitch_login';
    const API_URL = 'https://api.kolodahearthstone.com/v1/hsguru/streamers';
    const MAX_BODY = 2097152;
    const PAGE_SIZE = 100;
    const MAX_PAGES = 30;
    const CHANNEL_BASE = 'https://www.twitch.tv/';

    private static $stored = null;

    public static function init() {
        add_action('init', array(__CLASS__, 'register_meta'));
        add_action('init', array(__CLASS__, 'ensure_schedule'));
        add_action(self::CRON_HOOK, array(__CLASS__, 'refresh'));
    }

    public static function register_meta() {
        register_post_meta('hs_deck', self::META_KEY, array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => false,
            'sanitize_callback' => array(__CLASS__, 'sanitize_login'),
            'auth_callback' => static function () {
                return current_user_can('edit_posts');
            },
        ));
    }

    public static function ensure_schedule() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    /**
     * Twitch-логин: 4–25 латинских букв, цифр и подчёркиваний. Остальное — пусто.
     */
    public static function sanitize_login($value) {
        $login = strtolower(trim((string) $value));
        return preg_match('/^[a-z0-9_]{4,25}$/', $login) ? $login : '';
    }

    public static function channel_url($login) {
        $login = self::sanitize_login($login);
        return $login === '' ? '' : self::CHANNEL_BASE . $login;
    }

    /**
     * Логин канала для карточки колоды: сначала мета колоды, затем справочник по имени.
     */
    public static function login_for_deck($post_id, $streamer_name) {
        $login = self::sanitize_login(get_post_meta(absint($post_id), self::META_KEY, true));
        if ($login !== '') {
            return $login;
        }

        return self::login_for_name($streamer_name);
    }

    public static function login_for_name($streamer_name) {
        $key = self::name_key($streamer_name);
        if ($key === '') {
            return '';
        }

        $stored = self::stored();
        return isset($stored['names'][$key]) ? self::sanitize_login($stored['names'][$key]) : '';
    }

    public static function name_key($name) {
        $name = trim(html_entity_decode(wp_strip_all_tags((string) $name), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    }

    /**
     * Перечитывает справочник целиком. Неполный или пустой ответ не затирает
     * прежние данные, чтобы сбой Data API не убирал ссылки с карточек.
     */
    public static function refresh() {
        $rows = array();
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = self::fetch_page($page * self::PAGE_SIZE);
            if ($data === null) {
                return false;
            }
            $rows = array_merge($rows, $data);
            if (count($data) < self::PAGE_SIZE) {
                break;
            }
        }

        $names = self::build_index($rows);
        if (empty($names)) {
            return false;
        }

        $stored = self::stored();
        $previous_hash = isset($stored['hash']) ? (string) $stored['hash'] : '';
        ksort($names);
        $stored = array(
            'names' => $names,
            'hash' => md5(wp_json_encode($names)),
            'fetched_at' => time(),
        );
        update_option(self::OPTION, $stored, false);
        self::$stored = $stored;

        if ($stored['hash'] !== $previous_hash) {
            // Ссылки входят в кэшированный HTML ленты.
            do_action(self::UPDATED_ACTION);
        }

        return true;
    }

    /**
     * Ключ — имя в нижнем регистре (отображаемое имя и логин), значение — логин.
     *
     * @param array<int, mixed> $rows Строки /v1/hsguru/streamers.
     * @return array<string, string>
     */
    public static function build_index(array $rows) {
        $names = array();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $login = self::sanitize_login(isset($row['login']) ? $row['login'] : '');
            if ($login === '') {
                continue;
            }
            foreach (array(isset($row['display_name']) ? $row['display_name'] : '', $login) as $name) {
                $key = self::name_key(sanitize_text_field((string) $name));
                if ($key !== '' && !isset($names[$key])) {
                    $names[$key] = $login;
                }
            }
        }

        return $names;
    }

    /**
     * Одна страница справочника; null — сеть, статус, тип или JSON не те.
     *
     * @return array<int, mixed>|null
     */
    private static function fetch_page($offset) {
        $response = wp_safe_remote_get(
            add_query_arg(array('limit' => self::PAGE_SIZE, 'offset' => absint($offset)), self::API_URL),
            array(
                'timeout' => 10,
                'redirection' => 0,
                'limit_response_size' => self::MAX_BODY,
                'headers' => array('Accept' => 'application/json'),
                'user-agent' => 'hs-manacost-decks/1.0 (+https://hs-manacost.ru)',
            )
        );
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        return is_array($data) && isset($data['data']) && is_array($data['data']) ? $data['data'] : null;
    }

    /** Сбрасывает кэш процесса; нужен тестам после записи опции. */
    public static function flush_runtime_cache() {
        self::$stored = null;
    }

    private static function stored() {
        if (self::$stored === null) {
            $stored = get_option(self::OPTION, array());
            if (!is_array($stored)) {
                $stored = array();
            }
            if (!isset($stored['names']) || !is_array($stored['names'])) {
                $stored['names'] = array();
            }
            self::$stored = $stored;
        }

        return self::$stored;
    }
}
