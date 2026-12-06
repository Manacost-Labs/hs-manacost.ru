<?php
/**
 * Integration assertions for Russian archetype names: the shared dictionary,
 * new deck titles, term rename/merge with redirects, the hourly monitor and the
 * deck added time. The translation service is stubbed.
 */

require_once WP_PLUGIN_DIR . '/wp-manacost-decks_old/unified-hs-plugins.php';

$at_manager = new HS_Decks_Manager();
if (!post_type_exists('hs_deck')) {
    $at_manager->register_post_type();
    $at_manager->register_taxonomies();
}

$at_dictionary = array(
    'Mill Rogue' => 'Милл Разбойник',
    'raza dh' => 'Раза Охотник на демонов',
    'Token Demon Hunter' => 'Токен Охотник на демонов',
    'Egg Priest' => 'Кхелос Жрец',
    'Fatigue Warlock' => 'Фатиг Чернокнижник',
    'Insanity Warlock' => 'Фатиг Чернокнижник',
);
for ($at_i = 0; $at_i < 60; $at_i++) {
    $at_dictionary['Filler Archetype ' . $at_i] = 'Заполнитель ' . $at_i;
}
$at_batch = array(
    'Blaze Warrior' => array('Пылающий Воин', 'auto'),
    'Hooktusk Rogue' => array('Hooktusk Разбойник', 'auto'),
    'Burn Rogue' => array('Агро Разбойник', 'auto'),
);
$at_http = array('dictionary' => 0, 'batch' => 0, 'mode' => 'ok');
$at_stub = function ($preempt, $args, $url) use (&$at_dictionary, &$at_batch, &$at_http) {
    $reply = static function ($code, $body, $headers = array()) {
        return array(
            'headers' => $headers,
            'body' => $body,
            'response' => array('code' => $code, 'message' => ''),
            'cookies' => array(),
            'filename' => null,
        );
    };
    if ($url === Unified_HS_Archetype_Translations::DICTIONARY_URL) {
        $at_http['dictionary']++;
        if ($at_http['mode'] === 'fail') {
            return new WP_Error('http_request_failed', 'stubbed outage');
        }
        if ($at_http['mode'] === 'tiny') {
            return $reply(200, wp_json_encode(array('layered_map' => array('mill rogue' => 'Не то'))));
        }
        if (!empty($args['headers']['If-None-Match']) && $args['headers']['If-None-Match'] === '"r7"') {
            return $reply(304, '', array('etag' => '"r7"'));
        }
        $map = array();
        foreach ($at_dictionary as $english => $russian) {
            $map[strtolower($english)] = $russian;
        }
        return $reply(200, wp_json_encode(array('revision' => 7, 'layered_map' => $map)), array('etag' => '"r7"'));
    }
    if ($url === Unified_HS_Archetype_Translations::BATCH_URL) {
        $at_http['batch']++;
        $payload = json_decode((string) $args['body'], true);
        $items = array();
        foreach ((array) $payload['names'] as $name) {
            $hit = $at_batch[$name] ?? array($name, 'none');
            $items[] = array('source' => $name, 'translated' => $hit[0], 'match' => $hit[1]);
        }
        return $reply(200, wp_json_encode(array('success' => true, 'items' => $items)));
    }
    return $preempt;
};
add_filter('pre_http_request', $at_stub, 10, 3);

$at_initial_terms = get_terms(array('taxonomy' => 'deck_archetype', 'hide_empty' => false, 'fields' => 'ids'));
$at_cleanup_posts = array();
$at_new_deck = static function ($title, $archetype_slug = '') use (&$at_cleanup_posts) {
    $id = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => $title), true);
    hs_integration_assert(!is_wp_error($id), 'deck fixture was not created: ' . $title);
    if ($archetype_slug !== '') {
        wp_set_object_terms($id, $archetype_slug, 'deck_archetype');
    }
    $at_cleanup_posts[] = $id;
    return $id;
};
$at_term = static function ($name, $slug) {
    $existing = get_term_by('slug', $slug, 'deck_archetype');
    if ($existing) {
        wp_delete_term($existing->term_id, 'deck_archetype');
    }
    $term = wp_insert_term($name, 'deck_archetype', array('slug' => $slug));
    hs_integration_assert(!is_wp_error($term), 'term fixture was not created: ' . $name);
    update_term_meta($term['term_id'], '_hs_archetype_key', Unified_HS_Archetype_Detector::normalize_title($name));
    return (int) $term['term_id'];
};

