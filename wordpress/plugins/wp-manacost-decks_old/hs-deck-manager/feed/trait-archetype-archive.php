<?php
/**
 * Архив архетипа, его превью и шаблон страницы.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Archetype_Archive {
    public function archetype_shortcode($atts) {
        $default_per_page = (int) get_option('hs_decks_per_page', self::DEFAULT_PER_PAGE);
        if ($default_per_page < 1) {
            $default_per_page = self::DEFAULT_PER_PAGE;
        }

        $atts = shortcode_atts(array(
            'slug' => '',
            'per_page' => $default_per_page,
            'ads' => '1',
        ), $atts);

        $slug = sanitize_title($atts['slug']);
        if ($slug === '' && is_tax('deck_archetype')) {
            $term = get_queried_object();
            $slug = $term && !is_wp_error($term) ? $term->slug : '';
        }

        if ($slug === '') {
            return '<p class="no-decks">Укажите slug архетипа.</p>';
        }

        $term = get_term_by('slug', $slug, 'deck_archetype');
        if (!$term || is_wp_error($term)) {
            return '<p class="no-decks">Архетип не найден.</p>';
        }

        $filters = HS_Decks_Feed_Filters::read();
        $filters['archetype'] = $term->slug;
        $mode_data = $this->get_archetype_page_mode_data($term->term_id, $filters['mode']);
        $filters['mode'] = !empty($mode_data['slug']) ? sanitize_title($mode_data['slug']) : '';
        $per_page = max(1, absint($atts['per_page']));

        if (class_exists('Unified_HS_Deck_Events')) {
            Unified_HS_Deck_Events::record(0, Unified_HS_Deck_Events::EVENT_ARCHETYPE_OPEN, array('term_id' => $term->term_id, 'slug' => $term->slug), 'shortcode');
        }

        $this->enqueue_front_assets();

        $is_tax_page = is_tax('deck_archetype');
        $term_link = get_term_link($term, 'deck_archetype');
        $atts['_pagination_base'] = !is_wp_error($term_link) && is_string($term_link) ? $term_link : '';
        $cache_ttl = $this->outer_feed_cache_ttl((int) apply_filters('hs_deck_archetype_page_cache_ttl', 12 * HOUR_IN_SECONDS));
        $cache_key = '';
        if ($cache_ttl > 0) {
            $cache_key = 'hs_arch_page_' . md5(wp_json_encode($this->with_feed_ad_salt(array(
                'v' => self::get_decks_cache_version(),
                'plugin' => $this->get_frontend_version(''),
                'term' => $term->term_id,
                'slug' => $term->slug,
                'filters' => $this->normalize_deck_feed_filters_for_cache($filters),
                'per_page' => $per_page,
                'atts' => $atts,
                'taxonomy_page' => $is_tax_page,
            ))));
            $cached_html = get_transient($cache_key);
            if (is_string($cached_html) && $cached_html !== '') {
                return $cached_html;
            }
        }

        $feed = $this->render_decks_feed($filters, $per_page, $atts);

        $image_id = absint(get_term_meta($term->term_id, '_hs_archetype_image_id', true));
        $image_url = $image_id ? wp_get_attachment_image_url($image_id, 'hs_archetype_hero') : '';
        if (!$image_url && $image_id) {
            $image_url = wp_get_attachment_image_url($image_id, 'large');
        }

        $heading_tag = $is_tax_page ? 'h1' : 'h2';
        $class_data = $this->get_archetype_primary_class_data($term->term_id);
        $class_slug = !empty($class_data['slug']) ? sanitize_title((string) $class_data['slug']) : '';
        $class_name = !empty($class_data['name']) ? (string) $class_data['name'] : '';
        $class_info = $class_slug !== '' ? apply_filters('hs_decks_class_info', null, $class_slug) : null;
        if (!is_array($class_info) && $class_slug !== '' && $class_name !== '') {
            $class_info = array(
                'url'          => home_url('/hearthstone-top-decks/' . $class_slug . '/'),
                'name'         => $class_name,
                'genitive'     => $class_name,
                'guide_rubric' => $class_slug,
            );
        }
        $preview_cards = $this->get_archetype_preview_cards($term->term_id, 6, $filters['mode']);
        $mode_entries = $this->get_archetype_index_mode_entries(array($term));
        $updated_ts = !empty($feed['updated']) ? (int) $feed['updated'] : 0;
        $is_archive = $updated_ts > 0 && (time() - $updated_ts) > 60 * DAY_IN_SECONDS;
        // The archetype's statistics page on this site; without a match there is no link.
        $stats_page = $this->get_site_archetype_page(
            $filters['mode'] === 'volnyj' ? 'wild' : 'standard',
            array($term),
            $this->get_archetype_lookup_names(0, $term->name, array($term)),
            $class_slug !== '' || $class_name !== '' ? $this->get_deck_class_key(array($class_slug), array($class_name)) : ''
        );

        ob_start();
        ?>
        <section class="hs-archetype-page" data-archetype="<?php echo esc_attr($term->slug); ?>" data-mode="<?php echo esc_attr($filters['mode']); ?>">
            <header class="hs-archetype-page__header<?php echo $image_url ? ' has-image' : ''; ?>">
                <?php if ($image_url): ?>
                    <span class="hs-archetype-page__media" style="background-image:url(<?php echo esc_url($image_url); ?>);"></span>
                <?php endif; ?>
                <span class="hs-archetype-page__heading">
                    <<?php echo $heading_tag; ?>><?php echo esc_html($term->name); ?></<?php echo $heading_tag; ?>>
                    <?php if (!empty($mode_data['name'])): ?>
                        <span class="hs-archetype-page__mode hs-archetype-row__mode hs-archetype-row__mode--<?php echo esc_attr($filters['mode']); ?>"><?php echo esc_html($mode_data['name']); ?></span>
                    <?php endif; ?>
                    <?php if ($updated_ts > 0): ?>
                        <p class="hs-archetype-page__meta">Последняя сборка: <time datetime="<?php echo esc_attr(gmdate('c', $updated_ts)); ?>"><?php echo esc_html(wp_date('d.m.Y', $updated_ts)); ?></time><?php echo $class_name !== '' ? ' · ' . esc_html($class_name) : ''; ?></p>
                    <?php endif; ?>
                    <?php if (!empty($term->description)): ?>
                        <p><?php echo esc_html($term->description); ?></p>
                    <?php endif; ?>
                </span>
            </header>
            <?php if ($is_archive || (int) ($feed['total'] ?? 0) === 0): ?>
                <div class="hs-archetype-page__notice">
                    <p>
                        <?php if ($updated_ts > 0): ?>
                            <strong>Архив архетипа:</strong> последняя сборка в этом формате датирована <?php echo esc_html(wp_date('d.m.Y', $updated_ts)); ?>.
                        <?php else: ?>
                            <strong>В этом формате пока нет свежих сборок архетипа.</strong>
                        <?php endif; ?>
                        <?php if (is_array($class_info) && !empty($class_info['url'])): ?>
                            Посмотрите актуальные <a href="<?php echo esc_url($class_info['url']); ?>">колоды <?php echo esc_html($class_info['genitive']); ?></a> или <a href="<?php echo esc_url(home_url('/hearthstone-top-decks/')); ?>">общую ленту колод</a>.
                        <?php else: ?>
                            Посмотрите <a href="<?php echo esc_url(home_url('/hearthstone-top-decks/')); ?>">актуальные колоды в общей ленте</a>.
                        <?php endif; ?>
                    </p>
                </div>
            <?php endif; ?>
            <nav class="hs-archetype-page__links" aria-label="Навигация по архетипу">
                <?php if (count($mode_entries) > 1 && is_string($term_link)): ?>
                    <span class="hs-archetype-page__modes">
                        <?php foreach ($mode_entries as $entry): ?>
                            <?php
                            $m_slug = !empty($entry['mode_slug']) ? sanitize_title((string) $entry['mode_slug']) : '';
                            $m_name = !empty($entry['mode_name']) ? (string) $entry['mode_name'] : $m_slug;
                            if ($m_slug === '') {
                                continue;
                            }
                            $m_url = $this->get_archetype_mode_url($term_link, $m_slug);
                            $is_cur = $m_slug === $filters['mode'];
                            ?>
                            <a class="hs-archetype-page__link<?php echo $is_cur ? ' is-current' : ''; ?>" href="<?php echo esc_url($m_url); ?>"<?php echo $is_cur ? ' aria-current="page"' : ''; ?>><?php echo esc_html($m_name); ?></a>
                        <?php endforeach; ?>
                    </span>
                <?php endif; ?>
                <?php if (is_array($class_info)): ?>
                    <a class="hs-archetype-page__link" href="<?php echo esc_url($class_info['url']); ?>">Все колоды: <?php echo esc_html($class_info['name']); ?></a>
                    <a class="hs-archetype-page__link" href="<?php echo esc_url(home_url('/category/gajdy-hearthstone/' . $class_info['guide_rubric'] . '/')); ?>">Гайды и разборы (<?php echo esc_html($class_info['name']); ?>)</a>
                <?php else: ?>
                    <a class="hs-archetype-page__link" href="<?php echo esc_url(home_url('/hearthstone-top-decks/')); ?>">Все топ колоды</a>
                <?php endif; ?>
                <?php if ($stats_page !== null): ?>
                    <a class="hs-archetype-page__link hs-archetype-page__link--stats" href="<?php echo esc_url((string) $stats_page['url']); ?>">Статистика архетипа</a>
                <?php endif; ?>
            </nav>
            <?php if (!empty($preview_cards)): ?>
                <div class="hs-archetype-page__cards">
                    <span class="hs-archetype-page__cards-label">Ключевые карты:</span>
                    <?php
                    $card_labels = array();
                    foreach ($preview_cards as $p_card) {
                        if (!empty($p_card['name'])) {
                            $card_labels[] = (string) $p_card['name'];
                        }
                    }
                    echo esc_html(implode(', ', array_unique($card_labels)));
                    ?>
                </div>
            <?php endif; ?>
            <div class="hs-decks-grid" id="decks-grid" data-server-feed="1" data-per-page="<?php echo esc_attr($per_page); ?>" data-archetype="<?php echo esc_attr($term->slug); ?>" data-mode="<?php echo esc_attr($filters['mode']); ?>">
                <?php echo $feed['html']; ?>
            </div>
            <div class="hs-load-more-container" id="hs-load-more"><?php echo $feed['pagination']; ?></div>
        </section>
        <?php
        $html = ob_get_clean();
        if ($cache_key !== '' && $cache_ttl > 0) {
            self::cache_mode_result($cache_key, $html, $cache_ttl);
        }
        return $html;
    }

    public function template_include_archetype_archive($template) {
        if (!is_tax('deck_archetype')) {
            return $template;
        }

        $custom_template = UNIFIED_HS_PLUGINS_DIR . 'templates/taxonomy-deck-archetype.php';
        if (file_exists($custom_template)) {
            return $custom_template;
        }

        return $template;
    }

    private function get_archetype_preview_cards($term_id, $limit = 5, $mode_slug = '') {
        $term_id = absint($term_id);
        $limit = max(1, min(8, absint($limit)));
        $mode_slug = sanitize_title((string) $mode_slug);
        if (!$term_id) {
            return array();
        }

        $cache_key = 'hs_arch_cards_img5_' . $term_id . '_' . $limit . '_' . md5($mode_slug) . '_v' . self::get_decks_cache_version();
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }

        $tax_query = array(
            array(
                'taxonomy' => 'deck_archetype',
                'field' => 'term_id',
                'terms' => $term_id,
            ),
        );
        $post__in = array();
        if ($mode_slug !== '') {
            $post__in = $this->get_archetype_deck_ids_for_decoded_mode($term_id, $mode_slug);
            if (empty($post__in)) {
                self::cache_mode_result($cache_key, array(), 12 * HOUR_IN_SECONDS);
                return array();
            }
        }

        $deck_query_args = array(
            'post_type' => 'hs_deck',
            'post_status' => 'publish',
            'fields' => 'ids',
            'posts_per_page' => 12,
            'orderby' => 'date',
            'order' => 'DESC',
            'no_found_rows' => true,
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
        if (!empty($post__in)) {
            $deck_query_args['post__in'] = $post__in;
        }

        $deck_ids = get_posts($deck_query_args);

        $scores = array();
        if (!empty($deck_ids) && class_exists('Unified_HS_Deckstring_Helper')) {
            update_meta_cache('post', $deck_ids);
            foreach ($deck_ids as $deck_id) {
                $deck_code = get_post_meta($deck_id, '_deck_code', true);
                if ($deck_code === '') {
                    continue;
                }
                $decoded = Unified_HS_Deckstring_Helper::decode($deck_code);
                if (is_wp_error($decoded) || empty($decoded['cards']) || !is_array($decoded['cards'])) {
                    continue;
                }
                foreach ($decoded['cards'] as $dbf_id => $quantity) {
                    $dbf_id = absint($dbf_id);
                    $quantity = absint($quantity);
                    if (!$dbf_id || !$quantity) {
                        continue;
                    }
                    if (!isset($scores[$dbf_id])) {
                        $scores[$dbf_id] = 0;
                    }
                    $scores[$dbf_id] += $quantity;
                }
            }
        }

        if (empty($scores)) {
            self::cache_mode_result($cache_key, array(), 12 * HOUR_IN_SECONDS);
            return array();
        }

        arsort($scores, SORT_NUMERIC);
        $cards = array();
        foreach (array_keys($scores) as $dbf_id) {
            $card = $this->get_tooltip_card_data($dbf_id);
            if (empty($card)) {
                continue;
            }
            $card['score'] = $scores[$dbf_id];
            $cards[] = $card;
            if (count($cards) >= $limit) {
                break;
            }
        }

        self::cache_mode_result($cache_key, $cards, 12 * HOUR_IN_SECONDS);
        return $cards;
    }
}
