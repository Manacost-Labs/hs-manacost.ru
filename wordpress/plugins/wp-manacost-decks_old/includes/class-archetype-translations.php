<?php
/**
 * Russian archetype names from the shared translation service
 * (api.kolodahearthstone.com/translate/archetype, edited in archetype.manacost.app).
 *
 * - New decks: an English title found in the cached dictionary is replaced before
 *   the insert; the original stays in _hs_english_title_source.
 * - Archetype terms: renamed to Russian or merged into the Russian term with the same
 *   name. English keys stay on the surviving term, so new English decks keep landing
 *   in it and HearthPulse links still match; removed slugs redirect to it.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Unified_HS_Archetype_Translations {
    const DICTIONARY_URL = 'https://api.kolodahearthstone.com/translate/archetype/dictionary';
    const BATCH_URL = 'https://api.kolodahearthstone.com/translate/archetype/batch';
    const OPTION = 'unified_hs_archetype_dictionary';
    const REDIRECTS_OPTION = 'unified_hs_archetype_redirects';
    const CRON_HOOK = 'unified_hs_refresh_archetype_dictionary';
    const TAXONOMY = 'deck_archetype';
    const KEY_META = '_hs_archetype_key';
    const SOURCE_META = '_hs_english_title_source';
    const STATUS_META = '_hs_english_title_status';
    const TRANSLATED_META = '_hs_english_title_translated_at';
    const BATCH_LIMIT = 500;
    const MIN_DICTIONARY_SIZE = 50;

    /** English titles replaced in this request, waiting for the new post ID. */
    private static $pending_sources = array();

    /** Dictionary map loaded once per request. */
    private static $map = null;

    public static function init() {
        add_action('init', array(__CLASS__, 'ensure_schedule'));
        add_action(self::CRON_HOOK, array(__CLASS__, 'refresh_dictionary'));
        add_filter('wp_insert_post_data', array(__CLASS__, 'translate_new_deck_title'), 20, 2);
        add_action('save_post_hs_deck', array(__CLASS__, 'store_pending_source'), 5, 3);
        add_action('template_redirect', array(__CLASS__, 'redirect_merged_archetype'), 1);
    }

    public static function ensure_schedule() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 120, 'hourly', self::CRON_HOOK);
        }
    }

    // --- Dictionary ------------------------------------------------------------

    /**
     * Downloads the layered dictionary (ETag-aware). A failed or suspiciously small
     * response keeps the previous copy.
     *
     * @return bool Whether a usable dictionary is stored.
     */
    public static function refresh_dictionary() {
        $stored = get_option(self::OPTION, array());
        $stored = is_array($stored) ? $stored : array();
        $headers = array(
            'Accept' => 'application/json',
            'User-Agent' => 'Manacost-Archetype-Translations/1.0',
        );
        if (!empty($stored['etag']) && !empty($stored['map'])) {
            $headers['If-None-Match'] = (string) $stored['etag'];
        }

        $response = wp_remote_get(
            (string) apply_filters('unified_hs_archetype_dictionary_url', self::DICTIONARY_URL),
            array('timeout' => 10, 'headers' => $headers)
        );
        if (is_wp_error($response)) {
            return !empty($stored['map']);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code === 304 && !empty($stored['map'])) {
            $stored['checked_at'] = time();
            update_option(self::OPTION, $stored, false);
            return true;
        }
        if ($code !== 200) {
            return !empty($stored['map']);
        }

        $payload = json_decode((string) wp_remote_retrieve_body($response), true);
        $layered = is_array($payload) && isset($payload['layered_map']) && is_array($payload['layered_map'])
            ? $payload['layered_map']
            : array();

        $map = array();
        foreach ($layered as $english => $russian) {
            $key = self::key((string) $english);
            $russian = self::clean_label((string) $russian);
            if ($key !== '' && self::has_cyrillic($russian)) {
                $map[$key] = $russian;
            }
        }
        if (count($map) < self::MIN_DICTIONARY_SIZE) {
            return !empty($stored['map']);
        }

        update_option(self::OPTION, array(
            'map' => $map,
            'etag' => (string) wp_remote_retrieve_header($response, 'etag'),
            'revision' => isset($payload['revision']) ? absint($payload['revision']) : 0,
            'fetched_at' => time(),
            'checked_at' => time(),
        ), false);
        self::$map = null;

        return true;
    }

    /** Russian name for an English archetype from the cached dictionary, or ''. */
    public static function lookup($name) {
        if (self::$map === null) {
            $stored = get_option(self::OPTION, array());
            self::$map = is_array($stored) && isset($stored['map']) && is_array($stored['map']) ? $stored['map'] : array();
        }
        if (empty(self::$map)) {
            return '';
        }

        foreach (self::key_variants(self::key((string) $name)) as $key) {
            if (isset(self::$map[$key])) {
                return self::$map[$key];
            }
        }

        return '';
    }

    /** Drops the per-request dictionary copy; tests need it after writing the option. */
    public static function flush_runtime_cache() {
        self::$map = null;
    }

    /**
     * Translates English names: the cached dictionary first, then the batch endpoint.
     * Only complete translations are returned: exact dictionary rows, or automatic
     * labels without leftover Latin words.
     *
     * @param string[] $names English names.
     * @return array<string,string> name => Russian name.
     */
    public static function translate_names(array $names) {
        $result = array();
        $missing = array();
        foreach (array_unique(array_map('strval', $names)) as $name) {
            $name = trim($name);
            if ($name === '' || !self::looks_english($name)) {
                continue;
            }
            $russian = self::lookup($name);
            if ($russian !== '') {
                $result[$name] = $russian;
            } else {
                $missing[] = $name;
            }
        }

        foreach (array_chunk($missing, self::BATCH_LIMIT) as $chunk) {
            $response = wp_remote_post(
                (string) apply_filters('unified_hs_archetype_batch_url', self::BATCH_URL),
                array(
                    'timeout' => 15,
                    'headers' => array(
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json',
                        'User-Agent' => 'Manacost-Archetype-Translations/1.0',
                    ),
                    'body' => wp_json_encode(array('names' => array_values($chunk))),
                )
            );
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
                continue;
            }
            $payload = json_decode((string) wp_remote_retrieve_body($response), true);
            if (!is_array($payload) || empty($payload['items']) || !is_array($payload['items'])) {
                continue;
            }
            foreach ($payload['items'] as $item) {
                if (!is_array($item) || !isset($item['source'], $item['translated'], $item['match'])) {
                    continue;
                }
                $source = (string) $item['source'];
                $russian = self::clean_label((string) $item['translated']);
                if (!in_array($source, $chunk, true) || !self::is_complete_translation($russian, (string) $item['match'])) {
                    continue;
                }
                $result[$source] = $russian;
            }
        }

        return $result;
    }

    private static function is_complete_translation($russian, $match) {
        if (!self::has_cyrillic($russian)) {
            return false;
        }
        if (in_array($match, array('exact', 'fallback'), true)) {
            return true;
        }

        return $match === 'auto' && !preg_match('/[A-Za-z]/', $russian);
    }

    // --- New decks -------------------------------------------------------------

    /**
     * Replaces the English title of a new deck before it is stored. The slug has
     * already been built from the English title by then, so URLs stay Latin.
     */
    public static function translate_new_deck_title($data, $postarr) {
        if (!is_array($data) || !isset($data['post_type']) || $data['post_type'] !== 'hs_deck') {
            return $data;
        }
        if (!empty($postarr['ID']) || in_array((string) ($data['post_status'] ?? ''), array('auto-draft', 'inherit', 'trash'), true)) {
            return $data;
        }

        $title = trim((string) wp_unslash($data['post_title'] ?? ''));
        if (!self::looks_english($title)) {
            return $data;
        }

        $russian = self::lookup($title);
        if ($russian === '') {
            return $data;
        }

        $data['post_title'] = wp_slash($russian);
        self::$pending_sources[] = array('title' => $russian, 'source' => $title);

        return $data;
    }

    /** Keeps the English original of a title replaced on insert. */
    public static function store_pending_source($post_id, $post = null, $update = false) {
        if ($update || empty(self::$pending_sources) || !$post || $post->post_type !== 'hs_deck') {
            return;
        }

        foreach (self::$pending_sources as $index => $pending) {
            if ($pending['title'] !== $post->post_title) {
                continue;
            }
            unset(self::$pending_sources[$index]);
            update_post_meta($post_id, self::SOURCE_META, $pending['source']);
            update_post_meta($post_id, self::STATUS_META, 'resolved');
            update_post_meta($post_id, self::TRANSLATED_META, current_time('mysql'));
            return;
        }
    }

    // --- Archetype terms -------------------------------------------------------

    /**
     * Groups English archetype terms with the existing terms of their Russian name.
     *
     * @param array<string,string> $map English term name => Russian name.
     * @return array<string,array{name:string,term_ids:int[]}> Normalized Russian name => group.
     */
    public static function plan_term_groups(array $map) {
        $terms = get_terms(array('taxonomy' => self::TAXONOMY, 'hide_empty' => false));
        if (is_wp_error($terms) || empty($terms)) {
            return array();
        }

        $normalized_map = array();
        foreach ($map as $english => $russian) {
            $russian = self::clean_label((string) $russian);
            if (self::has_cyrillic($russian)) {
                $normalized_map[self::label_key((string) $english)] = $russian;
            }
        }

        $by_label = array();
        foreach ($terms as $term) {
            $by_label[self::label_key($term->name)][] = (int) $term->term_id;
        }

        $groups = array();
        foreach ($terms as $term) {
            $name = html_entity_decode($term->name, ENT_QUOTES, 'UTF-8');
            if (!self::looks_english($name)) {
                continue;
            }
            $russian = $normalized_map[self::label_key($name)] ?? '';
            if ($russian === '') {
                continue;
            }
            $group_key = self::label_key($russian);
            if (!isset($groups[$group_key])) {
                $groups[$group_key] = array(
                    'name' => $russian,
                    'term_ids' => $by_label[$group_key] ?? array(),
                );
            }
            $groups[$group_key]['term_ids'][] = (int) $term->term_id;
        }

        foreach ($groups as $group_key => $group) {
            $groups[$group_key]['term_ids'] = array_values(array_unique($group['term_ids']));
        }

        return $groups;
    }

    /**
     * Leaves exactly one term named $russian: the term already named so with the most
     * decks, otherwise the busiest term. Decks, English keys and the image of the other
     * terms move to it; their slugs redirect to it.
     *
     * @param int[]  $term_ids Terms of one archetype.
     * @param string $russian  Russian name.
     * @param bool   $dry_run  Only report the plan.
     * @return array Summary: canonical term, renamed flag, merged terms and moved decks.
     */
    public static function apply_term_group(array $term_ids, $russian, $dry_run = false) {
        $russian = self::clean_label((string) $russian);
        if (!self::has_cyrillic($russian)) {
            return array('error' => 'not a Russian name');
        }

        $terms = array();
        foreach (array_unique(array_map('absint', $term_ids)) as $term_id) {
            $term = get_term($term_id, self::TAXONOMY);
            if ($term instanceof WP_Term) {
                $terms[] = $term;
            }
        }
        if (empty($terms)) {
            return array('error' => 'no terms');
        }

        $russian_key = self::label_key($russian);
        usort($terms, static function ($a, $b) use ($russian_key) {
            $a_named = self::label_key($a->name) === $russian_key ? 1 : 0;
            $b_named = self::label_key($b->name) === $russian_key ? 1 : 0;
            if ($a_named !== $b_named) {
                return $b_named - $a_named;
            }
            if ((int) $a->count !== (int) $b->count) {
                return (int) $b->count - (int) $a->count;
            }
            return (int) $a->term_id - (int) $b->term_id;
        });

        $canonical = array_shift($terms);
        $summary = array(
            'canonical' => (int) $canonical->term_id,
            'slug' => $canonical->slug,
            'name' => $russian,
            'renamed' => html_entity_decode($canonical->name, ENT_QUOTES, 'UTF-8') !== $russian,
            'merged' => array(),
            'moved' => 0,
        );
        foreach ($terms as $term) {
            $summary['merged'][] = array('term_id' => (int) $term->term_id, 'slug' => $term->slug, 'name' => $term->name);
        }
        if ($dry_run) {
            return $summary;
        }

        if ($summary['renamed']) {
            $updated = wp_update_term($canonical->term_id, self::TAXONOMY, array('name' => wp_slash($russian), 'slug' => $canonical->slug));
            if (is_wp_error($updated)) {
                return array('error' => $updated->get_error_message()) + $summary;
            }
        }

        $keys = self::term_keys($canonical->term_id);
        if (class_exists('Unified_HS_Archetype_Detector')) {
            $keys[] = Unified_HS_Archetype_Detector::normalize_title($russian);
        }

        $redirects = get_option(self::REDIRECTS_OPTION, array());
        $redirects = is_array($redirects) ? $redirects : array();
        $canonical_description = trim((string) $canonical->description);

        foreach ($terms as $term) {
            $object_ids = get_objects_in_term($term->term_id, self::TAXONOMY);
            foreach (is_wp_error($object_ids) ? array() : $object_ids as $object_id) {
                wp_set_object_terms((int) $object_id, array((int) $canonical->term_id), self::TAXONOMY, true);
                wp_remove_object_terms((int) $object_id, array((int) $term->term_id), self::TAXONOMY);
                $summary['moved']++;
            }

            $keys = array_merge($keys, self::term_keys($term->term_id));
            $image_id = get_term_meta($term->term_id, '_hs_archetype_image_id', true);
            if ($image_id && !get_term_meta($canonical->term_id, '_hs_archetype_image_id', true)) {
                update_term_meta($canonical->term_id, '_hs_archetype_image_id', $image_id);
            }
            if ($canonical_description === '' && trim((string) $term->description) !== '') {
                $canonical_description = trim((string) $term->description);
                wp_update_term($canonical->term_id, self::TAXONOMY, array('description' => wp_slash($canonical_description)));
            }

            $redirects[$term->slug] = (int) $canonical->term_id;
            foreach ($redirects as $slug => $target) {
                if ((int) $target === (int) $term->term_id) {
                    $redirects[$slug] = (int) $canonical->term_id;
                }
            }
            wp_delete_term($term->term_id, self::TAXONOMY);
        }

        $existing_keys = self::term_keys($canonical->term_id);
        foreach (array_unique(array_filter($keys)) as $key) {
            if (!in_array($key, $existing_keys, true)) {
                add_term_meta($canonical->term_id, self::KEY_META, $key);
            }
        }

        unset($redirects[$canonical->slug]);
        update_option(self::REDIRECTS_OPTION, $redirects, false);
        clean_term_cache(array((int) $canonical->term_id), self::TAXONOMY);
        update_option('hs_decks_cache_version', (int) get_option('hs_decks_cache_version', 1) + 1, false);

        return $summary;
    }

    /**
     * Gives the English archetype terms of a deck their Russian names. Used when a
     * deck title is translated after the insert.
     *
     * @param array<string,string> $translations English name => Russian name.
     */
    public static function translate_deck_terms($post_id, array $translations) {
        $terms = get_the_terms($post_id, self::TAXONOMY);
        if (!$terms || is_wp_error($terms)) {
            return 0;
        }

        $changed = 0;
        foreach ($terms as $term) {
            $name = html_entity_decode($term->name, ENT_QUOTES, 'UTF-8');
            if (!self::looks_english($name)) {
                continue;
            }
            $russian = $translations[$name] ?? self::lookup($name);
            if ($russian === '') {
                continue;
            }
            $group = self::plan_term_groups(array($name => $russian));
            $group = reset($group);
            if (!$group) {
                continue;
            }
            $result = self::apply_term_group($group['term_ids'], $group['name']);
            if (empty($result['error'])) {
                $changed++;
            }
        }

        return $changed;
    }

    /** English names kept on a term (its detector keys) for HearthPulse lookups. */
    public static function english_names_for_term($term_id) {
        return array_values(array_filter(self::term_keys($term_id), array(__CLASS__, 'looks_english')));
    }

    private static function term_keys($term_id) {
        $keys = get_term_meta((int) $term_id, self::KEY_META, false);
        return is_array($keys) ? array_values(array_filter(array_map('strval', $keys))) : array();
    }

    // --- Redirects -------------------------------------------------------------

    public static function redirect_merged_archetype() {
        if (!is_404()) {
            return;
        }
        $target = self::redirect_target(get_query_var(self::TAXONOMY), $_GET); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect.
        if ($target === '') {
            return;
        }
        wp_safe_redirect($target, 301, 'Manacost');
        exit;
    }

    /** URL of the surviving archetype for a removed slug, query string preserved; '' if none. */
    public static function redirect_target($slug, array $query = array()) {
        $slug = sanitize_title((string) $slug);
        if ($slug === '') {
            return '';
        }
        $redirects = get_option(self::REDIRECTS_OPTION, array());
        if (!is_array($redirects) || empty($redirects[$slug])) {
            return '';
        }
        $link = get_term_link((int) $redirects[$slug], self::TAXONOMY);
        if (is_wp_error($link)) {
            return '';
        }

        $args = array();
        foreach ($query as $name => $value) {
            if (is_scalar($value) && preg_match('/^[a-z0-9_]{1,40}$/', (string) $name)) {
                $args[(string) $name] = rawurlencode(sanitize_text_field(wp_unslash((string) $value)));
            }
        }
        unset($args[self::TAXONOMY]);

        return $args ? add_query_arg($args, $link) : $link;
    }

    // --- Helpers ---------------------------------------------------------------

    /** Dictionary key: lower case, one apostrophe, single spaces. */
    public static function key($name) {
        $name = html_entity_decode(wp_strip_all_tags((string) $name), ENT_QUOTES, 'UTF-8');
        $name = str_replace(array('’', '‘', '`', 'ʼ'), "'", $name);
        $name = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    private static function key_variants($key) {
        if ($key === '') {
            return array();
        }
        $short = preg_replace(array('/\bdemon hunter\b/u', '/\bdeath knight\b/u'), array('dh', 'dk'), $key);
        $long = preg_replace(array('/\bdh$/u', '/\bdk$/u'), array('demon hunter', 'death knight'), $key);

        return array_values(array_unique(array($key, (string) $short, (string) $long)));
    }

    /** Key for comparing archetype names: ё = е, apostrophes and case ignored. */
    public static function label_key($name) {
        return str_replace('ё', 'е', self::key($name));
    }

    private static function clean_label($label) {
        return trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags($label)));
    }

    public static function looks_english($value) {
        $value = (string) $value;
        return $value !== '' && preg_match('/[A-Za-z]/', $value) && !self::has_cyrillic($value);
    }

    public static function has_cyrillic($value) {
        return (bool) preg_match('/[А-Яа-яЁё]/u', (string) $value);
    }
}