// --- Dictionary ---------------------------------------------------------------
delete_option(Unified_HS_Archetype_Translations::OPTION);
delete_option(Unified_HS_Archetype_Translations::REDIRECTS_OPTION);
Unified_HS_Archetype_Translations::flush_runtime_cache();
hs_integration_assert(Unified_HS_Archetype_Translations::lookup('Mill Rogue') === '', 'lookup must be empty without a dictionary');

$at_http['mode'] = 'tiny';
hs_integration_assert(Unified_HS_Archetype_Translations::refresh_dictionary() === false, 'a truncated dictionary must be rejected');
$at_http['mode'] = 'ok';
hs_integration_assert(Unified_HS_Archetype_Translations::refresh_dictionary() === true, 'dictionary refresh failed');
hs_integration_assert(Unified_HS_Archetype_Translations::lookup('mill  ROGUE') === 'Милл Разбойник', 'dictionary lookup must ignore case and spacing');
hs_integration_assert(Unified_HS_Archetype_Translations::lookup('Raza Demon Hunter') === 'Раза Охотник на демонов', 'Demon Hunter must match the DH dictionary key');
hs_integration_assert(Unified_HS_Archetype_Translations::lookup('Unknown Rogue') === '', 'unknown names must not be guessed');

$at_calls = $at_http['dictionary'];
hs_integration_assert(Unified_HS_Archetype_Translations::refresh_dictionary() === true, 'unchanged dictionary (304) must keep the copy');
$at_http['mode'] = 'fail';
hs_integration_assert(Unified_HS_Archetype_Translations::refresh_dictionary() === true, 'an outage must keep the previous dictionary');
$at_http['mode'] = 'tiny';
Unified_HS_Archetype_Translations::refresh_dictionary();
$at_http['mode'] = 'ok';
Unified_HS_Archetype_Translations::flush_runtime_cache();
hs_integration_assert(Unified_HS_Archetype_Translations::lookup('Mill Rogue') === 'Милл Разбойник', 'failed or truncated refreshes must keep the previous dictionary');
hs_integration_assert($at_http['dictionary'] === $at_calls + 3, 'each refresh must make exactly one request');

$at_translated = Unified_HS_Archetype_Translations::translate_names(array('Mill Rogue', 'Blaze Warrior', 'Hooktusk Rogue', 'Уже русский'));
hs_integration_assert(
    $at_translated === array('Mill Rogue' => 'Милл Разбойник', 'Blaze Warrior' => 'Пылающий Воин'),
    'translate_names must use the dictionary, then accept only complete automatic labels'
);

// --- Spelling variants -------------------------------------------------------------
$at_same = static function ($a, $b) {
    return Unified_HS_Archetype_Translations::variant_key($a) === Unified_HS_Archetype_Translations::variant_key($b);
};
hs_integration_assert($at_same('UUB Egg Death Knight', 'BUU Egg DK'), 'rune letters and DK spelling must be one archetype');
hs_integration_assert($at_same('Zoolock', 'Zoo Warlock') && $at_same("Zee C'Thun Shaman", 'C’Thun Zee Shaman'), 'fused -lock and word order must be one archetype');
hs_integration_assert($at_same('Renathal Reno Druid', 'XL HL Druid') && $at_same('Harold Warlock', 'Herald Warlock'), 'XL/HL/Herald spellings must be one archetype');
hs_integration_assert(!$at_same('Fatigue Warlock', 'Insanity Warlock') && !$at_same('Seed Warlock', 'Renathal Seed Warlock'), 'different archetypes must stay apart');

