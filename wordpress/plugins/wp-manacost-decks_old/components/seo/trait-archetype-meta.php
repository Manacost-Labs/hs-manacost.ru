<?php
/**
 * Заголовок, описание, канонический URL и социальные метаданные текущего архетипа.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Archetype_SEO_Meta {
    private function register_seo_hooks() {
        add_filter('wp_robots', array($this, 'filter_wp_robots'), 999);
        add_filter('indexpilot_robots', array($this, 'filter_indexpilot_robots'), 30, 2);
        add_filter('aioseo_robots_meta', array($this, 'filter_aioseo_robots_meta'), 20);
        add_action('send_headers', array($this, 'send_deck_robots_header'), 20);
        add_filter('document_title_parts', array($this, 'filter_document_title_parts'));
        add_filter('indexpilot_title', array($this, 'filter_aioseo_archetype_title'), 20);
        add_filter('indexpilot_description', array($this, 'filter_aioseo_archetype_description'), 20);
        add_filter('indexpilot_canonical', array($this, 'filter_aioseo_archetype_canonical_url'), 20);
        add_filter('get_canonical_url', array($this, 'filter_aioseo_archetype_canonical_url'), 20);
        add_filter('aioseo_title', array($this, 'filter_aioseo_archetype_title'), 20);
        add_filter('aioseo_description', array($this, 'filter_aioseo_archetype_description'), 20);
        add_filter('aioseo_canonical_url', array($this, 'filter_aioseo_archetype_canonical_url'), 20);
        add_filter('aioseo_facebook_tags', array($this, 'filter_aioseo_archetype_facebook_tags'), 20);
        add_filter('aioseo_twitter_tags', array($this, 'filter_aioseo_archetype_twitter_tags'), 20);
        add_filter('template_include', array($this, 'template_include_archetype_archive'));
        add_action('wp_head', array($this, 'render_archetype_seo_meta'), 2);
        add_action('wp_head', array($this, 'render_deck_single_noindex_meta'), 1);
    }

    private function get_archetype_seo_data($term = null) {
        if (!$term) {
            $term = $this->get_current_archetype_term_for_seo();
        }
        if (!$term || is_wp_error($term)) {
            return array();
        }

        static $runtime = array();
        $term_id = absint($term->term_id);
        list($filters, $mode_data) = $this->archetype_filters($term);
        $mode_slug = $filters['mode'];
        $runtime_key = $term_id . ':' . self::get_decks_cache_version() . ':' . md5(home_url() . wp_json_encode($filters));
        if (isset($runtime[$runtime_key])) {
            return $runtime[$runtime_key];
        }

        $url = get_term_link($term);
        if (is_wp_error($url)) {
            return array();
        }
        $url = $this->get_archetype_mode_url($url, $mode_slug);

        $aliases = $this->get_archetype_english_aliases($term);
        $primary_en = !empty($aliases) ? $aliases[0] : '';
        $class_data = $this->get_archetype_primary_class_data($term_id);
        $class_name = !empty($class_data['name']) ? (string) $class_data['name'] : '';
        $mode_name = !empty($mode_data['name']) ? (string) $mode_data['name'] : '';
        $preview_cards = $this->get_archetype_preview_cards($term_id, 5, $mode_slug);
        $card_names = array();
        foreach ($preview_cards as $card) {
            if (!empty($card['name'])) {
                $card_names[] = (string) $card['name'];
            }
        }
        $card_names = array_slice(array_values(array_unique($card_names)), 0, 5);
        $deck_items = $this->get_archetype_seo_deck_items($filters);
        $deck_count = $deck_items ? absint($term->count) : 0;
        if ($deck_items && $mode_slug !== '') {
            foreach ($this->get_archetype_index_mode_entries(array($term)) as $entry) {
                if (!empty($entry['mode_slug']) && sanitize_title($entry['mode_slug']) === $mode_slug) {
                    $deck_count = absint($entry['deck_count']);
                    break;
                }
            }
        }
        $count_text = $deck_count > 0 ? number_format_i18n($deck_count) . ' колод' : 'актуальные колоды';
        $display_en = $this->pick_display_english_alias($aliases, (string) $term->name);
        $alias_title = $display_en !== '' ? ' (' . $display_en . ')' : '';
        $mode_title = $mode_name !== '' ? ' — ' . $mode_name : '';
        $title_candidates = array(
            sprintf('%s%s%s: топ колоды Hearthstone | Манакост', $term->name, $mode_title, $alias_title),
            sprintf('%s%s: топ колоды Hearthstone | Манакост', $term->name, $mode_title),
            sprintf('%s: колоды Hearthstone | Манакост', $term->name),
        );
        $title = '';
        foreach ($title_candidates as $candidate_title) {
            $candidate_len = function_exists('mb_strlen') ? mb_strlen($candidate_title, 'UTF-8') : strlen($candidate_title);
            if ($candidate_len <= 70) {
                $title = $candidate_title;
                break;
            }
        }
        if ($title === '') {
            $title = $this->trim_seo_text(end($title_candidates), 70);
        }

        $description_parts = array();
        if (!$deck_items) {
            $description_parts[] = sprintf('%s%s. В этой подборке пока нет доступных колод.', $term->name, $mode_title);
        } elseif (!empty($term->description)) {
            $description_parts[] = wp_strip_all_tags($term->description);
        } else {
            $description_parts[] = sprintf(
                '%s — %s Hearthstone%s%s с кодами, винрейтом и актуальными сборками.',
                $term->name,
                $count_text,
                $class_name !== '' ? ' для класса ' . $class_name : '',
                $mode_name !== '' ? ' в режиме ' . $mode_name : ''
            );
        }
        if (!empty($card_names)) {
            $description_parts[] = 'Ключевые карты: ' . implode(', ', array_slice($card_names, 0, 3)) . '.';
        }
        $description = $this->trim_seo_text(implode(' ', $description_parts), 160);

        $keywords = array_merge(
            array(
                (string) $term->name,
                (string) $term->name . ' колода',
                (string) $term->name . ' код колоды',
                'Hearthstone decks',
                'Hearthstone deck code',
                'топ колоды Hearthstone',
                'коды колод Hearthstone',
                'winrate Hearthstone',
            ),
            $aliases,
            $mode_name !== '' ? array($mode_name, $mode_name . ' Hearthstone') : array(),
            $mode_slug === 'standart' ? array('Standard Hearthstone', 'стандарт Hearthstone') : array(),
            $mode_slug === 'volnyj' ? array('Wild Hearthstone', 'вольный Hearthstone') : array(),
            $class_name !== '' ? array($class_name, $class_name . ' Hearthstone') : array(),
            $card_names
        );
        $keywords = $this->normalize_archetype_aliases($keywords);

        $image = $this->get_archetype_seo_image($term_id, $preview_cards);

        $list_items = array();
        foreach ($deck_items as $index => $item) {
            $list_items[] = array(
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $item['name'],
                'url' => $item['url'],
            );
        }

        $graph = array(
            array(
                '@type' => 'WebSite',
                '@id' => home_url('/#website'),
                'name' => get_bloginfo('name'),
                'url' => home_url('/'),
                'inLanguage' => 'ru-RU',
            ),
            array(
                '@type' => 'CollectionPage',
                '@id' => $url . '#webpage',
                'url' => $url,
                'name' => $title,
                'alternateName' => array_values(array_filter(array_merge(array((string) $term->name), $aliases))),
                'description' => $description,
                'inLanguage' => 'ru-RU',
                'isPartOf' => array('@id' => home_url('/#website')),
                'about' => array(
                    '@type' => 'VideoGame',
                    'name' => 'Hearthstone',
                    'genre' => 'Digital collectible card game',
                ),
                'keywords' => implode(', ', array_slice($keywords, 0, 24)),
            ),
            array(
                '@type' => 'BreadcrumbList',
                '@id' => $url . '#breadcrumb',
                'itemListElement' => array(
                    array(
                        '@type' => 'ListItem',
                        'position' => 1,
                        'name' => 'Манакост',
                        'item' => home_url('/'),
                    ),
                    array(
                        '@type' => 'ListItem',
                        'position' => 2,
                        'name' => 'Архетипы Hearthstone',
                        'item' => home_url('/hearthstone-top-decks/'),
                    ),
                    array(
                        '@type' => 'ListItem',
                        'position' => 3,
                        'name' => $mode_name !== '' ? (string) $term->name . ' — ' . $mode_name : (string) $term->name,
                        'item' => $url,
                    ),
                ),
            ),
        );
        if (!empty($list_items)) {
            $graph[] = array(
                '@type' => 'ItemList',
                '@id' => $url . '#deck-list',
                'name' => sprintf('Колоды архетипа %s%s', $term->name, $mode_name !== '' ? ' — ' . $mode_name : ''),
                'numberOfItems' => count($list_items),
                'itemListElement' => $list_items,
            );
        }
        if ($image !== '') {
            $graph[1]['image'] = $image;
            $graph[1]['primaryImageOfPage'] = array(
                '@type' => 'ImageObject',
                'url' => $image,
            );
        }

        $runtime[$runtime_key] = array(
            'title' => $title,
            'description' => $description,
            'keywords' => implode(', ', array_slice($keywords, 0, 24)),
            'url' => $url,
            'image' => $image,
            'aliases' => $aliases,
            'mode' => $mode_data,
            'schema' => array(
                '@context' => 'https://schema.org',
                '@graph' => $graph,
            ),
        );

        return $runtime[$runtime_key];
    }

    public function filter_document_title_parts($parts) {
        $data = $this->get_archetype_seo_data();
        if (!empty($data['title'])) {
            $parts['title'] = $data['title'];
        }
        return $parts;
    }

    public function filter_aioseo_archetype_title($title) {
        $data = $this->get_archetype_seo_data();
        return !empty($data['title']) ? $data['title'] : $title;
    }

    public function filter_aioseo_archetype_description($description) {
        $data = $this->get_archetype_seo_data();
        return !empty($data['description']) ? $data['description'] : $description;
    }

    public function filter_aioseo_archetype_canonical_url($url) {
        $data = $this->get_archetype_seo_data();
        return !empty($data['url']) ? $data['url'] : $url;
    }

    public function filter_aioseo_archetype_facebook_tags($meta) {
        $data = $this->get_archetype_seo_data();
        if (empty($data)) {
            return $meta;
        }

        $meta['og:type'] = 'website';
        $meta['og:title'] = $data['title'];
        $meta['og:description'] = $data['description'];
        $meta['og:url'] = $data['url'];
        $meta['og:locale'] = 'ru_RU';
        if (!empty($data['image'])) {
            $meta['og:image'] = $data['image'];
            $meta['og:image:secure_url'] = $data['image'];
        }

        return $meta;
    }

    public function filter_aioseo_archetype_twitter_tags($meta) {
        $data = $this->get_archetype_seo_data();
        if (empty($data)) {
            return $meta;
        }

        $meta['twitter:card'] = !empty($data['image']) ? 'summary_large_image' : 'summary';
        $meta['twitter:title'] = $data['title'];
        $meta['twitter:description'] = $data['description'];
        if (!empty($data['image'])) {
            $meta['twitter:image'] = $data['image'];
        }

        return $meta;
    }

    public function render_archetype_seo_meta() {
        $data = $this->get_archetype_seo_data();
        if (empty($data)) {
            return;
        }

        // IndexPilot or AIOSEO already emits canonical, description, Open Graph and Twitter tags via filters.
        $has_seo_plugin = function_exists('aioseo') || class_exists('IndexPilot\\Plugin');
        if ($has_seo_plugin) {
            ?>
            <script type="application/ld+json"><?php echo wp_json_encode($data['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG); ?></script>
            <?php
            return;
        }
        ?>
        <link rel="canonical" href="<?php echo esc_url($data['url']); ?>">
        <meta name="description" content="<?php echo esc_attr($data['description']); ?>">
        <meta property="og:type" content="website">
        <meta property="og:title" content="<?php echo esc_attr($data['title']); ?>">
        <meta property="og:description" content="<?php echo esc_attr($data['description']); ?>">
        <meta property="og:url" content="<?php echo esc_url($data['url']); ?>">
        <meta property="og:locale" content="ru_RU">
        <?php if (!empty($data['image'])): ?>
            <meta property="og:image" content="<?php echo esc_url($data['image']); ?>">
            <meta name="twitter:card" content="summary_large_image">
            <meta name="twitter:image" content="<?php echo esc_url($data['image']); ?>">
        <?php else: ?>
            <meta name="twitter:card" content="summary">
        <?php endif; ?>
        <meta name="twitter:title" content="<?php echo esc_attr($data['title']); ?>">
        <meta name="twitter:description" content="<?php echo esc_attr($data['description']); ?>">
        <script type="application/ld+json"><?php echo wp_json_encode($data['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG); ?></script>
        <?php
    }
}
