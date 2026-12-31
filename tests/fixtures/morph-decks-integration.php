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
$morph_meanwhile = null;
$morph_answer = static function ($code, $name, $russian = 'Имя Morph', $confidence = 'high', $source = 'rule') use (&$morph_answers) {
    $morph_answers[$code] = array(
        'archetype' => $name === '' ? null : $name, 'archetype_ru' => $russian, 'hero_class' => 'WARRIOR',
        'format' => 'standard', 'source' => $source, 'confidence' => $confidence,
    );
    return $code;
};
$morph_stub = static function ($response, $args, $url) use (&$morph_answers, &$morph_requests, &$morph_down, &$morph_meanwhile) {
    if ($url !== 'http://127.0.0.1:18096/detect') {
        return $response;
    }
    $morph_requests++;
    if ($morph_down) {
        return new WP_Error('http_request_failed', 'timeout');
    }
    if ($morph_meanwhile) {
        list($meanwhile, $morph_meanwhile) = array($morph_meanwhile, null);
        $meanwhile();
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
$morph_gone = $morph_term('Gone Warrior', array('Gone Warrior'));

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

// An archetype removed in the block editor is not put back by the same save.
wp_set_object_terms($morph_rest_deck, array(), 'deck_archetype');
do_action('rest_after_insert_hs_deck', get_post($morph_rest_deck));
hs_integration_assert($morph_terms($morph_rest_deck) === array(), 'the archetype an editor removed came back at once');
wp_set_object_terms($morph_rest_deck, array($morph_hand), 'deck_archetype');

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
    'gone' => $morph_new('Удалённый архетип', $morph_a, array($morph_gone)),
    // The mark of the automation: another term, or none, is the choice of an editor; only the junk one is not.
    'chosen' => $morph_new('Латиница редактора', $morph_a, array($morph_latin)),
    'removed' => $morph_new('Архетип снят', $morph_a),
    'junk' => $morph_new('Черновик после автоматики', $morph_a, array($morph_draft)),
    'automatic' => $morph_new('Архетип по заголовку', $morph_a, array($morph_hand)),
);
$morph_auto = static function ($deck) {
    return array_map('intval', get_post_meta($deck, Unified_HS_Archetype_Detector::META_AUTO));
};
foreach (array('chosen' => $morph_blood, 'removed' => $morph_blood, 'junk' => $morph_blood, 'automatic' => $morph_hand) as $morph_name => $morph_mark) {
    update_post_meta($morph_decks[$morph_name], Unified_HS_Archetype_Detector::META_AUTO, $morph_mark);
}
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
    $morph_preview['complete'] && $morph_counts['corrected'] === 8 && $morph_counts['differ'] === 4 && $morph_counts['unresolved'] === 1
        && $morph_counts['term_chosen'] === 3 && $morph_counts['outdated'] === 1 && $morph_counts['no_code'] === 1
        && $morph_preview['new_terms'] === array('Второй Новый Воин' => 1)
        && $morph_preview['differ']['Ramp Warrior → Воин Крови'] === 1 && $morph_preview['differ']['без архетипа → Воин Крови'] === 1,
    'the dry run counts are wrong: ' . wp_json_encode($morph_preview, JSON_UNESCAPED_UNICODE)
);
$morph_pairs = $morph_preview['corrections'];
ksort($morph_pairs);
hs_integration_assert($morph_pairs === array(
    'Gone Warrior → Воин Крови' => 1,
    'Ramp Warrior → Воин Крови' => 1,
    'Выбор редактора → Воин Крови' => 1,
    'Выключенный Воин → Воин Крови' => 1,
    'Черновик → Воин Крови' => 2,
    'без архетипа → Воин Крови' => 1,
    'без архетипа → Второй Новый Воин' => 1,
), 'the dry run does not list the corrections: ' . wp_json_encode($morph_pairs, JSON_UNESCAPED_UNICODE));

