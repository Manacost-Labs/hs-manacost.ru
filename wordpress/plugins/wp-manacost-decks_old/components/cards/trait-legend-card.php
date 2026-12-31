<?php
/**
 * Карточка ленты «Топ колоды игроков Легенды»: место игрока, колода, картинка, числа и кнопка.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Legend_Card {
    /** Лучшее место игрока с этой колодой. Источники пишут его как «18» или «#18 Legend»; без места — 0. */
    public static function legend_place($post_id) {
        // Разделители тысяч («2,710») — часть числа.
        return preg_match('/\d+(?:[\s.,]\d{3}(?!\d))*/u', (string) get_post_meta($post_id, '_deck_peak', true), $match)
            ? (int) preg_replace('/\D+/', '', $match[0]) : 0;
    }

    /** Медаль с местом. Размер цифр зависит от их числа: место бывает от 1 до пятизначного. */
    private function render_legend_medal($place, $class = '', $note = '') {
        return $place > 0
            ? '<span class="legend-place legend-place--d' . min(5, strlen((string) $place)) . $class . '"><b>' . (int) $place . '</b>'
                . ($note !== '' ? '<span class="screen-reader-text"> ' . esc_html($note) . '</span>' : '') . '</span>'
            : '';
    }

    /**
     * @param array<string, mixed> $deck Готовые данные render_deck_card().
     */
    private function render_legend_card(array $deck) {
        $place = self::legend_place($deck['post_id']);
        $class_key = $this->get_deck_class_key($deck['class_slugs'], $deck['class_names']);
        $art = $deck['all_classes'] || $class_key === '' ? '' : $this->get_plugin_image_url('legend/' . $class_key . '.webp');
        $title = esc_html($deck['title']);
        $title = $deck['permalink'] !== '' ? '<a href="' . esc_url($deck['permalink']) . '">' . $title . '</a>' : '<span>' . $title . '</span>';
        $caption = implode(', ', array_filter(array($place > 0 ? 'место в Легенде' : '', $deck['all_classes'] ? 'Все режимы' : $deck['mode_name'])));
        $class_name = $deck['all_classes'] ? 'Все классы' : $deck['class_name'];
        if ($place > 0) {
            $mark = $this->render_legend_medal($place);
        } else {
            $mark = '<span class="legend-place legend-place--none">' . ($deck['crest_url'] !== ''
                ? '<img class="deck-chip-icon" src="' . esc_url($deck['crest_url']) . '" alt="" width="56" height="56" loading="lazy" decoding="async">' : '') . '</span>';
        }

        $html = '<div class="deck-card deck-card--legend"' . $deck['data'] . '>';
        $html .= '<div class="deck-header">';
        $html .= $art !== '' ? '<img class="legend-art" src="' . esc_url($art) . '" alt="" aria-hidden="true" width="480" height="225" loading="lazy" decoding="async">' : '';
        $html .= $mark . '<div class="legend-about">';
        $html .= '<p class="legend-caption">' . esc_html($caption)
            . ($class_name !== '' ? '<span class="screen-reader-text">' . esc_html(($caption !== '' ? ', ' : '') . $class_name) . '</span>' : '') . '</p>';
        $html .= '<h3 class="deck-title">' . $title . '</h3>';
        $html .= '<p class="legend-who">' . $this->render_legend_player($deck['post_id'], $deck['streamer'], $deck['player'])
            . $this->render_legend_date($deck['post_id']) . '</p>';
        $html .= '</div></div>';

        if ($deck['image'] !== '') {
            $html .= '<div class="deck-image deck-feed-preview' . $this->legend_picture_class($deck['thumbnail_id']) . '">' . $deck['image'] . '</div>';
        }
        $html .= $this->render_legend_foot($deck, $class_key);
        // Кнопка стоит в разметке раньше ссылок на карты: так же её проходит клавиатура.
        $html .= $this->render_feed_tiles($deck['list_cards'], $deck['title']);

        return $html . $this->render_deck_list_row(array(
            'place' => $place,
            'post_id' => $deck['post_id'],
            'title' => $deck['title'],
            'permalink' => $deck['permalink'],
            'class_icon_url' => $deck['crest_url'],
            'class_name' => $class_name,
            'dust' => (int) $deck['dust'],
            'deck_code' => $deck['deck_code'],
            'has_stats' => $deck['stats']['has_stats'],
            'games' => $deck['stats']['games'],
            'winrate_label' => $deck['winrate_label'],
            'winrate_class' => $deck['winrate_class'],
            'streamer' => $deck['streamer'],
            'added' => $this->get_deck_added_time($deck['post_id'], true),
        ), $deck['list_cards']) . '</div>';
    }

    /** Результат колоды, её цена, код и ссылки. */
    private function render_legend_foot(array $deck, $class_key) {
        $stats = '';
        if ($deck['stats']['has_stats']) {
            $games = (int) $deck['stats']['games'];
            $stats .= '<div><dt>Винрейт</dt><dd class="winrate-' . esc_attr($deck['winrate_class']) . '">' . esc_html($deck['winrate_label']) . '%</dd></div>'
                . '<div><dt>' . esc_html(array(1 => 'Игра', 2 => 'Игры', 5 => 'Игр')[self::plural_form($games)]) . '</dt><dd>' . esc_html(number_format($games, 0, ',', ' ')) . '</dd></div>';
        }
        if ($deck['dust'] > 0) {
            $stats .= '<div><dt>Пыль</dt><dd>' . esc_html(number_format((int) $deck['dust'], 0, ',', ' ')) . '</dd></div>';
        }

        $links = '';
        $page = $deck['all_classes'] ? null : $this->get_deck_archetype_page($deck['post_id'], $deck['title'], $deck['mode_slugs'], $class_key);
        if ($page !== null) {
            $links .= '<a href="' . esc_url((string) $page['url']) . '">Подробнее об архетипе<span class="screen-reader-text"> ' . esc_html((string) $page['name']) . '</span></a>';
        }
        if ($deck['proof'] !== '') {
            $links .= '<button type="button" class="proof-btn" data-proof="' . esc_url($deck['proof']) . '">Доказательство Легенды</button>';
        }

        return '<div class="legend-foot">' . ($stats !== '' ? '<dl class="legend-stats">' . $stats . '</dl>' : '')
            . $this->render_copy_code_button($deck['deck_code'])
            . ($links !== '' ? '<div class="legend-links">' . $links . '</div>' : '') . '</div>';
    }

    /**
     * Имя игрока. Есть страница в таблицах лидеров — имя ведёт на неё, а канал остаётся значком рядом.
     * Канал без страницы — ссылка из render_streamer_name().
     */
    private function render_legend_player($post_id, $streamer, $player) {
        $names = array_values(array_filter(array($streamer, $player)));
        if (!$names) {
            return '<span class="legend-player legend-player--unknown">Игрок без имени</span>';
        }
        $html = '';
        $known = array('');
        foreach ($names as $name) {
            // Профиль ищется для каждого имени отдельно: ссылка ведёт к тому, кто на ней подписан.
            $profile = (string) apply_filters('hs_deck_player_url', '', $name);
            $channel = $name === $streamer ? $this->get_twitch_channel_url($post_id, $streamer) : '';
            if (in_array($profile, $known, true)) {
                // Без профиля или второе написание того же имени: одна ссылка на страницу.
                $html .= '<span class="legend-person"><span class="legend-player">' . ($channel !== '' ? $this->render_streamer_name($post_id, $streamer) : esc_html($name)) . '</span></span>';
                continue;
            }
            $known[] = $profile;
            $html .= '<span class="legend-person">' . ($channel !== '' ? '<a class="legend-channel" href="' . esc_url($channel) . '" target="_blank" rel="noopener noreferrer nofollow">'
                    . self::TWITCH_ICON . '<span class="screen-reader-text">Канал ' . esc_html($streamer) . ' на Twitch (откроется в новой вкладке)</span></a>' : '')
                . '<a class="legend-player" href="' . esc_url($profile) . '">' . esc_html($name) . '<span class="screen-reader-text">, профиль игрока</span></a></span>';
        }

        return $html;
    }

    /** Точная дата по Москве. «Сегодня» и «вчера» ставит hs-decks-front.js: готовая лента живёт в кэше до 12 часов. */
    private function render_legend_date($post_id) {
        $time = (int) get_post_time('U', true, $post_id);
        if ($time <= 0) {
            return '';
        }
        $age = time() - $time;
        $day = wp_date('j', $time) . ' ' . self::MONTHS[(int) wp_date('n', $time) - 1];
        $text = $day . ($age > 180 * DAY_IN_SECONDS ? ' ' . wp_date('Y', $time) : ($age < 2 * DAY_IN_SECONDS ? wp_date(', H:i', $time) : ''));

        return '<time datetime="' . esc_attr(wp_date('c', $time)) . '" title="' . esc_attr('Добавлена в ленту ' . $day . wp_date(' Y в H:i', $time)) . '">' . esc_html($text) . '</time>';
    }

    /**
     * Название колоды стоит в шапке карточки, поэтому полосу с заголовком на картинке Deckview прячет рамка.
     * Высота полосы одна во всех его картинках с марта 2026 года, пергамент вместо тёмного фона — с 19 ноября.
     * Остальные картинки, в том числе редакторские, видны целиком.
     */
    private function legend_picture_class($thumbnail_id) {
        $file = wp_basename((string) get_post_meta($thumbnail_id, '_wp_attached_file', true));
        // Поле бывает пустым у файла без разобранных размеров.
        $meta = get_post_meta($thumbnail_id, '_wp_attachment_metadata', true);
        $width = is_array($meta) ? (int) ($meta['width'] ?? 0) : 0;
        $added = (string) get_post_field('post_date', $thumbnail_id);
        if ($width < 1670 || $width > 1920 || $added < '2026-03-01' || !preg_match('/^deck-[0-9a-f]{12}(?:-[0-9]+)?\.jpg$/D', $file)) {
            return '';
        }
        return ' is-titled' . ($added >= '2026-11-19' ? ' is-parchment' : '');
    }
}
