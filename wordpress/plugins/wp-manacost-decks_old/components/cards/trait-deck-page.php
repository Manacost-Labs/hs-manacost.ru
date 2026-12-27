<?php
/**
 * Одиночная колода, соседние сборки архетипа и блоки страницы.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Deck_Page {
    public function single_deck_shortcode($atts) {
        $atts = shortcode_atts(array(
            'id' => 0,
        ), $atts);

        $deck_id = intval($atts['id']);

        if (!Unified_HS_Deck_Visibility::can_show($deck_id)) {
            return '<p style="color:red;">Колода не найдена</p>';
        }

        if (get_post_meta($deck_id, '_hs_deck_archived', true) === '1' && !current_user_can('edit_post', $deck_id)) {
            return '<p class="no-decks">Колода находится в архиве</p>';
        }

        $show_announcement_single = get_post_meta($deck_id, '_show_announcement_single', true) === '1';

        $this->enqueue_front_assets();
        require_once dirname(__DIR__, 2) . '/includes/class-unified-hs-article-deck.php';

        $announcement_box = $show_announcement_single
            ? $this->get_global_announcement_box(true)
            : '';

        // [hs_deck] и [tape-deck] всегда выводят одну колоду. Настройки вида
        // ленты на этой же странице не должны подменять её шорткодом из ленты.
        $card = $this->get_single_deck_html($deck_id);

        ob_start();
        ?>
        <div class="hs-single-deck-container">
            <?php if ($announcement_box): ?>
            <div class="hs-announcement-wrapper">
                <?php echo $announcement_box; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered announcement. ?>
            </div>
            <?php endif; ?>
            <?php echo $card; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered deck. ?>
        </div>

        <?php
        return ob_get_clean();
    }

    private function get_single_deck_html($post_id) {
        $show_proof_option = get_post_meta($post_id, '_show_proof_single', true);
        return $this->render_deck_card($post_id, $show_proof_option === '1', article: true);
    }

    public function inject_deck_into_single($content) {
        if (is_admin() || !in_the_loop() || !is_main_query()) {
            return $content;
        }

        $post = get_post();
        if (!$post || $post->post_type !== 'hs_deck') {
            return $content;
        }

        if (has_shortcode($content, 'hs_deck') || has_shortcode($content, 'hs_decks') || has_shortcode($content, 'hs_deck_group')) {
            return $content;
        }

        $top_block = $this->get_layout_block_html('hs_decks_single_top_content', 'top');
        $bottom_block = $this->get_layout_block_html('hs_decks_single_bottom_content', 'bottom');

        // Заголовок, дату и картинку колоды выводит тема; панель добавляет только то,
        // чего на странице ещё нет: режим, пыль, код с копированием, статистику и ссылки.
        $deck_html = $this->render_deck_page_panel($post->ID);

        return $top_block . $deck_html . $bottom_block . $content;
    }

    private function render_deck_page_panel($post_id) {
        if (!Unified_HS_Deck_Visibility::can_show_panel($post_id)) {
            return '';
        }
        if (get_post_meta($post_id, '_hs_deck_archived', true) === '1' && !current_user_can('edit_post', $post_id)) {
            return '<p class="no-decks">Колода находится в архиве</p>';
        }

        $this->enqueue_front_assets();
        $announcement_box = get_post_meta($post_id, '_show_announcement_single', true) === '1'
            ? $this->get_global_announcement_box(true)
            : '';
        $show_proof = get_post_meta($post_id, '_show_proof_single', true) === '1';

        return '<div class="hs-single-deck-container hs-deck-page-panel">'
            . ($announcement_box ? '<div class="hs-announcement-wrapper">' . $announcement_box . '</div>' : '')
            . $this->render_deck_card($post_id, $show_proof, true, false, null, true)
            . '</div>'
            . $this->render_related_decks($post_id);
    }

    /**
     * Источник «Других колод»: тот же архетип и режим, а для колод без настоящего
     * архетипа — тот же класс и режим. Видимость — как в ленте.
     *
     * «Все колоды архетипа» ведёт на страницу архетипа на сайте (с режимом).
     *
     * @return array{filters: array, title: string, all_url: string, all_label: string}|null
     */
    private function get_related_decks_source($post_id) {
        $mode = $this->get_deck_code_mode_data(get_post_meta($post_id, '_deck_code', true), $post_id);
        $mode_slug = !empty($mode['slug']) ? (string) $mode['slug'] : '';
        $mode_name = !empty($mode['name']) ? (string) $mode['name'] : '';
        if ($mode_slug === '') {
            return null;
        }

        $archetypes = get_the_terms($post_id, 'deck_archetype');
        if ($archetypes && !is_wp_error($archetypes)) {
            foreach ($archetypes as $archetype) {
                if (in_array($archetype->slug, self::PLACEHOLDER_ARCHETYPE_SLUGS, true)) {
                    continue;
                }
                // The site's archetype term page with the deck's format.
                $archetype_url = get_term_link($archetype, 'deck_archetype');
                $all_url = is_wp_error($archetype_url)
                    ? $this->get_decks_feed_url(array('hs_archetype' => $archetype->slug, 'hs_mode' => $mode_slug))
                    : $this->get_archetype_mode_url($archetype_url, $mode_slug);

                return array(
                    'filters' => array('hs_archetype' => $archetype->slug, 'hs_mode' => $mode_slug),
                    'title' => sprintf('Другие колоды архетипа «%s»', apply_filters('hs_decks_related_archetype_name', $archetype->name)),
                    'all_url' => $all_url,
                    'all_label' => 'Все колоды архетипа',
                );
            }
        }

        $classes = get_the_terms($post_id, 'deck_class');
        if (!$classes || is_wp_error($classes) || count($classes) !== 1) {
            return null;
        }
        $class = reset($classes);

        return array(
            'filters' => array('hs_class' => $class->slug, 'hs_mode' => $mode_slug),
            'title' => sprintf('Другие колоды: %s, %s', $class->name, hs_mb_lower($mode_name)),
            'all_url' => $this->get_decks_feed_url(array('hs_class' => $class->slug, 'hs_mode' => $mode_slug)),
            'all_label' => 'Все такие колоды',
        );
    }

    private function get_related_deck_ids($post_id, array $source) {
        $filters = HS_Decks_Feed_Filters::read(array(), $source['filters']);
        $cache_key = 'hs_deck_related_' . absint($post_id) . '_v' . self::get_decks_cache_version();
        if (!empty($filters['archetype'])) {
            // During a file-by-file release the previous manager can still normalize without a term ID.
            $cache_key .= '_a' . ($this->normalize_deck_feed_filters_for_cache($filters)['archive_id'] ?? 'legacy');
        }
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return array_values(array_filter(array_map('absint', $cached)));
        }

        $args = $this->build_deck_feed_query_args($filters, self::RELATED_DECKS_LIMIT);
        // WP_Query игнорирует post__not_in при заданном post__in (архетип + режим), поэтому исключаем так.
        if (!empty($args['post__in'])) {
            $args['post__in'] = array_values(array_diff(array_map('absint', $args['post__in']), array(absint($post_id))));
            if (empty($args['post__in'])) {
                $args['post__in'] = array(0);
            }
        } else {
            $args['post__not_in'] = array(absint($post_id));
        }
        $ids = array_map('absint', self::query_deck_ids_for_transient($args));

        self::cache_mode_result($cache_key, $ids, 6 * HOUR_IN_SECONDS);
        return $ids;
    }

    private function render_related_decks($post_id) {
        $source = $this->get_related_decks_source($post_id);
        if ($source === null) {
            return '';
        }
        $ids = $this->get_related_deck_ids($post_id, $source);
        if (empty($ids)) {
            return '';
        }
        update_meta_cache('post', $ids);
        update_object_term_cache($ids, 'hs_deck');

        $items = '';
        foreach ($ids as $deck_id) {
            $title = get_the_title($deck_id);
            $classes = get_the_terms($deck_id, 'deck_class');
            $class_slugs = array();
            $class_names = array();
            if ($classes && !is_wp_error($classes)) {
                foreach ($classes as $term) {
                    $class_slugs[] = $term->slug;
                    $class_names[] = $term->name;
                }
            }
            $icon_url = $this->get_filter_class_icon_url($class_slugs, $class_names);
            $stats = $this->get_deck_stats($deck_id);
            $dust = (int) get_post_meta($deck_id, '_dust_cost', true);
            $streamer = trim((string) get_post_meta($deck_id, '_deck_streamer', true));
            if ($this->is_unknown_deck_author($streamer)) {
                $streamer = '';
            }

            $meta = array();
            if ($streamer !== '') {
                $meta[] = $streamer;
            }
            $meta[] = get_the_date('d.m.Y', $deck_id);
            if ($dust > 0) {
                $meta[] = number_format($dust, 0, ',', ' ') . ' пыли';
            }

            $stat = '';
            if ($stats['has_stats']) {
                $winrate_class = $stats['winrate'] >= 50 ? 'good' : ($stats['winrate'] >= 40 ? 'medium' : 'low');
                $stat = '<span class="hs-deck-related-stat">'
                    . '<span class="hs-deck-related-winrate winrate-' . esc_attr($winrate_class) . '">' . esc_html($this->format_winrate($stats['winrate'])) . '%</span>'
                    . '<span class="hs-deck-related-games">' . esc_html(self::format_game_count((int) $stats['games'])) . '</span>'
                    . '</span>';
            }

            $items .= '<li><a class="hs-deck-related-item" href="' . esc_url(get_permalink($deck_id)) . '">'
                . ($icon_url !== '' ? '<img class="hs-deck-related-icon" src="' . esc_url($icon_url) . '" alt="" width="32" height="32" loading="lazy" decoding="async">' : '')
                . '<span class="hs-deck-related-body">'
                . '<span class="hs-deck-related-title">' . esc_html($title) . '</span>'
                . '<span class="hs-deck-related-meta">' . esc_html(implode(' · ', $meta)) . '</span>'
                . '</span>'
                . $stat
                . '</a></li>';
        }

        $heading_id = 'hs-deck-related-title-' . absint($post_id);

        return '<section class="hs-deck-related" aria-labelledby="' . esc_attr($heading_id) . '">'
            . '<div class="hs-deck-related-head">'
            . '<h2 class="hs-deck-related-heading" id="' . esc_attr($heading_id) . '">' . esc_html($source['title']) . '</h2>'
            . '<a class="hs-deck-related-all" href="' . esc_url($source['all_url']) . '">'
            . esc_html($source['all_label']) . '<span aria-hidden="true"> →</span>'
            . '</a>'
            . '</div>'
            . '<ul class="hs-deck-related-list">' . $items . '</ul>'
            . '</section>';
    }

    private function get_announcement_data() {
        return array(
            'text' => wp_kses_post(get_option('hs_decks_announcement_text', '')),
            'image' => esc_url_raw(get_option('hs_decks_announcement_image', '')),
            'button_text' => sanitize_text_field(get_option('hs_decks_announcement_button_text', '')),
            'button_url' => esc_url_raw(get_option('hs_decks_announcement_button_url', ''))
        );
    }

    private function has_announcement() {
        $data = $this->get_announcement_data();
        return !empty(trim(wp_strip_all_tags($data['text']))) || !empty($data['image']);
    }

    private function get_global_announcement_box($allow_render = false) {
        if (!$allow_render || !$this->has_announcement()) {
            return '';
        }
        $data = $this->get_announcement_data();
        $image_html = '';
        if (!empty($data['image'])) {
            $image_html = '<div class="hs-announcement-image"><img src="' . esc_url($data['image']) . '" alt=""></div>';
        }
        $text_html = '';
        if (!empty($data['text'])) {
            $text_html = wpautop($data['text']);
        }
        $button_html = '';
        if (!empty($data['button_text']) && !empty($data['button_url'])) {
            $button_html = '<div class="hs-announcement-actions"><a class="hs-announcement-btn" href="' . esc_url($data['button_url']) . '" target="_blank" rel="noopener noreferrer">' . esc_html($data['button_text']) . '</a></div>';
        }
        return '<div class="hs-announcement"><div class="hs-announcement-inner">' . $image_html . '<div class="hs-announcement-text">' . $text_html . $button_html . '</div></div></div>';
    }

    private function get_layout_block_html($option_name, $position) {
        $raw = get_option($option_name, '');
        if (!$raw || trim($raw) === '') {
            return '';
        }
        $content = do_shortcode(wp_kses_post($raw));
        return '<div class="hs-deck-layout-block hs-deck-layout-block--' . esc_attr($position) . '">' . $content . '</div>';
    }
}