// --- New decks ----------------------------------------------------------------------
$at_mill_term = $at_term('Mill Rogue', 'at-mill-rogue');
$at_mill_old = $at_new_deck('Старый милл', 'at-mill-rogue');
$at_mill = $at_new_deck('Mill Rogue');
$at_mill_post = get_post($at_mill);
hs_integration_assert($at_mill_post->post_title === 'Милл Разбойник', 'new deck title must be translated before the insert');
hs_integration_assert(strpos($at_mill_post->post_name, 'mill-rogue') === 0, 'new deck slug must stay Latin');
hs_integration_assert(get_post_meta($at_mill, '_hs_english_title_source', true) === 'Mill Rogue', 'English original must be kept');
hs_integration_assert(get_post_meta($at_mill, '_hs_english_title_status', true) === 'resolved', 'translated deck must not wait in the monitor');
hs_integration_assert(
    wp_get_object_terms($at_mill, 'deck_archetype', array('fields' => 'ids')) === array($at_mill_term),
    'a translated new deck must join the archetype of its English name, not create a Russian twin'
);

$at_egg = $at_new_deck('Egg Priest');
hs_integration_assert(wp_get_object_terms($at_egg, 'deck_archetype', array('fields' => 'names')) === array('Кхелос Жрец'), 'without an English archetype the detector must use the Russian title');

wp_update_post(array('ID' => $at_mill, 'post_title' => 'Mill Rogue'));
hs_integration_assert(get_post_field('post_title', $at_mill) === 'Mill Rogue', 'editing an existing deck must not translate its title');

wp_clear_scheduled_hook(Unified_HS_English_Title_Monitor::CRON_HOOK . '_soon');
$at_blaze = $at_new_deck('Blaze Warrior');
hs_integration_assert(get_post_field('post_title', $at_blaze) === 'Blaze Warrior', 'a title missing from the dictionary must stay as sent');
hs_integration_assert(get_post_meta($at_blaze, '_hs_english_title_status', true) === 'open', 'an untranslated deck must wait in the monitor');
hs_integration_assert((bool) wp_next_scheduled(Unified_HS_English_Title_Monitor::CRON_HOOK . '_soon'), 'an untranslated new deck must schedule a quick check');
$at_hook = $at_new_deck('Hooktusk Rogue');
$at_agro_term = $at_term('Агро Разбойник', 'at-agro-razbojnik');
$at_burn = $at_new_deck('Burn Rogue');
$at_burn_term = wp_get_object_terms($at_burn, 'deck_archetype');
$at_draft = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => 'draft', 'post_title' => 'Blaze Warrior'), true);
$at_cleanup_posts[] = $at_draft;

// --- Monitor: titles through the batch endpoint, archetypes rename-only ---------------
$at_blaze_slug = get_post_field('post_name', $at_blaze);
$at_blaze_term = wp_get_object_terms($at_blaze, 'deck_archetype');
hs_integration_assert(count($at_blaze_term) === 1 && $at_blaze_term[0]->name === 'Blaze Warrior', 'detector must create the English archetype');

Unified_HS_Archetype_Translations::set_migration_lock(true);
hs_integration_assert(Unified_HS_Archetype_Translations::translate_deck_terms($at_blaze, array('Blaze Warrior' => 'Пылающий Воин')) === 0, 'the cron must leave archetypes alone while the migration runs');
Unified_HS_Archetype_Translations::set_migration_lock(false);