// The service going down in the middle does not lose the place.
$morph_down = true;
hs_integration_assert(HS_Morph_Backfill::step(100) === 'wait' && HS_Morph_Backfill::state()['cursor'] === 0, 'a failed batch moved the place');
$morph_down = false;
delete_transient(HS_Morph_Client::DOWN);
// A killed batch leaves wrong numbers of decks behind; the end of the pass counts them again.
$GLOBALS['wpdb']->update($GLOBALS['wpdb']->term_taxonomy, array('count' => 99), array('term_id' => $morph_taken));
// One pass at a time, also when the other one is another process.
$morph_other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$morph_lock = (new ReflectionMethod('HS_Morph_Store', 'lock_name'))->invoke(null);
$morph_other->get_var($morph_other->prepare('SELECT GET_LOCK(%s, 0)', $morph_lock));
hs_integration_assert(HS_Morph_Backfill::step(4) === 'wait' && HS_Morph_Backfill::undo(false, 0) === null, 'two passes run at once');
$morph_other->get_var($morph_other->prepare('SELECT RELEASE_LOCK(%s)', $morph_lock));
// The undo asked the other pass to stop; only a new start lifts that.
hs_integration_assert(HS_Morph_Backfill::step(4) === 'stopped', 'a stopped pass went on');
HS_Morph_Backfill::allow();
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
$morph_expect(array('none' => $morph_blood, 'draft' => $morph_blood, 'latin' => $morph_blood, 'other' => $morph_hand, 'taken' => $morph_draft, 'outdated' => $morph_draft, 'no_code' => $morph_draft, 'unpublished' => $morph_draft, 'gone' => $morph_blood));
$morph_expect(array('chosen' => $morph_latin, 'removed' => 0, 'junk' => $morph_blood, 'automatic' => $morph_blood));
hs_integration_assert($morph_auto($morph_decks['none']) === array($morph_blood) && $morph_auto($morph_decks['automatic']) === array($morph_blood) && $morph_auto($morph_decks['other']) === array(), 'the pass did not mark its own archetypes');
clean_term_cache(array($morph_taken), 'deck_archetype');
hs_integration_assert(get_term($morph_taken)->count === 0, 'the decks of an archetype were not counted again');
hs_integration_assert(get_term($morph_terms($morph_decks['created'])[0])->name === 'Второй Новый Воин', 'the pass did not create the missing archetype');
hs_integration_assert($morph_meta($morph_decks['other'])[0] === 'Blood Warrior' && $morph_meta($morph_decks['outdated'])[0] === '' && $morph_meta($morph_decks['unpublished'])[0] === '', 'the pass stored wrong answers');
hs_integration_assert($morph_snapshot()[2] === $morph_before[2], 'the pass changed dates or revisions');

// A second pass finds nothing to do.
$morph_after = $morph_snapshot();
$morph_version = HS_Decks_Manager::get_decks_cache_version();
delete_option(HS_Morph_Backfill::STATE);
HS_Morph_Backfill::step(100);
hs_integration_assert($morph_snapshot() === $morph_after && HS_Decks_Manager::get_decks_cache_version() === $morph_version, 'the second pass wrote something');

// A mistake of the automation is not a choice: a new code and a repaired answer both replace it.
$morph_repaired = $morph_new('Ошибка Morph', $morph_answer($morph_code(18), 'Chef Warrior', 'Совсем Новый Воин'), array($morph_draft));
delete_option(HS_Morph_Backfill::STATE);
HS_Morph_Backfill::step(100);
hs_integration_assert($morph_terms($morph_repaired) === $morph_created[0], 'the pass skipped a new deck');
$morph_answer($morph_code(18), 'Blood Warrior');
delete_option(HS_Morph_Backfill::STATE);
HS_Morph_Backfill::step(100);
hs_integration_assert($morph_terms($morph_repaired) === array($morph_blood), 'a second pass did not repair a mistake of the first one');
$morph_recode = $morph_answer($morph_code(20), 'Chef Warrior', 'Совсем Новый Воин');
update_post_meta($morph_repaired, '_deck_code', $morph_recode);
wp_update_post(array('ID' => $morph_repaired, 'post_title' => 'Ошибка Morph 2'));
hs_integration_assert($morph_terms($morph_repaired) === $morph_created[0], 'an archetype given by the pass outlived its code');
// The correction of the pass is history now: the same archetype picked by an editor is the editor's.
hs_integration_assert(!metadata_exists('post', $morph_repaired, HS_Morph_Backfill::ASSIGNED) && !metadata_exists('post', $morph_repaired, HS_Morph_Backfill::PREVIOUS), 'a new automatic archetype left the old correction behind');
wp_set_object_terms($morph_repaired, array($morph_blood), 'deck_archetype');
$morph_answer($morph_recode, 'Blood Warrior');
delete_option(HS_Morph_Backfill::STATE);
HS_Morph_Backfill::step(100);
hs_integration_assert($morph_auto($morph_repaired) === $morph_created[0] && HS_Morph_Terms::chosen($morph_repaired), 'the pass took the choice of an editor for its own');
wp_delete_post($morph_repaired, true);

