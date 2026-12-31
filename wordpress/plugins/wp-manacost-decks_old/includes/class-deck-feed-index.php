<?php
/**
 * Индекс ленты колод: значения для сортировки/фильтров и режим колоды.
 *
 * Лента сортирует и фильтрует колоды SQL-запросом по post meta, а карточка
 * показывает статистику из HS_Decks_Manager::get_deck_stats(): победы и
 * поражения либо введённые редактором «игры/винрейт». Колоды из deckview
 * приходят только с победами и поражениями, поэтому храним отдельные ключи
 * ровно с теми числами, что видны на карточке.
 *
 * Фильтр режима читает таксономию deck_mode, а значок режима на карточке
 * определяется по коду колоды. Термин Стандарт/Вольный приводим к коду, когда
 * код колоды меняется (deckview ставит термин раньше кода); ручной выбор
 * редактора при обычном сохранении не трогаем. Потасовку и колоды с несколькими
 * режимами не трогаем никогда.
 *
 * Старые колоды заполняет `wp hs-decks feed-index`. Там Стандарт ставится только
 * после проверки карт по базе сетов генератора: у старых колод байт формата
 * «Стандарт» не означает, что карты не ушли в Вольный.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Unified_HS_Deck_Feed_Index {
    const GAMES_META = HS_Decks_Manager::FEED_SORT_GAMES_META;
    const WINRATE_META = HS_Decks_Manager::FEED_SORT_WINRATE_META;
    const RANK_META = HS_Decks_Manager::FEED_SORT_RANK_META;
    /** Колода без места стоит после всех мест и не попадает в отбор «Топ-100». */
    const NO_RANK = 999999;

    const STATS_SOURCE_META_KEYS = array(
        '_deck_wins',
        '_deck_losses',
        '_deck_games',
        '_deck_winrate',
        '_deck_win_loss',
        '_deck_stats',
        '_deck_peak',
    );

    const SYNCED_MODE_SLUGS = array('standart', 'volnyj');
    const CODE_MODE_SOURCES = array('deck_code', 'generator_set_validation');

    /** @var array<int, true> Колоды, которые сейчас удаляются: их meta не пересчитываем. */
    private static $deleting = array();

    public static function init() {
        add_action('added_post_meta', array(__CLASS__, 'on_meta_change'), 20, 3);
        add_action('updated_post_meta', array(__CLASS__, 'on_meta_change'), 20, 3);
        add_action('delete_post_meta', array(__CLASS__, 'on_before_delete_meta'), 20, 3);
        add_action('deleted_post_meta', array(__CLASS__, 'on_meta_change'), 20, 3);
        add_action('set_object_terms', array(__CLASS__, 'on_archetype_change'), 20, 4);
        add_action('save_post_hs_deck', array(__CLASS__, 'on_save_post'), 30);
        add_action('before_delete_post', array(__CLASS__, 'on_before_delete_post'), 1);
        add_action('deleted_post', array(__CLASS__, 'on_deleted_post'));

        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            WP_CLI::add_command('hs-decks feed-index', array(__CLASS__, 'cli_reindex'));
        }
    }

    public static function on_before_delete_meta($meta_ids, $post_id, $meta_key) {
        if ($meta_key === Unified_HS_Auto_Tags::META_KEY && $post_id && !isset(self::$deleting[$post_id]) && get_post_type($post_id) === 'hs_deck') {
            Unified_HS_Auto_Tags::clear_auto_terms($post_id);
        }
    }

    /** REST и детектор могут назначить архетип уже после сохранения кода. */
    public static function on_archetype_change($post_id, $terms, $term_ids, $taxonomy) {
        if ($taxonomy === 'deck_archetype' && !isset(self::$deleting[$post_id]) && get_post_type($post_id) === 'hs_deck') {
            Unified_HS_Auto_Tags::sync_terms($post_id);
        }
    }

    public static function on_meta_change($meta_id, $post_id, $meta_key) {
        $post_id = absint($post_id);
        if (!$post_id || isset(self::$deleting[$post_id]) || get_post_type($post_id) !== 'hs_deck') {
            return;
        }

        if ($meta_key === '_deck_code') {
            self::sync_mode($post_id, false);
        }
        if (in_array($meta_key, array('_deck_code', '_custom_tags', '_dust_cost'), true)) {
            Unified_HS_Auto_Tags::sync_terms($post_id, $meta_key !== '_custom_tags');
        } elseif (in_array($meta_key, self::STATS_SOURCE_META_KEYS, true)) {
            self::sync_stats($post_id, false);
        }
    }

    /** Новая колода без статистики сразу получает нули и видна в сортировках. */
    public static function on_save_post($post_id) {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        self::sync_stats($post_id, false);
    }

    public static function on_before_delete_post($post_id) {
        self::$deleting[absint($post_id)] = true;
    }

    public static function on_deleted_post($post_id) {
        unset(self::$deleting[absint($post_id)]);
    }

    /**
     * @return array{stats: bool, mode: array{0: string, 1: string}|null, unvalidated: bool}
     */
    public static function sync($post_id, $dry_run = false, $require_validated_standard = false) {
        $unvalidated = false;
        return array(
            'stats' => self::sync_stats($post_id, $dry_run),
            'mode' => self::sync_mode($post_id, $dry_run, $require_validated_standard, $unvalidated),
            'unvalidated' => $unvalidated,
        );
    }

    /**
     * Копирует показанные на карточке игры, винрейт и место в Легенде в ключи сортировки.
     * Колода без статистики получает нули, чтобы не выпадать из сортировки.
     *
     * @return bool Нужна ли была запись.
     */
    public static function sync_stats($post_id, $dry_run = false) {
        $post_id = absint($post_id);
        if (!$post_id || !class_exists('HS_Decks_Manager')) {
            return false;
        }

        $stats = HS_Decks_Manager::get_deck_stats($post_id);
        $target = array(
            self::GAMES_META => (string) absint($stats['games']),
            self::WINRATE_META => self::format_number(HS_Decks_Manager::sanitize_winrate_meta($stats['winrate'])),
            self::RANK_META => (string) (HS_Decks_Manager::legend_place($post_id) ?: self::NO_RANK),
        );

        $changed = false;
        foreach ($target as $meta_key => $value) {
            if (get_post_meta($post_id, $meta_key, true) === $value) {
                continue;
            }
            $changed = true;
            if (!$dry_run) {
                update_post_meta($post_id, $meta_key, $value);
            }
        }

        return $changed;
    }

    /**
     * Приводит термин Стандарт/Вольный к режиму, который карточка берёт из кода колоды.
     *
     * @return array{0: string, 1: string}|null Пара [было, стало] или null без изменений.
     */
    public static function sync_mode($post_id, $dry_run = false, $require_validated_standard = false, &$unvalidated = null) {
        $post_id = absint($post_id);
        $manager = isset($GLOBALS['hs_decks_manager']) ? $GLOBALS['hs_decks_manager'] : null;
        if (!$post_id || !($manager instanceof HS_Decks_Manager) || !taxonomy_exists('deck_mode')) {
            return null;
        }

        $mode = $manager->get_deck_display_mode($post_id);
        if (
            empty($mode['slug'])
            || !in_array($mode['slug'], self::SYNCED_MODE_SLUGS, true)
            || empty($mode['source'])
            || !in_array($mode['source'], self::CODE_MODE_SOURCES, true)
        ) {
            return null;
        }

        $current = wp_get_object_terms($post_id, 'deck_mode', array('fields' => 'slugs'));
        if (is_wp_error($current) || count($current) > 1) {
            return null;
        }
        $current_slug = $current ? (string) reset($current) : '';
        if ($current_slug === $mode['slug'] || ($current_slug !== '' && !in_array($current_slug, self::SYNCED_MODE_SLUGS, true))) {
            return null;
        }

        if ($require_validated_standard && $mode['slug'] === 'standart' && empty($mode['standard_validated'])) {
            $unvalidated = true;
            return null;
        }

        $term = get_term_by('slug', $mode['slug'], 'deck_mode');
        if (!$term || is_wp_error($term)) {
            return null;
        }
        if (!$dry_run) {
            wp_set_object_terms($post_id, array((int) $term->term_id), 'deck_mode', false);
        }

        return array($current_slug, (string) $mode['slug']);
    }

    /**
     * Пересчёт для старых колод. Стандарт ставится только после проверки по базе сетов.
     *
     * @param int[] $post_ids
     * @return array{stats: int, modes: array<int, array{0: string, 1: string}>, unvalidated: int}
     */
    public static function reindex_posts(array $post_ids, $dry_run) {
        $result = array('stats' => 0, 'modes' => array(), 'unvalidated' => 0);
        foreach (array_filter(array_map('absint', $post_ids)) as $post_id) {
            if (get_post_type($post_id) !== 'hs_deck') {
                continue;
            }
            $changes = self::sync($post_id, $dry_run, true);
            if ($changes['stats']) {
                $result['stats']++;
            }
            if ($changes['mode'] !== null) {
                $result['modes'][$post_id] = $changes['mode'];
            }
            if ($changes['unvalidated']) {
                $result['unvalidated']++;
            }
        }

        return $result;
    }

    /**
     * Заполняет ключи сортировки и режим у существующих колод.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Только посчитать изменения, ничего не записывая.
     *
     * [--batch=<number>]
     * : Колод за один проход.
     * ---
     * default: 200
     * ---
     *
     * [--mode-log=<file>]
     * : Записать изменения режимов (post_id, было, стало) в TSV: для проверки
     * с --dry-run и для отката после записи. Файл не должен существовать.
     *
     * ## EXAMPLES
     *
     *     wp hs-decks feed-index --dry-run
     *     wp hs-decks feed-index --mode-log=/tmp/deck-modes.tsv
     *
     * @param array $args
     * @param array $assoc_args
     */
    public static function cli_reindex($args, $assoc_args) {
        $dry_run = !empty($assoc_args['dry-run']);
        $batch = max(1, min(1000, absint(isset($assoc_args['batch']) ? $assoc_args['batch'] : 200)));
        $mode_log = isset($assoc_args['mode-log']) ? (string) $assoc_args['mode-log'] : '';

        $log_handle = null;
        if ($mode_log !== '') {
            $log_handle = fopen($mode_log, 'x');
            if (!$log_handle) {
                WP_CLI::error('Не удалось создать файл ' . $mode_log . ' (он уже существует?).');
            }
            fwrite($log_handle, "post_id\tfrom\tto\n");
        }

        $totals = array('decks' => 0, 'stats' => 0, 'modes' => array(), 'unvalidated' => 0);
        $last_id = PHP_INT_MAX;
        do {
            $ids = self::next_batch_ids($last_id, $batch);
            if (!$ids) {
                break;
            }
            $last_id = (int) end($ids);
            update_meta_cache('post', $ids);
            update_object_term_cache($ids, 'hs_deck');

            $result = self::reindex_posts($ids, $dry_run);
            $totals['decks'] += count($ids);
            $totals['stats'] += $result['stats'];
            $totals['unvalidated'] += $result['unvalidated'];
            foreach ($result['modes'] as $post_id => $mode) {
                $key = ($mode[0] === '' ? '—' : $mode[0]) . ' → ' . $mode[1];
                $totals['modes'][$key] = (isset($totals['modes'][$key]) ? $totals['modes'][$key] : 0) + 1;
                if ($log_handle) {
                    fwrite($log_handle, $post_id . "\t" . $mode[0] . "\t" . $mode[1] . "\n");
                }
            }

            if (function_exists('wp_cache_supports') && wp_cache_supports('flush_runtime')) {
                wp_cache_flush_runtime();
            }
        } while (count($ids) === $batch);

        if ($log_handle) {
            fclose($log_handle);
        }

        $changed = $totals['stats'] > 0 || !empty($totals['modes']);
        if (!$dry_run && $changed) {
            update_option('hs_decks_cache_version', HS_Decks_Manager::get_decks_cache_version() + 1, false);
        }

        WP_CLI::log(sprintf('Колод проверено: %d', $totals['decks']));
        WP_CLI::log(sprintf('Ключи сортировки %s: %d', $dry_run ? 'будут записаны' : 'записаны', $totals['stats']));
        foreach ($totals['modes'] as $label => $count) {
            WP_CLI::log(sprintf('Режим %s: %d', $label, $count));
        }
        if ($totals['unvalidated'] > 0) {
            WP_CLI::warning(sprintf(
                'Не переведено в Стандарт без проверки карт по базе сетов: %d (база генератора недоступна или не знает карты).',
                $totals['unvalidated']
            ));
        }
        WP_CLI::success($dry_run ? 'Пробный прогон, ничего не записано.' : 'Готово.');
    }

    private static function next_batch_ids($before_id, $limit) {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = 'hs_deck' AND post_status NOT IN ('auto-draft', 'trash', 'inherit') AND ID < %d
             ORDER BY ID DESC
             LIMIT %d",
            $before_id,
            $limit
        )));
    }

    private static function format_number($value) {
        $formatted = rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.');
        return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
    }
}
