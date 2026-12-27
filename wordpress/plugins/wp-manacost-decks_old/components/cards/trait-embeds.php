<?php
/**
 * Встроенные карточки разделов сайта и группы колод в статьях.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Embeds {
    /** True while embed_markup renders feed cards for another page. */
    private $embedding = false;

    /**
     * Feed markup for another section, built by the feed's own renderers. Nothing is written.
     *
     * $args['posts']: published hs_deck IDs, shown as feed cards in the list view.
     * $args['rows']: decks that are not posts, each {title, code, class, class_name, games, winrate, permalink,
     * mode, optional list_cards keyed by DBF to skip dictionary loading, cards_html}, shown as feed cards: the card view has cards_html (the caller's escaped card list)
     * in place of the deck image, the list view the feed row (class is a class key such as 'druid', mode
     * 'standard' or 'wild').
     * $args['wrap']: extra classes of a feed container around the cards; it takes the feed's remembered view.
     * $args['view']: 'list' keeps the wrapped cards as rows whatever view the reader chose in the feed.
     * $args['brief']: rows also carry brief_html, the caller's escaped short card; it is the first view of the
     * container, with its own remembered choice, and gets the copy button (labelled brief_copy).
     * Feed scripts (paging, ads, view counts) leave the container alone.
     *
     * @param string $html Markup from an earlier filter.
     * @param array  $args What to render.
     * @return string
     */
    public function embed_markup($html, $args) {
        $args = is_array($args) ? $args : array();
        $out = '';
        if (!empty($args['posts']) && is_array($args['posts'])) {
            $ids = array_values(array_filter(array_map('absint', $args['posts']), static function ($id) {
                return $id > 0 && get_post_type($id) === 'hs_deck' && get_post_status($id) === 'publish' && Unified_HS_Deck_Visibility::can_show($id);
            }));
            update_object_term_cache($ids, 'hs_deck');
            // Embedded on the site's own archetype page: no outside «Об архетипе» link.
            $this->embedding = true;
            try {
                foreach ($ids as $id) {
                    $out .= $this->render_deck_card($id);
                }
            } finally {
                $this->embedding = false;
            }
        }
        if (!empty($args['rows']) && is_array($args['rows'])) {
            foreach ($args['rows'] as $row) {
                if (!is_array($row) || empty($row['code'])) {
                    continue;
                }
                $out .= $this->render_embed_row($row);
            }
        }
        if ($out !== '') {
            $this->enqueue_front_assets();
            if (isset($args['wrap'])) {
                $out = $this->embed_container($out, $args);
            }
        }
        return $html . $out;
    }

    /**
     * Prepare the feed fields of a deck that is not a post.
     *
     * @param array $row Embedded deck (see embed_markup).
     * @return string
     */
    private function render_embed_row(array $row) {
        $key = isset($row['class']) ? (string) $row['class'] : '';
        $key = array('demonhunter' => 'dh', 'deathknight' => 'dk')[$key] ?? $key;
        $winrate = isset($row['winrate']) && is_numeric($row['winrate']) ? (float) $row['winrate'] : null;
        $games = isset($row['games']) ? absint($row['games']) : 0;
        return $this->render_row_deck_card($row, array(
            'post_id' => 0,
            'title' => isset($row['title']) ? (string) $row['title'] : '',
            'permalink' => isset($row['permalink']) ? (string) $row['permalink'] : '',
            'class_icon_url' => $this->get_filter_class_icon_url(array($key), array()),
            'class_name' => isset($row['class_name']) ? (string) $row['class_name'] : '',
            'dust' => 0,
            'deck_code' => (string) $row['code'],
            'has_stats' => $games > 0 || $winrate !== null,
            'games' => number_format($games, 0, ',', ' '),
            'winrate_label' => $winrate === null ? '—' : number_format($winrate, 1, ',', ''),
            'winrate_class' => $winrate === null ? '' : ($winrate >= 50 ? 'good' : ($winrate >= 40 ? 'medium' : 'low')),
            'streamer' => '',
            'added' => array('html' => '', 'text' => ''),
        ));
    }

    /**
     * Feed container that opens with the reader's remembered view before the first paint.
     *
     * @param string $cards Rendered cards.
     * @param array  $args  What to render (see embed_markup).
     * @return string
     */
    private function embed_container($cards, array $args) {
        $open = static fn($view) => '<div class="hs-decks-container-server hs-view-' . $view . ' ' . esc_attr((string) $args['wrap']) . '" data-hs-decks-embed>';
        $grid = '<div class="hs-decks-grid">' . $cards . '</div></div>';
        if (isset($args['view']) && $args['view'] === 'list') {
            return $open('list') . $grid;
        }
        $first = empty($args['brief']) ? 'deckview' : 'brief';
        $key = $args['wrap'] === 'hscl-decks' ? 'hscl-decks-view-v2' : 'hs-decks-view-v2';
        if ($first === 'brief') {
            $key = 'hs-decks-brief-view';
        }
        return $open($first)
            . '<script>try{const v=localStorage.getItem(' . wp_json_encode($key) . '),box=document.currentScript.parentNode;if(["list","cards","deckview"].includes(v)){box.classList.remove("hs-view-' . $first . '");if(v!=="cards")box.classList.add("hs-view-"+v);}}catch(e){}</script>'
            . $grid;
    }

    /**
     * A deck that is not a post as a feed card: title, class and format, its card list where posts have
     * the deck image, the code field with the copy button, games and winrate; the list row for the list view.
     *
     * @param array $row  Embedded deck (see embed_markup).
     * @param array $list Feed row fields.
     * @return string
     */
    private function render_row_deck_card(array $row, array $list) {
        $mode = isset($row['mode']) && $row['mode'] === 'wild' ? array('volnyj', 'Вольный') : array('standart', 'Стандарт');
        $title = $list['title'] !== '' ? $list['title'] : 'Колода';
        $code = (string) $list['deck_code'];
        $copy_button = $this->render_copy_code_button($code);
        $cards = isset($row['cards_html']) ? (string) $row['cards_html'] : '';
        $html = '<div class="deck-card deck-card--embed">'
            . '<div class="deck-header"><h3 class="deck-title">'
            . ($list['permalink'] !== '' ? '<a href="' . esc_url($list['permalink']) . '">' . esc_html($title) . '</a>' : '<span>' . esc_html($title) . '</span>')
            . '</h3><div class="deck-meta">'
            . $this->render_deck_chip('deck-class', (string) $list['class_icon_url'], (string) $list['class_name'])
            . $this->render_deck_chip('deck-mode', $this->get_deck_mode_icon_url(array($mode[0])), $mode[1])
            . '</div></div>'
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the caller's escaped card list.
            . $this->render_tile_image($cards)
            . '<div class="deck-code-field">'
            . $copy_button . '<noscript><input aria-label="Код колоды" class="deck-code-input" readonly value="' . esc_attr($code) . '"></noscript>'
            . '</div>';
        if ($list['has_stats']) {
            $html .= '<div class="deck-stats deck-stats-modern"><div class="deck-stats-row">'
                . '<div class="deck-stat-item deck-stat-games"><span class="deck-stat-value">' . esc_html($list['games']) . '</span><span class="deck-stat-label">Игр</span></div>'
                . '<div class="deck-stat-item deck-stat-winrate-main"><span class="deck-stat-value deck-stat-winrate-value winrate-' . esc_attr($list['winrate_class']) . '">' . esc_html($list['winrate_label']) . '%</span><span class="deck-stat-label">Винрейт</span></div>'
                . '</div></div>';
        }
        if (!empty($row['brief_html'])) {
            $html .= '<div class="deck-brief">' . $row['brief_html']
                . $this->render_copy_code_button($code, (string) ($row['brief_copy'] ?? 'Код колоды')) . '</div>';
        }
        $cards = $this->get_deck_list_cards($code, $row['list_cards'] ?? null);
        return $html . $this->render_deck_list_row($list, $cards) . '</div>';
    }

    public function deck_group_shortcode($atts) {
        $atts = shortcode_atts(array(
            'ids' => '',
            'columns' => '3',
            'view' => ''
        ), $atts);

        $deck_ids = array_filter(array_map('intval', explode(',', $atts['ids'])), array(Unified_HS_Deck_Visibility::class, 'can_show'));
        if ($atts['view'] === 'list') {
            $visible = array_filter($deck_ids, static function ($deck_id) {
                return get_post_meta($deck_id, '_hs_deck_archived', true) !== '1' || current_user_can('edit_post', $deck_id);
            });
            return $this->embed_markup('', array('posts' => $visible, 'wrap' => 'hs-deck-group-list', 'view' => 'list'));
        }
        $columns = intval($atts['columns']);
        $announcement_box = $this->get_global_announcement_box();

        if (empty($deck_ids)) {
            return '<p>Не указаны ID колод</p>';
        }

        ob_start();

        $this->enqueue_front_assets();
        // Static CSS для группы (cacheable inline-style на handle).
        // grid-template-columns динамический → задаётся через CSS-переменную в data-атрибуте.
        wp_add_inline_style(
            'hs-decks-front',
            '.hs-deck-group-container{max-width:1200px;margin:20px auto}'
            . '.hs-deck-group-grid{display:grid;grid-template-columns:repeat(var(--hs-cols,3),1fr);gap:20px}'
            . '.hs-deck-group-card{background:linear-gradient(135deg,#ded5c5 0%,#b9a889 100%);border-radius:8px;padding:15px;box-shadow:0 5px 15px rgba(0,0,0,0.2)}'
            . '.hs-deck-group-card h4{margin:0 0 10px 0;color:#2c3e50;font-size:16px;text-align:center}'
            . '.hs-deck-group-card img{width:100%;border-radius:8px;margin-bottom:10px}'
            . '.hs-deck-group-card .copy-code-btn{width:100%}'
            . '@media (max-width:768px){.hs-deck-group-grid{grid-template-columns:1fr}}'
        );
        update_object_term_cache($deck_ids, 'hs_deck');
        $cols_safe = max(1, min(6, intval($columns)));
        ?>
        <div class="hs-deck-group-container" style="--hs-cols:<?php echo $cols_safe; ?>;">
            <?php if ($announcement_box): ?>
            <div class="hs-announcement-wrapper">
                <?php echo $announcement_box; ?>
            </div>
            <?php endif; ?>
            <div class="hs-deck-group-grid">
                <?php foreach ($deck_ids as $deck_id):
                    if (get_post_meta($deck_id, '_hs_deck_archived', true) === '1' && !current_user_can('edit_post', $deck_id)) {
                        continue;
                    }
                    $deck_code = get_post_meta($deck_id, '_deck_code', true);
                    $post_type = get_post_type($deck_id);
                    list(, $class_slugs) = $this->card_terms($deck_id, $post_type, 'deck_class', 'tags_top_deck_legend');
                    list(, $mode_slugs) = $this->card_modes($deck_id, $post_type, $deck_code);
                    $copy_class = $this->copy_class_slug($deck_code, $class_slugs);
                    $deck_image = get_the_post_thumbnail_url($deck_id, 'medium');
                    $title = get_the_title($deck_id);
                ?>
                <div class="hs-deck-group-card" data-deck-id="<?php echo $deck_id; ?>"
                     data-copy-class="<?php echo esc_attr($copy_class); ?>"
                     data-mode="<?php echo esc_attr(implode(',', $mode_slugs)); ?>">
                    <h4><?php echo esc_html($title); ?></h4>
                    <?php if ($deck_image): ?>
                        <img src="<?php echo esc_url($deck_image); ?>" alt="<?php echo esc_attr($title); ?>" loading="lazy" decoding="async">
                    <?php endif; ?>
                    <?php echo $this->render_copy_code_button($deck_code); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }
}