// Another process changes the site while the service is answering: an editor picks an archetype, a term appears.
$morph_raced = $morph_new('Гонка', $morph_a, array($morph_draft));
$morph_late_term = $morph_new('Термин из другого процесса', $morph_answer($morph_code(19), 'Quick Warrior', 'Быстрый Воин'));
remove_action('created_deck_archetype', array('HS_Morph_Terms', 'forget'), 10);
$morph_quick = wp_insert_term('Быстрый Воин', 'deck_archetype', array('slug' => 'morph-quick'))['term_id'];
add_action('created_deck_archetype', array('HS_Morph_Terms', 'forget'), 10, 0);
$morph_meanwhile = static function () use ($morph_raced, $morph_draft, $morph_hand) {
    $taxonomy = static function ($term) {
        return get_term($term, 'deck_archetype')->term_taxonomy_id;
    };
    $GLOBALS['wpdb']->update($GLOBALS['wpdb']->term_relationships, array('term_taxonomy_id' => $taxonomy($morph_hand)), array('object_id' => $morph_raced, 'term_taxonomy_id' => $taxonomy($morph_draft)));
};
delete_option(HS_Morph_Backfill::STATE);
HS_Morph_Backfill::step(100);
clean_object_term_cache($morph_raced, 'hs_deck');
hs_integration_assert($morph_terms($morph_raced) === array($morph_hand), 'the pass overwrote a choice made during the request');
hs_integration_assert($morph_terms($morph_late_term) === array($morph_quick) && count(array_keys($morph_names(), 'Быстрый Воин', true)) === 1, 'the pass did not see a term of another process');
wp_delete_post($morph_raced, true);
// The code itself changes meanwhile: the answer for the old one is not stored, neither by the pass nor on saving.
foreach (array('pass', 'save') as $morph_way) {
    $morph_recoded = $morph_new('Новый код', $morph_a, array($morph_draft));
    get_post_meta($morph_recoded, '_deck_code', true);
    $morph_meanwhile = static function () use ($morph_recoded, $morph_b) {
        $GLOBALS['wpdb']->update($GLOBALS['wpdb']->postmeta, array('meta_value' => $morph_b), array('post_id' => $morph_recoded, 'meta_key' => '_deck_code'));
    };
    if ($morph_way === 'pass') {
        delete_option(HS_Morph_Backfill::STATE);
        HS_Morph_Backfill::step(100);
    } else {
        HS_Morph_Decks::by_code(array(), $morph_recoded, true);
    }
    wp_cache_delete($morph_recoded, 'post_meta');
    hs_integration_assert($morph_meta($morph_recoded)[0] === '' && $morph_terms($morph_recoded) === array($morph_draft), 'an answer for the old code was stored: ' . $morph_way);
    wp_delete_post($morph_recoded, true);
}
wp_delete_post($morph_late_term, true);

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
    if (($deck['identity'] ?? '') === 'Blood Warrior') {
        return array('url' => home_url('/archetypes/blood-warrior/'), 'name' => 'Воин Крови', 'art' => '');
    }
    return in_array('Ramp Warrior', $deck['names'], true) ? array('url' => home_url('/archetypes/ramp-warrior/'), 'name' => 'Рамп Воин', 'art' => '') : $page;
};
add_filter('hs_decks_archetype_page', $morph_lookup, 5, 2);
$morph_link = new ReflectionMethod($morph_manager, 'render_deck_archetype_link');
hs_integration_assert(str_contains($morph_link->invoke($morph_manager, $morph_decks['other'], 'Спорная', array('standart'), 'warrior'), '/archetypes/blood-warrior/'), 'the archetype box ignores the code');
// The choice of an editor goes before the code; the junk term is no choice.
hs_integration_assert($morph_meta($morph_decks['chosen'])[0] === 'Blood Warrior' && str_contains($morph_link->invoke($morph_manager, $morph_decks['chosen'], 'Латиница редактора', array('standart'), 'warrior'), '/archetypes/ramp-warrior/'), 'the archetype box ignores the choice of an editor');
wp_set_object_terms($morph_decks['junk'], array($morph_draft), 'deck_archetype');
hs_integration_assert(str_contains($morph_link->invoke($morph_manager, $morph_decks['junk'], 'Черновик после автоматики', array('standart'), 'warrior'), '/archetypes/blood-warrior/'), 'the archetype box takes the junk term for a choice');
wp_set_object_terms($morph_decks['junk'], array($morph_blood), 'deck_archetype');
hs_integration_assert($morph_link->invoke($morph_manager, $morph_decks['outdated'], 'Старые карты', array('standart'), 'warrior') === '', 'the archetype box appeared from nowhere');
remove_filter('hs_decks_archetype_page', $morph_lookup, 5);
hs_integration_assert($morph_requests === 0, 'rendering a deck asked the service');

