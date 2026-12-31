<?php
/**
 * Подписи, иконки и ссылки для класса, режима, автора и архетипа колоды.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Card_Labels {
    private const TWITCH_ICON = '<svg class="deck-twitch-icon" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path fill="currentColor" d="M2.15 0 .54 4.12v16.84h5.73V24h3.22l3.05-3.04h4.66L23.46 14.7V0H2.15zm19.16 13.62-3.58 3.58H12l-3.05 3.04v-3.04H4.12V2.15h17.19v11.47zM17.73 6.27v6.26h-2.15V6.27h2.15zm-5.73 0v6.26H9.85V6.27H12z"/></svg>';

    private function display_token_key($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        $value = str_replace(array('ё', 'Ё'), array('е', 'е'), hs_mb_lower($value));
        $value = preg_replace('/[^\p{L}\p{N}]+/u', '', $value);
        return is_string($value) ? $value : '';
    }

    private function is_unknown_deck_author($value) {
        $key = $this->display_token_key($value);
        return in_array($key, array('unknown', 'unk', 'none', 'noauthor'), true);
    }

    private function get_upload_asset_url($relative_path) {
        $relative_path = ltrim((string) $relative_path, '/');
        if ($relative_path === '') {
            return '';
        }

        $content_relative_path = 'uploads/' . $relative_path;
        $absolute_path = trailingslashit(WP_CONTENT_DIR) . $content_relative_path;
        if (file_exists($absolute_path)) {
            return set_url_scheme(content_url('/' . $content_relative_path), 'https');
        }

        if (substr($relative_path, -5) === '.webp') {
            $fallback_relative_path = substr($relative_path, 0, -5);
            $fallback_absolute_path = trailingslashit(WP_CONTENT_DIR) . 'uploads/' . $fallback_relative_path;
            if (file_exists($fallback_absolute_path)) {
                return set_url_scheme(content_url('/uploads/' . $fallback_relative_path), 'https');
            }
        }

        return '';
    }

    /**
     * Канонический ключ класса (warlock, mage, …, dh, dk) по slug или названию термина.
     */
    private function get_deck_class_key(array $class_slugs, array $class_names) {
        $keys = array(
            'чернокнижник' => 'warlock',
            'chernoknizhnik' => 'warlock',
            'warlock' => 'warlock',
            'demonolog' => 'warlock',
            'маг' => 'mage',
            'mag' => 'mage',
            'mage' => 'mage',
            'друид' => 'druid',
            'druid' => 'druid',
            'паладин' => 'paladin',
            'paladin' => 'paladin',
            'воин' => 'warrior',
            'voin' => 'warrior',
            'warrior' => 'warrior',
            'шаман' => 'shaman',
            'shaman' => 'shaman',
            'разбойник' => 'rogue',
            'razbojnik' => 'rogue',
            'rogue' => 'rogue',
            'жрец' => 'priest',
            'zhrec' => 'priest',
            'priest' => 'priest',
            'охотник' => 'hunter',
            'oxotnik' => 'hunter',
            'hunter' => 'hunter',
            'охотникнадемонов' => 'dh',
            'oxotniknademonov' => 'dh',
            'demonhunter' => 'dh',
            'demonhunterclass' => 'dh',
            'dh' => 'dh',
            'рыцарьсмерти' => 'dk',
            'deathknight' => 'dk',
            'dk' => 'dk',
        );

        foreach (array_merge($class_slugs, $class_names) as $class_label) {
            $token = $this->display_token_key($class_label);
            if ($token !== '' && isset($keys[$token])) {
                return $keys[$token];
            }
        }

        return '';
    }

    private function get_deck_class_icon_url(array $class_slugs, array $class_names) {
        $icons = array(
            'warlock' => '2026/01/heroes_warlock_icon.png.webp',
            'mage' => '2026/01/heroes_mage_icon.png.webp',
            'druid' => '2026/01/heroes_druid_icon.png.webp',
            'paladin' => '2026/01/heroes_paladin_icon.png.webp',
            'warrior' => '2026/01/heroes_warrior_icon.png.webp',
            'shaman' => '2026/01/heroes_shaman_icon.png.webp',
            'rogue' => '2026/01/heroes_rogue_icon.png.webp',
            'priest' => '2026/01/heroes_priest_icon.png.webp',
            'hunter' => '2026/01/heroes_hunter_icon.png.webp',
            'dh' => '2026/01/icon_heroes_dh.png.webp',
            'dk' => '2022/11/heroes_dk_icon.png',
        );

        $class_key = $this->get_deck_class_key($class_slugs, $class_names);
        return isset($icons[$class_key]) ? $this->get_upload_asset_url($icons[$class_key]) : '';
    }

    /**
     * Иконка для фильтра ленты из ассетов плагина: оригиналы в медиатеке
     * вынесены в offload-хранилище и локально могут отсутствовать.
     */
    private function get_filter_class_icon_url(array $class_slugs, array $class_names) {
        $class_key = $this->get_deck_class_key($class_slugs, $class_names);
        if ($class_key === '' || !file_exists(UNIFIED_HS_PLUGINS_DIR . 'assets/images/classes/' . $class_key . '.webp')) {
            return '';
        }

        return UNIFIED_HS_PLUGINS_URL . 'assets/images/classes/' . $class_key . '.webp';
    }

    private function get_plugin_image_url($relative_path) {
        if (!file_exists(UNIFIED_HS_PLUGINS_DIR . 'assets/images/' . $relative_path)) {
            return '';
        }

        return UNIFIED_HS_PLUGINS_URL . 'assets/images/' . $relative_path;
    }

    private function get_deck_mode_icon_url(array $mode_slugs) {
        $icons = array(
            'standart' => 'formats/standard.webp',
            'volnyj' => 'formats/wild.webp',
            'tavern' => 'formats/tavern.webp',
        );
        foreach ($mode_slugs as $slug) {
            if (isset($icons[$slug])) {
                return $this->get_plugin_image_url($icons[$slug]);
            }
        }

        return '';
    }

    private function render_deck_chip_icon($url) {
        if ($url === '') {
            return '';
        }

        return '<img class="deck-chip-icon" src="' . esc_url($url) . '" alt="" width="18" height="18" loading="lazy" decoding="async">';
    }

    private function get_decks_feed_url(array $query_args = array()) {
        $url = (string) apply_filters('hs_decks_feed_url', home_url('/hearthstone-top-decks/'));
        $query_args = array_filter(array_map('sanitize_title', $query_args));
        $built = empty($query_args) ? $url : add_query_arg($query_args, $url);

        return (string) apply_filters('hs_decks_feed_built_url', $built, $url, $query_args);
    }

    /** Плашка класса или режима; на странице колоды — ссылка на ленту с этим фильтром. */
    private function render_deck_chip($class_name, $icon_url, $label, $url = '', $link_label = '') {
        $icon = $label !== '' ? $this->render_deck_chip_icon($icon_url) : '';
        if ($url === '' || $label === '') {
            return '<span class="' . esc_attr($class_name) . '">' . $icon . esc_html($label) . '</span>';
        }

        return '<a class="' . esc_attr($class_name) . ' deck-chip-link" href="' . esc_url($url) . '"'
            . ($link_label !== '' ? ' title="' . esc_attr($link_label) . '" aria-label="' . esc_attr($link_label) . '"' : '')
            . '>' . $icon . esc_html($label) . '</a>';
    }

    private function get_twitch_channel_url($post_id, $streamer) {
        return class_exists('Unified_HS_Twitch_Directory')
            ? (string) Unified_HS_Twitch_Directory::channel_url(Unified_HS_Twitch_Directory::login_for_deck($post_id, $streamer))
            : '';
    }

    /**
     * Имя стримера в карточке. Известен Twitch-логин — имя становится ссылкой
     * на канал со значком Twitch; иначе остаётся текстом.
     */
    private function render_streamer_name($post_id, $streamer) {
        $url = $this->get_twitch_channel_url($post_id, $streamer);
        if ($url === '') {
            return esc_html($streamer);
        }

        return '<a class="deck-streamer-twitch" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer nofollow">'
            . self::TWITCH_ICON
            . '<span class="deck-streamer-name">' . esc_html($streamer) . '</span>'
            . '<span class="screen-reader-text">, канал на Twitch (откроется в новой вкладке)</span>'
            . '</a>';
    }

    /**
     * Ссылка на страницу игрока в таблице лидеров. Адрес даёт раздел таблиц; без него и в статье ссылки нет.
     *
     * @param bool     $article Колода внутри статьи.
     * @param string[] $names Имена автора колоды.
     * @return string
     */
    private function render_player_link($article, array $names) {
        foreach ($article ? array() : array_filter($names) as $name) {
            $url = (string) apply_filters('hs_deck_player_url', '', $name);
            if ($url !== '') {
                return '<span class="deck-profile"><a href="' . esc_url($url) . '">Профиль игрока<span class="screen-reader-text"> ' . esc_html($name) . '</span></a></span>';
            }
        }
        return '';
    }

    private function render_copy_code_button($deck_code, $label = 'Скопировать код') {
        if (!is_string($deck_code) || trim($deck_code) === '') {
            return '';
        }
        return '<button type="button" class="copy-code-btn" data-code="' . esc_attr($deck_code) . '">'
            . '<span class="copy-code-icon" aria-hidden="true">'
            . '<svg class="copy-code-icon-copy" viewBox="0 0 24 24" width="18" height="18" focusable="false"><rect x="9" y="9" width="12" height="12" rx="2"></rect><path d="M5 15H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1"></path></svg>'
            . '<svg class="copy-code-icon-done" viewBox="0 0 24 24" width="18" height="18" focusable="false"><path d="M20 6 9 17l-5-5"></path></svg>'
            . '</span>'
            . '<span class="copy-code-label">' . esc_html($label) . '</span>'
            . '</button>';
    }

    /**
     * Несколько архетипов могли получить один русский перевод и общий термин.
     * Источник уточняет такой перевод, только когда сохранённое имя совпадает
     * с автопереводом, а страница источника подтверждает текущую подпись.
     */
    private function original_archetype_page($post_id, $format, array $terms, $class_key) {
        $stored = (string) get_post_field('post_title', $post_id, 'raw');
        if ($stored === '' || ($terms && (count($terms) !== 1 || reset($terms)->name !== $stored))) {
            return null;
        }

        $source = (string) get_post_meta($post_id, '_hs_english_title_source', true);
        $auto = (string) get_post_meta($post_id, '_hs_english_title_auto', true);
        if ($source === '' || $auto !== $stored) {
            return null;
        }

        $page = $this->get_site_archetype_page($format, array(), array($source), $class_key);
        return $page && $page['name'] === apply_filters('hs_decks_card_title', $stored, $post_id) ? $page : null;
    }

    /**
     * Страница архетипа на этом сайте (/archetypes/…), найденная модулем статистики через фильтр
     * hs_decks_archetype_page по формату, термину, названиям и классу колоды.
     *
     * @return array<string, mixed>|null
     */
    private function get_deck_archetype_page($post_id, $title, array $mode_slugs, $class_key = '') {
        if ($this->embedding) {
            return null;
        }
        $format = in_array('volnyj', $mode_slugs, true) ? 'wild' : (in_array('standart', $mode_slugs, true) ? 'standard' : '');
        if ($format === '') {
            return null;
        }

        $terms = get_the_terms($post_id, 'deck_archetype');
        $terms = $terms && !is_wp_error($terms) ? $terms : array();
        // Архетип, определённый по коду колоды, точнее догадки по названию или термину. Если термин выбрал
        // редактор, фильтр ничего не отвечает, и блок ведёт по этому термину.
        $identity = (string) apply_filters('hs_morph_deck_identity', '', $post_id, $format);
        return ($identity !== '' ? $this->get_site_archetype_page($format, array(), array(), $class_key, $identity) : null)
            ?? $this->original_archetype_page($post_id, $format, $terms, $class_key)
            ?? $this->get_site_archetype_page($format, $terms, $this->get_archetype_lookup_names($post_id, $title, $terms), $class_key);
    }

    /** Блок «Об архетипе». Нет страницы — нет блока; на внешние сайты он не ведёт. */
    private function render_deck_archetype_link($post_id, $title, array $mode_slugs, $class_key = '') {
        $page = $this->get_deck_archetype_page($post_id, $title, $mode_slugs, $class_key);
        if ($page === null) {
            return '';
        }

        return '<a class="deck-archetype-link deck-archetype-link--site" href="' . esc_url((string) $page['url']) . '">'
            . (!empty($page['art']) ? '<span class="deck-archetype-link-frame"><img class="deck-archetype-link-art" src="' . esc_url((string) $page['art']) . '" alt="" width="54" height="54" loading="lazy" decoding="async"></span>' : '')
            . '<span class="deck-archetype-link-text">'
            . '<span class="deck-archetype-link-title">Об архетипе</span>'
            . '<span class="deck-archetype-link-meta">' . esc_html((string) $page['name']) . '</span>'
            . '</span>'
            . '<svg class="deck-archetype-link-arrow" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M5 12h14"></path><path d="m13 6 6 6-6 6"></path></svg>'
            . '</a>';
    }

    private function filter_duplicate_visible_tags(array $tags, array $already_visible_labels) {
        $seen = array();
        foreach ($already_visible_labels as $label) {
            $key = $this->display_token_key($label);
            if ($key !== '') {
                $seen[$key] = true;
            }
        }

        $filtered = array();
        foreach ($tags as $tag) {
            $key = $this->display_token_key($tag);
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $filtered[] = $tag;
        }

        return $filtered;
    }

    private function get_legacy_deck_terms($post_id, $taxonomy) {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.name, t.slug
             FROM {$wpdb->term_relationships} tr
             INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
             INNER JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
             WHERE tr.object_id = %d AND tt.taxonomy = %s",
            $post_id,
            $taxonomy
        ));

        if (empty($rows)) {
            return array();
        }

        $terms = array();
        foreach ($rows as $row) {
            $terms[] = (object) array(
                'name' => $row->name,
                'slug' => $row->slug,
            );
        }

        return $terms;
    }

    /** Названия и метки для обычных и групповых карточек, включая архивные колоды. */
    private function card_terms($post_id, $post_type, $taxonomy, $legacy_taxonomy) {
        $terms = get_the_terms($post_id, $taxonomy);
        if ((empty($terms) || is_wp_error($terms)) && $post_type === 'top_deck_legend') {
            $terms = $this->get_legacy_deck_terms($post_id, $legacy_taxonomy);
        }
        if (empty($terms) || is_wp_error($terms)) {
            return array(array(), array());
        }
        return array(wp_list_pluck($terms, 'name'), wp_list_pluck($terms, 'slug'));
    }

    private function card_modes($post_id, $post_type, $deck_code) {
        $decoded_mode = $this->get_deck_code_mode_data($deck_code, $post_id);
        if (!empty($decoded_mode['slug']) && !empty($decoded_mode['name']) && (!isset($decoded_mode['source']) || $decoded_mode['source'] === 'deck_code')) {
            return array(array((string) $decoded_mode['name']), array((string) $decoded_mode['slug']));
        }
        return $this->card_terms($post_id, $post_type, 'deck_mode', 'tapes_top_deck_legend');
    }

    /** Старые метки могут включать и класс, и режим. Для статистики нужен один класс, без изменения фильтров. */
    private function copy_class_slug($deck_code, array $class_slugs) {
        if (count($class_slugs) === 1 && $this->get_deck_class_key($class_slugs, array()) !== '') {
            return reset($class_slugs);
        }
        if (!$deck_code || !class_exists('Unified_HS_Deckstring_Helper')) {
            return 'unknown';
        }
        $decoded = Unified_HS_Deckstring_Helper::decode($deck_code);
        if (is_wp_error($decoded) || count($decoded['heroes']) !== 1 || empty($decoded['class_term'])) {
            return 'unknown';
        }

        // Один поиск на класс за запрос, даже в большой подборке без меток.
        static $slugs = array();
        $name = $decoded['class_term'];
        if (!isset($slugs[$name])) {
            $term = get_term_by('name', $name, 'deck_class');
            $slugs[$name] = $term && !is_wp_error($term) ? $term->slug : 'unknown';
        }
        return $slugs[$name];
    }
}
