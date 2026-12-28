<?php
/** Integration assertions for hs-morph on real decks and terms, with a stub in place of the service. */

require_once WP_PLUGIN_DIR . '/wp-manacost-decks_old/unified-hs-plugins.php';

$morph_manager = new HS_Decks_Manager();
if (!post_type_exists('hs_deck')) {
    $morph_manager->register_post_type();
    $morph_manager->register_taxonomies();
}
$morph_previous_manager = $GLOBALS['hs_decks_manager'] ?? null;
$GLOBALS['hs_decks_manager'] = $morph_manager;
// The site has one manager; earlier fixtures left theirs on the hooks.
foreach (array('set_object_terms', 'added_post_meta', 'updated_post_meta', 'deleted_post_meta') as $morph_hook) {
    foreach ($GLOBALS['wp_filter'][$morph_hook]->callbacks[10] ?? array() as $morph_callback) {
        $morph_function = $morph_callback['function'];
        if (is_array($morph_function) && $morph_function[0] instanceof HS_Decks_Manager && $morph_function[0] !== $morph_manager) {
            remove_action($morph_hook, $morph_function, 10);
        }
    }
}
delete_transient(HS_Morph_Client::DOWN);
wp_clear_scheduled_hook(HS_Morph_Decks::RECHECK);
$morph_initial_terms = get_terms(array('taxonomy' => 'deck_archetype', 'hide_empty' => false, 'fields' => 'ids'));
$morph_initial_decks = get_posts(array('post_type' => 'hs_deck', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids'));
foreach ($morph_initial_decks as $morph_id) {
    // Decks of other fixtures must not take part in the pass.
    $GLOBALS['wpdb']->update($GLOBALS['wpdb']->posts, array('post_type' => 'hs_deck_aside'), array('ID' => $morph_id));
    clean_post_cache($morph_id);
}

// A Standard deck of ten different cards; the hero is a warrior.
$morph_code = static function ($first) {
    $bytes = "\x00\x01\x02\x01\x07\x0a";
    for ($card = $first; $card < $first + 10; $card++) {
        $bytes .= chr($card);
    }
    return base64_encode($bytes . "\x00\x00");
};
$morph_answers = array();
$morph_requests = 0;
$morph_down = false;
$morph_answer = static function ($code, $name, $russian = 'Имя Morph', $confidence = 'high', $source = 'rule') use (&$morph_answers) {
    $morph_answers[$code] = array(
        'archetype' => $name === '' ? null : $name, 'archetype_ru' => $russian, 'hero_class' => 'WARRIOR',
        'format' => 'standard', 'source' => $source, 'confidence' => $confidence,
    );
    return $code;
};
$morph_stub = static function ($response, $args, $url) use (&$morph_answers, &$morph_requests, &$morph_down) {
    if ($url !== 'http://127.0.0.1:18096/detect') {
        return $response;
    }
    $morph_requests++;
    if ($morph_down) {
        return new WP_Error('http_request_failed', 'timeout');
    }
    $results = array();
    foreach (json_decode($args['body'], true)['codes'] as $code) {
        $results[] = $morph_answers[$code] ?? array('error' => 'unknown code');
    }
    return array('headers' => array(), 'body' => wp_json_encode(array('version' => 'v', 'results' => $results)), 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
};
add_filter('pre_http_request', $morph_stub, 10, 3);

$morph_term = static function ($name, array $english = array(), $slug = '') {
    $term = wp_insert_term($name, 'deck_archetype', array('slug' => $slug !== '' ? $slug : 'morph-' . md5($name)));
    hs_integration_assert(!is_wp_error($term), 'morph term fixture was not created: ' . $name);
    foreach ($english as $value) {
        add_term_meta($term['term_id'], '_hs_archetype_name_en', $value);
        add_term_meta($term['term_id'], '_hs_archetype_key', Unified_HS_Archetype_Detector::normalize_title($value));
    }
    HS_Morph_Terms::forget();
    return (int) $term['term_id'];
};
$morph_terms = static function ($deck) {
    return wp_get_object_terms($deck, 'deck_archetype', array('fields' => 'ids'));
};
$morph_names = static function () {
    return get_terms(array('taxonomy' => 'deck_archetype', 'hide_empty' => false, 'fields' => 'names'));
};
$morph_meta = static function ($deck) {
    return array_map(static function ($key) use ($deck) {
        return get_post_meta($deck, $key, true);
    }, array(HS_Morph_Decks::ARCHETYPE, HS_Morph_Decks::FORMAT, HS_Morph_Decks::CONFIDENCE));
};
$morph_rest = static function (array $body) {
    $request = new WP_REST_Request('POST', '/manacost/v1/decks');
    $request->set_header('content-type', 'application/json');
    $request->set_body(wp_json_encode($body));
    $response = Unified_HS_REST_Controller::handle_create_deck($request);
    hs_integration_assert(!is_wp_error($response), 'morph REST fixture was refused');
    return (int) $response->get_data()['post_id'];
};

$morph_blood = $morph_term('Воин Крови', array('Blood Warrior'));
$morph_draft = $morph_term('Черновик');
$morph_latin = $morph_term('Ramp Warrior', array('Ramp Warrior'));
$morph_hand = $morph_term('Выбор редактора');
$morph_taken = $morph_term('Агро Воин', array('Aggro Warrior'));

// REST intake: the title says one thing, the code another. The title term set before the code arrived is replaced.
$morph_a = $morph_answer($morph_code(10), 'Blood Warrior');
$morph_rest_deck = $morph_rest(array('title' => 'Совсем другое название', 'deck_code' => $morph_a));
hs_integration_assert($morph_terms($morph_rest_deck) === array($morph_blood), 'a REST deck did not get the archetype of its code');
hs_integration_assert($morph_meta($morph_rest_deck) === array('Blood Warrior', 'standard', 'high'), 'the answer was not stored with the deck');

// An editor's choice survives another save, and a stored code is not asked about again.
wp_set_object_terms($morph_rest_deck, array($morph_hand), 'deck_archetype');
$morph_requests = 0;
wp_update_post(array('ID' => $morph_rest_deck, 'post_title' => 'Название редактора'));
hs_integration_assert($morph_terms($morph_rest_deck) === array($morph_hand) && $morph_requests === 0, 'saving a deck replaced the choice of an editor');
// A new code brings a new answer, the choice still stays.
$morph_b = $morph_answer($morph_code(11), 'Chef Warrior', 'Совсем Новый Воин', 'medium', 'similar');
update_post_meta($morph_rest_deck, '_deck_code', $morph_b);
hs_integration_assert($morph_meta($morph_rest_deck) === array('', '', ''), 'the answer of the old code stayed with the new one');
wp_update_post(array('ID' => $morph_rest_deck, 'post_title' => 'Название редактора 2'));
hs_integration_assert($morph_terms($morph_rest_deck) === array($morph_hand) && $morph_meta($morph_rest_deck)[0] === 'Chef Warrior', 'a changed code was not asked about');

// The junk term of an unsaved post is no choice.
$morph_new = static function ($title, $code, array $terms = array(), $status = 'publish') {
    // Past the detector: these are the decks that were on the site before the module.
    remove_action('save_post', array('Unified_HS_Archetype_Detector', 'assign_on_save'), 80);
    $deck = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => $status, 'post_title' => $title), true);
    add_action('save_post', array('Unified_HS_Archetype_Detector', 'assign_on_save'), 80, 3);
    hs_integration_assert(!is_wp_error($deck), 'morph deck fixture was not created');
    add_post_meta($deck, '_deck_code', $code);
    wp_set_object_terms($deck, $terms, 'deck_archetype');
    return $deck;
};
$morph_draft_deck = $morph_new('Черновая', $morph_a, array($morph_draft));
Unified_HS_Archetype_Detector::assign_deck($morph_draft_deck);
hs_integration_assert($morph_terms($morph_draft_deck) === array($morph_blood), 'the junk term was kept');

// A missing archetype is created once, with the site's keys; the name of another archetype is never doubled.
$morph_names_before = $morph_names();
$morph_created = array();
foreach (array('Первая новая', 'Вторая новая') as $morph_title) {
    $morph_deck = $morph_new($morph_title, $morph_b);
    Unified_HS_Archetype_Detector::assign_deck($morph_deck);
    $morph_created[] = $morph_terms($morph_deck);
}
hs_integration_assert($morph_created[0] === $morph_created[1] && count($morph_created[0]) === 1, 'one archetype got two terms');
hs_integration_assert(count(array_diff($morph_names(), $morph_names_before)) === 1 && get_term($morph_created[0][0])->name === 'Совсем Новый Воин', 'the new term has no Russian name');
hs_integration_assert(get_term_meta($morph_created[0][0], '_hs_archetype_name_en', true) === 'Chef Warrior' && get_term_meta($morph_created[0][0], '_hs_archetype_key', true) === 'chef warrior', 'the new term does not know its English name');
$morph_c = $morph_answer($morph_code(12), 'Face Warrior', 'Агро Воин');
$morph_resolved = HS_Morph_Terms::resolve(HS_Morph_Client::detect(array($morph_c))['answers'][$morph_c], true);
hs_integration_assert($morph_resolved['term_id'] === 0 && $morph_resolved['state'] === 'taken', 'another archetype took a Russian name that is in use');
hs_integration_assert(count(array_keys($morph_names(), 'Агро Воин', true)) === 1, 'a twin term was created');

// Without the service a deck is saved as before and asked about later.
$morph_down = true;
delete_transient(HS_Morph_Client::DOWN);
$morph_d = $morph_answer($morph_code(13), 'Blood Warrior');
$morph_late = $morph_rest(array('title' => 'Поздний Воин', 'deck_code' => $morph_d));
hs_integration_assert(get_term($morph_terms($morph_late)[0])->name === 'Поздний Воин' && $morph_meta($morph_late)[0] === '', 'without the service the title no longer names the archetype');
hs_integration_assert((bool) wp_next_scheduled(HS_Morph_Decks::RECHECK, array($morph_late, 1)), 'the deck is not asked about later');
$morph_down = false;
delete_transient(HS_Morph_Client::DOWN);
do_action(HS_Morph_Decks::RECHECK, $morph_late, 1);
hs_integration_assert($morph_terms($morph_late) === array($morph_blood), 'the postponed deck did not get its archetype');

// The switch.
update_option(HS_Morph_Client::DISABLED, 1);
$morph_requests = 0;
$morph_off = $morph_rest(array('title' => 'Выключенный Воин', 'deck_code' => $morph_answer($morph_code(14), 'Blood Warrior')));
hs_integration_assert($morph_requests === 0 && get_term($morph_terms($morph_off)[0])->name === 'Выключенный Воин', 'the switched-off module took part in saving a deck');
hs_integration_assert(apply_filters('hs_morph_deck_identity', '', $morph_late, 'standard') === '', 'the switched-off module still names decks');
delete_option(HS_Morph_Client::DISABLED);
hs_integration_assert(apply_filters('hs_morph_deck_identity', '', $morph_late, 'standard') === 'Blood Warrior' && apply_filters('hs_morph_deck_identity', '', $morph_late, 'wild') === '', 'a deck is named in its own format only');

// The pass over existing decks.
$morph_e = $morph_answer($morph_code(15), 'Lucky Warrior', 'Второй Новый Воин');
$morph_old = $morph_answer($morph_code(16), '', null, 'none', 'outdated');
$morph_decks = array(
    'none' => $morph_new('Без архетипа', $morph_a),
    'draft' => $morph_new('Черновик обхода', $morph_a, array($morph_draft)),
    'latin' => $morph_new('Латиница обхода', $morph_a, array($morph_latin)),
    'other' => $morph_new('Спорная', $morph_a, array($morph_hand)),
    'created' => $morph_new('Новый архетип', $morph_e),
    'taken' => $morph_new('Занятое имя', $morph_c, array($morph_draft)),
    'outdated' => $morph_new('Старые карты', $morph_old, array($morph_draft)),
    'no_code' => $morph_new('Без кода', '', array($morph_draft)),
    'unpublished' => $morph_new('Не опубликована', $morph_a, array($morph_draft), 'draft'),
);
$morph_snapshot = static function () use ($morph_decks) {
    global $wpdb;
    $ids = implode(',', array_map('intval', $morph_decks));
    return array(
        $wpdb->get_results("SELECT object_id, term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id IN ($ids) ORDER BY 1, 2", ARRAY_N),
        $wpdb->get_results("SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($ids) AND meta_key NOT LIKE '%auto_tags' ORDER BY 1, 2, 3", ARRAY_N),
        $wpdb->get_results("SELECT ID, post_modified FROM {$wpdb->posts} WHERE ID IN ($ids) OR post_type = 'revision' ORDER BY 1", ARRAY_N),
    );
};
$morph_before = $morph_snapshot();
$morph_terms_before = $morph_names();
$morph_version = HS_Decks_Manager::get_decks_cache_version();
$morph_preview = HS_Morph_Backfill::preview();
hs_integration_assert($morph_snapshot() === $morph_before && $morph_names() === $morph_terms_before && HS_Decks_Manager::get_decks_cache_version() === $morph_version && get_option(HS_Morph_Backfill::STATE) === false, 'the dry run wrote something');
$morph_counts = $morph_preview['counts'];
hs_integration_assert(
    $morph_preview['complete'] && $morph_counts['corrected'] === 4 && $morph_counts['differ'] === 3 && $morph_counts['unresolved'] === 1
        && $morph_counts['outdated'] === 1 && $morph_counts['no_code'] === 1 && $morph_preview['new_terms'] === array('Второй Новый Воин' => 1)
        && ($morph_preview['differ']['Выключенный Воин → Воин Крови'] ?? 0) === 1,
    'the dry run counts are wrong: ' . wp_json_encode($morph_preview, JSON_UNESCAPED_UNICODE)
);

// The service going down in the middle does not lose the place.
$morph_down = true;
hs_integration_assert(HS_Morph_Backfill::step(100) === 'wait' && HS_Morph_Backfill::state()['cursor'] === 0, 'a failed batch moved the place');
$morph_down = false;
delete_transient(HS_Morph_Client::DOWN);
// Small batches: the feed cache is reset at most once in each, and the pass ends by itself.
$morph_steps = 0;
do {
    $morph_step_version = HS_Decks_Manager::get_decks_cache_version();
    $morph_step = HS_Morph_Backfill::step(4);
    $morph_steps++;
    hs_integration_assert(HS_Decks_Manager::get_decks_cache_version() - $morph_step_version <= 1, 'a batch reset the feed cache more than once');
} while ($morph_step === 'more' && $morph_steps < 50);
hs_integration_assert($morph_step === 'done' && HS_Morph_Backfill::state()['counts'] == $morph_counts, 'the pass did not do what the dry run promised');
hs_integration_assert(has_action('set_object_terms', array($morph_manager, 'bump_decks_cache_version_on_term_change')) === 10, 'the pass left the feed cache hook off');
$morph_expect = static function (array $expected) use ($morph_decks, $morph_terms) {
    foreach ($expected as $name => $term) {
        hs_integration_assert($morph_terms($morph_decks[$name]) === ($term ? array($term) : array()), 'wrong archetype after the pass: ' . $name);
    }
};
$morph_expect(array('none' => $morph_blood, 'draft' => $morph_blood, 'latin' => $morph_blood, 'other' => $morph_hand, 'taken' => $morph_draft, 'outdated' => $morph_draft, 'no_code' => $morph_draft, 'unpublished' => $morph_draft));
hs_integration_assert(get_term($morph_terms($morph_decks['created'])[0])->name === 'Второй Новый Воин', 'the pass did not create the missing archetype');
hs_integration_assert($morph_meta($morph_decks['other'])[0] === 'Blood Warrior' && $morph_meta($morph_decks['outdated'])[0] === '' && $morph_meta($morph_decks['unpublished'])[0] === '', 'the pass stored wrong answers');
hs_integration_assert($morph_snapshot()[2] === $morph_before[2], 'the pass changed dates or revisions');

// A second pass finds nothing to do.
$morph_after = $morph_snapshot();
$morph_version = HS_Decks_Manager::get_decks_cache_version();
delete_option(HS_Morph_Backfill::STATE);
HS_Morph_Backfill::step(100);
hs_integration_assert($morph_snapshot() === $morph_after && HS_Decks_Manager::get_decks_cache_version() === $morph_version, 'the second pass wrote something');

// Cards of public feed decks for an archetype without builds, under any spelling.
$morph_hidden = $morph_new('Скрытая', $morph_answer($morph_code(17), 'Blood Warrior'));
update_post_meta($morph_hidden, '_hide_from_feed', '1');
Unified_HS_Archetype_Detector::assign_deck($morph_hidden);
// A new deck is hidden until it is shown in the feed.
hs_integration_assert(apply_filters('hs_morph_archetype_cards', array(), 'standard', 'Blood Warrior') === array(), 'hidden decks gave their cards');
foreach (array($morph_late, $morph_draft_deck, $morph_decks['none'], $morph_decks['draft']) as $morph_shown) {
    update_post_meta($morph_shown, '_hide_from_feed', '0');
}
$morph_cards = apply_filters('hs_morph_archetype_cards', array(), 'standard', 'blood warrior');
$morph_first = array_map(static function ($cards) {
    return $cards[0];
}, $morph_cards);
sort($morph_first);
hs_integration_assert($morph_first === array(array(10, 1), array(13, 1)) && count($morph_cards[0]) === 10, 'wrong cards of an archetype: ' . wp_json_encode($morph_cards));
hs_integration_assert(apply_filters('hs_morph_archetype_cards', array(), 'wild', 'Blood Warrior') === array() && apply_filters('hs_morph_archetype_cards', array(), 'standard', 'No Such Warrior') === array(), 'cards of another format or archetype');

// The box «Об архетипе» trusts the code more than the title and the term, and does not ask the service.
$morph_requests = 0;
$morph_lookup = static function ($page, $deck) {
    return ($deck['identity'] ?? '') === 'Blood Warrior' ? array('url' => home_url('/archetypes/blood-warrior/'), 'name' => 'Воин Крови', 'art' => '') : $page;
};
add_filter('hs_decks_archetype_page', $morph_lookup, 5, 2);
$morph_link = new ReflectionMethod($morph_manager, 'render_deck_archetype_link');
hs_integration_assert(str_contains($morph_link->invoke($morph_manager, $morph_decks['other'], 'Спорная', array('standart'), 'warrior'), '/archetypes/blood-warrior/'), 'the archetype box ignores the code');
hs_integration_assert($morph_link->invoke($morph_manager, $morph_decks['outdated'], 'Старые карты', array('standart'), 'warrior') === '', 'the archetype box appeared from nowhere');
remove_filter('hs_decks_archetype_page', $morph_lookup, 5);
hs_integration_assert($morph_requests === 0, 'rendering a deck asked the service');

// Undo: the dry run writes nothing, a term changed by hand since stays.
wp_set_object_terms($morph_decks['latin'], array($morph_hand), 'deck_archetype');
$morph_after = $morph_snapshot();
hs_integration_assert(HS_Morph_Backfill::undo(true) === array('restored' => 3, 'changed_since' => 1) && $morph_snapshot() === $morph_after, 'the dry run of the undo is wrong');
hs_integration_assert(HS_Morph_Backfill::undo() === array('restored' => 3, 'changed_since' => 1), 'the undo is wrong');
$morph_expect(array('none' => 0, 'draft' => $morph_draft, 'latin' => $morph_hand, 'created' => 0, 'other' => $morph_hand));
hs_integration_assert(HS_Morph_Backfill::undo() === array('restored' => 0, 'changed_since' => 0), 'the undo is not finished');

// --- Cleanup ---
remove_filter('pre_http_request', $morph_stub, 10);
foreach (get_posts(array('post_type' => 'hs_deck', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids')) as $morph_id) {
    wp_delete_post($morph_id, true);
}
foreach ($morph_initial_decks as $morph_id) {
    $GLOBALS['wpdb']->update($GLOBALS['wpdb']->posts, array('post_type' => 'hs_deck'), array('ID' => $morph_id));
    clean_post_cache($morph_id);
}
foreach (get_terms(array('taxonomy' => 'deck_archetype', 'hide_empty' => false, 'exclude' => $morph_initial_terms)) as $morph_leftover) {
    wp_delete_term($morph_leftover->term_id, 'deck_archetype');
}
delete_option(HS_Morph_Backfill::STATE);
delete_transient(HS_Morph_Client::DOWN);
wp_unschedule_hook(HS_Morph_Decks::RECHECK);
$GLOBALS['hs_decks_manager'] = $morph_previous_manager;
echo "Morph decks: OK\n";
