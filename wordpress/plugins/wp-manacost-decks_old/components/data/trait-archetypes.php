<?php
/**
 * Подбор колод и форматов архетипа для ленты, карточек и SEO.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Archetypes {
    /** Shared, newest-first source for archive modes, feed candidates and XML. */
    private function public_archetype_rows(array $term_ids) {
        $term_ids = array_values(array_unique(array_filter(array_map('absint', $term_ids))));
        if (!$term_ids) {
            return array();
        }
        static $runtime = array();
        $floor = $this->feed_game_threshold();
        $key = self::get_decks_cache_version() . ':' . $floor . ':' . implode(',', $term_ids);
        if (isset($runtime[$key])) {
            return $runtime[$key];
        }

        global $wpdb;
        $ids_sql = implode(',', array_map('absint', $term_ids));
        $rows = $wpdb->get_results(
            "SELECT
                tt_arch.term_id AS term_id,
                p.ID AS post_id,
                p.post_name AS post_name,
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
                AND p.post_password = ''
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

        if (!self::mode_query_succeeded() || !$rows) {
            $runtime[$key] = array();
            return $runtime[$key];
        }

        $ids = array_unique(array_map('absint', array_column($rows, 'post_id')));
        update_meta_cache('post', $ids);
        update_object_term_cache($ids, 'hs_deck');
        $runtime[$key] = array_filter($rows, function ($row) use ($floor) {
            return $this->meets_game_threshold((int) $row['post_id'], $floor);
        });
        return $runtime[$key];
    }

    /** Resolve all requested primary modes in one query for the sitemap. */
    private function primary_archetype_modes(array $term_ids) {
        $key = 'hs_arch_primary_modes_' . self::get_decks_cache_version() . '_' . md5(implode(',', $term_ids) . '|' . $this->feed_game_threshold());
        $modes = get_transient($key);
        if (is_array($modes)) {
            return $modes;
        }

        $modes = array();
        foreach ($this->public_archetype_rows($term_ids) as $row) {
            $id = (int) $row['term_id'];
            if (isset($modes[$id])) {
                continue;
            }
            $mode = $this->get_deck_code_mode_data((string) $row['deck_code'], (int) $row['post_id']);
            if (!empty($mode['slug'])) {
                $modes[$id] = $mode;
            }
        }
        self::cache_mode_result($key, $modes, 12 * HOUR_IN_SECONDS);
        return $modes;
    }

    private function get_archetype_page_mode_data($term_id, $mode_slug = '') {
        $mode = $this->get_deck_mode_term_data($mode_slug);
        if (!empty($mode)) {
            return $mode;
        }

        return $this->primary_archetype_modes(array($term_id))[$term_id] ?? array();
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

        $cache_key = 'hs_arch_mode_entries_decoded_v3_' . md5(implode(',', $term_ids) . '|v' . self::get_decks_cache_version() . '|' . $this->feed_game_threshold());
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }

        $rows = $this->public_archetype_rows($term_ids);
        $entries = $this->group_archetype_modes($rows, $term_map);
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

    /** Feed inputs are slugs with an optional mode. The ID lookup used by other sections requires a mode. */
    private function get_archetype_deck_ids_for_decoded_mode($archetype, $mode_slug, bool $from_feed = false) {
        $mode_slug = sanitize_title((string) $mode_slug);
        if ($mode_slug === '' && !$from_feed) {
            return array();
        }

        if (!$from_feed && is_numeric($archetype)) {
            $term = get_term(absint($archetype), 'deck_archetype');
        } else {
            $term = get_term_by('slug', sanitize_title((string) $archetype), 'deck_archetype');
        }
        if (!$term || is_wp_error($term)) {
            return array();
        }

        $term_id = absint($term->term_id);
        $cache_key = 'hs_arch_decoded_mode_ids_v5_' . $term_id . '_' . md5($mode_slug . '|' . $this->feed_game_threshold()) . '_v' . self::get_decks_cache_version();
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return array_values(array_filter(array_map('absint', $cached)));
        }

        $rows = $this->public_archetype_rows(array($term_id));
        // Older imports can share a permalink. Choose its newest public build
        // before WP_Query paginates, including pages beyond the feed scan limit.
        $ids = $seen = array();
        foreach ($rows as $row) {
            $post_id = absint($row['post_id']);
            $slug = (string) ($row['post_name'] ?? '');
            if (!$post_id || isset($seen[$slug])) {
                continue;
            }
            if ($mode_slug !== '') {
                $mode = $this->get_deck_code_mode_data((string) ($row['deck_code'] ?? ''), $post_id);
                if (sanitize_title($mode['slug'] ?? '') !== $mode_slug) {
                    continue;
                }
            }
            if ($slug !== '') {
                $seen[$slug] = true;
            }
            $ids[$post_id] = $post_id;
        }

        $ids = array_values($ids);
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
                AND p.post_password = ''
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
     * @param string    $identity  English archetype known from the deck code; it goes before terms and names.
     * @return array|null
     */
    private function get_site_archetype_page($format, array $terms, array $names, $class_key = '', $identity = '') {
        $page = apply_filters('hs_decks_archetype_page', null, array(
            'format' => $format,
            'terms' => array_map(static function ($term) { return (int) $term->term_id; }, $terms),
            'names' => $names,
            'class' => (string) $class_key,
            'identity' => (string) $identity,
        ));

        return is_array($page) && !empty($page['url']) && !empty($page['name']) ? $page : null;
    }

    /**
     * The assigned term and the saved title take precedence over a previous import.
     * A translated display title may match an entirely different archetype.
     *
     * @param WP_Term[] $terms Archetype terms of the deck.
     * @return string[]
     */
    private function get_archetype_lookup_names($post_id, $title, array $terms) {
        $names = array();
        foreach ($terms as $term) {
            $names[] = $term->name;
        }
        $names[] = $post_id ? (string) get_post_field('post_title', $post_id, 'raw') : $title;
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
