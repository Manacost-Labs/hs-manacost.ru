<?php
/**
 * Случайная подборка для [hs_decks_random] и [hs_decks random_row].
 */

defined('ABSPATH') || exit;

trait HS_Decks_Random_Row {
    private function render_random_row(array $atts, $per_page, $random_count) {
        ob_start();
        // У подборки нет формы. Готовим старый список тегов только для подписчиков фильтра.
        if (has_filter('hs_decks_tag_scan_max_posts')) {
            $this->prime_legacy_filter_options($atts);
        }
        $this->enqueue_front_assets();
        ?>
        <div class="hs-decks-container hs-decks-container-random">
            <div class="hs-decks-grid hs-decks-grid-random"
                 id="decks-grid"
                 data-per-page="<?php echo esc_attr((string) $per_page); ?>"
                 data-random-columns="<?php echo esc_attr((string) $random_count); ?>">
                <?php $this->render_random_cards($atts, $random_count); ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    private function apply_row_filters(array $args, array $atts) {
        // Добавляем фильтр по классу
        if (!empty($atts['class'])) {
            $args['tax_query'] = array(
                array(
                    'taxonomy' => 'deck_class',
                    'field' => 'slug',
                    'terms' => sanitize_text_field($atts['class'])
                )
            );
        }

        return HS_Decks_Feed_Filters::with_shortcode_dates($args, $atts);
    }

    /** Сохраняет прежний фильтр лимита сканирования и формат транзиента вариантов фильтров. */
    private function prime_legacy_filter_options(array $atts) {
        // Получаем все уникальные теги с учетом фильтра по классу и дате
        $deck_args = array(
            'post_type' => 'hs_deck',
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => 500,
            'fields' => 'ids',
            'no_found_rows' => true,
            'update_post_term_cache' => false,
            'ignore_sticky_posts' => true,
        );

        $deck_args = $this->apply_row_filters($deck_args, $atts);

        // Кэш опций фильтров: инвалидируется через версию (bump_decks_cache_version)
        $cache_version = self::get_decks_cache_version();
        $cache_key = 'hs_decks_filters_v' . $cache_version . '_' . md5(wp_json_encode(array(
            isset($atts['class']) ? $atts['class'] : '',
            isset($atts['time']) ? $atts['time'] : '',
        )));
        $filter_options = get_transient($cache_key);
        if (is_array($filter_options) && isset($filter_options['tags'], $filter_options['streamers'])) {
            return;
        }

        $all_tags = array();
        $all_streamers = array();
        $seen = array();
        $seen_streamers = array();
        $scan_limit = (int) apply_filters('hs_decks_tag_scan_max_posts', 2000);
        $batch_size = 500;
        $paged = 1;
        $scanned = 0;

        do {
            $remaining = $scan_limit > 0 ? $scan_limit - $scanned : $batch_size;
            if ($remaining <= 0) {
                break;
            }

            $batch_args = $deck_args;
            $batch_args['posts_per_page'] = min($batch_size, $remaining);
            $batch_args['paged'] = $paged;
            $batch_args['orderby'] = 'ID';
            $batch_args['order'] = 'ASC';

            $raw_deck_ids = get_posts($batch_args);
            if (empty($raw_deck_ids)) {
                break;
            }

            $deck_ids = Unified_HS_Deck_Visibility::feed_ids($raw_deck_ids);

            foreach ($deck_ids as $deck_id) {
                $tags = get_post_meta($deck_id, '_custom_tags', true);
                if ($tags) {
                    $tags_array = self::custom_tags_to_array($tags);
                    foreach ($tags_array as $tag) {
                        $key = hs_mb_lower($tag);
                        if ($tag !== '' && !isset($seen[$key])) {
                            $seen[$key] = true;
                            $all_tags[] = $tag;
                        }
                    }
                }

                $streamer = trim((string) get_post_meta($deck_id, '_deck_streamer', true));
                if ($streamer !== '') {
                    $streamer_key = hs_mb_lower($streamer);
                    if (!isset($seen_streamers[$streamer_key])) {
                        $seen_streamers[$streamer_key] = true;
                        $all_streamers[] = $streamer;
                    }
                }
            }

            $scanned += count($raw_deck_ids);
            $paged++;
        } while (count($raw_deck_ids) === $batch_size);

        sort($all_tags);
        sort($all_streamers);

        // 1 час; при любом сохранении колоды версия кэша инкрементируется и ключ меняется
        set_transient($cache_key, array(
            'tags' => $all_tags,
            'streamers' => $all_streamers,
        ), HOUR_IN_SECONDS);
    }

    public function decks_random_shortcode($atts) {
        $atts = shortcode_atts(array(
            'count' => 2,
            'class' => '',
            'time' => '',
        ), $atts);

        $atts['random_row'] = max(1, intval($atts['count']));
        unset($atts['count']);

        return $this->decks_shortcode($atts);
    }

    /** Random rows never use feed HTML transients, promotions or pagination. */
    private function render_random_cards(array $atts, int $count) {
        $args = $this->apply_row_filters(array(
            'post_type' => 'hs_deck',
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => $count * 6,
            'orderby' => 'rand',
            'order' => 'DESC',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            'update_post_term_cache' => true,
            'date_query' => array(array(
                'after' => date('Y-m-d', strtotime('-2 days')),
                'inclusive' => true,
            )),
        ), $atts);

        $query = new WP_Query($args);
        $ids = Unified_HS_Deck_Visibility::feed_ids(wp_list_pluck((array) $query->posts, 'ID'), true);
        $ids = array_slice($this->filter_decks($ids), 0, $count);
        if (!$ids) {
            echo '<p class="no-decks">Колоды не найдены</p>';
            return;
        }

        foreach ($ids as $post_id) {
            echo $this->render_deck_card($post_id, true);
        }
    }
}
