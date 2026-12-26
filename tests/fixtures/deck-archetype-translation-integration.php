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
    'Renathal Reno UUB Plague Death Knight' => array('Ренатал Рено Рыцарь смерти на чуме (UUB)', 'auto'),
    'Cannon Warrior' => array('Cannon Воин', 'auto'),
);
$at_http = array('dictionary' => 0, 'batch' => 0, 'mode' => 'ok', 'revision' => 7, 'etag' => '"r7"', 'table_map' => array());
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
        if (!empty($args['headers']['If-None-Match']) && $args['headers']['If-None-Match'] === $at_http['etag']) {
            return $reply(304, '', array('etag' => $at_http['etag']));
        }
        $map = array();
        foreach ($at_dictionary as $english => $russian) {
            $map[strtolower($english)] = $russian;
        }
        $payload = array('revision' => $at_http['revision'], 'layered_map' => $map);
        if (!empty($at_http['table_map'])) {
            $table_map = array();
            foreach ($at_http['table_map'] as $english => $russian) {
                $table_map[strtolower($english)] = $russian;
            }
            $payload['table_map'] = $table_map;
        }
        return $reply(200, wp_json_encode($payload), array('etag' => $at_http['etag']));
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

$at_translated = Unified_HS_Archetype_Translations::translate_names(array('Mill Rogue', 'Blaze Warrior', 'Hooktusk Rogue', 'Renathal Reno UUB Plague Death Knight', 'Cannon Warrior', 'Уже русский'));
hs_integration_assert(
    $at_translated === array('Mill Rogue' => 'Милл Разбойник', 'Blaze Warrior' => 'Пылающий Воин', 'Renathal Reno UUB Plague Death Knight' => 'Ренатал Рено Рыцарь смерти на чуме (UUB)'),
    'translate_names must use the dictionary, then accept only complete automatic labels (rune codes allowed, Latin words not)'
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

// --- Dynamic re-translation when archetype.manacost.app translations change ----------
// 1. Cron schedule upgrades from hourly to every 2 minutes.
wp_clear_scheduled_hook(Unified_HS_Archetype_Translations::CRON_HOOK);
wp_schedule_event(time() + 60, 'hourly', Unified_HS_Archetype_Translations::CRON_HOOK);
Unified_HS_Archetype_Translations::ensure_schedule();
hs_integration_assert(
    wp_get_schedule(Unified_HS_Archetype_Translations::CRON_HOOK) === Unified_HS_Archetype_Translations::CRON_SCHEDULE,
    'dictionary refresh cron must upgrade from hourly to 2-minute interval'
);

// 2. Setup decks & terms before editing translations in the dictionary:
//    - Auto-translated deck + auto-created Russian term (Egg Priest => Кхелос Жрец)
//    - Editorial hand-edited decks (with and without marker words, plus manual English rename,
//      plus manually translated open deck) that must NEVER be overwritten
//    - Legacy deck without _hs_english_title_source whose title equals its term's old name
//    - Legacy deck without _hs_english_title_auto whose title matches previous dictionary label
//    - Untranslated English term with no open English-title decks
$at_egg_term_before = wp_get_object_terms($at_egg, 'deck_archetype');
hs_integration_assert(
    count($at_egg_term_before) === 1 && in_array('Egg Priest', get_term_meta($at_egg_term_before[0]->term_id, '_hs_archetype_name_en', false), true),
    'auto-created Russian archetype term must record the deck English source name'
);
$at_egg_slug_before = get_post_field('post_name', $at_egg);

$at_editorial = $at_new_deck('Egg Priest');
wp_update_post(array('ID' => $at_editorial, 'post_title' => 'Кхелос Жрец — Топ-1 Легенды от игрока'));

// Manually edited plain Russian title without marker words (legacy style: no _hs_english_title_auto).
$at_editorial_plain = $at_new_deck('Egg Priest');
delete_post_meta($at_editorial_plain, Unified_HS_Archetype_Translations::AUTO_TITLE_META);
wp_update_post(array('ID' => $at_editorial_plain, 'post_title' => 'Бюджетный Жрец без легендарок'));

// Editor manually translated an open English deck in wp-admin (no _hs_english_title_auto).
$at_manual_open = $at_new_deck('Hooktusk Rogue');
wp_update_post(array('ID' => $at_manual_open, 'post_title' => 'Пиратский Разбойник с Крюкозубом'));

// Editor manually renamed an auto-translated deck to a custom English title.
$at_manual_en = $at_new_deck('Egg Priest');
wp_update_post(array('ID' => $at_manual_en, 'post_title' => 'Wild Control Priest'));

// Legacy auto-translated deck without _hs_english_title_auto whose title matches prior dictionary.
$at_legacy_auto = $at_new_deck('Egg Priest');
delete_post_meta($at_legacy_auto, Unified_HS_Archetype_Translations::AUTO_TITLE_META);

$at_thief_term = $at_term('Жрец на воровстве', 'at-thief-priest');
update_term_meta($at_thief_term, '_hs_archetype_name_en', 'Thief Priest');
$at_thief_legacy_deck = $at_new_deck('Жрец на воровстве', 'at-thief-priest');
$at_thief_custom_deck = $at_new_deck('Жрец на воровстве от Про-игрока', 'at-thief-priest');

$at_summoner_term = $at_term('Summoner Mage', 'at-summoner-mage');
$at_cache_ver_before = (int) get_option('hs_decks_cache_version', 1);

// 3. Edit existing translations AND add a new one + test table_map precedence over layered_map.
$at_dictionary['Egg Priest'] = 'Яйцо Жрец';
$at_dictionary['Hooktusk Rogue'] = 'Крюкозуб Разбойник';
$at_dictionary['Thief Priest'] = 'Старый вор Жрец';
$at_dictionary['Summoner Mage'] = 'Манашторм Маг';
$at_dictionary["C'Thun DH"] = "К'Тун Охотник на демонов";
$at_http['table_map'] = array(
    'Thief Priest' => 'Азалина Жрец',
    'Holy Paladin' => 'Паладин Света',
);
$at_http['revision'] = 8;
$at_http['etag'] = '"r8"';

hs_integration_assert(Unified_HS_Archetype_Translations::refresh_dictionary() === true, 'updated dictionary refresh failed');
hs_integration_assert(Unified_HS_Archetype_Translations::lookup('Thief Priest') === 'Азалина Жрец', 'table_map must override layered_map fallback');

foreach (array($at_egg, $at_editorial, $at_editorial_plain, $at_manual_open, $at_manual_en, $at_legacy_auto, $at_thief_legacy_deck, $at_thief_custom_deck) as $at_pid) {
    clean_post_cache($at_pid);
}

hs_integration_assert(get_post_field('post_title', $at_egg) === 'Яйцо Жрец', 'editing a translation must update previously translated deck titles');
hs_integration_assert(get_post_field('post_name', $at_egg) === $at_egg_slug_before, 're-translating a deck must preserve its Latin slug');
hs_integration_assert(get_post_field('post_title', $at_legacy_auto) === 'Яйцо Жрец', 'legacy auto-translated deck matching prior dictionary label must update');
hs_integration_assert(
    get_term($at_egg_term_before[0]->term_id, 'deck_archetype')->name === 'Яйцо Жрец',
    'editing a translation must rename the auto-created Russian archetype term'
);
hs_integration_assert(
    get_post_field('post_title', $at_editorial) === 'Кхелос Жрец — Топ-1 Легенды от игрока',
    'automatic re-translation must never overwrite a custom editorial deck title'
);
hs_integration_assert(
    get_post_field('post_title', $at_editorial_plain) === 'Бюджетный Жрец без легендарок',
    'automatic re-translation must never overwrite a plain hand-edited Russian title lacking marker words'
);
hs_integration_assert(
    get_post_field('post_title', $at_manual_open) === 'Пиратский Разбойник с Крюкозубом',
    'automatic re-translation must never overwrite a manually translated open English deck'
);
hs_integration_assert(
    get_post_field('post_title', $at_manual_en) === 'Wild Control Priest',
    'automatic re-translation must never overwrite a manually edited English title'
);
// Running the hourly monitor afterward must also respect the manually edited English title.
Unified_HS_English_Title_Monitor::run_hourly_check();
clean_post_cache($at_manual_en);
hs_integration_assert(
    get_post_field('post_title', $at_manual_en) === 'Wild Control Priest',
    'English title monitor must not overwrite a manually renamed English title on an auto-translated deck'
);
hs_integration_assert(
    get_term($at_thief_term, 'deck_archetype')->name === 'Азалина Жрец' && get_term($at_thief_term, 'deck_archetype')->slug === 'at-thief-priest',
    'editing a translation must rename an existing Russian archetype term and preserve its slug'
);
hs_integration_assert(
    get_post_field('post_title', $at_thief_legacy_deck) === 'Азалина Жрец' && get_post_meta($at_thief_legacy_deck, '_hs_english_title_source', true) === 'Thief Priest',
    'legacy decks matching a renamed archetype term name must update automatically and record their English source'
);
hs_integration_assert(
    get_post_field('post_title', $at_thief_custom_deck) === 'Жрец на воровстве от Про-игрока',
    'custom-titled decks in a renamed archetype term must keep their editorial titles'
);
hs_integration_assert(
    get_term($at_summoner_term, 'deck_archetype')->name === 'Манашторм Маг',
    'adding a new translation must rename an existing English archetype term even without open English-title decks'
);
hs_integration_assert(
    (int) get_option('hs_decks_cache_version', 1) > $at_cache_ver_before,
    'propagating updated translations must bump hs_decks_cache_version'
);

// 4. Multi-batch sync continuation preserves pending_previous_map for legacy decks in batch #2.
$at_batch_deck_1 = $at_new_deck('Egg Priest');
$at_batch_deck_2 = $at_new_deck('Egg Priest');
delete_post_meta($at_batch_deck_1, Unified_HS_Archetype_Translations::AUTO_TITLE_META);
delete_post_meta($at_batch_deck_2, Unified_HS_Archetype_Translations::AUTO_TITLE_META);
$at_opt_before_batch = get_option(Unified_HS_Archetype_Translations::OPTION);
$at_opt_before_batch['map']['egg priest'] = 'Новое Яйцо Жрец';
$at_opt_before_batch['map_hash'] = md5(wp_json_encode($at_opt_before_batch['map']));
$at_opt_before_batch['synced_hash'] = '';
$at_opt_before_batch['pending_previous_map'] = array('egg priest' => array('Яйцо Жрец'));
update_option(Unified_HS_Archetype_Translations::OPTION, $at_opt_before_batch, false);
Unified_HS_Archetype_Translations::flush_runtime_cache();

$at_step1 = Unified_HS_Archetype_Translations::sync_translations_to_site($at_opt_before_batch['pending_previous_map'], $at_opt_before_batch['map'], 1);
hs_integration_assert($at_step1['decks_updated'] === 1 && $at_step1['remaining'] > 0, 'bounded batch must stop at deck_limit and report remaining work');
hs_integration_assert((bool) wp_next_scheduled(Unified_HS_Archetype_Translations::SYNC_STEP_HOOK), 'bounded batch with remaining work must schedule continuation hook');
Unified_HS_Archetype_Translations::run_sync_step();
Unified_HS_Archetype_Translations::run_sync_step();
clean_post_cache($at_batch_deck_1);
clean_post_cache($at_batch_deck_2);
hs_integration_assert(
    get_post_field('post_title', $at_batch_deck_1) === 'Новое Яйцо Жрец'
        && get_post_field('post_title', $at_batch_deck_2) === 'Новое Яйцо Жрец',
    'continuation run_sync_step must preserve pending_previous_map and update legacy decks in later batches'
);

// 4b. Out-of-process concurrent dictionary revision written directly to DB mid-sync
//     (leaving in-process WP_Object_Cache stale) must NOT be rolled back or falsely marked synced.
$at_race_opt = get_option(Unified_HS_Archetype_Translations::OPTION);
$at_race_h1_map = $at_race_opt['map'];
$at_race_h2_map = $at_race_h1_map;
$at_race_h2_map['egg priest'] = 'Конкурентное Яйцо Жрец';
$at_race_h2_opt = $at_race_opt;
$at_race_h2_opt['map'] = $at_race_h2_map;
$at_race_h2_opt['map_hash'] = md5(wp_json_encode($at_race_h2_map));
$at_race_h2_opt['revision'] = 88;
$at_race_h2_opt['synced_hash'] = '';
$at_race_h2_opt['pending_previous_map'] = array('egg priest' => array('Новое Яйцо Жрец'));
$at_race_injected = false;
$at_race_hook = static function ($post_id) use (&$at_race_injected, $at_race_h2_opt) {
    global $wpdb;
    if ($at_race_injected) {
        return;
    }
    $at_race_injected = true;
    // Simulate another PHP worker writing revision 88 directly to MariaDB without clearing this worker's L1 cache.
    $wpdb->update(
        $wpdb->options,
        array('option_value' => maybe_serialize($at_race_h2_opt)),
        array('option_name' => Unified_HS_Archetype_Translations::OPTION)
    );
};
$at_race_deck = $at_new_deck('Egg Priest');
$at_race_h1_map['egg priest'] = 'Промежуточное Яйцо Жрец';
add_action('save_post_hs_deck', $at_race_hook, 1);
Unified_HS_Archetype_Translations::sync_translations_to_site(array('egg priest' => array('Новое Яйцо Жрец')), $at_race_h1_map, 10);
remove_action('save_post_hs_deck', $at_race_hook, 1);
wp_cache_delete(Unified_HS_Archetype_Translations::OPTION, 'options');
$at_race_after = get_option(Unified_HS_Archetype_Translations::OPTION);
hs_integration_assert(
    $at_race_injected
        && (int) ($at_race_after['revision'] ?? 0) === 88
        && ($at_race_after['map']['egg priest'] ?? '') === 'Конкурентное Яйцо Жрец'
        && ($at_race_after['synced_hash'] ?? '') === '',
    'sync finishing H1 must never clobber a concurrent H2 revision written out-of-process or falsely mark H2 synced'
);
// Restore option back to revision 8 state before graphs assertions.
update_option(Unified_HS_Archetype_Translations::OPTION, $at_race_opt, false);
Unified_HS_Archetype_Translations::flush_runtime_cache();

// 4c. Atomic sync lock must reject overlapping workers and never delete another owner's lock.
$at_acquire = new ReflectionMethod('Unified_HS_Archetype_Translations', 'acquire_sync_lock');
$at_acquire->setAccessible(true);
$at_release = new ReflectionMethod('Unified_HS_Archetype_Translations', 'release_sync_lock');
$at_release->setAccessible(true);
$at_lock_a = $at_acquire->invoke(null);
hs_integration_assert($at_lock_a !== '', 'first worker must acquire sync lock');
hs_integration_assert($at_acquire->invoke(null) === '', 'second overlapping worker must not acquire held sync lock');
$at_release->invoke(null, '0:wrong-owner-token');
hs_integration_assert($at_acquire->invoke(null) === '', 'releasing with wrong owner token must not clear active lock');
$at_release->invoke(null, $at_lock_a);
$at_lock_b = $at_acquire->invoke(null);
hs_integration_assert($at_lock_b !== '', 'worker must acquire sync lock after owner releases it');
$at_release->invoke(null, $at_lock_b);

// 5. Interactive graphs plugin (hs-parses-graphs-wp): plugin MUST exist in integration site,
//    ETag 304 revalidation, stale-while-error fallback, canonical origin sanitization,
//    table_map precedence, apostrophe/DH/DK normalization, and invalidation on dictionary update.
$at_graphs_plugin = WP_PLUGIN_DIR . '/hs-parses-graphs-wp/hs-parses-graphs-wp.php';
hs_integration_assert(file_exists($at_graphs_plugin), 'hs-parses-graphs-wp must be present in the integration site');
require_once $at_graphs_plugin;
hs_parses_graphs_invalidate_archetype_cache(true);

// Canonical origin rejects arbitrary ports, paths, schemes, and raw IPs.
hs_integration_assert(
    hs_parses_graphs_canonical_translation_base('http://135.125.171.168:9000/evil?x=1') === 'https://api.kolodahearthstone.com'
        && hs_parses_graphs_canonical_translation_base('http://api.kolodahearthstone.com:8080/foo/bar') === 'https://api.kolodahearthstone.com'
        && hs_parses_graphs_canonical_translation_base('http://api.decks.hs-manacost.ru/weird') === 'https://api.decks.hs-manacost.ru',
    'graphs endpoint must canonicalize translation base strictly to allowed HTTPS origins'
);

// The radar dataset has one source, whatever address the visitor sends.
$at_dataset_urls = array();
$at_dataset_stub = static function ($preempt, $args, $url) use (&$at_dataset_urls) {
    $at_dataset_urls[] = $url;
    return array(
        'headers' => array(),
        'body' => '{"rows":[]}',
        'response' => array('code' => 200, 'message' => ''),
        'cookies' => array(),
        'filename' => null,
    );
};
add_filter('pre_http_request', $at_dataset_stub, 20, 3);
$at_dataset_key = 'hs_parses_dataset_' . md5('https://api.kolodahearthstone.com|vicious_syndicate_radars');
foreach (array('', 'https://api.kolodahearthstone.com:8443/any/path?', 'http://api.kolodahearthstone.com:8080#', 'https://u:p@api.kolodahearthstone.com/x?') as $at_dataset_base) {
    delete_transient($at_dataset_key);
    $at_dataset_request = new WP_REST_Request('GET', '/hs-parses-graphs/v1/datasets/vicious_syndicate_radars');
    $at_dataset_request->set_param('source', 'vicious_syndicate_radars');
    $at_dataset_request->set_param('base', $at_dataset_base);
    hs_integration_assert(!is_wp_error(hs_parses_graphs_rest_dataset($at_dataset_request)), 'radar dataset endpoint failed');
}
remove_filter('pre_http_request', $at_dataset_stub, 20);
delete_transient($at_dataset_key);
hs_integration_assert(
    $at_dataset_urls === array_fill(0, 4, 'https://api.kolodahearthstone.com/datasets/vicious_syndicate_radars'),
    'radar dataset must be fetched from its own address only: ' . implode(' ', $at_dataset_urls)
);

$at_graph_res = hs_parses_graphs_rest_archetype_translations(new WP_REST_Request('GET', '/hs-parses-graphs/v1/archetype-translations'));
hs_integration_assert(!is_wp_error($at_graph_res), 'graphs archetype translations endpoint failed');
$at_graph_data = $at_graph_res instanceof WP_REST_Response ? $at_graph_res->get_data() : $at_graph_res;
hs_integration_assert(($at_graph_data['revision'] ?? 0) === 8, 'graphs endpoint must expose dictionary revision');
$at_graph_names = hs_parses_graphs_archetype_names();
hs_integration_assert(
    hs_parses_graphs_translate_archetype('Thief Priest', $at_graph_names) === 'Азалина Жрец',
    'graphs plugin must prefer table_map over layered_map'
);
hs_integration_assert(
    hs_parses_graphs_translate_archetype('Holy Paladin', $at_graph_names) === 'Паладин Света',
    'graphs plugin live dictionary must override hardcoded ARCHETYPE_FALLBACK'
);
hs_integration_assert(
    hs_parses_graphs_translate_archetype('C’Thun Demon Hunter', $at_graph_names) === "К'Тун Охотник на демонов",
    'graphs plugin must normalize curly apostrophes and Demon Hunter <-> DH variants'
);

// Force soft-TTL expiry and verify 304 ETag revalidation + stale-while-error + truncated rejection.
$at_graph_key = hs_parses_graphs_archetype_cache_key(hs_parses_graphs_get_default_archetypes_api_url());
$at_graph_cache = get_transient($at_graph_key);
$at_graph_cache['checked_at'] = time() - 120;
set_transient($at_graph_key, $at_graph_cache, HOUR_IN_SECONDS);
$at_calls_before_304 = $at_http['dictionary'];
$at_graph_304 = hs_parses_graphs_rest_archetype_translations(new WP_REST_Request('GET', '/hs-parses-graphs/v1/archetype-translations'));
hs_integration_assert(!is_wp_error($at_graph_304) && $at_http['dictionary'] === $at_calls_before_304 + 1, 'graphs endpoint must revalidate via ETag after soft TTL');

$at_graph_cache = get_transient($at_graph_key);
$at_graph_cache['checked_at'] = time() - 120;
set_transient($at_graph_key, $at_graph_cache, HOUR_IN_SECONDS);
$at_http['mode'] = 'tiny';
$at_graph_tiny = hs_parses_graphs_rest_archetype_translations(new WP_REST_Request('GET', '/hs-parses-graphs/v1/archetype-translations'));
hs_integration_assert(
    !is_wp_error($at_graph_tiny) && count($at_graph_tiny->get_data()['items']) >= 50,
    'graphs endpoint must reject truncated responses and keep cached dictionary'
);

$at_graph_cache = get_transient($at_graph_key);
$at_graph_cache['checked_at'] = time() - 120;
$at_graph_cache['retry_at'] = 0;
set_transient($at_graph_key, $at_graph_cache, HOUR_IN_SECONDS);
$at_http['mode'] = 'fail';
$at_graph_stale = hs_parses_graphs_rest_archetype_translations(new WP_REST_Request('GET', '/hs-parses-graphs/v1/archetype-translations'));
hs_integration_assert(
    !is_wp_error($at_graph_stale) && ($at_graph_stale->get_data()['revision'] ?? 0) === 8,
    'graphs endpoint must serve stale cached payload during upstream outages'
);
$at_http['mode'] = 'ok';

// Deckview creates the post through core REST, then sends a separate statistics update.
// A repeated edit or the second request must not replace a title chosen by an editor.
Unified_HS_Capabilities::add_caps_to_administrator();
wp_get_current_user()->get_role_caps();
if (!isset(rest_get_server()->get_routes()['/wp/v2/hs_deck'])) {
    get_post_type_object('hs_deck')->get_rest_controller()->register_routes();
}
if (!isset(rest_get_server()->get_routes()['/manacost/v1/decks'])) {
    Unified_HS_REST_Controller::register_routes();
}
$at_request = static function ($path, $payload) {
    $request = new WP_REST_Request('POST', $path);
    $request->set_header('Content-Type', 'application/json');
    $request->set_body(wp_json_encode($payload));
    return rest_do_request($request);
};
// Rogue, 2 singles and 14 pairs. Different ordering and a hero skin describe the same cards.
$at_code = static function ($singles, $hero = "\xa2\x07", $format = 2, $first_pair = 3) {
    return base64_encode("\0\1" . chr($format) . "\1" . $hero . "\2" . $singles . "\x0e"
        . chr($first_pair) . implode('', array_map('chr', range(4, 16))) . "\0\0");
};
$at_sample = $at_code("\1\2");
$at_renamed = $at_code("\2\1", "\x83\xba\2"); // DBF 40195, another Rogue.
$at_source_url = 'https://hsreplay.net/decks/example/';
$at_catalog = array(
    array('archetype' => 'Mill Rogue', 'format' => 'standard', 'decks' => array(array('deck_code' => $at_sample))),
);
$at_catalog_error = false;
$at_catalog_requests = array();
$at_get_catalog = static function ($pre, $args, $url) use (&$at_catalog, &$at_catalog_error, &$at_catalog_requests, $at_code) {
    if (wp_parse_url($url, PHP_URL_PATH) !== '/v1/hsguru/archetypes') {
        return $pre;
    }
    parse_str(wp_parse_url($url, PHP_URL_QUERY), $query);
    $at_catalog_requests[] = $url;
    $rows = $query['format'] === 'standard' ? $at_catalog : array(
        array('archetype' => 'Burn Rogue', 'format' => 'wild', 'decks' => array(array('deck_code' => $at_code("\1\2", "\xa2\x07", 1)))),
    );
    return array(
        'headers' => array('content-type' => 'application/json'),
        'response' => array('code' => 200, 'message' => 'OK'),
        'body' => wp_json_encode(array(
            'meta' => array('count' => count($rows), 'stale' => $at_catalog_error, 'source_id' => 'hsguru_meta_matrix'),
            'data' => $rows,
        )),
    );
};
add_filter('pre_http_request', $at_get_catalog, 10, 3);
$at_resolve = static function ($code) use ($at_source_url) {
    return Unified_HS_HSReplay_Titles::resolve('Исходное', $at_source_url, $code);
};
hs_integration_assert($at_resolve($at_sample) === 'Исходное' && !$at_catalog_requests, 'cold import must not fetch the catalog');
do_action(Unified_HS_Archetype_Translations::CRON_HOOK);
$at_clear_catalog_cache = static function () use (&$at_catalog_requests) {
    foreach (array_unique($at_catalog_requests) as $url) {
        delete_transient('hs_koloda_' . hash('sha256', $url));
    }
};
$at_clear_catalog_cache();
Unified_HS_HSReplay_Titles::refresh();
hs_integration_assert(count($at_catalog_requests) === 2, 'catalog refresh ignored the hourly cooldown');
$at_payload = array(
    'title' => 'Разбойник на монетках',
    'status' => 'publish',
    'meta' => array('_deck_source_url' => $at_source_url, '_deck_code' => $at_renamed),
);
$at_created = $at_request('/wp/v2/hs_deck', $at_payload);
hs_integration_assert($at_created->get_status() === 201, 'the Deckview REST payload was rejected: ' . $at_created->get_status());
$at_id = $at_created->get_data()['id'];
$at_cleanup_posts[] = $at_id;
hs_integration_assert(get_post_field('post_title', $at_id) === 'Милл Разбойник', 'HSReplay title was not determined from decoded cards before insert');
hs_integration_assert(
    get_post_meta($at_id, '_hs_english_title_source', true) === 'Mill Rogue'
        && get_post_meta($at_id, '_hs_english_title_auto', true) === 'Милл Разбойник'
        && has_term('Милл Разбойник', 'deck_archetype', $at_id),
    'HSReplay import did not preserve the source, automatic label and archetype'
);
$at_payload['title'] = 'Правка редактора';
hs_integration_assert($at_request('/wp/v2/hs_deck/' . $at_id, $at_payload)->get_status() === 200, 'REST edit failed');
$at_meta = array('source_url' => $at_source_url, 'deck_code' => $at_renamed, 'wins' => 12, 'losses' => 5, 'hide_from_feed' => '0');
$at_updated = $at_request('/manacost/v1/deck-meta/' . $at_id, $at_meta);
hs_integration_assert(
    $at_updated->get_status() === 200 && get_post_field('post_title', $at_id) === 'Правка редактора'
        && get_post_meta($at_id, '_deck_code', true) === $at_renamed && get_post_meta($at_id, '_deck_wins', true) === '12',
    'second import step lost the code or overwrote an editorial title'
);
Unified_HS_Ingest_Logs::install();
$at_meta['title'] = 'Исходное';
$at_meta['dedupe_by_deck_code'] = true;
$at_duplicate = $at_request('/manacost/v1/decks', $at_meta);
hs_integration_assert(
    $at_duplicate->get_status() === 200 && $at_duplicate->get_data()['post_id'] === $at_id
        && get_post_field('post_title', $at_id) === 'Правка редактора',
    'deduplication must preserve an editorial title'
);
$at_meta['deck_code'] = $at_code("\1\x11");
$at_single = $at_request('/manacost/v1/decks', $at_meta);
hs_integration_assert($at_single->get_status() === 201, 'one-step import failed');
$at_single_id = $at_single->get_data()['post_id'];
$at_cleanup_posts[] = $at_single_id;
hs_integration_assert(get_post_field('post_title', $at_single_id) === 'Милл Разбойник', 'missed a one-card variant');
foreach (array('https://hsguru.com/decks/1', 'https://hsreplay.net.example.org/decks/1', 'https://hsreplay.net@other.test/decks/1') as $at_url) {
    hs_integration_assert(Unified_HS_HSReplay_Titles::resolve('Исходное', $at_url, $at_sample) === 'Исходное', 'another source was renamed');
}
$at_binary = substr(base64_decode($at_sample), 0, -1);
foreach (array(
    'corrupt code' => '!!!',
    'truncated main list' => base64_encode(substr($at_binary, 0, -1)),
    'truncated sideboard' => base64_encode($at_binary . "\1\1\x11"),
    'different sideboard' => base64_encode($at_binary . "\1\1\x11\1\0\0"),
    'trailing data' => base64_encode($at_binary . "\0\1"),
    'different class' => $at_code("\1\2", "\7"),
    'different format and missing translation' => $at_code("\1\2", "\xa2\x07", 1),
    'four replacements' => $at_code("\x12\x13", "\xa2\x07", 2, 17),
) as $at_case => $at_invalid) {
    hs_integration_assert($at_resolve($at_invalid) === 'Исходное', 'unexpected HSReplay match for ' . $at_case);
}
add_filter('unified_hs_hsreplay_titles_enabled', '__return_false');
hs_integration_assert($at_resolve($at_sample) === 'Исходное', 'HSReplay kill switch ignored');
remove_filter('unified_hs_hsreplay_titles_enabled', '__return_false');
hs_integration_assert(count($at_catalog_requests) === 2, 'title recognition made an HTTP request');

$at_refresh_catalog = static function () use ($at_clear_catalog_cache) {
    $at_clear_catalog_cache();
    delete_transient(Unified_HS_HSReplay_Titles::COOLDOWN);
    Unified_HS_HSReplay_Titles::refresh();
};
$at_catalog[] = array('archetype' => 'Hooktusk Rogue', 'format' => 'standard', 'decks' => array(array('deck_code' => $at_sample)));
$at_catalog_error = true;
$at_refresh_catalog();
hs_integration_assert($at_resolve($at_sample) === 'Mill Rogue', 'stale catalog replaced the good copy');
$at_catalog_error = false;
$at_catalog[0]['deck_count'] = 2;
$at_refresh_catalog();
hs_integration_assert($at_resolve($at_sample) === 'Mill Rogue', 'a partial reference list displaced the last complete catalog');
$at_catalog[0]['deck_count'] = 1;
$at_refresh_catalog();
hs_integration_assert($at_resolve($at_sample) === 'Исходное', 'equal matches must not pick an arbitrary archetype');
$at_catalog[1]['decks'][0]['deck_code'] = 'broken';
$at_refresh_catalog();
hs_integration_assert($at_resolve($at_sample) === 'Исходное', 'invalid reference removed a competing archetype');
$at_catalog[1]['decks'][0]['deck_code'] = $at_code("\x11\x12");
$at_refresh_catalog();
hs_integration_assert($at_resolve($at_code("\1\x13")) === 'Исходное', 'a one-card lead was treated as conclusive');
hs_integration_assert($at_resolve($at_sample) === 'Mill Rogue', 'valid catalog did not recover');
$at_catalog[1]['decks'][0]['deck_code'] = $at_code("\x12\x13", "\xa2\x07", 2, 17);
$at_refresh_catalog();
foreach (array('Hooktusk Rogue', 'Крюкозуб Разбойник') as $at_known) {
    hs_integration_assert(
        Unified_HS_HSReplay_Titles::resolve($at_known, $at_source_url, $at_code("\1\x11")) === $at_known
            && Unified_HS_HSReplay_Titles::resolve($at_known, $at_source_url, $at_sample) === 'Mill Rogue',
        'only an exact match may replace the name of a competing archetype'
    );
}
$at_dh = "\xe6\xb9\3"; // DBF 56550.
$at_catalog[] = array('archetype' => 'Raza DH', 'format' => 'standard', 'decks' => array(array('deck_code' => $at_code("\1\2", $at_dh))));
$at_catalog[] = array('archetype' => "C'Thun DH", 'format' => 'standard', 'decks' => array(array('deck_code' => $at_code("\x12\x13", $at_dh, 2, 17))));
$at_refresh_catalog();
$at_alias = "C'Thun Demon Hunter";
hs_integration_assert(
    $at_resolve($at_code("\1\x11", $at_dh)) === 'Raza DH'
        && Unified_HS_HSReplay_Titles::resolve($at_alias, $at_source_url, $at_code("\1\x11", $at_dh)) === $at_alias,
    'a variant displaced the long form of a recognized DH alias'
);
$at_cached_catalog = get_option(Unified_HS_HSReplay_Titles::OPTION);
$at_cached_catalog['standard']['time'] -= 3 * DAY_IN_SECONDS;
update_option(Unified_HS_HSReplay_Titles::OPTION, $at_cached_catalog, false);
hs_integration_assert($at_resolve($at_sample) === 'Исходное', 'expired catalog was used');
remove_filter('pre_http_request', $at_get_catalog, 10);
$at_clear_catalog_cache();
delete_transient(Unified_HS_HSReplay_Titles::COOLDOWN);
delete_option(Unified_HS_HSReplay_Titles::OPTION);

// Dictionary update action marks graphs cache stale so next request sees revision 9 immediately.
$at_http['table_map']['Holy Paladin'] = 'Светлый Паладин';
$at_http['revision'] = 9;
$at_http['etag'] = '"r9"';
Unified_HS_Archetype_Translations::refresh_dictionary();
$at_graph_names_after = hs_parses_graphs_archetype_names();
hs_integration_assert(
    hs_parses_graphs_translate_archetype('Holy Paladin', $at_graph_names_after) === 'Светлый Паладин',
    'graphs archetype cache must refresh immediately after a dictionary update'
);
hs_parses_graphs_invalidate_archetype_cache(true);

// A reviewed deck code, not the incoming label, identifies the archetype.
require_once __DIR__ . '/repair-deck-titles.php';
// The integration fixture loads the plugin directly, without its activation hook.
Unified_HS_Capabilities::add_caps_to_administrator();
wp_get_current_user()->get_role_caps();
$at_import = $at_new_deck('Разбойник на монетках');
$at_code = 'AAECAaIHBoaoB4eoB4ioB4jZB4XrB5n3Bwz3nwTO/ga+hwfBlwfXlwftrAe0wQeN2gfP4AeAgwi4iwinkggAAA==';
update_post_meta($at_import, '_deck_source_url', 'https://hsreplay.net/decks/example/');
update_post_meta($at_import, '_deck_code', $at_code);
$at_slug = get_post_field('post_name', $at_import);
$at_plan = array(
    'site' => home_url(),
    'at' => '2026-01-01 10:00:00',
    'rows' => array(array(
        'id' => $at_import,
        'host' => 'hsreplay.net',
        'sha256' => hash('sha256', $at_code),
        'before' => array('Разбойник на монетках', null, null, null, null),
        'en' => 'Mill Rogue',
        'ru' => 'Милл Разбойник',
    )),
);
$at_reject = static function (array $plan, string $mode = 'apply') {
    try {
        HS_Deck_Title_Repair::run($plan, $mode);
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException('Unsafe deck title change was accepted');
};
$at_operator = get_current_user_id();
update_post_meta($at_import, '_hide_from_feed', '1');
$at_reject($at_plan);
update_post_meta($at_import, '_hide_from_feed', '0');
wp_set_current_user(0);
$at_reject($at_plan);
wp_set_current_user($at_operator);
hs_integration_assert(HS_Deck_Title_Repair::run($at_plan) === array($at_import), 'dry run missed a fallback title');
hs_integration_assert(get_post_field('post_title', $at_import) === 'Разбойник на монетках', 'dry run wrote a title');
foreach (array('sha256' => str_repeat('0', 64), 'ru' => 'Не из словаря', 'host' => 'example.org') as $at_key => $at_bad) {
    $at_invalid = $at_plan;
    $at_invalid['rows'][0][$at_key] = $at_bad;
    $at_reject($at_invalid);
}
$at_partial = $at_plan;
$at_partial['rows'][] = array_merge($at_plan['rows'][0], array('id' => $at_egg));
$at_reject($at_partial);
clean_post_cache($at_import);
hs_integration_assert(get_post_field('post_title', $at_import) === 'Разбойник на монетках', 'partial batch escaped rollback');
hs_integration_assert(HS_Deck_Title_Repair::run($at_plan, 'apply') === array($at_import), 'title was not repaired');
hs_integration_assert(
    get_post_field('post_title', $at_import) === 'Милл Разбойник'
        && get_post_field('post_name', $at_import) === $at_slug
        && get_post_meta($at_import, '_deck_code', true) === $at_code
        && get_post_meta($at_import, '_hs_english_title_source', true) === 'Mill Rogue'
        && get_post_meta($at_import, '_hs_english_title_auto', true) === 'Милл Разбойник',
    'repair must preserve the deck and bind the translated title to the corrected source'
);
hs_integration_assert(HS_Deck_Title_Repair::run($at_plan, 'apply') === array(), 'repair was not idempotent');
hs_integration_assert(HS_Deck_Title_Repair::run($at_plan, 'rollback') === array($at_import), 'rollback missed the deck');
hs_integration_assert(
    get_post_field('post_title', $at_import) === 'Разбойник на монетках'
        && !metadata_exists('post', $at_import, '_hs_english_title_source'),
    'rollback did not restore the title and absent metadata'
);
HS_Deck_Title_Repair::run($at_plan, 'apply');
wp_update_post(array('ID' => $at_import, 'post_title' => 'Правка редактора'));
$at_reject($at_plan, 'rollback');
$at_reject($at_plan);
hs_integration_assert(get_post_field('post_title', $at_import) === 'Правка редактора', 'editorial edit overwritten');

// Older imports have a translation timestamp but no auto label. Only a
// title that still matches its single archetype can be repaired.
$at_legacy = $at_new_deck('Разбойник на монетках');
update_post_meta($at_legacy, '_hide_from_feed', '0');
update_post_meta($at_legacy, '_deck_source_url', 'https://hsreplay.net/decks/legacy/');
update_post_meta($at_legacy, '_deck_code', $at_code);
update_post_meta($at_legacy, '_hs_english_title_source', 'Coin Rogue');
update_post_meta($at_legacy, '_hs_english_title_status', 'resolved');
update_post_meta($at_legacy, '_hs_english_title_translated_at', '2025-12-01 11:00:00');
$at_plan['rows'][0]['id'] = $at_legacy;
$at_plan['rows'][0]['before'] = array('Разбойник на монетках', 'Coin Rogue', null, 'resolved', '2025-12-01 11:00:00');
hs_integration_assert(HS_Deck_Title_Repair::run($at_plan, 'apply') === array($at_legacy), 'legacy title ignored');
hs_integration_assert(HS_Deck_Title_Repair::run($at_plan, 'rollback') === array($at_legacy), 'legacy rollback failed');
hs_integration_assert(get_post_meta($at_legacy, '_hs_english_title_source', true) === 'Coin Rogue', 'legacy source not restored');
wp_update_post(array('ID' => $at_legacy, 'post_title' => 'Особый вариант Разбойника'));
$at_plan['rows'][0]['before'][0] = 'Особый вариант Разбойника';
$at_reject($at_plan);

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
delete_option(Unified_HS_Archetype_Translations::SYNC_LOCK_OPTION);
wp_clear_scheduled_hook(Unified_HS_Archetype_Translations::SYNC_STEP_HOOK);
wp_clear_scheduled_hook(Unified_HS_English_Title_Monitor::CRON_HOOK . '_soon');
Unified_HS_Archetype_Translations::flush_runtime_cache();
