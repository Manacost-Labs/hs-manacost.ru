<?php
/**
 * Общая карточка для ленты, отдельной колоды и групп. Подготовка статистики для вывода.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Card {
    private const MONTHS = array('января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря');

    /**
     * @param bool $deck_page Своя страница колоды: заголовок и картинку уже выводит тема,
     *                        поэтому карточка становится панелью с кодом, статистикой и ссылками.
     */
    private function render_deck_card($post_id, $show_proof = true, $show_dust = true, $priority_image = false, $wide_image = null, $deck_page = false, $feed_card = false, $article = false) { // phpcs:ignore Generic.Metrics.CyclomaticComplexity.MaxExceeded -- Прежний долг, снижен с 65 до 63: карточка ленты вынесена в trait-legend-card.php.
        $post_type = get_post_type($post_id);
        // AJAX и WP-CLI формируют ту же ленту до первого вызова шорткода.
        $is_single = $article || $deck_page || (!$feed_card && !did_action('hs_decks_shortcode_called'));
        $use_wide_image = is_bool($wide_image) ? $wide_image : $is_single;
        $single_class = ($is_single ? ' deck-single' : '') . ($deck_page ? ' deck-page' : '');
        $deck_code = get_post_meta($post_id, '_deck_code', true);
        if (empty($deck_code) && $post_type === 'top_deck_legend') {
            $deck_code = get_post_meta($post_id, 'code', true);
        }
        $deck_code = is_string($deck_code) ? trim($deck_code) : '';
        $rank_proof = (string) get_post_meta($post_id, '_rank_proof', true);
        if (empty($rank_proof) && $post_type === 'top_deck_legend') {
            $rank_proof = (string) get_post_meta($post_id, 'evidence', true);
        }
        $custom_tags = get_post_meta($post_id, '_custom_tags', true);
        $custom_tags_array = array();
        foreach (self::custom_tags_to_array($custom_tags) as $custom_tag) {
            if (!$this->is_unknown_deck_author($custom_tag)) {
                $custom_tags_array[] = $custom_tag;
            }
        }
        if (class_exists('Unified_HS_Auto_Tags')) {
            $custom_tags_array = Unified_HS_Auto_Tags::merge($custom_tags_array, Unified_HS_Auto_Tags::stored_tags($post_id));
        }
        $title = $this->deck_card_title($post_id);
        $dust_cost = get_post_meta($post_id, '_dust_cost', true);
        $likes = get_post_meta($post_id, '_deck_likes', true) ?: 0;
        $dislikes = get_post_meta($post_id, '_deck_dislikes', true) ?: 0;
        $thumbnail_id = get_post_thumbnail_id($post_id);
        $deck_image = ($thumbnail_id && !$deck_page) ? $this->render_deck_image_markup($thumbnail_id, $title, $priority_image, $use_wide_image, $post_id, $deck_code, $feed_card) : '';
        $dust_cost = $article ? Unified_HS_Article_Deck::dust((string) $deck_code, $dust_cost) : (int) $dust_cost;
        $stats = $this->get_deck_stats($post_id);
        $wins = $stats['wins'];
        $losses = $stats['losses'];
        $total_games = $stats['games'];
        $winrate = $stats['winrate'];
        $winrate_label = $this->format_winrate($winrate);
        $winrate_class = $winrate >= 50 ? 'good' : ($winrate >= 40 ? 'medium' : 'low');

        // Стример
        $streamer = get_post_meta($post_id, '_deck_streamer', true);
        $player = get_post_meta($post_id, '_deck_player', true);
        $use_feed_shortcode = get_post_meta($post_id, '_use_feed_shortcode', true) === '1';
        $feed_shortcode = get_post_meta($post_id, '_feed_shortcode', true);

        list($class_names, $class_slugs) = $this->card_terms($post_id, $post_type, 'deck_class', 'tags_top_deck_legend');
        $class_name_display = !empty($class_names) ? implode(', ', $class_names) : '';
        $copy_class = $this->copy_class_slug($deck_code, $class_slugs);
        $class_icon_url = $this->get_deck_class_icon_url($class_slugs, $class_names);
        list($mode_names, $mode_slugs) = $this->card_modes($post_id, $post_type, $deck_code);
        $mode_name_display = !empty($mode_names) ? implode(', ', $mode_names) : '';
        $class_chip_icon_url = $this->get_filter_class_icon_url($class_slugs, $class_names);
        $mode_chip_icon_url = $this->get_deck_mode_icon_url($mode_slugs);
        $dust_icon_url = $this->get_plugin_image_url('dust.webp');
        $class_chip_url = $deck_page && count($class_slugs) === 1 ? $this->get_decks_feed_url(array('hs_class' => $class_slugs[0])) : '';
        $mode_chip_url = $deck_page && count($mode_slugs) === 1 ? $this->get_decks_feed_url(array('hs_mode' => $mode_slugs[0])) : '';

        $show_all_class_modes = get_post_meta($post_id, '_show_all_class_modes', true) === '1';
        $display_streamer = $this->is_unknown_deck_author($streamer) ? '' : trim((string) $streamer);
        $display_player_raw = $this->is_unknown_deck_author($player) ? '' : trim((string) $player);
        $display_player = $this->display_token_key($display_player_raw) !== $this->display_token_key($display_streamer)
            ? $display_player_raw
            : '';
        $custom_tags_array = $this->filter_duplicate_visible_tags(
            $custom_tags_array,
            array_merge($class_names, $mode_names, array($display_streamer, $display_player))
        );

        $date_timestamp = get_post_time('U', true, $post_id);
        $added = $this->get_deck_added_time($post_id);
        $tag_keys = array_values(array_map('hs_mb_lower', $custom_tags_array));
        $streamer_key = hs_mb_lower($display_streamer);
        $search_string = hs_mb_lower($title . ' ' . $deck_code . ' ' . implode(' ', $custom_tags_array) . ' ' . $display_streamer . ' ' . $display_player . ' ' . implode(' ', $class_names) . ' ' . implode(' ', $mode_names));
        $deck_post_type = get_post_type($post_id);
        $permalink = '';
        if ($deck_post_type === 'hs_deck' && get_post_status($post_id) === 'publish') {
            $candidate_permalink = get_permalink($post_id);
            if (is_string($candidate_permalink) && $candidate_permalink !== '' && strpos($candidate_permalink, '?p=') === false) {
                $permalink = $candidate_permalink;
            }
        }

        $data = array(
            'deck-id' => $post_id,
            'copy-class' => $copy_class,
            'class' => $show_all_class_modes ? 'all' : implode(',', $class_slugs),
            'mode' => $show_all_class_modes ? 'all' : implode(',', $mode_slugs),
            'title' => hs_mb_lower($title),
            'dust' => $dust_cost,
        );
        $data = $this->card_data_attributes($article ? $data : $data + array(
            'likes' => $likes,
            'dislikes' => $dislikes,
            'games' => $total_games,
            'winrate' => $winrate,
            'date' => $date_timestamp,
            'streamer' => $streamer_key,
            'tags' => wp_json_encode($tag_keys),
            'search' => $search_string,
        ));

        $is_feed_context = !$is_single;
        if ($is_feed_context && $use_feed_shortcode && !empty(trim($feed_shortcode))) {
            $normalized_shortcode = trim($feed_shortcode);
            if (strpos($normalized_shortcode, '[') !== false && substr($normalized_shortcode, -1) !== ']') {
                $normalized_shortcode .= ']';
            }
            $shortcode_html = do_shortcode(shortcode_unautop($normalized_shortcode));
            ob_start();
            ?>
            <div class="deck-card deck-shortcode<?php echo $single_class; ?>"<?php echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- card_data_attributes() экранирует сама. ?>>
                <div class="deck-shortcode-content">
                    <?php echo $shortcode_html; ?>
                </div>
            </div>
            <?php
            return ob_get_clean();
        }

        $list_cards = $deck_page ? array() : $this->get_deck_list_cards((string) $deck_code);
        if ($feed_card) {
            return $this->render_legend_card(array(
                'post_id' => $post_id,
                'data' => $data,
                'title' => $title,
                'permalink' => $permalink,
                'image' => $deck_image,
                'thumbnail_id' => $thumbnail_id,
                'all_classes' => $show_all_class_modes,
                'class_name' => $class_name_display,
                'class_names' => $class_names,
                'class_slugs' => $class_slugs,
                'crest_url' => $class_chip_icon_url ? $class_chip_icon_url : $class_icon_url,
                'mode_name' => $mode_name_display,
                'mode_slugs' => $mode_slugs,
                'streamer' => $display_streamer,
                'player' => $display_player,
                'dust' => $dust_cost,
                'stats' => $stats,
                'winrate_label' => $winrate_label,
                'winrate_class' => $winrate_class,
                'deck_code' => $deck_code,
                'proof' => $show_proof ? $rank_proof : '',
                'list_cards' => $list_cards,
            ));
        }

        $manual = ($article || $deck_page) && $deck_code !== ''
            ? '<noscript><input aria-label="Код колоды" class="deck-code-input" readonly value="' . esc_attr($deck_code) . '"></noscript>'
            : '';
        ob_start();
        ?>
        <div class="deck-card<?php echo $single_class; ?>"<?php echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- card_data_attributes() экранирует сама. ?>>

            <div class="deck-header">
                <?php if (!$deck_page): ?>
                <h3 class="deck-title">
                    <?php if ($class_icon_url): ?>
                    <img class="deck-class-icon" src="<?php echo esc_url($class_icon_url); ?>" alt="<?php echo esc_attr($show_all_class_modes ? 'Все классы' : $class_name_display); ?>" loading="lazy" decoding="async">
                    <?php endif; ?>
                    <?php if ($permalink !== ''): ?>
                    <a href="<?php echo esc_url($permalink); ?>"><?php echo esc_html($title); ?></a>
                    <?php else: ?>
                    <span><?php echo esc_html($title); ?></span>
                    <?php endif; ?>
                </h3>
                <?php endif; ?>
                <div class="deck-meta">
                    <?php
                    // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- render_deck_chip() экранирует сам.
                    echo $show_all_class_modes
                        ? $this->render_deck_chip('deck-class', '', 'Все классы')
                        : $this->render_deck_chip('deck-class', $class_chip_icon_url, $class_name_display, $class_chip_url, 'Колоды класса ' . $class_name_display);
                    echo $show_all_class_modes
                        ? $this->render_deck_chip('deck-mode', '', 'Все режимы')
                        : $this->render_deck_chip('deck-mode', $mode_chip_icon_url, $mode_name_display, $mode_chip_url, 'Колоды режима ' . $mode_name_display);
                    // phpcs:enable
                    ?>
                    <?php if ($show_dust && $dust_cost > 0): ?>
                    <span class="deck-dust"><?php echo $this->render_deck_chip_icon($dust_icon_url); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo esc_html(number_format($dust_cost, 0, ',', ' ')); ?> пыли</span>
                    <?php endif; ?>
                </div>
                <?php if (!$deck_page || $display_streamer || $display_player): ?>
                <div class="deck-meta-secondary">
                    <?php if (!$deck_page): ?>
                    <span class="deck-date"><?php echo $added['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_deck_added_time() экранирует сам. ?></span>
                    <?php endif; ?>
                    <?php if ($display_streamer): ?>
                    <span class="deck-streamer"><?php echo $deck_page ? '<span class="deck-meta-label">Стример</span> ' : ''; ?><?php echo $this->render_streamer_name($post_id, $display_streamer); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_streamer_name() экранирует сам. ?></span>
                    <?php endif; ?>
                    <?php if ($display_player): ?>
                    <span class="deck-player"><?php echo $deck_page ? '<span class="deck-meta-label">Игрок</span> ' : ''; ?><?php echo esc_html($display_player); ?></span>
                    <?php endif; ?>
                    <?php echo $this->render_player_link((bool) $article, array($display_streamer, $display_player)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_player_link() экранирует сам. ?>
                    <?php if ($article) { echo Unified_HS_Article_Deck::contents($list_cards); } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped card names and links. ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($custom_tags_array)): ?>
                <div class="deck-tags">
                    <?php foreach ($custom_tags_array as $tag): ?>
                    <span class="deck-tag"><?php echo esc_html($tag); ?></span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($deck_image): ?>
            <div class="deck-image">
                <?php echo $deck_image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            </div>
            <?php endif; ?>

            <?php if ($deck_page && $deck_code !== ''): ?>
            <div class="deck-code-field">
                <?php echo $this->render_copy_code_button($deck_code) . $manual; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            </div>
            <?php endif; ?>
            <?php if (!$deck_page || ($show_proof && $rank_proof)): ?>
            <div class="deck-actions">
                <?php if (!$deck_page) { echo $this->render_copy_code_button($deck_code) . $manual; } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                <?php if ($show_proof && $rank_proof): ?>
                    <button type="button" class="proof-btn" data-proof="<?php echo esc_url($rank_proof); ?>">
                        Доказательство Легенды
                    </button>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($stats['has_stats']): ?>
            <div class="deck-stats deck-stats-modern">
                <div class="deck-stats-row">
                    <div class="deck-stat-item deck-stat-games">
                        <span class="deck-stat-value"><?php echo esc_html($total_games); ?></span>
                        <span class="deck-stat-label">Игр</span>
                    </div>
                    <div class="deck-stat-item deck-stat-winrate-main">
                        <span class="deck-stat-value deck-stat-winrate-value winrate-<?php echo esc_attr($winrate_class); ?>">
                            <?php echo esc_html($winrate_label); ?>%
                        </span>
                        <span class="deck-stat-label">Винрейт</span>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php echo $show_all_class_modes ? '' : $this->render_deck_archetype_link($post_id, $title, $mode_slugs, $this->get_deck_class_key($class_slugs, $class_names)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            <?php
            if (!$deck_page && !$article) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_deck_list_row() экранирует сам.
                echo $this->render_deck_list_row(array(
                    'post_id' => $post_id,
                    'title' => $title,
                    'permalink' => $permalink,
                    'class_icon_url' => $class_chip_icon_url ? $class_chip_icon_url : $class_icon_url,
                    'class_name' => $show_all_class_modes ? 'Все классы' : $class_name_display,
                    'dust' => (int) $dust_cost,
                    'deck_code' => (string) $deck_code,
                    'has_stats' => !empty($stats['has_stats']),
                    'games' => $total_games,
                    'winrate_label' => isset($winrate_label) ? $winrate_label : '',
                    'winrate_class' => isset($winrate_class) ? $winrate_class : '',
                    'streamer' => $display_streamer,
                    'added' => $this->get_deck_added_time($post_id, true),
                ), $list_cards);
            }
            ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /** Поля карточки для скриптов страницы; пустое значение null пропускает атрибут. */
    private function card_data_attributes(array $data) {
        $html = '';
        foreach ($data as $name => $value) {
            $html .= $value === null ? '' : ' data-' . $name . '="' . esc_attr((string) $value) . '"';
        }
        return $html;
    }

    /**
     * When the deck reached the feed (its publish time, site time zone): visible text
     * and a <time> element with the exact moment for machines and screen readers.
     *
     * @param bool $short Drop the year for the current year (compact list view).
     * @return array{html:string,text:string}
     */
    private function get_deck_added_time($post_id, $short = false) {
        $timestamp = (int) get_post_time('U', true, $post_id);
        if ($timestamp <= 0) {
            return array('html' => '', 'text' => '', 'label' => 'Добавлена');
        }

        $same_year = wp_date('Y', $timestamp) === wp_date('Y');
        $text = wp_date(($short && $same_year) ? 'd.m, H:i' : 'd.m.Y, H:i', $timestamp);
        $label = sprintf(
            'Добавлена в ленту %d %s %s в %s',
            (int) wp_date('j', $timestamp),
            self::MONTHS[(int) wp_date('n', $timestamp) - 1],
            wp_date('Y', $timestamp),
            wp_date('H:i', $timestamp)
        );
        $html = '<time datetime="' . esc_attr(wp_date('c', $timestamp)) . '" title="' . esc_attr($label) . '">'
            . esc_html($text) . '</time>';

        return array('html' => $html, 'text' => $text, 'label' => 'Добавлена');
    }

    public static function get_deck_stats($post_id) {
        $wins = 0;
        $losses = 0;
        $has_record = false;

        $wins_meta = get_post_meta($post_id, '_deck_wins', true);
        $losses_meta = get_post_meta($post_id, '_deck_losses', true);

        if ($wins_meta !== '' && $losses_meta !== '') {
            $wins = absint($wins_meta);
            $losses = absint($losses_meta);
            $has_record = true;
        } else {
            foreach (array('_deck_win_loss', '_deck_stats') as $legacy_key) {
                $legacy_value = get_post_meta($post_id, $legacy_key, true);
                if (!empty($legacy_value) && preg_match('/(\d+)\s*-\s*(\d+)/', $legacy_value, $matches)) {
                    $wins = absint($matches[1]);
                    $losses = absint($matches[2]);
                    $has_record = true;
                    break;
                }
            }
        }

        $record_games = $has_record ? $wins + $losses : 0;
        $games_meta = get_post_meta($post_id, '_deck_games', true);
        $winrate_meta = get_post_meta($post_id, '_deck_winrate', true);
        $games = $games_meta !== '' ? absint($games_meta) : $record_games;

        if ($winrate_meta !== '') {
            $winrate = self::sanitize_winrate_meta($winrate_meta);
        } else {
            $winrate = $record_games > 0 ? round(($wins / $record_games) * 100, 1) : 0;
        }

        return array(
            'wins' => $wins,
            'losses' => $losses,
            'games' => $games,
            'winrate' => $winrate,
            'has_record' => $has_record,
            'has_stats' => $games > 0 || $winrate_meta !== '' || $has_record,
        );
    }

    /** Переводим до wptexturize, чтобы апостроф в Lo'Gosh не мешал поиску при прогреве WP-CLI. */
    private function deck_card_title($post_id) {
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'hs_deck' || $post->post_status !== 'publish' || $post->post_password !== '') {
            return get_the_title($post_id);
        }

        $card = clone $post;
        $card->post_title = apply_filters('hs_decks_card_title', $post->post_title, $post_id);
        return get_the_title($card);
    }

    private function format_winrate($value) {
        return rtrim(rtrim(number_format((float) $value, 1, ',', ''), '0'), ',');
    }

    /** Форма слова при числе: 1 — «игра», 2 — «игры», 5 — «игр». */
    private static function plural_form($count) {
        $mod100 = abs((int) $count) % 100;
        $mod10 = $mod100 % 10;
        if ($mod10 === 1 && $mod100 !== 11) {
            return 1;
        }
        return $mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14) ? 2 : 5;
    }

    private static function format_game_count($count) {
        $count = max(0, (int) $count);

        return number_format($count, 0, ',', ' ') . ' ' . array(1 => 'игра', 2 => 'игры', 5 => 'игр')[self::plural_form($count)];
    }
}
