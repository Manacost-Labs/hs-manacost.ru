<?php
/**
 * Определение игрового режима по выбору редактора, коду колоды и доступным наборам.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Deck_Mode {
    private function get_deck_mode_term_data($mode_slug) {
        $mode_slug = sanitize_title((string) $mode_slug);
        if ($mode_slug === '') {
            return array();
        }

        $mode = get_term_by('slug', $mode_slug, 'deck_mode');
        if (!$mode || is_wp_error($mode)) {
            return array();
        }

        return array(
            'term_id' => absint($mode->term_id),
            'slug' => (string) $mode->slug,
            'name' => (string) $mode->name,
        );
    }

    private function get_deck_mode_data_from_format($format) {
        $map = array(
            1 => array('slug' => 'volnyj', 'name' => 'Вольный'),
            2 => array('slug' => 'standart', 'name' => 'Стандарт'),
            3 => array('slug' => 'klassicheskij', 'name' => 'Классический'),
            4 => array('slug' => 'tavern', 'name' => 'Потасовка'),
        );
        $format = absint($format);
        if (empty($map[$format])) {
            return array();
        }

        $mode = $this->get_deck_mode_term_data($map[$format]['slug']);
        if (!empty($mode)) {
            return $mode;
        }

        return array(
            'term_id' => 0,
            'slug' => $map[$format]['slug'],
            'name' => $map[$format]['name'],
        );
    }

    private function validate_standard_mode_with_generator(array $decoded, array $mode) {
        if (empty($mode['slug']) || sanitize_title($mode['slug']) !== 'standart' || empty($decoded['cards']) || !is_array($decoded['cards'])) {
            return $mode;
        }

        $card_rows = HS_Decks_Card_Catalog::get_generator_card_format_rows(array_keys($decoded['cards']));
        if (empty($card_rows)) {
            return $mode;
        }

        $standard_sets = HS_Decks_Card_Catalog::get_standard_deck_set_map();
        if (empty($standard_sets)) {
            return $mode;
        }
        foreach (array_keys($decoded['cards']) as $dbf_id) {
            $dbf_id = absint($dbf_id);
            if (!$dbf_id || empty($card_rows[$dbf_id])) {
                continue;
            }

            $set = isset($card_rows[$dbf_id]['set']) ? (string) $card_rows[$dbf_id]['set'] : '';
            $is_core = !empty($card_rows[$dbf_id]['is_core']);
            if ($is_core || ($set !== '' && isset($standard_sets[$set]))) {
                continue;
            }

            if ($set === '') {
                continue;
            }

            $wild_mode = $this->get_deck_mode_data_from_format(1);
            if (!empty($wild_mode)) {
                $wild_mode['source'] = 'generator_set_validation';
                $wild_mode['format_reason'] = 'non_standard_set:' . $set;
                return $wild_mode;
            }
        }

        // Все карты проверены по базе сетов: Стандарт подтверждён, а не взят из байта формата.
        $mode['standard_validated'] = true;
        return $mode;
    }

    /** Режим, который показывает карточка: из кода колоды, иначе из таксономии. */
    public function get_deck_display_mode($post_id) {
        $post_id = absint($post_id);
        return $this->get_deck_code_mode_data((string) get_post_meta($post_id, '_deck_code', true), $post_id);
    }

    private function get_deck_code_mode_data($deck_code, $post_id = 0) {
        $deck_code = trim((string) $deck_code);
        $post_id = absint($post_id);
        $runtime_key = self::get_decks_cache_version() . ':' . md5($deck_code . '|' . $post_id);
        static $runtime = array();
        if (isset($runtime[$runtime_key])) {
            return $runtime[$runtime_key];
        }

        // Режимы, которые не кодируются в байте формата deckstring (Потасовка, Арена),
        // всегда берём из таксономии как единого источника правды.
        if ($post_id) {
            $terms = get_the_terms($post_id, 'deck_mode');
            if ($terms && !is_wp_error($terms)) {
                foreach ($terms as $term) {
                    if ($term && !is_wp_error($term) && in_array((string) $term->slug, array('tavern', 'arena'), true)) {
                        $mode = array(
                            'term_id' => absint($term->term_id),
                            'slug' => (string) $term->slug,
                            'name' => (string) $term->name,
                            'source' => 'taxonomy_explicit',
                        );
                        $runtime[$runtime_key] = $mode;
                        return $mode;
                    }
                }
            }
        }

        $mode = array();
        if ($deck_code !== '' && class_exists('Unified_HS_Deckstring_Helper')) {
            $decoded = Unified_HS_Deckstring_Helper::decode($deck_code);
            if (!is_wp_error($decoded) && isset($decoded['format'])) {
                $mode = $this->get_deck_mode_data_from_format($decoded['format']);
                if (!empty($mode)) {
                    $mode = $this->validate_standard_mode_with_generator($decoded, $mode);
                }
                if (!empty($mode)) {
                    if (empty($mode['source'])) {
                        $mode['source'] = 'deck_code';
                    }
                }
            }
        }

        if (empty($mode) && $post_id) {
            $terms = get_the_terms($post_id, 'deck_mode');
            if ($terms && !is_wp_error($terms)) {
                $term = reset($terms);
                if ($term && !is_wp_error($term)) {
                    $mode = array(
                        'term_id' => absint($term->term_id),
                        'slug' => (string) $term->slug,
                        'name' => (string) $term->name,
                        'source' => 'taxonomy_fallback',
                    );
                }
            }
        }

        $runtime[$runtime_key] = $mode;
        return $mode;
    }

    private static bool $mode_query_failed = false;

    /**
     * Read wpdb::last_error immediately. Each query replaces this value.
     *
     * @phpstan-impure
     */
    private static function mode_query_succeeded(): bool {
        global $wpdb;
        if (empty($wpdb->last_error)) {
            return true;
        }
        self::$mode_query_failed = true;
        return false;
    }

    /** Do not persist derived indexes, previews or feeds after a database error. */
    private static function cache_mode_result($key, $value, $ttl) {
        if (self::can_cache_mode_results()) {
            set_transient($key, $value, $ttl);
        }
    }

    private static function can_cache_mode_results(): bool {
        return !self::$mode_query_failed && HS_Decks_Card_Catalog::can_cache_formats();
    }
}
