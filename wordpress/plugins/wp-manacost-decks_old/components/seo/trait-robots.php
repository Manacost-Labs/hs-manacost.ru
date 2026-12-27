<?php
/**
 * Единые правила индексации колод и архетипов для WordPress, IndexPilot и AIOSEO.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Robots {
    /**
     * Single source of truth for whether an individual hs_deck page may be indexed.
     *
     * Thin/auto-imported lists remain noindex, follow by default. A deck is indexable only when
     * explicitly marked (_hs_deck_indexable = 1) or has a substantive editorial guide (>= 300 chars)
     * plus a valid deck code and known author/source, and is neither archived nor hidden.
     */
    public static function is_deck_indexable($post_id) {
        $post_id = absint($post_id);
        if (!$post_id) {
            return false;
        }
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'hs_deck' || $post->post_status !== 'publish' || $post->post_password !== '') {
            return false;
        }
        if (get_post_meta($post_id, '_hs_deck_archived', true) === '1' || get_post_meta($post_id, '_hide_from_feed', true) === '1') {
            return false;
        }
        if (filter_var(get_post_meta($post_id, '_indexpilot_noindex', true), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }
        $code = trim((string) get_post_meta($post_id, '_deck_code', true));
        if ($code === '') {
            return false;
        }
        if (get_post_meta($post_id, '_hs_deck_indexable', true) === '1') {
            return true;
        }
        $plain = trim(wp_strip_all_tags((string) $post->post_content));
        $len = function_exists('mb_strlen') ? mb_strlen($plain, 'UTF-8') : strlen($plain);
        if ($len < 300) {
            return false;
        }
        $streamer = trim((string) get_post_meta($post_id, '_deck_streamer', true));
        $source = trim((string) get_post_meta($post_id, '_deck_source_url', true));
        return ($streamer !== '' && !in_array(strtolower($streamer), array('unknown', 'неизвестно', 'n/a'), true)) || $source !== '';
    }

    public function send_deck_robots_header() {
        if (headers_sent() || !is_singular('hs_deck')) {
            return;
        }
        if ('0' === (string) get_option('blog_public')) {
            return;
        }
        $post_id = get_queried_object_id();
        if (!self::is_deck_indexable($post_id)) {
            header('X-Robots-Tag: noindex, follow', true);
        }
    }

    private function archetype_noindex($term) {
        if (!$term instanceof WP_Term) {
            return true;
        }
        if (self::is_placeholder_archetype_slug($term->slug) || filter_var(get_term_meta($term->term_id, '_indexpilot_noindex', true), FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }
        // Only the queried archive has a selected mode. A term count includes hidden decks.
        return is_tax('deck_archetype') && get_queried_object_id() === $term->term_id
            && !$this->get_archetype_seo_deck_items($this->archetype_filters($term)[0]);
    }

    public function filter_indexpilot_robots($robots, $context = null) {
        if (!is_array($robots) || '0' === (string) get_option('blog_public')) {
            return $robots;
        }
        $type = is_object($context) ? (string) ($context->type ?? '') : '';
        $subtype = is_object($context) ? (string) ($context->subtype ?? '') : '';
        $obj_id = is_object($context) ? (int) ($context->object_id ?? 0) : 0;

        $follow = in_array('nofollow', $robots, true) ? 'nofollow' : 'follow';

        if (($type === 'post' && $subtype === 'hs_deck') || is_singular('hs_deck')) {
            $deck_id = $obj_id > 0 ? $obj_id : get_queried_object_id();
            if (self::is_deck_indexable($deck_id)) {
                $clean = array_values(array_diff($robots, array('noindex', 'follow', 'nofollow')));
                if (!in_array('index', $clean, true)) {
                    array_unshift($clean, 'index');
                }
                $clean[] = $follow;
                return array_values(array_unique($clean));
            }
            return array('noindex', $follow);
        }

        if (($type === 'term' && $subtype === 'deck_archetype') || is_tax('deck_archetype')) {
            $term = $obj_id > 0 ? get_term($obj_id, 'deck_archetype') : $this->get_current_archetype_term_for_seo();
            if ($this->archetype_noindex($term)) {
                return array('noindex', $follow);
            }
            $clean = array_values(array_diff($robots, array('noindex', 'follow', 'nofollow')));
            if (!in_array('index', $clean, true)) {
                array_unshift($clean, 'index');
            }
            $clean[] = $follow;
            return array_values(array_unique($clean));
        }

        return $robots;
    }

    public function filter_wp_robots($robots) {
        if ('0' === (string) get_option('blog_public') || !is_array($robots)) {
            return $robots;
        }
        $keep_nofollow = !empty($robots['nofollow']);
        if (is_singular('hs_deck')) {
            if (self::is_deck_indexable(get_queried_object_id())) {
                unset($robots['noindex']);
                $robots['index'] = true;
                if (!$keep_nofollow) {
                    $robots['follow'] = true;
                }
            } else {
                unset($robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview']);
                $robots['noindex'] = true;
                if (!$keep_nofollow) {
                    $robots['follow'] = true;
                }
            }
        }

        if (is_tax('deck_archetype')) {
            $term = $this->get_current_archetype_term_for_seo();
            if ($this->archetype_noindex($term)) {
                unset($robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview']);
                $robots['noindex'] = true;
                if (!$keep_nofollow) {
                    $robots['follow'] = true;
                }
            } else {
                unset($robots['noindex']);
                $robots['index'] = true;
                if (!$keep_nofollow) {
                    $robots['follow'] = true;
                }
            }
        }

        return $robots;
    }

    public function filter_aioseo_robots_meta($attributes) {
        $attributes = is_array($attributes) ? $attributes : array();
        if ('0' === (string) get_option('blog_public')) {
            return $attributes;
        }
        $keep_nofollow = !empty($attributes['nofollow']);

        if (is_singular('hs_deck')) {
            if (self::is_deck_indexable(get_queried_object_id())) {
                unset($attributes['noindex']);
                $attributes['index'] = 'index';
                if (!$keep_nofollow) {
                    $attributes['follow'] = 'follow';
                }
            } else {
                unset($attributes['index']);
                $attributes['noindex'] = 'noindex';
                if (!$keep_nofollow) {
                    $attributes['follow'] = 'follow';
                }
            }
        }

        if (is_tax('deck_archetype')) {
            $term = $this->get_current_archetype_term_for_seo();
            if ($this->archetype_noindex($term)) {
                unset($attributes['index']);
                $attributes['noindex'] = 'noindex';
            } else {
                unset($attributes['noindex']);
                $attributes['index'] = 'index';
            }
            if (!$keep_nofollow) {
                $attributes['follow'] = 'follow';
            }
        }

        return $attributes;
    }

    public function render_deck_single_noindex_meta() {
        // Robots directives are emitted once via wp_robots / IndexPilot to avoid duplicate meta robots tags.
        return;
    }
}
