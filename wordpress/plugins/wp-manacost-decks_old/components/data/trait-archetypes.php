<?php
/**
 * Подбор колод и форматов архетипа для ленты, карточек и SEO.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Archetypes {
    private function get_latest_archetype_mode_data($term_id) {
        $term_id = absint($term_id);
        if (!$term_id) {
            return array();
        }

        $cache_key = 'hs_arch_latest_mode_decoded_v3_' . $term_id . '_v' . self::get_decks_cache_version();
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }

        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT p.ID AS post_id, code.meta_value AS deck_code
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->term_relationships} tr_arch
                ON tr_arch.object_id = p.ID
             INNER JOIN {$wpdb->term_taxonomy} tt_arch
                ON tt_arch.term_taxonomy_id = tr_arch.term_taxonomy_id
             LEFT JOIN {$wpdb->postmeta} code
                ON code.post_id = p.ID
               AND code.meta_key = %s
             WHERE p.post_type = %s
                AND p.post_status = %s
                AND tt_arch.taxonomy = %s
                AND tt_arch.term_id = %d
                AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} hidden
                    WHERE hidden.post_id = p.ID
                       AND hidden.meta_key = %s
                       AND hidden.meta_value = %s
                )
                AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} archived
                    WHERE archived.post_id = p.ID
                       AND archived.meta_key = %s
                       AND archived.meta_value = %s
                )
             ORDER BY p.post_date DESC, p.ID DESC
             LIMIT 1",
            '_deck_code',
            'hs_deck',
            'publish',
            'deck_archetype',
            $term_id,
            '_hide_from_feed',
            '1',
            '_hs_deck_archived',
            '1'
        ), ARRAY_A);

        if (!self::mode_query_succeeded()) {
            return array();
        }
        $data = empty($row) ? array() : $this->get_deck_code_mode_data(
            isset($row['deck_code']) ? (string) $row['deck_code'] : '',
            isset($row['post_id']) ? absint($row['post_id']) : 0
        );

        self::cache_mode_result($cache_key, $data, 12 * HOUR_IN_SECONDS);
        return $data;
    }

    private function get_archetype_page_mode_data($term_id, $mode_slug = '') {
        $mode = $this->get_deck_mode_term_data($mode_slug);
        if (!empty($mode)) {
            return $mode;
        }

        return $this->get_latest_archetype_mode_data($term_id);
    }

    private function get_archetype_mode_url($url, $mode_slug) {
        $mode_slug = sanitize_title((string) $mode_slug);
        if ($mode_slug === '') {
            return $url;
        }

        return add_query_arg('hs_mode', $mode_slug, $url);
    }

    private function get_archetype_index_mode_entries(array $terms) {
        if (empty($terms)) {
            return array();
        }

        $term_map = array();
        $term_ids = array();
        foreach ($terms as $term) {
            if (!$term || is_wp_error($term) || empty($term->term_id)) {
                continue;
            }
            $term_id = absint($term->term_id);
            $term_ids[] = $term_id;
            $term_map[$term_id] = $term;
        }

        $term_ids = array_values(array_unique(array_filter($term_ids)));
        if (empty($term_ids)) {
            return array();
        }

        $cache_key = 'hs_arch_mode_entries_decoded_v3_' . md5(implode(',', $term_ids) . '|v' . self::get_decks_cache_version());
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }

        global $wpdb;
        $ids_sql = implode(',', array_map('absint', $term_ids));
        $rows = $wpdb->get_results(
            "SELECT
                tt_arch.term_id AS term_id,
                p.ID AS post_id,
                p.post_date AS latest_date,
                code.meta_value AS deck_code
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->term_relationships} tr_arch
                ON tr_arch.object_id = p.ID
             INNER JOIN {$wpdb->term_taxonomy} tt_arch
                ON tt_arch.term_taxonomy_id = tr_arch.term_taxonomy_id
             LEFT JOIN {$wpdb->postmeta} code
                ON code.post_id = p.ID
               AND code.meta_key = '_deck_code'
             WHERE p.post_type = 'hs_deck'
                AND p.post_status = 'publish'
                AND tt_arch.taxonomy = 'deck_archetype'
                AND tt_arch.term_id IN ({$ids_sql})
                AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} hidden
                    WHERE hidden.post_id = p.ID
                       AND hidden.meta_key = '_hide_from_feed'
                       AND hidden.meta_value = '1'
                )
                AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} archived
                    WHERE archived.post_id = p.ID
                       AND archived.meta_key = '_hs_deck_archived'
                       AND archived.meta_value = '1'
                )
             ORDER BY p.post_date DESC, p.ID DESC",
            ARRAY_A
        );

        if (!self::mode_query_succeeded()) {
            return array();
        }
        $entries = $this->group_archetype_modes((array) $rows, $term_map);
        self::cache_mode_result($cache_key, $entries, 12 * HOUR_IN_SECONDS);
        return $entries;
    }

    /** Group published decks by archetype and decoded mode, ordered by popularity and recency. */
    private function group_archetype_modes(array $rows, array $term_map) {
        $entries = array();
        foreach ($rows as $row) {
            $term_id = absint($row['term_id']);
            if (empty($term_map[$term_id])) {
                continue;
            }
            $term = $term_map[$term_id];
            $mode = $this->get_deck_code_mode_data(
                isset($row['deck_code']) ? (string) $row['deck_code'] : '',
                isset($row['post_id']) ? absint($row['post_id']) : 0
            );
            $mode_slug = !empty($mode['slug']) ? sanitize_title($mode['slug']) : '';
            $group_key = $term_id . ':' . $mode_slug;
            if (!isset($entries[$group_key])) {
                $entries[$group_key] = array(
                    'term_id' => $term_id,
                    'term_name' => (string) $term->name,
                    'term_slug' => (string) $term->slug,
                    'term_count' => absint($term->count),
                    'mode_id' => !empty($mode['term_id']) ? absint($mode['term_id']) : 0,
                    'mode_slug' => $mode_slug,
                    'mode_name' => !empty($mode['name']) ? (string) $mode['name'] : '',
                    'mode_source' => !empty($mode['source']) ? (string) $mode['source'] : '',
                    'deck_count' => 0,
                    'latest_date' => isset($row['latest_date']) ? (string) $row['latest_date'] : '',
                );
            }
            $entries[$group_key]['deck_count']++;
            if ((string) $row['latest_date'] > (string) $entries[$group_key]['latest_date']) {
                $entries[$group_key]['latest_date'] = (string) $row['latest_date'];
            }
        }

        $entries = array_values($entries);
        usort($entries, static function($a, $b) {
            if ((int) $a['deck_count'] !== (int) $b['deck_count']) {
                return (int) $b['deck_count'] <=> (int) $a['deck_count'];
            }
            if ((string) $a['latest_date'] !== (string) $b['latest_date']) {
                return strcmp((string) $b['latest_date'], (string) $a['latest_date']);
            }
            return strnatcasecmp((string) $a['term_name'], (string) $b['term_name']);
        });

        return $entries;
    }

    private function get_archetype_deck_ids_for_decoded_mode($archetype, $mode_slug) {
        $mode_slug = sanitize_title((string) $mode_slug);
        if ($mode_slug === '') {
            return array();
        }

        if (is_numeric($archetype)) {
            $term = get_term(absint($archetype), 'deck_archetype');
        } else {
            $term = get_term_by('slug', sanitize_title((string) $archetype), 'deck_archetype');
        }
        if (!$term || is_wp_error($term)) {
            return array();
        }

        $term_id = absint($term->term_id);
        $cache_key = 'hs_arch_decoded_mode_ids_v3_' . $term_id . '_' . md5($mode_slug) . '_v' . self::get_decks_cache_version();
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return array_values(array_filter(array_map('absint', $cached)));
        }

        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID AS post_id, code.meta_value AS deck_code
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->term_relationships} tr_arch
                ON tr_arch.object_id = p.ID
             INNER JOIN {$wpdb->term_taxonomy} tt_arch
                ON tt_arch.term_taxonomy_id = tr_arch.term_taxonomy_id
             LEFT JOIN {$wpdb->postmeta} code
                ON code.post_id = p.ID
               AND code.meta_key = %s
             WHERE p.post_type = %s
                AND p.post_status = %s
                AND tt_arch.taxonomy = %s
                AND tt_arch.term_id = %d
                AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} hidden
                    WHERE hidden.post_id = p.ID
                       AND hidden.meta_key = %s
                       AND hidden.meta_value = %s
                )
                AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} archived
                    WHERE archived.post_id = p.ID
                       AND archived.meta_key = %s
                       AND archived.meta_value = %s
                )
             ORDER BY p.post_date DESC, p.ID DESC",
            '_deck_code',
            'hs_deck',
            'publish',
            'deck_archetype',
            $term_id,
            '_hide_from_feed',
            '1',
            '_hs_deck_archived',
            '1'
        ), ARRAY_A);

        if (!self::mode_query_succeeded()) {
            return array();
        }
        $ids = array();
        foreach ((array) $rows as $row) {
            $post_id = isset($row['post_id']) ? absint($row['post_id']) : 0;
            if (!$post_id) {
                continue;
            }
            $mode = $this->get_deck_code_mode_data(isset($row['deck_code']) ? (string) $row['deck_code'] : '', $post_id);
            if (!empty($mode['slug']) && sanitize_title($mode['slug']) === $mode_slug) {
                $ids[] = $post_id;
            }
        }

        $ids = array_values(array_unique(array_filter(array_map('absint', $ids))));
        self::cache_mode_result($cache_key, $ids, 12 * HOUR_IN_SECONDS);
        return $ids;
    }

    private function get_archetype_primary_class_data($term_id) {
        $term_id = absint($term_id);
        if (!$term_id) {
            return array();
        }

        $cache_key = 'hs_arch_class_' . $term_id . '_v' . self::get_decks_cache_version();
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }

        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT t.slug, t.name, COUNT(*) AS deck_count
             FROM {$wpdb->term_relationships} tr_arch
             INNER JOIN {$wpdb->term_taxonomy} tt_arch
                ON tt_arch.term_taxonomy_id = tr_arch.term_taxonomy_id
             INNER JOIN {$wpdb->posts} p
                ON p.ID = tr_arch.object_id
             INNER JOIN {$wpdb->term_relationships} tr_class
                ON tr_class.object_id = tr_arch.object_id
             INNER JOIN {$wpdb->term_taxonomy} tt_class
                ON tt_class.term_taxonomy_id = tr_class.term_taxonomy_id
             INNER JOIN {$wpdb->terms} t
                ON t.term_id = tt_class.term_id
             WHERE tt_arch.taxonomy = %s
                AND tt_arch.term_id = %d
                AND tt_class.taxonomy = %s
                AND p.post_type = %s
                AND p.post_status = %s
             GROUP BY t.term_id
             ORDER BY deck_count DESC, t.name ASC
             LIMIT 1",
            'deck_archetype',
            $term_id,
            'deck_class',
            'hs_deck',
            'publish'
        ), ARRAY_A);

        if (!self::mode_query_succeeded()) {
            return array();
        }
        if (empty($row)) {
            set_transient($cache_key, array(), 6 * HOUR_IN_SECONDS);
            return array();
        }

        $data = array(
            'slug' => isset($row['slug']) ? (string) $row['slug'] : '',
            'name' => isset($row['name']) ? (string) $row['name'] : '',
        );
        $data['icon_url'] = $this->get_deck_class_icon_url(array($data['slug']), array($data['name']));

        set_transient($cache_key, $data, 12 * HOUR_IN_SECONDS);
        return $data;
    }

    /**
     * The site's archetype statistics page of an archetype ({url, name, art}), from the archetypes module's
     * lookup by term, then by name within the class; null when the archetype has no page there.
     *
     * @param string    $format    'standard' or 'wild'.
     * @param WP_Term[] $terms     Archetype terms.
     * @param string[]  $names     Names to match.
     * @param string    $class_key Class key such as 'druid'; '' when unknown.
     * @return array|null
     */
    private function get_site_archetype_page($format, array $terms, array $names, $class_key = '') {
        $page = apply_filters('hs_decks_archetype_page', null, array(
            'format' => $format,
            'terms' => array_map(static function ($term) { return (int) $term->term_id; }, $terms),
            'names' => $names,
            'class' => (string) $class_key,
        ));

        return is_array($page) && !empty($page['url']) && !empty($page['name']) ? $page : null;
    }

    /**
     * Names to look an archetype up by: Russian term names and title first,
     * then the English originals kept after translation (deck title and term keys).
     *
     * @param WP_Term[] $terms Archetype terms of the deck.
     * @return string[]
     */
    private function get_archetype_lookup_names($post_id, $title, array $terms) {
        $names = array();
        foreach ($terms as $term) {
            $names[] = $term->name;
        }
        $names[] = $title;
        $english_title = (string) get_post_meta($post_id, '_hs_english_title_source', true);
        if ($english_title !== '') {
            $names[] = $english_title;
        }
        if (class_exists('Unified_HS_Archetype_Translations')) {
            foreach ($terms as $term) {
                $names = array_merge($names, Unified_HS_Archetype_Translations::english_names_for_term($term->term_id));
            }
        }

        return array_values(array_unique(array_filter(array_map('strval', $names))));
    }
}
