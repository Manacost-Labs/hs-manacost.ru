<?php
/**
 * Подбор записей для ленты с учётом видимости, сортировки, повторов и количества игр.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Feed_Query {
    private function get_search_post_ids($search) {
        global $wpdb;

        $search = trim((string) $search);
        if ($search === '') {
            return array();
        }

        $like = '%' . $wpdb->esc_like($search) . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded title substring scan. Do not retain arbitrary search terms as cache keys.
        $titles = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = %s
               AND post_status = %s
               AND post_password = ''
               AND post_title LIKE %s
             LIMIT 500",
            'hs_deck',
            'publish',
            $like
        ));
        if (!self::mode_query_succeeded()) {
            return array();
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Separate 500-match budget for metadata. Only the public feed can cache the combined selection.
        $metadata = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta}
             WHERE meta_key IN ('_deck_code', '_custom_tags', '_deck_streamer', '_deck_player', '_deck_source_url')
               AND meta_value LIKE %s
             LIMIT 500",
            $like
        ));
        if (!self::mode_query_succeeded()) {
            return array();
        }

        $ids = array_map('absint', array_merge((array) $titles, (array) $metadata));
        return array_values(array_unique(array_filter($ids)));
    }

    /** Keep publication, visibility and archive rules identical in all deck lists. */
    private static function visible_deck_query_args(array $tax_query): array {
        return array(
            'post_type' => 'hs_deck',
            'post_status' => 'publish',
            'has_password' => false,
            'ignore_sticky_posts' => true,
            'tax_query' => $tax_query,
            'meta_query' => array(
                'relation' => 'AND',
                array(
                    'relation' => 'OR',
                    array('key' => '_hide_from_feed', 'compare' => 'NOT EXISTS'),
                    array('key' => '_hide_from_feed', 'value' => '1', 'compare' => '!='),
                ),
                array(
                    'relation' => 'OR',
                    array('key' => '_hs_deck_archived', 'compare' => 'NOT EXISTS'),
                    array('key' => '_hs_deck_archived', 'value' => '1', 'compare' => '!='),
                ),
            ),
        );
    }

    /**
     * Cache only the checked result in the caller's transient. WP_Query
     * otherwise caches an empty ID list even when the SELECT failed.
     */
    private static function query_deck_ids_for_transient(array $args): array {
        $args['fields'] = 'ids';
        $args['no_found_rows'] = true;
        $args['cache_results'] = false;
        $ids = get_posts($args);

        return self::mode_query_succeeded() ? $ids : array();
    }

    private function get_visible_archetype_deck_ids($term_id, $mode_slug, $limit): array {
        $args = self::visible_deck_query_args(array(
            array(
                'taxonomy' => 'deck_archetype',
                'field' => 'term_id',
                'terms' => $term_id,
            ),
        ));
        $args['posts_per_page'] = $limit;
        $args['orderby'] = 'date';
        $args['order'] = 'DESC';
        if ($mode_slug !== '') {
            $args['post__in'] = $this->get_archetype_deck_ids_for_decoded_mode($term_id, $mode_slug);
            if (!$args['post__in']) {
                return array();
            }
        }

        return self::query_deck_ids_for_transient($args);
    }

    private function build_deck_feed_query_args(array $filters, $per_page, array $shortcode_atts = array()) {
        $args = self::visible_deck_query_args(array('relation' => 'AND'));
        $args['posts_per_page'] = max(1, absint($per_page));
        $args['paged'] = max(1, absint($filters['page']));
        $args['update_post_meta_cache'] = true;
        $args['update_post_term_cache'] = true;

        if ($filters['search'] !== '') {
            $search_ids = $this->get_search_post_ids($filters['search']);
            $args['post__in'] = !empty($search_ids) ? $search_ids : array(0);
        }

        $skip_mode_tax_query = false;
        if ($filters['archetype'] !== '') {
            // The archive index already applies the game threshold and keeps just one row per URL.
            $decoded_mode_ids = $this->get_archetype_deck_ids_for_decoded_mode($filters['archetype'], $filters['mode'], true);
            $args['post__in'] = isset($args['post__in'])
                ? array_values(array_intersect(array_map('absint', $args['post__in']), $decoded_mode_ids))
                : $decoded_mode_ids;
            if (empty($args['post__in'])) {
                $args['post__in'] = array(0);
            }
            $skip_mode_tax_query = true;
        }

        if ($filters['period'] > 0) {
            $args['date_query'] = array(array(
                'after' => wp_date('Y-m-d', current_time('timestamp') - ($filters['period'] * DAY_IN_SECONDS)),
                'inclusive' => true,
            ));
        } else {
            $args = HS_Decks_Feed_Filters::with_shortcode_dates($args, $shortcode_atts);
        }

        foreach (array(
            'deck_class' => $filters['class'],
            'deck_mode' => $filters['mode'],
            'deck_archetype' => $filters['archetype'],
            'deck_streamer' => $filters['streamer'],
            'deck_source' => $filters['source'],
        ) as $taxonomy => $slug) {
            if ($taxonomy === 'deck_mode' && $skip_mode_tax_query) {
                continue;
            }
            if ($slug !== '') {
                $args['tax_query'][] = array(
                    'taxonomy' => $taxonomy,
                    'field' => 'slug',
                    'terms' => $slug,
                );
            }
        }

        if (!empty($filters['tag_ids'])) {
            // Фильтруем по ID без повторной транслитерации в WP_Term_Query.
            // Неизвестный тег с ID 0 исключает совпадения в режиме «все».
            $args['tax_query'][] = array(
                'taxonomy' => 'deck_custom_tag',
                'field' => 'term_taxonomy_id',
                'terms' => $filters['tag_ids'],
                'operator' => $filters['tags_mode'] === 'all' ? 'AND' : 'IN',
            );
        }

        if (count($args['tax_query']) <= 1) {
            unset($args['tax_query']);
        }

        return $this->apply_feed_stats_and_order($args, $filters);
    }

    private function apply_feed_stats_and_order(array $args, array $filters) {
        if ($filters['dust_max'] > 0) {
            $args['meta_query'][] = array('key' => '_dust_cost', 'value' => $filters['dust_max'], 'compare' => '<=', 'type' => 'NUMERIC');
        }
        // Игры и винрейт берутся из ключей индекса: у колод deckview есть только победы/поражения.
        if ($filters['games_min'] > 0) {
            $args['meta_query'][] = array('key' => self::FEED_SORT_GAMES_META, 'value' => $filters['games_min'], 'compare' => '>=', 'type' => 'NUMERIC');
        }
        if ($filters['winrate_min'] > 0) {
            $args['meta_query'][] = array('key' => self::FEED_SORT_WINRATE_META, 'value' => $filters['winrate_min'], 'compare' => '>=', 'type' => 'DECIMAL(5,1)');
        }

        // Равные значения и даты должны сохранять один порядок при разных LIMIT.
        $args['orderby'] = array('date' => 'DESC', 'ID' => 'DESC');
        switch ($filters['sort']) {
            case 'dust':
                $args['meta_key'] = '_dust_cost';
                break;
            case 'copies':
                $args['meta_key'] = '_deck_copies';
                break;
            case 'winrate':
            case 'games':
                $args['meta_key'] = $filters['sort'] === 'winrate' ? self::FEED_SORT_WINRATE_META : self::FEED_SORT_GAMES_META;
                break;
            default:
                return $args;
        }

        $args['orderby'] = array('meta_value_num' => $filters['sort'] === 'dust' ? 'ASC' : 'DESC') + $args['orderby'];
        return $args;
    }

    /** The route counts exactly the same selection as the visible feed. */
    private function public_feed_pages(string $slug, int $per_page): int {
        $key = sprintf('hs_decks_public_pages_v2_%s_%d_%d', $slug ?: 'all', $per_page, self::get_decks_cache_version());
        $ttl = Unified_HS_Deck_Visibility::cache_ttl(2 * MINUTE_IN_SECONDS);
        $cached = $ttl > 0 ? get_transient($key) : false;
        if (is_int($cached) && $cached > 0) {
            return $cached;
        }
        $filters = HS_Decks_Feed_Filters::read(array(), array('hs_class' => $slug));
        $args = $this->build_deck_feed_query_args($filters, $per_page);
        $pages = $this->get_filtered_feed_page_data($args, $per_page)['pages'];
        if ($ttl > 0) {
            self::cache_mode_result($key, $pages, $ttl);
        }
        return $pages;
    }

    private static function visible_feed_ids(WP_Query $query): array {
        $posts = (array) $query->posts;
        $ids = array();
        foreach ($posts as $post) {
            // Hydration may fail after the ID query or fall back to the global post.
            if (empty($post->ID) || $post->post_type !== 'hs_deck' || $post->post_status !== 'publish' || $post->post_password !== '') {
                self::$mode_query_failed = true;
                return array();
            }
            $ids[] = $post->ID;
        }

        // Reuse the full rows even when WP_Query did not split the query. Cards
        // need terms independently of filtering. feed_ids primes the metadata.
        update_post_caches($posts, 'hs_deck', true, false);
        if (!self::mode_query_succeeded()) {
            return array();
        }
        $visible = Unified_HS_Deck_Visibility::feed_ids($ids);
        return self::mode_query_succeeded() ? $visible : array();
    }

    private function get_filtered_feed_page_data(array $query_args, $per_page, bool $one_archetype = false) {
        $current_page = isset($query_args['paged']) ? max(1, absint($query_args['paged'])) : 1;
        $per_page = max(1, absint($per_page));
        $scan_limit = (int) apply_filters('hs_decks_feed_filter_scan_limit', 600, $query_args, $per_page, $current_page);
        $scan_limit = max($per_page, $scan_limit);
        $candidate_limit = max(60, $per_page * max(6, $current_page * 4));
        $candidate_limit = min($candidate_limit, $scan_limit);

        // Only cache the checked feed and page count. A post-queries hit leaves
        // wpdb's previous error intact and a failed SELECT can cache an empty list.
        $query_args['cache_results'] = false;
        $scan_args = $query_args;
        $scan_args['posts_per_page'] = $candidate_limit;
        $scan_args['paged'] = 1;
        unset($scan_args['offset']);

        $unavailable = array('post_ids' => array(), 'total' => 0, 'pages' => 1);
        $scan_query = new WP_Query($scan_args);
        if (!self::mode_query_succeeded()) {
            return $unavailable;
        }
        // If the whole selection fits the existing cap, count only the decks the reader can reach.
        // Keep the bounded initial scan for larger feeds instead of loading the entire archive.
        if ($scan_query->found_posts > $candidate_limit && $scan_query->found_posts <= $scan_limit) {
            $candidate_limit = $scan_limit;
            $scan_args['posts_per_page'] = $candidate_limit;
            $scan_query = new WP_Query($scan_args);
            if (!self::mode_query_succeeded()) {
                return $unavailable;
            }
        }
        // A split WP_Query can clear a failed FOUND_ROWS() error when fetching
        // the posts. Keep the available rows, but never cache a truncated count.
        if ((int) $scan_query->found_posts < count((array) $scan_query->posts)) {
            self::$mode_query_failed = true;
        }
        // Diversity rules belong to a mixed feed. On a single archetype the titles can all be identical.
        $visible_ids = self::visible_feed_ids($scan_query);
        $filtered_ids = $one_archetype ? $visible_ids : $this->filter_decks($visible_ids);

        $offset = ($current_page - 1) * $per_page;
        $exhaustive = (int) $scan_query->found_posts <= $candidate_limit;
        $total_items = $exhaustive ? count($filtered_ids) : (int) $scan_query->found_posts;

        $page_ids = array_slice($filtered_ids, $offset, $per_page);
        $page_end = min($total_items, $offset + $per_page);
        if (!$exhaustive && $offset < $page_end && (!$page_ids || $page_end > $candidate_limit)) {
            // A page can straddle the scan limit. Fetch only its unscanned tail,
            // leaving both the filtered prefix and the next SQL page in place.
            if ($offset < $candidate_limit && $page_end > $candidate_limit) {
                $query_args['offset'] = $candidate_limit;
                $query_args['posts_per_page'] = $page_end - $candidate_limit;
            }
            $query_args['no_found_rows'] = true;
            $query = new WP_Query($query_args);
            if (!self::mode_query_succeeded()) {
                return $unavailable;
            }
            $page_ids = array_merge($page_ids, self::visible_feed_ids($query));
        }
        $pages = max(1, (int) ceil($total_items / $per_page));

        $result = array('post_ids' => $page_ids, 'total' => $total_items, 'pages' => $pages);
        if ($one_archetype) {
            $result['first'] = $filtered_ids[0] ?? $page_ids[0] ?? 0;
        }
        return $result;
    }

    /**
     * Фильтрация колод: убирает последовательные дубликаты, ограничивает повторы архетипов
     * и скрывает колоды с малым числом игр.
     *
     * Фильтрует:
     * 1. Последовательные дубликаты (одинаковые названия колод подряд)
     * 2. Повторы одного архетипа в скользящем окне последних карточек
     * 3. Колоды с малым числом игр (по умолчанию меньше self::FEED_MIN_GAMES)
     */
    private function filter_decks($post_ids) {
        // Можно отключить фильтрацию через фильтр
        if (apply_filters('hs_decks_disable_filtering', false)) {
            return $post_ids;
        }

        if (empty($post_ids)) {
            return array();
        }

        $filtered = array();
        $previous_deck_name = null;
        // Минимальное количество игр для показа колоды (можно изменить через фильтр)
        $min_games = $this->feed_game_threshold();
        $filter_duplicates = apply_filters('hs_decks_filter_duplicates', true);
        $archetype_window_size = max(1, absint(apply_filters('hs_decks_archetype_window_size', 6)));
        $archetype_window_limit = max(1, absint(apply_filters('hs_decks_archetype_window_max', 2)));
        $filter_archetype_window = apply_filters('hs_decks_filter_archetype_window', true)
            && $archetype_window_size > 1
            && $archetype_window_limit > 0;
        $recent_archetypes = array();
        $archetype_lookback = max(0, $archetype_window_size - 1);

        // Прогреваем мета-кэш одним запросом — get_deck_stats() ниже делает несколько
        // get_post_meta() на пост, без префетча это N×3+ запросов к БД.
        if ($min_games > 0) {
            update_meta_cache('post', $post_ids);
        }
        if ($filter_archetype_window) {
            update_object_term_cache($post_ids, 'hs_deck');
        }

        // Заголовки берём напрямую из объекта поста без второго get_posts():
        // WP_Cache уже содержит их после основного WP_Query.
        // Фильтруем по исходному порядку
        foreach ($post_ids as $post_id) {
            $post = get_post($post_id);
            if (!$post) {
                self::$mode_query_failed = true;
                continue;
            }

            $deck_name = $post->post_title;
            $normalized_name = $this->normalize_deck_name($deck_name);

            // Пропускаем последовательные дубликаты
            if ($filter_duplicates && $previous_deck_name !== null && $normalized_name === $previous_deck_name) {
                continue;
            }

            if (!$this->meets_game_threshold($post_id, $min_games)) {
                continue;
            }

            $archetype_key = '';
            if ($filter_archetype_window) {
                $archetype_key = $this->get_deck_primary_archetype_key($post_id, $normalized_name);
                if ($archetype_key !== '') {
                    $same_archetype_count = 0;
                    foreach ($recent_archetypes as $recent_archetype_key) {
                        if ($recent_archetype_key === $archetype_key) {
                            $same_archetype_count++;
                        }
                    }
                    if ($same_archetype_count >= $archetype_window_limit) {
                        continue;
                    }
                }
            }

            // Колода прошла фильтрацию
            $filtered[] = $post_id;
            $previous_deck_name = $normalized_name;
            if ($filter_archetype_window && $archetype_key !== '') {
                $recent_archetypes[] = $archetype_key;
                if ($archetype_lookback > 0 && count($recent_archetypes) > $archetype_lookback) {
                    $recent_archetypes = array_slice($recent_archetypes, -1 * $archetype_lookback);
                }
            }
        }

        return $filtered;
    }

    private function feed_game_threshold() {
        return apply_filters('hs_decks_filter_low_games', true)
            ? (int) apply_filters('hs_decks_min_games_filter', self::FEED_MIN_GAMES) : 0;
    }

    /** A zero game count means no statistics; these decks remain eligible. */
    private function meets_game_threshold($post_id, $min_games) {
        if ($min_games <= 0) {
            return true;
        }
        $games = (int) self::get_deck_stats($post_id)['games'];
        return $games === 0 || $games >= $min_games;
    }

    /**
     * Нормализация названия колоды для сравнения (убирает лишние пробелы, приводит к нижнему регистру)
     */
    private function normalize_deck_name($name) {
        $normalized = trim($name);
        $normalized = hs_mb_lower($normalized);
        // Убираем множественные пробелы
        $normalized = preg_replace('/\s+/', ' ', $normalized);
        return $normalized;
    }

    /** Для отбора берём то же сохранённое имя, что и при проверке соседних повторов. */
    private function get_deck_primary_archetype_key($post_id, $normalized_name) {
        $terms = get_the_terms($post_id, 'deck_archetype');
        if (empty($terms) || is_wp_error($terms)) {
            return $normalized_name;
        }

        $keys = array();
        foreach ($terms as $term) {
            $key = $this->display_token_key($term->slug . ' ' . $term->name);
            if ($key !== '') {
                $keys[] = $key;
            }
        }

        if (empty($keys)) {
            return $normalized_name;
        }

        sort($keys, SORT_STRING);
        return implode('|', $keys);
    }
}