// The card, the search and the check for repeats in the feed go by the archetype of the code, not by the imported title.
$morph_named = array();
foreach (array(21 => array('Догадка импорта', 'Armor Warrior'), 22 => array('Другая догадка', 'Armor Warrior'), 23 => array('Другая догадка', "C'Thun Warrior")) as $morph_first_card => $morph_deck) {
    $morph_id = $morph_new($morph_deck[0], $morph_code($morph_first_card));
    HS_Morph_Decks::save($morph_id, $morph_code($morph_first_card), array('archetype' => $morph_deck[1], 'format' => 'standard', 'confidence' => 'high'));
    update_post_meta($morph_id, '_hide_from_feed', '0');
    $morph_named[] = $morph_id;
}
$morph_requests = 0;
$morph_private = static function ($method, ...$arguments) use ($morph_manager) {
    return (new ReflectionMethod($morph_manager, $method))->invoke($morph_manager, ...$arguments);
};
hs_integration_assert($morph_private('deck_card_title', $morph_named[0]) === 'Воин на броне' && get_post_field('post_title', $morph_named[0], 'raw') === 'Догадка импорта', 'the card is not named after the archetype of its code');
hs_integration_assert($morph_private('deck_card_title', $morph_decks['outdated']) === 'Старые карты', 'a deck Morph does not know lost its title');
$morph_found = static function ($text) use ($morph_private, $morph_named) {
    return array_values(array_intersect($morph_named, $morph_private('get_search_post_ids', $text)));
};
hs_integration_assert($morph_found('на БРОНЕ') === array($morph_named[0], $morph_named[1]) && $morph_found('К’Тун воин') === array($morph_named[2]), 'the feed is not searched by the names on its cards');
hs_integration_assert($morph_found('догадка импорта') === array($morph_named[0]) && $morph_found('ничего похожего') === array() && $morph_found('%') === array(), 'the search by the saved title changed');
hs_integration_assert($morph_private('filter_decks', $morph_named) === array($morph_named[0], $morph_named[2]), 'repeats in the feed are not told by the names on the cards');
update_post_meta($morph_named[1], '_hide_from_feed', '1');
hs_integration_assert($morph_private('deck_card_title', $morph_named[1]) === 'Другая догадка', 'a deck made for an article lost the name written there');
$morph_version = HS_Decks_Manager::get_decks_cache_version();
update_post_meta($morph_named[2], '_hs_morph_archetype', 'Armor Warrior');
hs_integration_assert(HS_Decks_Manager::get_decks_cache_version() > $morph_version && $morph_private('deck_card_title', $morph_named[2]) === 'Воин на броне', 'a new answer left the old name in the cached feed');
update_option(HS_Morph_Client::DISABLED, 1);
hs_integration_assert($morph_found('на броне') === array() && $morph_private('deck_card_title', $morph_named[0]) === 'Догадка импорта', 'the switched-off module still names cards');
delete_option(HS_Morph_Client::DISABLED);
hs_integration_assert($morph_requests === 0, 'naming a card asked the service');
foreach ($morph_named as $morph_id) {
    wp_delete_post($morph_id, true);
}

