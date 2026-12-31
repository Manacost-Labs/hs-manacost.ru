<?php
/**
 * Состав колоды, кривая маны, дополнительные карты и подсказки для режима списка.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Card_List {
    /**
     * Filter callback: the feed's card mana map (dbf => cost) on top of what the filter got.
     *
     * @param mixed $map Earlier map.
     * @return array<int, int>
     */
    public function card_mana_filter($map) {
        return (is_array($map) ? $map : array()) + HS_Decks_Card_Catalog::get_card_mana_map();
    }

    /**
     * Карты колоды для вида «Список»: по стоимости, затем по имени, и кривая маны.
     *
     * @return array{cards: array<int, array<string, mixed>>, curve: int[], sideboards: array<int, array<int, array<string, mixed>>>, incomplete?: bool}
     */
    private function get_deck_list_cards($deck_code, ?array $known = null) {
        $result = array('cards' => array(), 'curve' => array(), 'sideboards' => array());
        if (trim((string) $deck_code) === '' || !class_exists('Unified_HS_Deckstring_Helper')) {
            return $result;
        }
        $decoded = Unified_HS_Deckstring_Helper::decode($deck_code);
        if (is_wp_error($decoded) || empty($decoded['cards']) || !is_array($decoded['cards'])) {
            return $result;
        }

        $mana = $known === null ? HS_Decks_Card_Catalog::get_card_mana_map() : array();
        $card_cost = static function (array $card, int $dbf) use ($mana) {
            return $card['cost'] ?? $mana[$dbf] ?? apply_filters('hs_deck_card_cost', null, $dbf, (string) ($card['asset_id'] ?? ''));
        };
        $curve = array_fill(0, 8, 0);
        $has_mana = false;
        foreach ($decoded['cards'] as $dbf_id => $count) {
            $card = $known === null ? $this->get_tooltip_card_data($dbf_id) : ($known[$dbf_id] ?? array());
            if (empty($card)) {
                $result['incomplete'] = true;
                continue;
            }
            $cost = $card_cost($card, (int) $dbf_id);
            if ($cost !== null) {
                $has_mana = true;
                $curve[min(7, $cost)] += (int) $count;
            }
            $card['count'] = (int) $count;
            $card['cost'] = $cost;
            $result['cards'][] = $card;
        }

        $by_cost = static function ($left, $right) {
            $left_cost = $left['cost'] === null ? 99 : $left['cost'];
            $right_cost = $right['cost'] === null ? 99 : $right['cost'];
            return ($left_cost <=> $right_cost) ?: strcmp((string) $left['name'], (string) $right['name']);
        };
        usort($result['cards'], $by_cost);
        $result['curve'] = $has_mana ? $curve : array();

        // Карты вне колоды (модули Зиллиакса, группа E.T.C.) — отдельно, в кривую не входят.
        $owner_names = array();
        foreach ($result['cards'] as $card) {
            $owner_names[(int) $card['dbf_id']] = (string) $card['name'];
        }
        $sideboards = isset($decoded['sideboards']) && is_array($decoded['sideboards']) ? $decoded['sideboards'] : array();
        foreach ($sideboards as $owner_id => $owner_cards) {
            if (!isset($owner_names[(int) $owner_id])) {
                continue;
            }
            foreach ((array) $owner_cards as $dbf_id => $count) {
                $card = $known === null ? $this->get_tooltip_card_data($dbf_id) : ($known[$dbf_id] ?? array());
                // Косметический облик владельца (у Зиллиакса — TOY_330t*) называется так же, как он сам: это не модуль.
                if (empty($card) || (string) $card['name'] === $owner_names[(int) $owner_id]) {
                    continue;
                }
                $card['count'] = (int) $count;
                $card['cost'] = $card_cost($card, (int) $dbf_id);
                $result['sideboards'][(int) $owner_id][] = $card;
            }
            if (!empty($result['sideboards'][(int) $owner_id])) {
                usort($result['sideboards'][(int) $owner_id], $by_cost);
            }
        }

        return $result;
    }

    /**
     * Строка колоды для вида «Список»: класс, название, пыль, винрейт, игры,
     * стример, время добавления, кнопка копирования, портреты карт с подсказкой и кривая маны.
     * В видах «Картинки» и «Плитки» строка скрыта CSS, её портреты не загружаются.
     */
    private function render_deck_list_row(array $deck, array $list) {
        $title_html = $deck['permalink'] !== ''
            ? '<a class="deck-list-title" href="' . esc_url($deck['permalink']) . '">' . esc_html($deck['title']) . '</a>'
            : '<span class="deck-list-title">' . esc_html($deck['title']) . '</span>';

        $html = '<div class="deck-list-row">';
        $html .= '<div class="deck-list-main">';
        // Место в Легенде есть у колод ленты; на телефоне медаль занимает место герба.
        $html .= empty($deck['place']) ? '' : $this->render_legend_medal($deck['place'], ' deck-list-place', 'место в Легенде');
        $html .= '<span class="deck-list-class">';
        if ($deck['class_icon_url'] !== '' && $deck['class_icon_url'] !== null) {
            $html .= '<img src="' . esc_url($deck['class_icon_url']) . '" alt="' . esc_attr($deck['class_name']) . '" width="40" height="40" loading="lazy" decoding="async">';
        }
        $html .= '</span>';
        $html .= '<span class="deck-list-name">' . $title_html;
        if ($deck['dust'] > 0) {
            $html .= '<span class="deck-list-dust">' . $this->render_deck_chip_icon($this->get_plugin_image_url('dust.webp'))
                . esc_html(number_format($deck['dust'], 0, ',', ' ')) . '<span class="screen-reader-text"> пыли</span></span>';
        }
        $html .= '</span>';

        $html .= '<dl class="deck-list-stats">';
        if ($deck['has_stats']) {
            $html .= '<div class="deck-list-stat"><dt>Винрейт</dt><dd class="winrate-' . esc_attr($deck['winrate_class']) . '">'
                . esc_html($deck['winrate_label']) . '%</dd></div>';
            $html .= '<div class="deck-list-stat"><dt>Игр</dt><dd>' . esc_html($deck['games']) . '</dd></div>';
        }
        if ($deck['streamer'] !== '') {
            $html .= '<div class="deck-list-stat deck-list-stat--streamer"><dt>Стример</dt><dd class="deck-streamer">'
                . $this->render_streamer_name($deck['post_id'], $deck['streamer']) . '</dd></div>';
        }
        if (!empty($deck['added']['html'])) {
            $html .= '<div class="deck-list-stat deck-list-stat--date"><dt>' . esc_html($deck['added']['label']) . '</dt><dd>' . $deck['added']['html'] . '</dd></div>';
        }
        $html .= '</dl>';
        $html .= $deck['deck_code'] !== '' ? $this->render_copy_code_button($deck['deck_code']) : '';
        $html .= '</div>';

        if (!empty($list['cards'])) {
            // On a phone every portrait, those of a sideboard too, takes one cell of the grid.
            $cells = count($list['cards']) + array_sum(array_map('count', $list['sideboards']));
            $html .= '<ul class="deck-list-cards" data-cells="' . $cells . '" aria-label="' . esc_attr('Карты колоды ' . $deck['title']) . '">';
            foreach ($list['cards'] as $card) {
                $owner_id = isset($card['dbf_id']) ? (int) $card['dbf_id'] : 0;
                if (!empty($list['sideboards'][$owner_id])) {
                    // Карта и её группа в одном пункте списка: при переносе строки они не разъезжаются.
                    $html .= '<li class="deck-list-card deck-list-card--owner">' . $this->render_deck_list_card($card)
                        . $this->render_deck_list_sideboard($card, $list['sideboards'][$owner_id]) . '</li>';
                    continue;
                }
                $html .= '<li class="deck-list-card">' . $this->render_deck_list_card($card) . '</li>';
            }
            $html .= '</ul>';
        }

        return $html . (empty($list['curve']) ? '' : $this->render_deck_list_curve($list['curve'])) . '</div>';
    }

    private function render_deck_list_curve(array $curve) {
        $peak = max(1, max($curve));
        $summary = array();
        $bars = '';
        foreach ($curve as $cost => $amount) {
            $summary[] = ($cost === 7 ? '7+' : $cost) . ': ' . $amount;
            $bars .= '<span class="deck-list-curve-bar" style="height:' . (int) round($amount / $peak * 100) . '%"></span>';
        }
        return '<div class="deck-list-curve" role="img" aria-label="' . esc_attr('Кривая маны — ' . implode(', ', $summary)) . '">' . $bars . '</div>';
    }

    /**
     * Карты вне колоды сразу за своей картой: «Модули» Зиллиакса, «Группа» E.T.C.
     * и подпись «Доп. карты» для остальных владельцев сайдборда.
     */
    private function render_deck_list_sideboard(array $owner, array $cards) {
        $owner_name = isset($owner['name']) ? (string) $owner['name'] : '';
        $owner_dbf = isset($owner['dbf_id']) ? (int) $owner['dbf_id'] : 0;
        $key = function_exists('mb_strtolower') ? mb_strtolower($owner_name, 'UTF-8') : strtolower($owner_name);
        $label = 'Доп. карты';
        // 102983 — «Зиллиакс Делюкс 3000», 90749 — «Музыкальный менеджер E.T.C.».
        if ($owner_dbf === 102983 || strpos($key, 'зиллиакс') !== false || strpos($key, 'zilliax') !== false) {
            $label = 'Модули';
        } elseif ($owner_dbf === 90749 || strpos($key, 'e.t.c') !== false) {
            $label = 'Группа';
        }

        $html = '<span class="deck-list-sideboard">'
            . '<span class="deck-list-sideboard-label" aria-hidden="true">' . esc_html($label) . '</span>'
            . '<span class="screen-reader-text">' . esc_html($label . ' для «' . $owner_name . '»:') . '</span>';
        foreach ($cards as $card) {
            $html .= $this->render_deck_list_card($card);
        }

        return $html . '</span>';
    }

    /** Портрет карты: арт в круге, ×2 или звезда легендарки, подсказка с картинкой карты. */
    private function render_deck_list_card(array $card) {
        $name = isset($card['name']) && $card['name'] !== '' ? (string) $card['name'] : ('DBF ' . absint($card['dbf_id']));
        $rarity = isset($card['rarity']) && in_array($card['rarity'], array('common', 'rare', 'epic', 'legendary'), true) ? $card['rarity'] : 'common';
        // Портреты грузятся прямо с CDN HearthstoneJSON (как в ленте игр Полей сражений):
        // прокси сайта — это PHP с лимитом запросов, он не выдерживает 100+ картинок на экране.
        // Прокси остаётся запасным вариантом для отдельной картинки, которая не загрузилась.
        $art = !empty($card['art_image_raw']) ? (string) $card['art_image_raw'] : (!empty($card['art_image']) ? (string) $card['art_image'] : '');
        $badge = '';
        if ((int) $card['count'] > 1) {
            $badge = '<span class="deck-list-card-badge"><span aria-hidden="true">×' . (int) $card['count'] . '</span>'
                . '<span class="screen-reader-text">, ' . (int) $card['count'] . ' копии</span></span>';
        } elseif ($rarity === 'legendary') {
            $badge = '<span class="deck-list-card-badge deck-list-card-badge--legendary">'
                . '<svg viewBox="0 0 12 12" width="10" height="10" aria-hidden="true" focusable="false"><path fill="currentColor" d="M6 .7 7.6 4l3.7.5-2.7 2.6.7 3.6L6 9l-3.3 1.7.7-3.6L.7 4.5 4.4 4z"/></svg>'
                . '<span class="screen-reader-text">, легендарная</span></span>';
        }
        // Если картинка не загрузилась, в круге видна стоимость карты, а не обрывок alt-текста.
        $label = '<span class="deck-list-card-art"' . ($card['cost'] !== null ? ' data-cost="' . (int) $card['cost'] . '"' : '') . '>';
        $fallback = !empty($card['art_image']) && $card['art_image'] !== $art ? (string) $card['art_image'] : '';
        $label .= $art !== ''
            ? '<img class="deck-list-card-img" src="' . esc_url($art) . '"' . ($fallback !== '' ? ' data-fallback="' . esc_url($fallback) . '"' : '')
                . ' alt="' . esc_attr($name) . '" width="40" height="40" loading="lazy" decoding="async" data-no-lazy="1">'
            : '<span class="screen-reader-text">' . esc_html($name) . '</span>';
        $label .= '</span>' . $badge;

        if (empty($card['raw_image'])) {
            return '<span class="deck-list-card-face hs-rarity-' . esc_attr($rarity) . '">' . $label . '</span>';
        }
        $tooltip_image = function_exists('hs_smart_tooltip_image_proxy_url')
            ? hs_smart_tooltip_image_proxy_url((string) $card['raw_image'])
            : (string) $card['raw_image'];

        $path = apply_filters('hs_deck_card_path', '', (int) ($card['dbf_id'] ?? 0));
        $attrs = ' class="deck-list-card-face hs-card-tooltip hs-rarity-' . esc_attr($rarity) . '" data-image="' . esc_url($tooltip_image)
            . '" data-image-raw="' . esc_url($card['raw_image']) . '"';
        if ($path !== '') {
            return '<a href="' . esc_url($path) . '"' . $attrs . '>' . $label . '</a>';
        }
        return '<span' . $attrs . '>' . $label . '</span>';
    }

    private function get_tooltip_card_asset_id(array $entry, $fallback = '') {
        $img = isset($entry['img']) ? (string) $entry['img'] : '';
        if ($img !== '') {
            $path = wp_parse_url($img, PHP_URL_PATH);
            if (is_string($path) && preg_match('#/([^/]+)\.(?:png|webp|jpg|jpeg)$#i', $path, $matches)) {
                $asset_id = $this->sanitize_tooltip_card_asset_id($matches[1]);
                if ($asset_id !== '') {
                    return $asset_id;
                }
            }
        }

        return $this->sanitize_tooltip_card_asset_id((string) $fallback);
    }

    /**
     * HearthstoneJSON art paths are case-sensitive, so the ID must not pass
     * through sanitize_file_name(): cyr2lat lowercases it and the art 404s.
     */
    private function sanitize_tooltip_card_asset_id($asset_id) {
        $asset_id = (string) $asset_id;
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $asset_id) || ctype_digit($asset_id)) {
            return '';
        }
        return $asset_id;
    }

    private function get_tooltip_card_data($dbf_id) {
        static $bundle = null;

        $dbf_id = absint($dbf_id);
        if (!$dbf_id
            || !function_exists('hs_smart_tooltip_get_dictionary')
            || !function_exists('hs_smart_tooltip_resolve_card_id')
            || !function_exists('hs_smart_tooltip_normalize_entry')
        ) {
            return array();
        }

        if ($bundle === null) {
            $bundle = hs_smart_tooltip_get_dictionary(false);
        }

        $by_id = isset($bundle['by_id']) && is_array($bundle['by_id']) ? $bundle['by_id'] : array();
        if (empty($by_id)) {
            return array();
        }

        $resolved = hs_smart_tooltip_resolve_card_id($by_id, (string) $dbf_id);
        if (!$resolved || empty($by_id[$resolved])) {
            return array();
        }

        $entry = hs_smart_tooltip_normalize_entry($by_id[$resolved]);
        if (empty($entry['img'])) {
            return array();
        }

        $asset_id = $this->get_tooltip_card_asset_id($entry, $resolved);
        if ($asset_id === '') {
            return array();
        }

        $art_id = rawurlencode($asset_id);
        $tile_image = 'https://art.hearthstonejson.com/v1/tiles/' . $art_id . '.webp';
        $background_image = 'https://art.hearthstonejson.com/v1/256x/' . $art_id . '.webp';
        $raw_image = (string) $entry['img'];
        $display_image = function_exists('hs_smart_tooltip_image_proxy_url')
            ? hs_smart_tooltip_image_proxy_url($background_image)
            : $background_image;
        $fallback_image = function_exists('hs_smart_tooltip_image_proxy_url')
            ? hs_smart_tooltip_image_proxy_url($tile_image)
            : $tile_image;

        return array(
            'dbf_id' => $dbf_id,
            'card_id' => $resolved,
            'asset_id' => $asset_id,
            'name' => isset($entry['name']) ? (string) $entry['name'] : '',
            'image' => $display_image,
            'art_image' => $display_image,
            'art_image_raw' => $background_image,
            'raw_image' => $raw_image,
            'fallback_image' => $fallback_image,
            'tile_image' => $tile_image,
            'rarity' => isset($entry['rarity']) ? (string) $entry['rarity'] : 'common',
            'set_icon' => isset($entry['set_icon']) ? (string) $entry['set_icon'] : '',
        );
    }
}
