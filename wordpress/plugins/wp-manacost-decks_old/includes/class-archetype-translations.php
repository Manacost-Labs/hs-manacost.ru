<?php
/**
 * Russian archetype names from the shared translation service
 * (api.kolodahearthstone.com/translate/archetype, edited in archetype.manacost.app).
 *
 * - New decks: an English title found in the cached dictionary is replaced before
 *   the insert; the original stays in _hs_english_title_source.
 * - Archetype terms: renamed to Russian or merged into the Russian term with the same
 *   name. English keys stay on the surviving term, so new English decks keep landing
 *   in it and local archetype links still match. Removed slugs redirect to it.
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
    const CRON_SCHEDULE = 'unified_hs_every_2_minutes';
    const CRON_INTERVAL = 120;
    const SYNC_STEP_HOOK = 'unified_hs_sync_archetype_translations';
    const UPDATED_ACTION = 'unified_hs_archetype_dictionary_updated';
    const TAXONOMY = 'deck_archetype';
    const KEY_META = '_hs_archetype_key';
    const NAME_EN_META = '_hs_archetype_name_en';
    const LOCK_OPTION = 'unified_hs_archetype_migration_lock';
    const SYNC_LOCK_OPTION = 'unified_hs_archetype_sync_lock';
    const SYNC_LOCK_TTL = 120;
    const SOURCE_META = '_hs_english_title_source';
    const AUTO_TITLE_META = '_hs_english_title_auto';
    const STATUS_META = '_hs_english_title_status';
    const TRANSLATED_META = '_hs_english_title_translated_at';
    const BATCH_LIMIT = 500;
    const SYNC_DECK_BATCH = 200;
    const MIN_DICTIONARY_SIZE = 50;
    const SCHEMA_VERSION = 2;

    /** English titles replaced in this request, waiting for the new post ID. */
    private static $pending_sources = array();

    /** Dictionary map loaded once per request. */
    private static $map = null;

    public static function init() {
        add_filter('cron_schedules', array(__CLASS__, 'add_cron_schedule'));
        add_action('init', array(__CLASS__, 'ensure_schedule'));
        add_action(self::CRON_HOOK, array(__CLASS__, 'refresh_dictionary'));
        add_action(self::SYNC_STEP_HOOK, array(__CLASS__, 'run_sync_step'));
        add_filter('wp_insert_post_data', array(__CLASS__, 'translate_new_deck_title'), 20, 2);
        add_action('save_post_hs_deck', array(__CLASS__, 'store_pending_source'), 5, 3);
        add_action('save_post', array(__CLASS__, 'record_english_name_on_deck_term'), 85, 3);
        add_action('template_redirect', array(__CLASS__, 'redirect_merged_archetype'), 1);
    }

    public static function add_cron_schedule($schedules) {
        if (!is_array($schedules)) {
            $schedules = array();
        }
        $schedules[self::CRON_SCHEDULE] = array(
            'interval' => self::CRON_INTERVAL,
            'display' => 'Every 2 minutes (Archetype Translations)',
        );

        return $schedules;
    }

    public static function ensure_schedule() {
        $current = wp_get_schedule(self::CRON_HOOK);
        if ($current === self::CRON_SCHEDULE && wp_next_scheduled(self::CRON_HOOK)) {
            return;
        }
        wp_clear_scheduled_hook(self::CRON_HOOK);
        wp_schedule_event(time() + self::CRON_INTERVAL, self::CRON_SCHEDULE, self::CRON_HOOK);
    }

    // --- Dictionary ------------------------------------------------------------

    /**
     * Reads an option row directly from {$wpdb->options}, bypassing in-process object cache.
     *
     * @param string $option_name
     * @return array{exists:bool,raw:?string,value:mixed}
     */
    private static function read_option_fresh_raw($option_name) {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                $option_name
            ),
            ARRAY_A
        );
        if (!is_array($row) || !array_key_exists('option_value', $row)) {
            return array('exists' => false, 'raw' => null, 'value' => null);
        }

        return array(
            'exists' => true,
            'raw' => (string) $row['option_value'],
            'value' => maybe_unserialize((string) $row['option_value']),
        );
    }

    /** Clears both the option value and WordPress's negative notoptions cache entry. */
    private static function clear_option_cache($option_name) {
        wp_cache_delete($option_name, 'options');
        $notoptions = wp_cache_get('notoptions', 'options');
        if (is_array($notoptions) && isset($notoptions[$option_name])) {
            unset($notoptions[$option_name]);
            wp_cache_set('notoptions', $notoptions, 'options');
        }
    }

    /**
     * Atomically updates an array option via DB compare-and-swap (bypassing stale L1 cache).
     *
     * @param string   $option_name
     * @param callable $mutator     Receives fresh array, returns updated array or null for no-op.
     * @return bool
     */
    private static function cas_update_option_array($option_name, $mutator) {
        global $wpdb;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $fresh = self::read_option_fresh_raw($option_name);
            $current = is_array($fresh['value']) ? $fresh['value'] : array();
            $next = call_user_func($mutator, $current);
            if ($next === null) {
                return true;
            }
            $next_raw = maybe_serialize($next);
            if (!$fresh['exists']) {
                $inserted = (int) $wpdb->query(
                    $wpdb->prepare(
                        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                        $option_name,
                        $next_raw
                    )
                );
                if ($inserted === 1) {
                    self::clear_option_cache($option_name);
                    return true;
                }
                continue;
            }
            if ($fresh['raw'] === $next_raw) {
                return true;
            }
            $updated = (int) $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                    $next_raw,
                    $option_name,
                    (string) $fresh['raw']
                )
            );
            if ($updated > 0) {
                self::clear_option_cache($option_name);
                return true;
            }
        }

        return false;
    }

    /**
     * Downloads the dictionary (ETag-aware, table_map overriding layered_map fallbacks).
     * A failed or suspiciously small response keeps the previous copy. When translations
     * change (or a prior sync is incomplete), propagates updates to archetype terms and
     * deck titles in bounded batches.
     *
     * @param bool $force Bypass ETag and force a site sync pass.
     * @return bool Whether a usable dictionary is stored.
     */
    public static function refresh_dictionary($force = false) {
        $fresh_before = self::read_option_fresh_raw(self::OPTION);
        $stored = is_array($fresh_before['value']) ? $fresh_before['value'] : array();
        $previous_map = isset($stored['map']) && is_array($stored['map']) ? $stored['map'] : array();
        $stored_schema = isset($stored['schema']) ? (int) $stored['schema'] : 1;

        $headers = array(
            'Accept' => 'application/json',
            'User-Agent' => 'Manacost-Archetype-Translations/1.0',
        );
        if (!$force && $stored_schema >= self::SCHEMA_VERSION && !empty($stored['etag']) && !empty($previous_map)) {
            $headers['If-None-Match'] = (string) $stored['etag'];
        }

        $response = wp_remote_get(
            (string) apply_filters('unified_hs_archetype_dictionary_url', self::DICTIONARY_URL),
            array('timeout' => 10, 'headers' => $headers)
        );
        if (is_wp_error($response)) {
            return !empty($previous_map);
        }

        $now = time();
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code === 304 && !empty($previous_map)) {
            self::cas_update_option_array(self::OPTION, static function (array $current) use ($now) {
                $checked_at = isset($current['checked_at']) ? (int) $current['checked_at'] : 0;
                if ($now - $checked_at < HOUR_IN_SECONDS) {
                    return null;
                }
                $current['checked_at'] = $now;
                return $current;
            });

            $fresh_after = self::read_option_fresh_raw(self::OPTION);
            $latest = is_array($fresh_after['value']) ? $fresh_after['value'] : $stored;
            $latest_map = isset($latest['map']) && is_array($latest['map']) ? $latest['map'] : $previous_map;
            $latest_hash = isset($latest['map_hash']) && $latest['map_hash'] !== ''
                ? (string) $latest['map_hash']
                : self::hash_map($latest_map);
            $synced_hash = isset($latest['synced_hash']) ? (string) $latest['synced_hash'] : '';
            $needs_resume = $force || ($synced_hash !== $latest_hash && !self::migration_running_fresh()) || !empty($latest['pending_term_renames']);
            if ($needs_resume) {
                $pending_prev = isset($latest['pending_previous_map']) && is_array($latest['pending_previous_map'])
                    ? $latest['pending_previous_map']
                    : array();
                self::sync_translations_to_site($pending_prev, $latest_map);
            }
            return true;
        }
        if ($code !== 200) {
            return !empty($previous_map);
        }

        $payload = json_decode((string) wp_remote_retrieve_body($response), true);
        $map = self::parse_dictionary_payload($payload);
        if (count($map) < self::MIN_DICTIONARY_SIZE) {
            return !empty($previous_map);
        }

        $map_hash = self::hash_map($map);
        $revision = is_array($payload) && isset($payload['revision']) ? absint($payload['revision']) : 0;
        $etag = (string) wp_remote_retrieve_header($response, 'etag');

        $state = array(
            'map_changed' => false,
            'changed_keys' => array(),
            'synced_hash' => '',
            'pending_term_renames' => array(),
            'pending_previous_map' => array(),
        );

        self::cas_update_option_array(self::OPTION, static function (array $current) use ($map, $map_hash, $revision, $etag, $now, &$state) {
            $cur_map = isset($current['map']) && is_array($current['map']) ? $current['map'] : array();
            $cur_hash = isset($current['map_hash']) && $current['map_hash'] !== ''
                ? (string) $current['map_hash']
                : (!empty($cur_map) ? self::hash_map($cur_map) : '');
            $changed_keys = self::diff_maps($cur_map, $map);
            $map_changed = $map_hash !== $cur_hash || !empty($changed_keys);
            $synced_hash = isset($current['synced_hash']) ? (string) $current['synced_hash'] : '';
            $pending_term_renames = isset($current['pending_term_renames']) && is_array($current['pending_term_renames'])
                ? $current['pending_term_renames']
                : array();
            $pending_previous_map = isset($current['pending_previous_map']) && is_array($current['pending_previous_map'])
                ? $current['pending_previous_map']
                : array();
            if (!empty($changed_keys)) {
                $pending_previous_map = self::merge_pending_previous_map($pending_previous_map, $cur_map, $changed_keys);
            }

            $state = array(
                'map_changed' => $map_changed,
                'changed_keys' => $changed_keys,
                'synced_hash' => $map_changed ? '' : $synced_hash,
                'pending_term_renames' => $pending_term_renames,
                'pending_previous_map' => $pending_previous_map,
            );

            return array(
                'schema' => self::SCHEMA_VERSION,
                'map' => $map,
                'map_hash' => $map_hash,
                'etag' => $etag,
                'revision' => $revision,
                'fetched_at' => $now,
                'checked_at' => $now,
                'synced_hash' => $state['synced_hash'],
                'pending_term_renames' => $pending_term_renames,
                'pending_previous_map' => $pending_previous_map,
            );
        });
        self::$map = $map;

        if ($state['map_changed'] || $force) {
            do_action(self::UPDATED_ACTION, $revision, $state['changed_keys']);
        }
        if ($state['map_changed'] || $force || ($state['synced_hash'] !== $map_hash && !self::migration_running_fresh()) || !empty($state['pending_term_renames'])) {
            self::sync_translations_to_site($state['pending_previous_map'], $map);
        }

        return true;
    }

    /**
     * Parses a dictionary API response: layered_map as base, overlaid with table_map
     * and items so edits made in archetype.manacost.app always take precedence.
     *
     * @param mixed $payload Decoded JSON payload.
     * @return array<string,string> Normalized English key => Russian label.
     */
    private static function parse_dictionary_payload($payload) {
        if (!is_array($payload)) {
            return array();
        }

        $map = array();
        if (isset($payload['layered_map']) && is_array($payload['layered_map'])) {
            foreach ($payload['layered_map'] as $english => $russian) {
                $key = self::key((string) $english);
                $russian = self::clean_label((string) $russian);
                if ($key !== '' && self::has_cyrillic($russian)) {
                    $map[$key] = $russian;
                }
            }
        }

        if (!empty($payload['table_map']) && is_array($payload['table_map'])) {
            foreach ($payload['table_map'] as $english => $russian) {
                $key = self::key((string) $english);
                $russian = self::clean_label((string) $russian);
                if ($key !== '' && self::has_cyrillic($russian)) {
                    $map[$key] = $russian;
                }
            }
        } elseif (!empty($payload['items']) && is_array($payload['items'])) {
            foreach ($payload['items'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $english = isset($item['name_en']) ? (string) $item['name_en'] : (string) ($item['eng'] ?? '');
                $russian = isset($item['name_ru']) ? (string) $item['name_ru'] : (string) ($item['rus'] ?? '');
                $key = self::key($english);
                $russian = self::clean_label($russian);
                if ($key !== '' && self::has_cyrillic($russian)) {
                    $map[$key] = $russian;
                }
            }
        }

        ksort($map);
        return $map;
    }

    /**
     * Records prior Russian labels for changed dictionary keys so multi-batch syncs
     * can safely recognize legacy decks whose titles match any prior dictionary value.
     *
     * @param array<string,string|string[]> $pending
     * @param array<string,string>          $previous_map
     * @param string[]                      $changed_keys
     * @return array<string,string[]>
     */
    private static function merge_pending_previous_map(array $pending, array $previous_map, array $changed_keys) {
        foreach ($changed_keys as $key) {
            if (!isset($previous_map[$key]) || $previous_map[$key] === '') {
                continue;
            }
            $existing = array();
            if (isset($pending[$key])) {
                $existing = is_array($pending[$key]) ? $pending[$key] : array((string) $pending[$key]);
            }
            $existing[] = (string) $previous_map[$key];
            $pending[$key] = array_slice(array_values(array_unique(array_filter(array_map('strval', $existing)))), -5);
        }

        return $pending;
    }

    private static function hash_map(array $map) {
        ksort($map);
        return md5((string) wp_json_encode($map));
    }

    /**
     * Returns dictionary keys whose Russian translation was added or modified.
     *
     * @param array<string,string> $previous_map
     * @param array<string,string> $new_map
     * @return string[]
     */
    private static function diff_maps(array $previous_map, array $new_map) {
        $changed = array();
        foreach ($new_map as $key => $russian) {
            if (!isset($previous_map[$key]) || $previous_map[$key] !== $russian) {
                $changed[] = (string) $key;
            }
        }

        return $changed;
    }

    /** Russian name for an English archetype from the cached dictionary, or ''. */
    public static function lookup($name) {
        if (self::$map === null) {
            $stored = get_option(self::OPTION, array());
            self::$map = is_array($stored) && isset($stored['map']) && is_array($stored['map']) ? $stored['map'] : array();
        }
        return self::lookup_in_map($name, self::$map);
    }

    private static function lookup_in_map($name, array $map) {
        if (empty($map)) {
            return '';
        }

        foreach (self::key_variants(self::key((string) $name)) as $key) {
            if (isset($map[$key])) {
                return $map[$key];
            }
        }

        return '';
    }

    /** Continuation hook for bounded site-wide translation syncs. */
    public static function run_sync_step() {
        $fresh = self::read_option_fresh_raw(self::OPTION);
        $stored = is_array($fresh['value']) ? $fresh['value'] : array();
        if (empty($stored['map']) || !is_array($stored['map'])) {
            return array('terms_updated' => 0, 'decks_updated' => 0, 'remaining' => 0);
        }
        $pending_prev = isset($stored['pending_previous_map']) && is_array($stored['pending_previous_map'])
            ? $stored['pending_previous_map']
            : array();

        return self::sync_translations_to_site($pending_prev, $stored['map']);
    }

    /**
     * Acquires an atomic, owner-tokened DB mutex in {$wpdb->options}.
     *
     * @return string Non-empty lock token on success, '' if another worker holds the lock.
     */
    private static function acquire_sync_lock() {
        global $wpdb;

        $now = time();
        $token = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('sync_', true);
        $lock_value = ($now + self::SYNC_LOCK_TTL) . ':' . $token;

        $inserted = (int) $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                self::SYNC_LOCK_OPTION,
                $lock_value
            )
        );
        if ($inserted === 1) {
            self::clear_option_cache(self::SYNC_LOCK_OPTION);
            return $lock_value;
        }

        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                self::SYNC_LOCK_OPTION
            )
        );
        if ($existing === null) {
            return '';
        }
        $existing_str = (string) $existing;
        $parts = explode(':', $existing_str, 2);
        $existing_expires = (int) $parts[0];
        if ($existing_expires > $now) {
            return '';
        }

        $claimed = (int) $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $lock_value,
                self::SYNC_LOCK_OPTION,
                $existing_str
            )
        );
        if ($claimed > 0) {
            self::clear_option_cache(self::SYNC_LOCK_OPTION);
            return $lock_value;
        }

        return '';
    }

    /** Releases the sync mutex only if this worker still owns $lock_value. */
    private static function release_sync_lock($lock_value) {
        global $wpdb;

        if ($lock_value === '') {
            return;
        }
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                self::SYNC_LOCK_OPTION,
                (string) $lock_value
            )
        );
        self::clear_option_cache(self::SYNC_LOCK_OPTION);
    }

    private static function migration_running_fresh() {
        $fresh = self::read_option_fresh_raw(self::LOCK_OPTION);
        return $fresh['exists'] && (int) $fresh['value'] > time();
    }

    /**
     * Propagates added or edited dictionary translations to existing deck_archetype terms
     * and published hs_deck titles in bounded batches.
     *
     * Safety guarantees:
     * - Serialized via an atomic owner-tokened DB mutex so overlapping cron/manual runs cannot race.
     * - Reads and persists dictionary sync state directly via DB CAS (never clobbering concurrent revisions).
     * - Never modifies post_name or term slugs (URLs stay stable).
     * - Never auto-merges or deletes deck_archetype terms (rename-only when free).
     * - Never overwrites custom hand-edited deck titles.
     *
     * @param array<string,string|string[]> $previous_map Previous Russian label(s) per key.
     * @param array<string,string>          $new_map      Current dictionary map (defaults to stored map).
     * @param int                           $deck_limit   Max deck updates per invocation.
     * @return array{terms_updated:int,decks_updated:int,remaining:int}
     */
    public static function sync_translations_to_site(array $previous_map = array(), array $new_map = array(), $deck_limit = self::SYNC_DECK_BATCH) {
        $lock_value = self::acquire_sync_lock();
        if ($lock_value === '') {
            if (!wp_next_scheduled(self::SYNC_STEP_HOOK)) {
                wp_schedule_single_event(time() + 15, self::SYNC_STEP_HOOK);
            }
            return array('terms_updated' => 0, 'decks_updated' => 0, 'remaining' => 1);
        }

        $deck_limit = max(1, min(1000, absint($deck_limit)));
        $summary = array(
            'terms_updated' => 0,
            'decks_updated' => 0,
            'remaining' => 0,
        );
        $clean_urls = array();

        try {
            $fresh_stored = self::read_option_fresh_raw(self::OPTION);
            $stored = is_array($fresh_stored['value']) ? $fresh_stored['value'] : array();
            if (empty($new_map)) {
                $new_map = isset($stored['map']) && is_array($stored['map']) ? $stored['map'] : array();
            }
            if (empty($new_map)) {
                return $summary;
            }
            if (empty($previous_map) && isset($stored['pending_previous_map']) && is_array($stored['pending_previous_map'])) {
                $previous_map = $stored['pending_previous_map'];
            }

            $synced_for_hash = self::hash_map($new_map);
            $pending_term_renames = isset($stored['pending_term_renames']) && is_array($stored['pending_term_renames'])
                ? $stored['pending_term_renames']
                : array();

            // 1. Rename deck_archetype terms (both untranslated English terms and previously
            //    translated Russian terms whose English source got a new Russian label).
            if (!self::migration_running_fresh() && taxonomy_exists(self::TAXONOMY)) {
                $renamed = self::sync_archetype_terms_from_map($new_map);
                foreach ($renamed as $term_id => $info) {
                    $summary['terms_updated']++;
                    $link = get_term_link((int) $term_id, self::TAXONOMY);
                    if (!is_wp_error($link) && is_string($link)) {
                        $clean_urls[] = $link;
                    }
                    $slot = 't' . (int) $term_id;
                    $old_names = array();
                    if (isset($pending_term_renames[$slot]['old_names']) && is_array($pending_term_renames[$slot]['old_names'])) {
                        $old_names = $pending_term_renames[$slot]['old_names'];
                    } elseif (!empty($pending_term_renames[$slot]['old_name'])) {
                        $old_names = array((string) $pending_term_renames[$slot]['old_name']);
                    }
                    $old_names[] = $info['old_name'];
                    $pending_term_renames[$slot] = array(
                        'term_id' => (int) $term_id,
                        'old_names' => array_values(array_unique(array_filter(array_map('strval', $old_names)))),
                        'new_name' => $info['new_name'],
                        'english' => $info['english'],
                        'step2_done' => false,
                    );
                }
            }

            // Keep a snapshot of active term renames (including old_names) for Step 3 legacy matching.
            $term_renames_for_decks = $pending_term_renames;

            // 2. Update published decks in renamed terms whose title was literally the old
            //    archetype term name (legacy decks imported before _hs_english_title_source existed).
            $updated_post_ids = array();
            foreach ($pending_term_renames as $term_key => $rename) {
                if (!empty($rename['step2_done'])) {
                    continue;
                }
                if ($summary['decks_updated'] >= $deck_limit) {
                    $summary['remaining']++;
                    continue;
                }
                $term_id = isset($rename['term_id']) ? absint($rename['term_id']) : 0;
                $old_names = array();
                if (isset($rename['old_names']) && is_array($rename['old_names'])) {
                    $old_names = array_values(array_filter(array_map('strval', $rename['old_names'])));
                } elseif (!empty($rename['old_name'])) {
                    $old_names = array((string) $rename['old_name']);
                }
                $new_name = isset($rename['new_name']) ? (string) $rename['new_name'] : '';
                $english = isset($rename['english']) ? (string) $rename['english'] : '';
                if (!$term_id || empty($old_names) || $new_name === '') {
                    unset($pending_term_renames[$term_key]);
                    continue;
                }
                // Refresh target against current dictionary in case the user edited again mid-batch.
                if ($english !== '') {
                    $latest = self::lookup_in_map($english, $new_map);
                    if ($latest !== '') {
                        $new_name = $latest;
                    }
                }

                $budget = $deck_limit - $summary['decks_updated'];
                $term_sync = self::sync_decks_for_renamed_term($term_id, $old_names, $new_name, $english, $budget, $updated_post_ids);
                $summary['decks_updated'] += $term_sync['updated'];
                $summary['remaining'] += $term_sync['remaining'];
                if ($term_sync['remaining'] === 0) {
                    // Keep old_names until Step 3 finishes too so multi-batch legacy decks match.
                    $pending_term_renames[$term_key]['step2_done'] = true;
                }
            }

            // 3. Update published decks with _hs_english_title_source or English post_title.
            $budget = max(0, $deck_limit - $summary['decks_updated']);
            if ($budget > 0) {
                $deck_sync = self::sync_decks_from_map($previous_map, $new_map, $term_renames_for_decks, $budget, $updated_post_ids);
                $summary['decks_updated'] += $deck_sync['updated'];
                $summary['remaining'] += $deck_sync['remaining'];
            } else {
                $summary['remaining'] = max(1, $summary['remaining']);
            }

            // Prune step2_done slots once Step 3 has drained completely.
            if ($summary['remaining'] === 0) {
                foreach ($pending_term_renames as $term_key => $rename) {
                    if (!empty($rename['step2_done'])) {
                        unset($pending_term_renames[$term_key]);
                    }
                }
            }

            // Persist sync progress via fresh DB CAS without clobbering concurrent dictionary updates.
            $migration_active = self::migration_running_fresh();
            self::cas_update_option_array(self::OPTION, static function (array $latest_stored) use ($synced_for_hash, $pending_term_renames, $migration_active, &$summary) {
                if (empty($latest_stored['map']) || !is_array($latest_stored['map'])) {
                    return null;
                }
                $current_hash = isset($latest_stored['map_hash']) && $latest_stored['map_hash'] !== ''
                    ? (string) $latest_stored['map_hash']
                    : self::hash_map($latest_stored['map']);

                if ($current_hash === $synced_for_hash) {
                    $latest_stored['pending_term_renames'] = $pending_term_renames;
                    if ($summary['remaining'] === 0 && empty($pending_term_renames) && !$migration_active) {
                        $latest_stored['synced_hash'] = $synced_for_hash;
                        $latest_stored['pending_previous_map'] = array();
                    } else {
                        $latest_stored['synced_hash'] = '';
                    }
                } else {
                    // A newer dictionary revision landed in DB while this batch was running:
                    // merge any unfinished term renames into the newer state and schedule continuation.
                    $newer_pending = isset($latest_stored['pending_term_renames']) && is_array($latest_stored['pending_term_renames'])
                        ? $latest_stored['pending_term_renames']
                        : array();
                    foreach ($pending_term_renames as $slot => $rename) {
                        if (!isset($newer_pending[$slot])) {
                            $newer_pending[$slot] = $rename;
                        } else {
                            $merged_old = array_values(array_unique(array_merge(
                                (array) ($newer_pending[$slot]['old_names'] ?? array()),
                                (array) ($rename['old_names'] ?? array())
                            )));
                            $newer_pending[$slot]['old_names'] = $merged_old;
                            if (empty($rename['step2_done'])) {
                                $newer_pending[$slot]['step2_done'] = false;
                            }
                        }
                    }
                    $latest_stored['pending_term_renames'] = $newer_pending;
                    $latest_stored['synced_hash'] = '';
                    $summary['remaining'] = max(1, $summary['remaining']);
                }

                return $latest_stored;
            });

            if ($summary['remaining'] > 0 && !wp_next_scheduled(self::SYNC_STEP_HOOK)) {
                wp_schedule_single_event(time() + 15, self::SYNC_STEP_HOOK);
            }

            if ($summary['terms_updated'] > 0 || $summary['decks_updated'] > 0) {
                self::bump_cache_version();
                self::purge_targeted_caches($clean_urls);
                do_action('unified_hs_archetype_translations_synced', $summary);
            }
        } finally {
            self::release_sync_lock($lock_value);
        }

        return $summary;
    }

    /**
     * Renames deck_archetype terms whose English source now maps to a different Russian label.
     *
     * @param array<string,string> $map
     * @return array<int,array{old_name:string,new_name:string,english:string}>
     */
    private static function sync_archetype_terms_from_map(array $map) {
        $terms = get_terms(array('taxonomy' => self::TAXONOMY, 'hide_empty' => false));
        if (is_wp_error($terms) || empty($terms)) {
            return array();
        }

        $by_label = array();
        foreach ($terms as $term) {
            $by_label[self::label_key($term->name)][(int) $term->term_id] = true;
        }

        $renamed = array();
        foreach ($terms as $term) {
            $term_id = (int) $term->term_id;
            $current_name = html_entity_decode($term->name, ENT_QUOTES, 'UTF-8');
            $english = self::english_names_of($term_id);
            if (empty($english)) {
                continue;
            }
            if (self::count_variants($english) > 1) {
                continue;
            }

            $targets = array();
            $matched_english = '';
            foreach ($english as $en_name) {
                $candidate = self::lookup_in_map($en_name, $map);
                if ($candidate !== '') {
                    $targets[self::label_key($candidate)] = $candidate;
                    if ($matched_english === '') {
                        $matched_english = $en_name;
                    }
                }
            }
            if (count($targets) !== 1) {
                continue;
            }

            $russian = (string) reset($targets);
            if ($russian === '' || $russian === $current_name) {
                continue;
            }

            $target_key = self::label_key($russian);
            $existing_holders = $by_label[$target_key] ?? array();
            unset($existing_holders[$term_id]);
            if (!empty($existing_holders)) {
                continue;
            }

            if (self::looks_english($current_name)) {
                self::add_term_meta_once($term_id, self::NAME_EN_META, $current_name);
            }
            $updated = wp_update_term($term_id, self::TAXONOMY, array(
                'name' => wp_slash($russian),
                'slug' => $term->slug,
            ));
            if (is_wp_error($updated)) {
                continue;
            }

            $old_key = self::label_key($current_name);
            unset($by_label[$old_key][$term_id]);
            $by_label[$target_key][$term_id] = true;

            if (class_exists('Unified_HS_Archetype_Detector')) {
                self::add_term_meta_once($term_id, self::KEY_META, Unified_HS_Archetype_Detector::normalize_title($russian));
            }

            $renamed[$term_id] = array(
                'old_name' => $current_name,
                'new_name' => $russian,
                'english' => $matched_english !== '' ? $matched_english : $english[0],
            );
        }

        return $renamed;
    }

    /**
     * Updates published decks inside a renamed archetype term when their title literally
     * equaled one of the term's previous names and they do not belong to a different English source.
     *
     * @param string[]        $old_names
     * @param array<int,bool> $updated_post_ids
     * @return array{updated:int,remaining:int}
     */
    private static function sync_decks_for_renamed_term($term_id, array $old_names, $new_name, $english, $budget, array &$updated_post_ids) {
        $object_ids = get_objects_in_term($term_id, self::TAXONOMY);
        if (is_wp_error($object_ids) || empty($object_ids)) {
            return array('updated' => 0, 'remaining' => 0);
        }

        $object_ids = array_values(array_filter(array_map('absint', $object_ids)));
        if (function_exists('_prime_post_caches') && !empty($object_ids)) {
            _prime_post_caches($object_ids, false, true);
        }

        $old_label_keys = array();
        foreach ($old_names as $old_name) {
            $k = self::label_key($old_name);
            if ($k !== '') {
                $old_label_keys[$k] = true;
            }
        }
        $updated = 0;
        $remaining = 0;

        foreach ($object_ids as $post_id) {
            if (isset($updated_post_ids[$post_id])) {
                continue;
            }
            $post = get_post($post_id);
            if (!$post || $post->post_type !== 'hs_deck' || $post->post_status !== 'publish') {
                continue;
            }
            $current_title = html_entity_decode((string) $post->post_title, ENT_QUOTES, 'UTF-8');
            if ($current_title === $new_name || !isset($old_label_keys[self::label_key($current_title)])) {
                continue;
            }
            // Leave decks with an explicit _hs_english_title_source to the source-driven pass.
            $existing_source = trim((string) get_post_meta($post_id, self::SOURCE_META, true));
            if ($existing_source !== '') {
                continue;
            }

            if ($updated >= $budget) {
                $remaining = 1;
                break;
            }

            if (self::apply_deck_title_update($post_id, $new_name, $english)) {
                $updated_post_ids[$post_id] = true;
                $updated++;
            }
        }

        return array('updated' => $updated, 'remaining' => $remaining);
    }

    /**
     * Updates published hs_deck posts whose _hs_english_title_source or English title
     * now maps to a new Russian translation, without touching custom editorial titles.
     *
     * @param array<string,string|string[]> $previous_map
     * @param array<string,string>          $new_map
     * @param array<string,array>           $term_renames
     * @param array<int,bool>               $updated_post_ids
     * @return array{updated:int,remaining:int}
     */
    private static function sync_decks_from_map(array $previous_map, array $new_map, array $term_renames, $budget, array &$updated_post_ids) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID,
                        MAX(p.post_title) AS post_title,
                        MAX(pm_src.meta_value) AS source_title,
                        MAX(pm_auto.meta_value) AS auto_title
                 FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm_src
                        ON pm_src.post_id = p.ID AND pm_src.meta_key = %s
                 LEFT JOIN {$wpdb->postmeta} pm_auto
                        ON pm_auto.post_id = p.ID AND pm_auto.meta_key = %s
                 WHERE p.post_type = 'hs_deck'
                   AND p.post_status = 'publish'
                   AND (
                       (pm_src.meta_value IS NOT NULL AND pm_src.meta_value <> '')
                       OR (p.post_title REGEXP '[A-Za-z]' AND p.post_title NOT REGEXP '[А-Яа-яЁё]')
                   )
                 GROUP BY p.ID
                 ORDER BY p.ID DESC",
                self::SOURCE_META,
                self::AUTO_TITLE_META
            )
        );
        if (!is_array($rows) || empty($rows)) {
            return array('updated' => 0, 'remaining' => 0);
        }

        // First narrow down to rows whose dictionary target differs from current title,
        // and prime term caches in one query for any legacy rows lacking _hs_english_title_auto.
        $candidates = array();
        $legacy_ids = array();
        foreach ($rows as $row) {
            $post_id = absint($row->ID);
            if (!$post_id || isset($updated_post_ids[$post_id])) {
                continue;
            }
            $current_title = html_entity_decode((string) $row->post_title, ENT_QUOTES, 'UTF-8');
            $source = trim(html_entity_decode((string) ($row->source_title ?? ''), ENT_QUOTES, 'UTF-8'));
            if ($source === '' && self::looks_english($current_title)) {
                $source = $current_title;
            }
            if ($source === '') {
                continue;
            }
            $target = self::lookup_in_map($source, $new_map);
            if ($target === '' || $target === $current_title || !self::has_cyrillic($target)) {
                continue;
            }
            $auto_title = html_entity_decode((string) ($row->auto_title ?? ''), ENT_QUOTES, 'UTF-8');
            $candidates[] = array(
                'post_id' => $post_id,
                'current_title' => $current_title,
                'source' => $source,
                'auto_title' => $auto_title,
                'target' => $target,
            );
            if ($auto_title === '' && !self::looks_english($current_title)) {
                $legacy_ids[] = $post_id;
            }
        }

        if (!empty($legacy_ids) && function_exists('update_object_term_cache')) {
            update_object_term_cache($legacy_ids, 'hs_deck');
        }

        $updated = 0;
        $remaining = 0;

        foreach ($candidates as $candidate) {
            if (!self::can_auto_update_deck_title(
                $candidate['post_id'],
                $candidate['current_title'],
                $candidate['source'],
                $candidate['auto_title'],
                $previous_map,
                $term_renames
            )) {
                continue;
            }

            if ($updated >= $budget) {
                $remaining = 1;
                break;
            }

            if (self::apply_deck_title_update($candidate['post_id'], $candidate['target'], $candidate['source'])) {
                $updated_post_ids[$candidate['post_id']] = true;
                $updated++;
            }
        }

        return array('updated' => $updated, 'remaining' => $remaining);
    }

    /**
     * Strict guard preventing automatic re-translation from overwriting manually edited titles:
     * 1. If _hs_english_title_auto is recorded, only update when the title still equals it.
     * 2. If the title is still English, only update when it still matches the recorded English source.
     * 3. For legacy Russian decks without _hs_english_title_auto, only update when the title
     *    matches a prior dictionary translation for $source or an assigned archetype term's
     *    current/previous name.
     *
     * @param array<string,string|string[]> $previous_map
     * @param array<string,array>           $term_renames
     */
    private static function can_auto_update_deck_title($post_id, $current_title, $source, $auto_title, array $previous_map, array $term_renames) {
        if ($auto_title !== '') {
            return $current_title === $auto_title;
        }
        if (self::looks_english($current_title)) {
            return self::key($current_title) === self::key($source);
        }

        foreach (self::previous_labels_for($source, $previous_map) as $previous_label) {
            if ($current_title === $previous_label) {
                return true;
            }
        }

        $terms = get_the_terms($post_id, self::TAXONOMY);
        if (is_array($terms)) {
            $current_key = self::label_key($current_title);
            foreach ($terms as $term) {
                if (self::label_key($term->name) === $current_key) {
                    return true;
                }
                $slot = 't' . (int) $term->term_id;
                if (isset($term_renames[$slot]['old_names']) && is_array($term_renames[$slot]['old_names'])) {
                    foreach ($term_renames[$slot]['old_names'] as $old_name) {
                        if (self::label_key((string) $old_name) === $current_key) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * Returns prior dictionary Russian labels recorded for $source across key variants.
     *
     * @param array<string,string|string[]> $previous_map
     * @return string[]
     */
    private static function previous_labels_for($source, array $previous_map) {
        if (empty($previous_map)) {
            return array();
        }
        $labels = array();
        foreach (self::key_variants(self::key((string) $source)) as $variant) {
            if (!isset($previous_map[$variant])) {
                continue;
            }
            $value = $previous_map[$variant];
            if (is_array($value)) {
                foreach ($value as $item) {
                    $labels[] = (string) $item;
                }
            } else {
                $labels[] = (string) $value;
            }
        }

        return array_values(array_unique(array_filter($labels)));
    }

    private static function apply_deck_title_update($post_id, $russian, $source = '') {
        $result = wp_update_post(wp_slash(array(
            'ID' => $post_id,
            'post_title' => $russian,
        )), true);
        if (is_wp_error($result)) {
            return false;
        }
        if ($source !== '' && (string) get_post_meta($post_id, self::SOURCE_META, true) === '') {
            update_post_meta($post_id, self::SOURCE_META, $source);
        }
        update_post_meta($post_id, self::AUTO_TITLE_META, $russian);
        update_post_meta($post_id, self::STATUS_META, 'resolved');
        update_post_meta($post_id, self::TRANSLATED_META, current_time('mysql'));
        return true;
    }

    private static function purge_targeted_caches(array $urls = array()) {
        $urls[] = home_url('/hearthstone-top-decks/');
        $urls[] = home_url('/vs-radar/');
        $expanded = array();
        foreach (array_unique(array_filter($urls)) as $url) {
            $expanded[] = $url;
            $expanded[] = trailingslashit($url);
        }
        if (function_exists('rocket_clean_files') && !empty($expanded)) {
            rocket_clean_files(array_values(array_unique($expanded)));
        }
    }

    /** Drops the per-request dictionary copy; tests need it after writing the option. */
    public static function flush_runtime_cache() {
        self::$map = null;
    }

    /**
     * Translates English names: the cached dictionary first, then the batch endpoint.
     * Only complete translations are returned: exact dictionary rows, or automatic
     * labels without leftover Latin words (Death Knight rune codes are not words).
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

        // Death Knight rune codes (UUB, BBU, FFF) stay Latin in Russian names too.
        $words = preg_replace('/(?<![A-Za-z])[BFU]{2,3}(?![A-Za-z])/', '', $russian);

        return $match === 'auto' && !preg_match('/[A-Za-z]/', (string) $words);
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

        $title = html_entity_decode((string) $post->post_title, ENT_QUOTES, 'UTF-8');
        foreach (self::$pending_sources as $index => $pending) {
            if (html_entity_decode($pending['title'], ENT_QUOTES, 'UTF-8') !== $title) {
                continue;
            }
            unset(self::$pending_sources[$index]);
            update_post_meta($post_id, self::SOURCE_META, html_entity_decode($pending['source'], ENT_QUOTES, 'UTF-8'));
            update_post_meta($post_id, self::AUTO_TITLE_META, $title);
            update_post_meta($post_id, self::STATUS_META, 'resolved');
            update_post_meta($post_id, self::TRANSLATED_META, current_time('mysql'));
            return;
        }
    }

    /**
     * Preserves the English archetype name on a Russian deck_archetype term created for
     * an auto-translated deck so future dictionary edits rename that term automatically.
     */
    public static function record_english_name_on_deck_term($post_id, $post = null, $update = false) {
        if ($update || !$post || $post->post_type !== 'hs_deck') {
            return;
        }
        $source = trim((string) get_post_meta($post_id, self::SOURCE_META, true));
        if ($source === '' || !self::looks_english($source)) {
            return;
        }
        $terms = get_the_terms($post_id, self::TAXONOMY);
        if (!is_array($terms) || count($terms) !== 1) {
            return;
        }
        $term = reset($terms);
        if (!$term instanceof WP_Term) {
            return;
        }
        $existing_en = self::english_names_of((int) $term->term_id);
        if (!empty($existing_en)) {
            // Only add spelling variants of the same archetype; never mix distinct archetypes.
            if (self::count_variants(array_merge($existing_en, array($source))) > 1) {
                return;
            }
        } else {
            // Only attach when the term name actually corresponds to this deck's translated title.
            $expected = self::lookup($source);
            if ($expected === '' || self::label_key($term->name) !== self::label_key($expected)) {
                return;
            }
        }
        self::add_term_meta_once($term->term_id, self::NAME_EN_META, $source);
        if (class_exists('Unified_HS_Archetype_Detector')) {
            self::add_term_meta_once($term->term_id, self::KEY_META, Unified_HS_Archetype_Detector::normalize_title($source));
        }
    }

    // --- Archetype terms -------------------------------------------------------

    /**
     * Groups English archetype terms with the existing terms of their Russian name.
     * A group is a conflict when its English names are different archetypes that the
     * dictionary happens to label alike (not just spellings of one archetype); such
     * groups are only reported, never merged automatically.
     *
     * @param array<string,string> $map English term name => Russian name.
     * @return array<string,array{name:string,term_ids:int[],english:string[],conflict:bool}>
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
                    'english' => array(),
                );
            }
            $groups[$group_key]['term_ids'][] = (int) $term->term_id;
            $groups[$group_key]['english'][] = $name;
        }

        foreach ($groups as $group_key => $group) {
            $term_ids = array_values(array_unique($group['term_ids']));
            $english = array();
            foreach ($term_ids as $term_id) {
                $english = array_merge($english, self::english_names_of($term_id));
            }
            $groups[$group_key]['term_ids'] = $term_ids;
            $groups[$group_key]['english'] = array_values(array_unique($english));
            $groups[$group_key]['conflict'] = self::count_variants($english) > 1;
        }

        return $groups;
    }

    /**
     * Leaves exactly one term named $russian. The busiest term survives (its URL is the
     * most established) and takes the Russian name; decks, English keys and names, and
     * the meta of the other terms move to it, and their slugs redirect to it. Each
     * merged term is fully recorded (redirect, keys) before it is deleted.
     *
     * @param int[]  $term_ids       Terms of one archetype.
     * @param string $russian        Russian name.
     * @param bool   $dry_run        Only report the plan.
     * @param bool   $allow_distinct Merge English names that are different archetypes (explicit approval only).
     * @return array Summary: canonical term, renamed flag, merged terms and moved decks.
     */
    public static function apply_term_group(array $term_ids, $russian, $dry_run = false, $allow_distinct = false) {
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

        $english = array();
        foreach ($terms as $term) {
            $english = array_merge($english, self::english_names_of($term->term_id));
        }
        if (self::count_variants($english) > 1 && !$allow_distinct) {
            return array('error' => 'different archetypes share the Russian name; merge needs approval');
        }

        $russian_key = self::label_key($russian);
        usort($terms, static function ($a, $b) use ($russian_key) {
            if ((int) $a->count !== (int) $b->count) {
                return (int) $b->count - (int) $a->count;
            }
            $a_named = self::label_key($a->name) === $russian_key ? 1 : 0;
            $b_named = self::label_key($b->name) === $russian_key ? 1 : 0;
            if ($a_named !== $b_named) {
                return $b_named - $a_named;
            }
            return (int) $a->term_id - (int) $b->term_id;
        });

        $canonical = array_shift($terms);
        $canonical_name = html_entity_decode($canonical->name, ENT_QUOTES, 'UTF-8');
        $summary = array(
            'canonical' => (int) $canonical->term_id,
            'slug' => $canonical->slug,
            'from' => $canonical_name,
            'name' => $russian,
            'renamed' => $canonical_name !== $russian,
            'merged' => array(),
            'moved' => 0,
        );
        foreach ($terms as $term) {
            $summary['merged'][] = array('term_id' => (int) $term->term_id, 'slug' => $term->slug, 'name' => $term->name, 'count' => (int) $term->count);
        }
        if ($dry_run) {
            return $summary;
        }

        if ($summary['renamed']) {
            if (self::looks_english($canonical_name)) {
                self::add_term_meta_once($canonical->term_id, self::NAME_EN_META, $canonical_name);
            }
            $updated = wp_update_term($canonical->term_id, self::TAXONOMY, array('name' => wp_slash($russian), 'slug' => $canonical->slug));
            if (is_wp_error($updated)) {
                return array('error' => $updated->get_error_message()) + $summary;
            }
        }
        if (class_exists('Unified_HS_Archetype_Detector')) {
            self::add_term_meta_once($canonical->term_id, self::KEY_META, Unified_HS_Archetype_Detector::normalize_title($russian));
        }

        $canonical_description = trim((string) $canonical->description);
        foreach ($terms as $term) {
            $object_ids = get_objects_in_term($term->term_id, self::TAXONOMY);
            foreach (is_wp_error($object_ids) ? array() : $object_ids as $object_id) {
                wp_set_object_terms((int) $object_id, array((int) $canonical->term_id), self::TAXONOMY, true);
                wp_remove_object_terms((int) $object_id, array((int) $term->term_id), self::TAXONOMY);
                $summary['moved']++;
            }

            $name = html_entity_decode($term->name, ENT_QUOTES, 'UTF-8');
            if (self::looks_english($name)) {
                self::add_term_meta_once($canonical->term_id, self::NAME_EN_META, $name);
            }
            foreach (get_term_meta($term->term_id) as $meta_key => $values) {
                if ($meta_key === self::KEY_META || $meta_key === self::NAME_EN_META) {
                    foreach ((array) $values as $value) {
                        self::add_term_meta_once($canonical->term_id, $meta_key, maybe_unserialize($value));
                    }
                } elseif (!metadata_exists('term', $canonical->term_id, $meta_key)) {
                    foreach ((array) $values as $value) {
                        add_term_meta($canonical->term_id, $meta_key, maybe_unserialize($value));
                    }
                }
            }
            if ($canonical_description === '' && trim((string) $term->description) !== '') {
                $canonical_description = trim((string) $term->description);
                wp_update_term($canonical->term_id, self::TAXONOMY, array('description' => wp_slash($canonical_description)));
            }

            self::record_redirect($term, (int) $canonical->term_id, $canonical->slug);
            wp_delete_term($term->term_id, self::TAXONOMY);
        }

        clean_term_cache(array((int) $canonical->term_id), self::TAXONOMY);
        self::bump_cache_version();

        return $summary;
    }

    /**
     * Cron path: gives a deck's English archetype terms their Russian names. Rename
     * only: when another term already has that name the term is left for the
     * reviewed migration, nothing is merged or deleted here.
     *
     * @param array<string,string> $translations English name => Russian name.
     * @return int Renamed terms.
     */
    public static function translate_deck_terms($post_id, array $translations) {
        if (self::migration_running()) {
            return 0;
        }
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
            if ($russian === '' || self::label_taken($russian, (int) $term->term_id)) {
                continue;
            }
            self::add_term_meta_once($term->term_id, self::NAME_EN_META, $name);
            $updated = wp_update_term($term->term_id, self::TAXONOMY, array('name' => wp_slash($russian), 'slug' => $term->slug));
            if (is_wp_error($updated)) {
                continue;
            }
            if (class_exists('Unified_HS_Archetype_Detector')) {
                self::add_term_meta_once($term->term_id, self::KEY_META, Unified_HS_Archetype_Detector::normalize_title($russian));
            }
            $changed++;
        }
        if ($changed) {
            self::bump_cache_version();
        }

        return $changed;
    }

    /** Marks the reviewed migration as running (the cron then leaves terms alone). */
    public static function set_migration_lock($running) {
        if ($running) {
            update_option(self::LOCK_OPTION, time() + 2 * HOUR_IN_SECONDS, false);
        } else {
            delete_option(self::LOCK_OPTION);
        }
    }

    private static function migration_running() {
        return (int) get_option(self::LOCK_OPTION, 0) > time();
    }

    private static function label_taken($russian, $except_term_id) {
        $key = self::label_key($russian);
        $terms = get_terms(array('taxonomy' => self::TAXONOMY, 'hide_empty' => false));
        foreach (is_wp_error($terms) ? array() : $terms as $term) {
            if ((int) $term->term_id !== $except_term_id && self::label_key($term->name) === $key) {
                return true;
            }
        }
        return false;
    }

    /** Saves the redirect of a removed slug right away and re-points chains to it. */
    private static function record_redirect(WP_Term $term, $target_id, $target_slug) {
        $redirects = get_option(self::REDIRECTS_OPTION, array());
        $redirects = is_array($redirects) ? $redirects : array();
        foreach ($redirects as $slug => $target) {
            if ((int) $target === (int) $term->term_id) {
                $redirects[$slug] = $target_id;
            }
        }
        $redirects[$term->slug] = $target_id;
        unset($redirects[$target_slug]);
        update_option(self::REDIRECTS_OPTION, $redirects, false);
    }

    private static function add_term_meta_once($term_id, $meta_key, $value) {
        if ($value === '' || $value === null) {
            return;
        }
        $existing = get_term_meta((int) $term_id, $meta_key, false);
        if (!in_array($value, is_array($existing) ? $existing : array(), true)) {
            add_term_meta((int) $term_id, $meta_key, $value);
        }
    }

    private static function bump_cache_version() {
        update_option('hs_decks_cache_version', (int) get_option('hs_decks_cache_version', 1) + 1, false);
    }

    /**
     * English names a term stands for: its current name when still English and the
     * originals kept after a rename (a term renamed by the cron must not hide that
     * it is a different archetype from its Russian namesakes).
     *
     * @return string[]
     */
    private static function english_names_of($term_id) {
        $names = array();
        $term = get_term((int) $term_id, self::TAXONOMY);
        if ($term instanceof WP_Term) {
            $name = html_entity_decode($term->name, ENT_QUOTES, 'UTF-8');
            if (self::looks_english($name)) {
                $names[] = $name;
            }
        }
        $kept = get_term_meta((int) $term_id, self::NAME_EN_META, false);
        foreach (is_array($kept) ? $kept : array() as $value) {
            $value = html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
            if (self::looks_english($value)) {
                $names[] = $value;
            }
        }

        return array_values(array_unique($names));
    }

    private static function count_variants(array $english_names) {
        return count(array_unique(array_map(array(__CLASS__, 'variant_key'), $english_names)));
    }

    /**
     * Key under which spellings of one archetype coincide: case, apostrophes,
     * DH/DK, XL = Renathal, HL = Reno = Highlander, Harold = Herald, Hand Buff,
     * rune letters (UUB, BBU…), "-lock" = Warlock and word order.
     */
    public static function variant_key($name) {
        $key = str_replace("'", '', self::key($name));
        $key = ' ' . trim((string) preg_replace('/[^a-z0-9]+/', ' ', $key)) . ' ';
        $key = str_replace(array(' demon hunter ', ' death knight ', ' hand buff '), array(' dh ', ' dk ', ' handbuff '), $key);
        $aliases = array('renathal' => 'xl', 'reno' => 'hl', 'highlander' => 'hl', 'higlander' => 'hl', 'harold' => 'herald', 'std' => '');
        $tokens = array();
        foreach (preg_split('/\s+/', trim($key)) as $token) {
            if ($token === '' || preg_match('/^[bfu]{2,3}$/', $token)) {
                continue;
            }
            if ($token !== 'warlock' && strlen($token) > 4 && substr($token, -4) === 'lock') {
                $tokens[] = substr($token, 0, -4);
                $tokens[] = 'warlock';
                continue;
            }
            $token = $aliases[$token] ?? $token;
            if ($token !== '') {
                $tokens[] = $token;
            }
        }
        $tokens = array_values(array_unique($tokens));
        sort($tokens);

        return implode(' ', $tokens);
    }

    /** English names kept on a term (original names, then detector keys) for local archetype lookups. */
    public static function english_names_for_term($term_id) {
        $names = get_term_meta((int) $term_id, self::NAME_EN_META, false);
        $names = array_merge(is_array($names) ? array_map('strval', $names) : array(), self::term_keys($term_id));

        return array_values(array_unique(array_filter($names, array(__CLASS__, 'looks_english'))));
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
        $long = preg_replace(array('/\bdh\b/u', '/\bdk\b/u'), array('demon hunter', 'death knight'), $key);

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