Unified_HS_English_Title_Monitor::run_hourly_check();
clean_post_cache($at_blaze);
hs_integration_assert(get_post_field('post_title', $at_blaze) === 'Пылающий Воин', 'monitor must translate the title via the batch endpoint');
hs_integration_assert(get_post_field('post_name', $at_blaze) === $at_blaze_slug, 'monitor must keep the slug');
hs_integration_assert(get_post_meta($at_blaze, '_hs_english_title_status', true) === 'resolved', 'translated deck must be resolved');
$at_term_after = get_term($at_blaze_term[0]->term_id, 'deck_archetype');
hs_integration_assert($at_term_after && $at_term_after->name === 'Пылающий Воин' && $at_term_after->slug === $at_blaze_term[0]->slug, 'monitor must rename the English archetype and keep its slug');
hs_integration_assert(in_array('Blaze Warrior', get_term_meta($at_blaze_term[0]->term_id, '_hs_archetype_name_en', false), true), 'renamed archetype must keep its English name');
hs_integration_assert(get_post_field('post_title', $at_hook) === 'Hooktusk Rogue', 'partial automatic labels must not be applied');
hs_integration_assert(get_post_meta($at_hook, '_hs_english_title_status', true) === 'open', 'untranslated deck must stay in the monitor');
hs_integration_assert(get_post_field('post_title', $at_burn) === 'Агро Разбойник', 'monitor must translate a title whose archetype name is taken');
$at_burn_after = get_term($at_burn_term[0]->term_id, 'deck_archetype');
hs_integration_assert(
    $at_burn_after && $at_burn_after->name === 'Burn Rogue' && get_term($at_agro_term, 'deck_archetype') instanceof WP_Term,
    'the cron must not rename into a taken name and must never merge or delete archetypes'
);
hs_integration_assert(get_post_field('post_title', $at_draft) === 'Blaze Warrior', 'the automatic run must not touch drafts');

// --- Term groups: merge spellings, keep the busiest URL, redirects --------------------
$at_raza_dh = $at_term('Raza DH', 'at-raza-dh');
$at_raza_long = $at_term('Raza Demon Hunter', 'at-raza-demon-hunter');
$at_raza_ru = $at_term('Раза Охотник на демонов', 'at-raza-ohotnik');
$at_raza_decks = array($at_new_deck('Раза 1', 'at-raza-dh'), $at_new_deck('Раза 2', 'at-raza-dh'), $at_new_deck('Раза 3', 'at-raza-demon-hunter'), $at_new_deck('Раза 4', 'at-raza-ohotnik'));
update_post_meta($at_raza_decks[0], '_hs_english_title_source', 'Raza DH');
update_term_meta($at_raza_ru, '_hs_archetype_image_id', 777);
$at_fatigue = $at_term('Fatigue Warlock', 'at-fatigue-warlock');
$at_insanity = $at_term('Insanity Warlock', 'at-insanity-warlock');
$at_fatigue_deck = $at_new_deck('Фатиг 1', 'at-fatigue-warlock');
$at_new_deck('Фатиг 2', 'at-insanity-warlock');
// The cron renames one of them first (its Russian name is still free)...
hs_integration_assert(
    Unified_HS_Archetype_Translations::translate_deck_terms($at_fatigue_deck, array('Fatigue Warlock' => 'Фатиг Чернокнижник')) === 1
        && get_term($at_fatigue, 'deck_archetype')->name === 'Фатиг Чернокнижник',
    'the cron must rename an English archetype whose Russian name is free'
);