// Undo: the dry run writes nothing, a term changed by hand since stays, and so does the present one when the earlier is gone.
wp_set_object_terms($morph_decks['latin'], array($morph_hand), 'deck_archetype');
wp_delete_term($morph_gone, 'deck_archetype');
$morph_after = $morph_snapshot();
$morph_undone = array('restored' => 6, 'changed_since' => 1, 'previous_gone' => 1);
hs_integration_assert(HS_Morph_Backfill::undo(true) === $morph_undone && $morph_snapshot() === $morph_after, 'the dry run of the undo is wrong');
delete_option(HS_Morph_Backfill::STATE);
HS_Morph_Backfill::start();
hs_integration_assert((bool) wp_next_scheduled(HS_Morph_Backfill::HOOK), 'the background pass did not start');
hs_integration_assert(HS_Morph_Backfill::undo() === $morph_undone, 'the undo is wrong');
$morph_expect(array('none' => 0, 'draft' => $morph_draft, 'latin' => $morph_hand, 'created' => 0, 'other' => $morph_hand, 'gone' => $morph_blood, 'chosen' => $morph_latin, 'removed' => 0, 'junk' => $morph_draft, 'automatic' => $morph_hand));
hs_integration_assert($morph_terms($morph_off) !== array($morph_blood), 'the undo skipped a deck');
hs_integration_assert($morph_auto($morph_decks['none']) === array() && $morph_auto($morph_decks['automatic']) === array($morph_hand) && $morph_auto($morph_decks['junk']) === array($morph_blood) && $morph_auto($morph_decks['gone']) === array($morph_blood), 'the undo did not restore the mark of the automation');
hs_integration_assert(HS_Morph_Backfill::undo() === array('restored' => 0, 'changed_since' => 0, 'previous_gone' => 0), 'the undo is not finished');
// No pass goes on after the undo, neither by cron nor one still open in a console, until it is started again.
hs_integration_assert(!wp_next_scheduled(HS_Morph_Backfill::HOOK) && HS_Morph_Backfill::step(100) === 'stopped', 'the pass goes on after the undo');
hs_integration_assert(HS_Morph_Backfill::state()['cursor'] === 0 && HS_Morph_Backfill::state()['done'] === 0, 'a pass after the undo would skip decks');
do_action(HS_Morph_Backfill::HOOK);
hs_integration_assert(!wp_next_scheduled(HS_Morph_Backfill::HOOK), 'a late cron event started the pass again');
$morph_expect(array('none' => 0, 'draft' => $morph_draft));

// Two spellings merged into one archetype: what the automation gave stays automatic, not an editor's choice.
$morph_twin = $morph_term('Двойник', array('Twin Warrior'));
$morph_survivor = $morph_term('Близнец', array('Twin Warrior'));
$morph_merged = $morph_new('Объединённая', $morph_a, array($morph_twin));
update_post_meta($morph_merged, Unified_HS_Archetype_Detector::META_AUTO, $morph_twin);
foreach (array('Первая', 'Вторая') as $morph_title) {
    $morph_new($morph_title, $morph_a, array($morph_survivor));
}
$morph_redirects = get_option(Unified_HS_Archetype_Translations::REDIRECTS_OPTION);
$morph_group = Unified_HS_Archetype_Translations::apply_term_group(array($morph_twin, $morph_survivor), 'Близнец');
hs_integration_assert(empty($morph_group['error']) && $morph_terms($morph_merged) === array($morph_survivor), 'the merge fixture failed');
hs_integration_assert($morph_auto($morph_merged) === array($morph_survivor) && !HS_Morph_Terms::chosen($morph_merged), 'a merge turned an automatic archetype into a choice');
if ($morph_redirects === false) {
    delete_option(Unified_HS_Archetype_Translations::REDIRECTS_OPTION);
} else {
    update_option(Unified_HS_Archetype_Translations::REDIRECTS_OPTION, $morph_redirects);
}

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
foreach (array(HS_Morph_Backfill::STATE, HS_Morph_Backfill::STOPPED, HS_Morph_Client::LAST_OK, HS_Morph_Client::LAST_ERROR) as $morph_option) {
    delete_option($morph_option);
}
delete_transient(HS_Morph_Client::DOWN);
wp_unschedule_hook(HS_Morph_Decks::RECHECK);
$GLOBALS['hs_decks_manager'] = $morph_previous_manager;
echo "Morph decks: OK\n";
