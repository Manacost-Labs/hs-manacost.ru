<?php
/**
 * Встроенные карточки разделов сайта и группы колод в статьях.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Embeds {
    /** The reader's view is applied before the first paint; hs-decks-front.js keeps the same key. */
    const VIEW_SCRIPT = '<script>try{const v=localStorage.getItem("hs-decks-view-v3");if(v==="list"||v==="cards")document.currentScript.parentNode.classList.replace("hs-view-deckview","hs-view-"+v);}catch(e){}</script>';
    /** True while embed_markup renders feed cards for another page. */
    private $embedding = false;

    /**
     * Feed markup for another section, built by the feed's own renderers. Nothing is written.
     *
     * $args['posts']: published hs_deck IDs, shown as feed cards in the list view.
     * $args['rows']: decks that are not posts, each {title, code, class, class_name, games, winrate, permalink,
     * mode, optional list_cards keyed by DBF to skip dictionary loading, cards_html, optional played_html},
     * shown as feed cards: the picture view waits for the rendered deck, the tile view has cards_html (the
     * caller's escaped card list), the list view the feed row (class is a class key such as 'druid', mode
     * 'standard' or 'wild'). played_html is the caller's escaped note about the game: when, place, recording.
     * $args['wrap']: extra classes of a feed container around the cards; it takes the reader's remembered view.
     * $args['view']: 'list' keeps the wrapped cards as rows whatever view the reader chose.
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
            'added' => array('html' => (string) ($row['played_html'] ?? ''), 'text' => '', 'label' => 'Сыграна'),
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
        if (isset($args['view']) && $args['view'] === 'list') {
            return $open('list') . '<div class="hs-decks-grid">' . $cards . '</div></div>';
        }
        // Opened early, the connections do not delay the first picture: one for the address, one for the image.
        return $open('deckview') . self::VIEW_SCRIPT
            . '<link rel="preconnect" href="https://api.decks.hs-manacost.ru" crossorigin><link rel="preconnect" href="https://api.decks.hs-manacost.ru">'
            . $this->picture_preload($args['rows'] ?? array())
            . '<div class="hs-decks-grid">' . $cards . '</div>' . $this->picture_script() . '</div>';
    }

    /**
     * The browser asks for the address of the first picture while it still reads the page, before styles and scripts.
     * On a wide screen the first row has more decks. hs-deck-picture.js makes the same request and gets this answer.
     *
     * @param mixed $rows Embedded decks (see embed_markup).
     * @return string
     */
    private function picture_preload($rows) {
        $html = '';
        foreach (array_slice(array_values(array_filter((array) $rows, static fn($row) => !empty($row['code']))), 0, 3) as $index => $row) {
            $html .= '<link rel="preload" as="fetch" crossorigin="anonymous" referrerpolicy="no-referrer"' . ($index ? ' media="(min-width: 1020px)"' : '')
                . ' href="' . esc_url('https://api.decks.hs-manacost.ru/render?deck_code=' . rawurlencode(trim((string) $row['code'])) . '&image_style=parchment') . '">';
        }
        return $html;
    }

    /**
     * The loader printed right after the decks: the first pictures start while the page is still loading its scripts.
     *
     * @return string
     */
    private function picture_script() {
        $path = dirname(__DIR__, 2) . '/assets/js/hs-deck-picture.js';
        $code = is_readable($path) ? (string) file_get_contents($path) : '';
        // The page prints it once per container. The comments stay in the file.
        $code = trim((string) preg_replace('#^\s*(?://.*|/\*\*(?s:.*?)\*/)\n#m', '', $code));
        return $code === '' ? '' : '<script>' . $code . "\nhsDeckPicture.start(document.currentScript.parentNode);</script>";
    }

    /**
     * Place for the rendered deck, so that it does not move the page when it arrives. Deckview draws one of a
     * few canvases by the number of different cards, sideboards included.
     *
     * @param array $list Card list of the deck.
     * @return string
     */
    private function render_picture_place(array $list) {
        $count = count($list['cards'] ?? array()) + array_sum(array_map('count', $list['sideboards'] ?? array()));
        $height = 718;
        foreach (array(12 => 524, 18 => 693, 24 => 569, 30 => 697, 36 => 611) as $limit => $value) {
            if ($count <= $limit) {
                $height = $value;
                break;
            }
        }
        return '<a class="hs-deckview is-waiting" style="aspect-ratio:720/' . $height . '"></a>';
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
        $tiles = isset($row['cards_html']) ? (string) $row['cards_html'] : '';
        $cards = $this->get_deck_list_cards($code, $row['list_cards'] ?? null);
        $html = '<div class="deck-card deck-card--embed">'
            . '<div class="deck-header"><h3 class="deck-title">'
            . ($list['permalink'] !== '' ? '<a href="' . esc_url($list['permalink']) . '">' . esc_html($title) . '</a>' : '<span>' . esc_html($title) . '</span>')
            . '</h3><div class="deck-meta">'
            . $this->render_deck_chip('deck-class', (string) $list['class_icon_url'], (string) $list['class_name'])
            . $this->render_deck_chip('deck-mode', $this->get_deck_mode_icon_url(array($mode[0])), $mode[1])
            . '</div>' . ($list['added']['html'] !== '' ? '<div class="deck-meta-secondary"><span class="deck-date"><span>' . $list['added']['html'] . '</span></span></div>' : '') . '</div>'
            . $this->render_picture_place($cards)
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the caller's escaped card list.
            . $this->render_tile_image($tiles)
            . '<div class="deck-code-field">'
            . $copy_button . '<noscript><input aria-label="Код колоды" class="deck-code-input" readonly value="' . esc_attr($code) . '"></noscript>'
            . '</div>';
        if ($list['has_stats']) {
            $html .= '<div class="deck-stats deck-stats-modern"><div class="deck-stats-row">'
                . '<div class="deck-stat-item deck-stat-games"><span class="deck-stat-value">' . esc_html($list['games']) . '</span><span class="deck-stat-label">Игр</span></div>'
                . '<div class="deck-stat-item deck-stat-winrate-main"><span class="deck-stat-value deck-stat-winrate-value winrate-' . esc_attr($list['winrate_class']) . '">' . esc_html($list['winrate_label']) . '%</span><span class="deck-stat-label">Винрейт</span></div>'
                . '</div></div>';
        }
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
