<?php
/**
 * Синхронизация поисковых таксономий и сброс версии ленты при изменении исходных данных.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Feed_Index {
    private function register_data_hooks() {
        add_action('init', array($this, 'register_post_type'), 5);
        add_action('init', array($this, 'register_taxonomies'), 5);
        add_action('init', array($this, 'register_rest_meta'), 6);
        add_action('init', array($this, 'maybe_refresh_feed_markup_cache'), 20);
        add_action('after_setup_theme', array($this, 'register_archetype_image_sizes'));
        add_action('save_post', array($this, 'save_meta_boxes'));
        add_action('save_post_hs_deck', array($this, 'bump_decks_cache_version'));
        // A public card may embed a legacy deck via [tape-deck].
        add_action('save_post_top_deck_legend', array($this, 'bump_decks_cache_version'));
        add_action('save_post_hs_deck', array($this, 'sync_filter_taxonomies'), 20);
        add_action('before_delete_post', array($this, 'bump_decks_cache_version_on_delete'));
        add_action('set_object_terms', array($this, 'bump_decks_cache_version_on_term_change'), 10, 6);
        add_action('added_post_meta', array($this, 'bump_decks_cache_version_on_meta_change'), 10, 4);
        add_action('updated_post_meta', array($this, 'bump_decks_cache_version_on_meta_change'), 10, 4);
        add_action('deleted_post_meta', array($this, 'bump_decks_cache_version_on_meta_change'), 10, 4);
        // The site's archetype pages changed: feed cards link to them, so the cached feed is rebuilt.
        add_action('hs_archetypes_lookup_updated', array($this, 'bump_decks_cache_version'));
        if (class_exists('Unified_HS_Twitch_Directory')) {
            add_action(Unified_HS_Twitch_Directory::UPDATED_ACTION, array($this, 'bump_decks_cache_version'));
        }
    }

    /**
     * Версия кэша для колод. Используется как часть ключа транзиентов,
     * чтобы инвалидировать весь пул одним инкрементом без сканирования wp_options.
     */
    public static function get_decks_cache_version() {
        // A later edit must invalidate any feed or sitemap built using this version.
        self::$meta_invalidated = false;
        $ver = get_option('hs_decks_cache_version');
        if (!$ver) {
            $ver = 1;
            update_option('hs_decks_cache_version', $ver, false);
        }
        return (int) $ver;
    }

    public function bump_decks_cache_version($post_id = 0) {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        $ver = self::get_decks_cache_version();
        update_option('hs_decks_cache_version', $ver + 1, false);
    }

    /** После выкладки новой разметки карточек кэш HTML ленты сбрасывается один раз. */
    public function maybe_refresh_feed_markup_cache() {
        if (get_option('hs_decks_feed_markup_version') === self::FEED_MARKUP_VERSION) {
            return;
        }
        update_option('hs_decks_feed_markup_version', self::FEED_MARKUP_VERSION, false);
        $this->bump_decks_cache_version();
    }

    public function bump_decks_cache_version_on_delete($post_id) {
        if (in_array(get_post_type($post_id), array('hs_deck', 'top_deck_legend'), true)) {
            $this->bump_decks_cache_version($post_id);
        }
    }

    /** Coalesce metadata writes until the next cache read in this request. */
    private static $meta_invalidated = false;

    public function bump_decks_cache_version_on_meta_change($meta_id, $post_id, $meta_key = '', $meta_value = null) {
        unset($meta_id, $meta_value);

        $post_id = absint($post_id);
        if (!$post_id || !in_array(get_post_type($post_id), array('hs_deck', 'top_deck_legend'), true)) {
            return;
        }

        if ((string) $meta_key !== '' && !$this->deck_meta_key_affects_feed_cache((string) $meta_key)) {
            return;
        }

        if (self::$meta_invalidated && !in_array($meta_key, array('_hs_deck_archived', '_hide_from_feed'), true)) {
            return;
        }

        $this->bump_decks_cache_version($post_id);
        self::$meta_invalidated = true;
    }

    /** Importers may assign the final mode and archetype after saving the post. */
    public function bump_decks_cache_version_on_term_change($id, $terms, $term_ids, $taxonomy, $append, $old_ids) {
        if (!in_array($taxonomy, array('deck_mode', 'deck_archetype', 'deck_class'), true) || get_post_type($id) !== 'hs_deck') {
            return;
        }
        if ($append || $term_ids !== $old_ids) {
            $this->bump_decks_cache_version($id);
        }
    }

    private function deck_meta_key_affects_feed_cache($meta_key) {
        $deck_feed_meta_keys = array(
            '_deck_code',
            '_deck_streamer',
            '_deck_player',
            '_deck_source_url',
            '_deck_wins',
            '_deck_losses',
            '_deck_games',
            '_deck_winrate',
            '_deck_peak',
            '_deck_latest',
            '_deck_worst',
            '_deck_stats',
            '_deck_win_loss',
            '_thumbnail_id',
            self::FEED_SORT_GAMES_META,
            self::FEED_SORT_WINRATE_META,
            self::FEED_SORT_RANK_META,
        );

        return in_array($meta_key, array_merge($deck_feed_meta_keys, array(
            '_custom_tags', '_deck_auto_tags',
            '_dust_cost',
            '_rank_proof',
            '_hide_from_feed',
            '_hs_deck_archived',
            '_hs_morph_archetype',
            '_exclude_from_random',
            '_use_feed_shortcode',
            '_feed_shortcode',
            '_show_all_class_modes',
            '_show_announcement_single',
        )), true);
    }

    public static function custom_tags_to_array($raw_tags) {
        if (is_array($raw_tags)) {
            $raw_tags = implode(',', array_map('strval', $raw_tags));
        }

        $raw_tags = wp_unslash((string) $raw_tags);
        $raw_tags = str_replace(array("\r\n", "\r", "\n", ';'), ',', $raw_tags);
        $parts = explode(',', $raw_tags);
        $tags = array();
        $seen = array();

        foreach ($parts as $part) {
            $tag = trim(wp_strip_all_tags((string) $part));
            $tag = preg_replace('/\s+/', ' ', $tag);
            if ($tag === '') {
                continue;
            }

            $key = hs_mb_lower($tag);
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $tags[] = $tag;
        }

        return $tags;
    }

    public static function normalize_custom_tags($raw_tags) {
        return implode(', ', self::custom_tags_to_array($raw_tags));
    }

    public function sync_filter_taxonomies($post_id) {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        self::sync_deck_filter_taxonomies($post_id);
    }

    public static function sync_deck_filter_taxonomies($post_id) {
        $post_id = absint($post_id);
        if (!$post_id || get_post_type($post_id) !== 'hs_deck') {
            return;
        }

        $streamer_terms = array();
        $streamer = trim((string) get_post_meta($post_id, '_deck_streamer', true));
        $player = trim((string) get_post_meta($post_id, '_deck_player', true));
        if ($streamer !== '') {
            $streamer_terms[] = $streamer;
        }
        if ($player !== '' && hs_mb_lower($player) !== hs_mb_lower($streamer)) {
            $streamer_terms[] = $player;
        }
        wp_set_object_terms($post_id, $streamer_terms, 'deck_streamer', false);

        if (class_exists('Unified_HS_Auto_Tags')) {
            Unified_HS_Auto_Tags::sync_terms($post_id);
        } else {
            $manual = self::custom_tags_to_array(get_post_meta($post_id, '_custom_tags', true));
            wp_set_object_terms($post_id, $manual, 'deck_custom_tag', false);
        }

        $source_terms = array();
        $source_url = trim((string) get_post_meta($post_id, '_deck_source_url', true));
        if ($source_url !== '') {
            $host = wp_parse_url($source_url, PHP_URL_HOST);
            $host = is_string($host) ? preg_replace('/^www\./', '', hs_mb_lower($host)) : '';
            if ($host !== '') {
                $source_terms[] = $host;
            }
        }
        wp_set_object_terms($post_id, $source_terms, 'deck_source', false);
    }

    public static function sync_existing_filter_taxonomies($limit = 5000) {
        $limit = max(1, absint($limit));
        $post_ids = get_posts(array(
            'post_type' => 'hs_deck',
            'post_status' => array('publish', 'private', 'draft', 'pending', 'future'),
            'posts_per_page' => $limit,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'DESC',
            'no_found_rows' => true,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => false,
            'ignore_sticky_posts' => true,
        ));

        foreach ($post_ids as $post_id) {
            self::sync_deck_filter_taxonomies($post_id);
        }
    }
}
