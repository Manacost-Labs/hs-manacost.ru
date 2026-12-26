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
        $random_args = array(
            'posts_per_page' => $random_count * 6,
            'orderby' => 'rand',
            'date_query' => array(
                array(
                    'after' => date('Y-m-d', strtotime('-2 days')),
                    'inclusive' => true
                )
            )
        );
        ?>
        <div class="hs-decks-container hs-decks-container-random">
            <div class="hs-decks-grid hs-decks-grid-random"
                 id="decks-grid"
                 data-per-page="<?php echo $per_page; ?>"
                 data-random-columns="<?php echo $random_count; ?>">
                <?php echo $this->get_decks_html($random_args, $atts); ?>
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

            $deck_ids = $this->filter_deck_feed_flags($raw_deck_ids);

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

    private function get_decks_html($args = array(), $shortcode_atts = array()) {
        $default_args = array(
            'post_type' => 'hs_deck',
            'posts_per_page' => (int) apply_filters('hs_decks_feed_max_posts', 250),
            'orderby' => 'date',
            'order' => 'DESC',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            // Прогреваем term cache: render_deck_card() ниже зовёт get_the_terms()
            // для deck_class/deck_mode на каждую колоду — без префетча это N+1.
            'update_post_term_cache' => true,
        );

        $args = wp_parse_args($args, $default_args);

        // --- Транзиент-кэш HTML карточек ---
        // Ключ привязан к версии (bump_decks_cache_version на save/delete колоды) и к параметрам.
        // НЕ кэшируем random-режим (orderby=rand) — иначе все посетители увидят одинаковую "случайность".
        // TTL увеличен до 12 часов для оптимальной производительности — кэш сбрасывается автоматически при сохранении колод
        $is_random = (isset($args['orderby']) && $args['orderby'] === 'rand');
        $cache_ttl = (int) apply_filters('hs_decks_html_cache_ttl', 12 * HOUR_IN_SECONDS);
        $cache_key = '';
        if (!$is_random && $cache_ttl > 0) {
            $key_payload = array(
                'v'    => self::get_decks_cache_version(),
                'plugin' => $this->get_frontend_version(''),
                'args' => $args,
                'sc'   => $shortcode_atts,
            );
            // Транзиенты в WP-БД ограничены 172 байтами на ключ — md5 укладывается.
            $cache_key = 'hs_decks_html_' . md5(wp_json_encode($key_payload));
            $cached = get_transient($cache_key);
            if (false !== $cached && is_string($cached)) {
                return $cached;
            }
        }

        $args = $this->apply_row_filters($args, $shortcode_atts);
        $query = new WP_Query($args);

        ob_start();

        if ($query->have_posts()) {
            // Собираем ID без the_post()/wp_reset_postdata() — нам не нужен глобальный $post,
            // и get_post() ниже работает из object cache, который WP_Query уже прогрел.
            $all_posts = wp_list_pluck($query->posts, 'ID');

            $all_posts = $this->filter_deck_feed_flags($all_posts, $is_random);

            // Фильтруем колоды: убираем последовательные дубликаты и колоды с малым числом игр
            $filtered_posts = $this->filter_decks($all_posts);
            if ($is_random && !empty($shortcode_atts['random_row'])) {
                $filtered_posts = array_slice($filtered_posts, 0, max(1, absint($shortcode_atts['random_row'])));
            }

            $show_feed_ads = $this->should_render_feed_ads($args, $shortcode_atts);

            // Выводим отфильтрованные колоды
            if (!empty($filtered_posts)) {
                $deck_index = 0;
                $ad_index = 0;
                foreach ($filtered_posts as $post_id) {
                    echo $this->render_deck_card($post_id, true);
                    $deck_index++;
                    if ($show_feed_ads && $this->should_insert_feed_ad_after($deck_index)) {
                        $ad_index++;
                        echo $this->render_feed_ad_card($ad_index);
                    }
                }
            } else {
                echo '<p class="no-decks">Колоды не найдены</p>';
            }
        } else {
            echo '<p class="no-decks">Колоды не найдены</p>';
        }

        $html = ob_get_clean();

        if ($cache_key !== '') {
            set_transient($cache_key, $html, $cache_ttl);
        }

        return $html;
    }
}