$at_groups = Unified_HS_Archetype_Translations::plan_term_groups(array(
    'Raza DH' => 'Раза Охотник на демонов',
    'Raza Demon Hunter' => 'Раза Охотник на демонов',
    'Fatigue Warlock' => 'Фатиг Чернокнижник',
    'Insanity Warlock' => 'Фатиг Чернокнижник',
));
$at_raza_group = $at_groups[Unified_HS_Archetype_Translations::label_key('Раза Охотник на демонов')] ?? null;
hs_integration_assert($at_raza_group && !$at_raza_group['conflict'] && count(array_intersect($at_raza_group['term_ids'], array($at_raza_dh, $at_raza_long, $at_raza_ru))) === 3, 'spellings of one archetype must form one mergeable group with the Russian term');
$at_fatigue_group = $at_groups[Unified_HS_Archetype_Translations::label_key('Фатиг Чернокнижник')] ?? null;
// ...and the migration must still see two different archetypes behind one Russian name.
hs_integration_assert(
    $at_fatigue_group && $at_fatigue_group['conflict'] && in_array($at_fatigue, $at_fatigue_group['term_ids'], true) && in_array('Fatigue Warlock', $at_fatigue_group['english'], true),
    'different archetypes with one Russian name must be reported as a conflict, also after a cron rename'
);
$at_refused = Unified_HS_Archetype_Translations::apply_term_group($at_fatigue_group['term_ids'], $at_fatigue_group['name']);
hs_integration_assert(!empty($at_refused['error']) && get_term($at_fatigue, 'deck_archetype') && get_term($at_insanity, 'deck_archetype'), 'a conflict group must not be merged without approval');

$at_dry = Unified_HS_Archetype_Translations::apply_term_group($at_raza_group['term_ids'], $at_raza_group['name'], true);
hs_integration_assert($at_dry['canonical'] === $at_raza_dh && get_term($at_raza_ru, 'deck_archetype') instanceof WP_Term, 'dry run must pick the busiest term and change nothing');

$at_result = Unified_HS_Archetype_Translations::apply_term_group($at_raza_group['term_ids'], $at_raza_group['name']);
$at_canonical = get_term($at_raza_dh, 'deck_archetype');
hs_integration_assert(empty($at_result['error']) && $at_result['moved'] === 2, 'merge failed');
hs_integration_assert($at_canonical->name === 'Раза Охотник на демонов' && $at_canonical->slug === 'at-raza-dh' && (int) $at_canonical->count === 4, 'the busiest term must take the Russian name, keep its slug and count every deck');
hs_integration_assert(get_term($at_raza_long, 'deck_archetype') === null && get_term($at_raza_ru, 'deck_archetype') === null, 'merged terms must be deleted');
foreach ($at_raza_decks as $at_deck) {
    hs_integration_assert(wp_get_object_terms($at_deck, 'deck_archetype', array('fields' => 'ids')) === array($at_raza_dh), 'every deck must end up in the surviving archetype');
}
$at_keys = get_term_meta($at_raza_dh, '_hs_archetype_key', false);
hs_integration_assert(in_array('raza dh', $at_keys, true) && in_array('raza demon hunter', $at_keys, true) && in_array('раза охотник на демонов', $at_keys, true), 'keys of every spelling must move to the surviving archetype');
$at_names_en = get_term_meta($at_raza_dh, '_hs_archetype_name_en', false);
hs_integration_assert(in_array('Raza DH', $at_names_en, true) && in_array('Raza Demon Hunter', $at_names_en, true), 'English names must stay on the surviving archetype');
hs_integration_assert((int) get_term_meta($at_raza_dh, '_hs_archetype_image_id', true) === 777, 'term meta of merged archetypes must move over');
hs_integration_assert(
    Unified_HS_Archetype_Translations::redirect_target('at-raza-ohotnik', array('hs_mode' => 'standart', 'evil"' => 'x')) === add_query_arg('hs_mode', 'standart', get_term_link($at_raza_dh, 'deck_archetype')),
    'removed archetype slug must redirect to the surviving archetype with a clean query string'
);
hs_integration_assert(Unified_HS_Archetype_Translations::redirect_target('at-raza-demon-hunter') === get_term_link($at_raza_dh, 'deck_archetype'), 'every removed slug must redirect');
$at_resolve = new ReflectionMethod($at_manager, 'resolve_filter_term_slug');
hs_integration_assert($at_resolve->invoke($at_manager, 'deck_archetype', 'at-raza-ohotnik') === 'at-raza-dh', 'feed filter links with a removed archetype slug must keep working');

