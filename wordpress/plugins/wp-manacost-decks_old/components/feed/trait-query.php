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

        // Карточка показывает имя архетипа по коду, а в записи может лежать другое: ищем и по видимому имени.
        $named = (array) apply_filters('hs_decks_search_ids', array(), $search);
        if (!self::mode_query_succeeded()) {
            return array();
        }

        $ids = array_map('absint', array_merge((array) $titles, (array) $metadata, $named));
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
        if ($filters['rank_max'] > 0) {
            $args['meta_query'][] = array('key' => self::FEED_SORT_RANK_META, 'value' => $filters['rank_max'], 'compare' => '<=', 'type' => 'NUMERIC');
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
            case 'rank':
                $args['meta_key'] = self::FEED_SORT_RANK_META; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Готовый числовой ключ, страница ленты лежит в кэше.
                break;
            case 'winrate':
            case 'games':
                $args['meta_key'] = $filters['sort'] === 'winrate' ? self::FEED_SORT_WINRATE_META : self::FEED_SORT_GAMES_META;
                break;
            default:
                return $args;
        }

        $args['orderby'] = array('meta_value_num' => in_array($filters['sort'], array('dust', 'rank'), true) ? 'ASC' : 'DESC') + $args['orderby'];
        return $args;
    }

    /** One request, from the public route's count to the matching shortcode. */
    private ?array $route_scan = null;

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
        $pages = $this->get_filtered_feed_page_data($args, $per_page, false, $ttl > 0)['pages'];
        if ($ttl > 0) {
            self::cache_mode_result($key, $pages, $ttl);
        }
        return $pages;
    }

    private static function visible_feed_ids(WP_Query $query): ?array {
        $posts = (array) $query->posts;
        $ids = array();
        foreach ($posts as $post) {
            // Hydration may fail after the ID query or fall back to the global post.
            if (empty($post->ID) || $post->post_type !== 'hs_deck' || $post->post_status !== 'publish' || $post->post_password !== '') {
                self::$mode_query_failed = true;
                return null;
            }
            $ids[] = $post->ID;
        }

        // Reuse the full rows even when WP_Query did not split the query. Cards
        // need terms independently of filtering. feed_ids primes the metadata.
        update_post_caches($posts, 'hs_deck', true, false);
        if (!self::mode_query_succeeded()) {
            return null;
        }
        $visible = Unified_HS_Deck_Visibility::feed_ids($ids);
        return self::mode_query_succeeded() ? $visible : null;
    }

    /**
     * Read disjoint windows in the same stable order. Smaller feeds need an
     * exact filtered total. For larger ones only the requested prefix matters.
     */
    private function scan_feed(array $args, int $cap, int $limit, int $target, bool $single, bool $route): ?array {
        $args['paged'] = 1;
        unset($args['offset']);
        $scan = $this->route_scan;
        $this->route_scan = null;
        $key = null;
        if ($route || $scan !== null) {
            $key = array($args, $cap, $single, self::get_decks_cache_version(), home_url());
            if ($scan !== null && ($scan['key'] !== $key || is_user_logged_in())) {
                $scan = null;
            }
        }

        if ($scan === null) {
            $scan = array('ids' => array(), 'state' => array(), 'read' => 0, 'found' => null);
            // Beyond the cap the mixed feed only needs the count before the SQL page.
            $first = $target === 0 ? 1 : min($limit, max(60, $target + $args['posts_per_page']));
            if (!$this->append_feed_window($scan, $args, $first, $single)) {
                return null;
            }
        }
        $exhaustive = $scan['found'] <= $cap;
        $end = $exhaustive ? $scan['found'] : $limit;
        if ($scan['read'] < $end && ($exhaustive || (!$route && count($scan['ids']) < $target))) {
            $args['no_found_rows'] = !$exhaustive;
            if (!$this->append_feed_window($scan, $args, $end - $scan['read'], $single)) {
                return null;
            }
        }
        if ($route && self::can_cache_mode_results()) {
            $this->route_scan = $scan + array('key' => $key);
        }
        return $scan;
    }

    private function append_feed_window(array &$scan, array $args, int $count, bool $single): bool {
        $args['posts_per_page'] = $count;
        $args['offset'] = $scan['read'];
        $query = new WP_Query($args);
        if (!self::mode_query_succeeded()) {
            return false;
        }
        $scan['found'] ??= (int) $query->found_posts;
        $size = count((array) $query->posts);
        // A split query can clear the error from FOUND_ROWS() while fetching
        // posts. Serve available rows, but never remember a truncated count.
        $wrong_total = empty($args['no_found_rows']) && (int) $query->found_posts !== $scan['found'];
        if ($wrong_total || $size !== min($count, $scan['found'] - $scan['read'])) {
            self::$mode_query_failed = true;
        }
        $visible = self::visible_feed_ids($query);
        if ($visible === null) {
            return false;
        }
        $scan['read'] += $size;
        $accepted = $single ? $visible : $this->filter_decks($visible, $scan['state']);
        $scan['ids'] = array_merge($scan['ids'], $accepted);
        return true;
    }

    private function get_filtered_feed_page_data(array $query_args, $per_page, bool $one_archetype = false, bool $route = false) {
        $current_page = isset($query_args['paged']) ? max(1, absint($query_args['paged'])) : 1;
        $per_page = max(1, absint($per_page));
        $scan_limit = (int) apply_filters('hs_decks_feed_filter_scan_limit', 600, $query_args, $per_page, $current_page);
        $scan_limit = max($per_page, $scan_limit);
        $candidate_limit = max(60, $per_page * max(6, $current_page * 4));
        $candidate_limit = min($candidate_limit, $scan_limit);

        // Only cache the checked feed and page count. A post-queries hit leaves
        // wpdb's previous error intact and a failed SELECT can cache an empty list.
        $query_args['cache_results'] = false;
        // visible_feed_ids primes both once, including on an unsplit WP_Query.
        $query_args['update_post_meta_cache'] = false;
        $query_args['update_post_term_cache'] = false;
        $unavailable = array('post_ids' => array(), 'total' => 0, 'pages' => 1);
        $offset = ($current_page - 1) * $per_page;
        $target = $offset >= $candidate_limit ? (int) $one_archetype : min($candidate_limit, $offset + $per_page);
        $scan = $this->scan_feed($query_args, $scan_limit, $candidate_limit, $target, $one_archetype, $route);
        if ($scan === null) {
            return $unavailable;
        }
        $filtered_ids = $scan['ids'];
        $exhaustive = $scan['found'] <= $scan_limit;
        $total_items = $exhaustive ? count($filtered_ids) : $scan['found'];

        $page_ids = array_slice($filtered_ids, $offset, $per_page);
        $page_end = min($total_items, $offset + $per_page);
        if (!$route && !$exhaustive && $offset < $page_end && (!$page_ids || $page_end > $candidate_limit)) {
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
            $page_ids = array_merge($page_ids, self::visible_feed_ids($query) ?? array());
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
    private function filter_decks($post_ids, array &$state = array()) {
        // Можно отключить фильтрацию через фильтр
        if (apply_filters('hs_decks_disable_filtering', false) || empty($post_ids)) {
            return $post_ids;
        }

        $filtered = array();
        $previous_deck_name = $state['previous'] ?? null;
        // Минимальное количество игр для показа колоды (можно изменить через фильтр)
        $min_games = $this->feed_game_threshold();
        $filter_duplicates = apply_filters('hs_decks_filter_duplicates', true);
        $archetype_window_size = max(1, absint(apply_filters('hs_decks_archetype_window_size', 6)));
        $archetype_window_limit = max(1, absint(apply_filters('hs_decks_archetype_window_max', 2)));
        $filter_archetype_window = apply_filters('hs_decks_filter_archetype_window', true)
            && $archetype_window_size > 1
            && $archetype_window_limit > 0;
        $recent_archetypes = $state['recent'] ?? array();
        $archetype_lookback = max(0, $archetype_window_size - 1);

        // Both the feed and random rows already prime terms and call feed_ids for metadata.
        foreach ($post_ids as $post_id) {
            $post = get_post($post_id);
            if (!$post) {
                self::$mode_query_failed = true;
                continue;
            }

            // Повтор — это одинаковые имена на карточках, а не в записях.
            $deck_name = (string) apply_filters('hs_decks_card_title', $post->post_title, $post_id);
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

        $state = array('previous' => $previous_deck_name, 'recent' => $recent_archetypes);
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

    /** Для отбора берём то же имя с карточки, что и при проверке соседних повторов. */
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
