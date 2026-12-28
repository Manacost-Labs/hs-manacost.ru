<?php
/**
 * Источники метаданных архетипа, английские названия и подборки для структурированных данных.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Archetype_SEO_Data {
    private function get_current_archetype_term_for_seo() {
        if (!is_tax('deck_archetype')) {
            return null;
        }

        $term = get_queried_object();
        if (!$term || is_wp_error($term) || empty($term->term_id)) {
            return null;
        }

        return $term;
    }

    private function normalize_archetype_aliases(array $aliases) {
        $normalized = array();
        $seen = array();

        foreach ($aliases as $alias) {
            if (is_array($alias)) {
                $normalized = array_merge($normalized, $this->normalize_archetype_aliases($alias));
                continue;
            }

            foreach (preg_split('/[,;|]+/u', (string) $alias) as $part) {
                $part = trim(wp_strip_all_tags($part));
                if ($part === '') {
                    continue;
                }
                $key = $this->display_token_key($part);
                if ($key === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $normalized[] = $part;
            }
        }

        usort($normalized, static function($a, $b) {
            return strlen((string) $b) <=> strlen((string) $a);
        });

        return array_values($normalized);
    }

    private function fetch_deckview_archetype_aliases($ru_name) {
        $ru_name = trim((string) $ru_name);
        if ($ru_name === '') {
            return array();
        }

        $url = add_query_arg(array(
            'search' => $ru_name,
            'limit' => 20,
        ), 'http://127.0.0.1:5000/deckview-api/v1/archetypes');

        $response = wp_remote_get($url, array(
            'timeout' => 0.8,
            'redirection' => 0,
            'user-agent' => 'hs-manacost-archetype-seo/1.0',
        ));
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return array();
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($data['items']) || !is_array($data['items'])) {
            return array();
        }

        $ru_key = $this->display_token_key($ru_name);
        $exact = array();
        $loose = array();
        foreach ($data['items'] as $item) {
            $name_en = isset($item['name_en']) ? trim((string) $item['name_en']) : '';
            $name_ru = isset($item['name_ru']) ? trim((string) $item['name_ru']) : '';
            if ($name_en === '' || $name_ru === '') {
                continue;
            }

            $item_key = $this->display_token_key($name_ru);
            if ($item_key === $ru_key) {
                $exact[] = $name_en;
            } elseif ($ru_key !== '' && $item_key !== '' && (strpos($item_key, $ru_key) !== false || strpos($ru_key, $item_key) !== false)) {
                $loose[] = $name_en;
            }
        }

        return $this->normalize_archetype_aliases(!empty($exact) ? $exact : $loose);
    }

    private function get_archetype_english_aliases($term) {
        if (!$term || is_wp_error($term) || empty($term->term_id)) {
            return array();
        }

        static $runtime = array();
        $term_id = absint($term->term_id);
        if (isset($runtime[$term_id])) {
            return $runtime[$term_id];
        }

        $cache_key = 'hs_arch_en_aliases_' . $term_id . '_' . md5((string) $term->name . '|' . (string) $term->slug);
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            $runtime[$term_id] = $cached;
            return $cached;
        }

        $aliases = array();
        foreach (array('_hs_archetype_name_en', '_hs_archetype_en', '_hs_archetype_names_en', '_hs_archetype_english_names') as $meta_key) {
            $aliases = array_merge($aliases, (array) get_term_meta($term_id, $meta_key, false));
        }

        $aliases = array_merge($aliases, $this->fetch_deckview_archetype_aliases($term->name));
        $aliases = array_slice($this->normalize_archetype_aliases($aliases), 0, 5);

        set_transient($cache_key, $aliases, !empty($aliases) ? DAY_IN_SECONDS : 2 * HOUR_IN_SECONDS);
        $runtime[$term_id] = $aliases;
        return $aliases;
    }

    private function get_archetype_seo_image($term_id, array $preview_cards) {
        $term_id = absint($term_id);
        $image_id = $term_id ? absint(get_term_meta($term_id, '_hs_archetype_image_id', true)) : 0;
        if ($image_id) {
            $url = wp_get_attachment_image_url($image_id, 'large');
            if ($url) {
                return $url;
            }
        }

        foreach ($preview_cards as $card) {
            if (!empty($card['raw_image'])) {
                $render = (string) apply_filters('hs_tooltip_card_render', '', (string) $card['raw_image']);
                return $render !== '' ? str_replace('_256.', '_512.', strtok($render, '#')) : (string) $card['raw_image'];
            }
            if (!empty($card['art_image'])) {
                return (string) $card['art_image'];
            }
        }

        return '';
    }

    /** Share one query across robots, metadata and the list in the schema graph. */
    private function get_archetype_seo_deck_items(array $filters, &$selection = null) {
        static $runtime = array();
        $per_page = $this->archetype_per_page();
        $key = self::get_decks_cache_version() . ':' . $per_page . ':' . md5(home_url() . wp_json_encode($this->normalize_deck_feed_filters_for_cache($filters)));
        if (isset($runtime[$key])) {
            $selection = $runtime[$key];
            return $selection['items'];
        }
        $args = $this->build_deck_feed_query_args($filters, $per_page);
        $page = $this->get_filtered_feed_page_data($args, $per_page, true);
        $ids = array_slice($page['post_ids'], 0, 8);
        $items = array();
        foreach ($ids as $post_id) {
            $post_id = absint($post_id);
            $title = get_the_title($post_id);
            $url = get_permalink($post_id);
            if ($title === '' || !$url) {
                continue;
            }
            $items[] = array(
                'id' => $post_id,
                'name' => wp_strip_all_tags($title),
                'url' => $url,
            );
        }

        $latest = $items && $filters['sort'] === 'date' ? (int) get_post_time('U', true, $page['first'] ?? $ids[0]) : 0;
        $selection = $runtime[$key] = array('items' => $items, 'total' => $page['total'], 'latest' => $latest);
        return $items;
    }

    private function trim_seo_text($text, $max_length) {
        $stripped = trim(wp_strip_all_tags((string) $text));
        $normalized = preg_replace('/\s+/u', ' ', $stripped);
        $text = is_string($normalized) ? $normalized : $stripped;
        $max_length = max(20, absint($max_length));
        if (function_exists('mb_strlen') && function_exists('mb_substr') && function_exists('mb_strrpos')) {
            if (mb_strlen($text, 'UTF-8') <= $max_length) {
                return $text;
            }
            $cut = mb_substr($text, 0, $max_length - 1, 'UTF-8');
            $last_space = mb_strrpos($cut, ' ', 0, 'UTF-8');
            if (false !== $last_space && $last_space > (int) ($max_length / 2)) {
                $cut = mb_substr($cut, 0, $last_space, 'UTF-8');
            }
            $trimmed = preg_replace('/[\s.,;:–—-]+$/u', '', $cut);
            return (is_string($trimmed) ? $trimmed : rtrim($cut, " \t\n\r\0\x0B.,;:-")) . '…';
        }
        if (strlen($text) <= $max_length) {
            return $text;
        }
        $cut = substr($text, 0, $max_length - 1);
        $last_space = strrpos($cut, ' ');
        if (false !== $last_space && $last_space > (int) ($max_length / 2)) {
            $cut = substr($cut, 0, $last_space);
        }
        return rtrim($cut, " \t\n\r\0\x0B.,;:-") . '…';
    }

    private function pick_display_english_alias(array $aliases, $term_name) {
        $norm_term = function_exists('mb_strtolower') ? mb_strtolower(trim((string) $term_name), 'UTF-8') : strtolower(trim((string) $term_name));
        foreach ($aliases as $alias) {
            $candidate = trim((string) $alias);
            if ($candidate === '' || preg_match('/[А-Яа-яЁё]/u', $candidate)) {
                continue;
            }
            // Skip internal import prefixes such as "jtu quest mage", "STD Dragon Warrior", "WC ...".
            if (preg_match('/^(?:jtu|std|wild|wc|bg|hsr|vs)\s+/i', $candidate)) {
                continue;
            }
            $norm_cand = function_exists('mb_strtolower') ? mb_strtolower($candidate, 'UTF-8') : strtolower($candidate);
            if ($norm_cand === $norm_term) {
                continue;
            }
            if ((function_exists('mb_strlen') ? mb_strlen($candidate, 'UTF-8') : strlen($candidate)) <= 24) {
                return $candidate;
            }
        }
        return '';
    }
}