// A later merge re-points older redirects (no chains, no loops).
$at_raza_big = $at_term('Раза Охотник на демонов', 'at-raza-big');
foreach (range(1, 5) as $at_i) {
    $at_new_deck('Раза big ' . $at_i, 'at-raza-big');
}
$at_result = Unified_HS_Archetype_Translations::apply_term_group(array($at_raza_dh, $at_raza_big), 'Раза Охотник на демонов');
$at_redirects = get_option(Unified_HS_Archetype_Translations::REDIRECTS_OPTION);
hs_integration_assert(
    $at_result['canonical'] === $at_raza_big && $at_redirects['at-raza-dh'] === $at_raza_big && $at_redirects['at-raza-ohotnik'] === $at_raza_big && !isset($at_redirects['at-raza-big']),
    'a second merge must re-point every redirect to the new survivor'
);

// The detector keeps sending new English decks to the surviving archetype.
$at_late = $at_new_deck('Raza DH');
hs_integration_assert(get_post_field('post_title', $at_late) === 'Раза Охотник на демонов', 'late deck title must be translated');
hs_integration_assert(wp_get_object_terms($at_late, 'deck_archetype', array('fields' => 'ids')) === array($at_raza_big), 'a new English deck must land in the merged archetype');

// HearthPulse lookups keep the English names.
$at_names = new ReflectionMethod($at_manager, 'get_archetype_lookup_names');
$at_lookup = $at_names->invoke($at_manager, $at_raza_decks[0], 'Раза 1', array(get_term($at_raza_big, 'deck_archetype')));
hs_integration_assert(
    $at_lookup[0] === 'Раза Охотник на демонов' && in_array('Raza DH', $at_lookup, true) && in_array('Raza Demon Hunter', $at_lookup, true),
    'HearthPulse lookup must try the Russian name first, then the English names'
);

// --- Deck added time ------------------------------------------------------------------
wp_update_post(array('ID' => $at_mill, 'post_title' => 'Милл Разбойник', 'post_date' => '2026-03-07 09:05:00', 'post_date_gmt' => get_gmt_from_date('2026-03-07 09:05:00')));
update_post_meta($at_mill, '_deck_code', 'AAECAaIHBoaoB4eoB4ioB4jZB4XrB5n3Bwz3nwTO/ga+hwfBlwfXlwftrAe0wQeN2gfP4AeAgwi4iwinkggAAA==');
$at_render = new ReflectionMethod($at_manager, 'render_deck_card');
$at_html = $at_render->invoke($at_manager, $at_mill);
$at_iso = wp_date('c', get_post_time('U', true, $at_mill));
hs_integration_assert(
    strpos($at_html, '<span class="deck-date"><time datetime="' . esc_attr($at_iso) . '" title="Добавлена в ленту 7 марта 2026 в 09:05">07.03.2026, 09:05</time></span>') !== false,
    'feed card must show the date and time the deck was added'
);
hs_integration_assert(
    (bool) preg_match('#<div class="deck-list-stat deck-list-stat--date"><dt>Добавлена</dt><dd><time datetime="[^"]+" title="[^"]+">07\.03(\.2026)?, 09:05</time></dd></div>#u', $at_html),
    'list row must show when the deck was added'
);

// --- Cleanup ------------------------------------------------------------------------------
remove_filter('pre_http_request', $at_stub, 10);
foreach ($at_cleanup_posts as $at_post_id) {
    wp_delete_post($at_post_id, true);
}
foreach (get_terms(array('taxonomy' => 'deck_archetype', 'hide_empty' => false, 'exclude' => $at_initial_terms)) as $at_leftover) {
    wp_delete_term($at_leftover->term_id, 'deck_archetype');
}
delete_option(Unified_HS_Archetype_Translations::OPTION);
delete_option(Unified_HS_Archetype_Translations::REDIRECTS_OPTION);
wp_clear_scheduled_hook(Unified_HS_English_Title_Monitor::CRON_HOOK . '_soon');
Unified_HS_Archetype_Translations::flush_runtime_cache();
