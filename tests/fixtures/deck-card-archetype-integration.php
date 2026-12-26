<?php
/**
 * Integration assertions for the deck card: the site archetype box (our archetype
 * page, never HearthPulse) instead of likes, chip icons and the copy button.
 */

require_once WP_PLUGIN_DIR . '/wp-manacost-decks_old/unified-hs-plugins.php';
Unified_HS_Deck_Activity_Log::install();
Unified_HS_Ad_Tracker::install();

$card_manager = new HS_Decks_Manager();
if (!post_type_exists('hs_deck')) {
    $card_manager->register_post_type();
    $card_manager->register_taxonomies();
}

// Name normalization shared by the index and the lookup.
hs_integration_assert(
    Unified_HS_Hearthpulse_Archetypes::name_key('  Чистый  Паладин ') === Unified_HS_Hearthpulse_Archetypes::name_key('чистый паладин'),
    'archetype names must match case and whitespace insensitively'
);
hs_integration_assert(
    Unified_HS_Hearthpulse_Archetypes::name_key('Ёлка Жрец') === Unified_HS_Hearthpulse_Archetypes::name_key('Елка Жрец'),
    'archetype names must treat ё as е'
);
hs_integration_assert(
    Unified_HS_Hearthpulse_Archetypes::name_key('UUB Egg Death Knight') === Unified_HS_Hearthpulse_Archetypes::name_key('UUB Egg DK'),
    'English archetype names must match DK/DH abbreviations'
);
hs_integration_assert(
    Unified_HS_Hearthpulse_Archetypes::name_key('C’Thun Zee Shaman') === Unified_HS_Hearthpulse_Archetypes::name_key("C'Thun Zee Shaman"),
    'archetype names must ignore apostrophe variants'
);

// Stub the HearthPulse API: one archetype per format, an invalid slug that must be skipped.
$card_api_calls = array();
$card_api_mode = 'ok';
$card_api_stub = function ($preempt, $args, $url) use (&$card_api_calls, &$card_api_mode) {
    if (strpos($url, 'https://hearthpulse.net/api/constructed-archetypes/teaser') !== 0) {
        return $preempt;
    }
    $card_api_calls[] = $url;
    if ($card_api_mode === 'fail') {
        return new WP_Error('http_request_failed', 'stubbed outage');
    }
    $format = strpos($url, 'format=wild') !== false ? 'wild' : 'standard';
    $items = $format === 'wild'
        ? array(array('slug' => 'rafaamlock', 'archetype' => 'Rafaamlock', 'archetypeLabel' => 'Рафаам Чернокнижник'))
        : array(
            array('slug' => 'pure-paladin', 'archetype' => 'Pure Paladin', 'archetypeLabel' => 'Чистый Паладин'),
            array('slug' => 'Bad Slug/../x', 'archetype' => 'Broken', 'archetypeLabel' => 'Сломанный'),
        );
    return array(
        'headers' => array(),
        'body' => wp_json_encode(array('format' => $format, 'items' => $items)),
        'response' => array('code' => 200, 'message' => 'OK'),
        'cookies' => array(),
        'filename' => null,
    );
};
add_filter('pre_http_request', $card_api_stub, 10, 3);

delete_option(Unified_HS_Hearthpulse_Archetypes::OPTION);
Unified_HS_Hearthpulse_Archetypes::flush_runtime_cache();
$card_cache_version = HS_Decks_Manager::get_decks_cache_version();
hs_integration_assert(Unified_HS_Hearthpulse_Archetypes::refresh() === true, 'HearthPulse index refresh failed');
hs_integration_assert(count($card_api_calls) === 2, 'refresh must request the standard and wild indexes');
hs_integration_assert(
    HS_Decks_Manager::get_decks_cache_version() > $card_cache_version,
    'a changed HearthPulse index must invalidate the cached feed HTML'
);

$card_link = Unified_HS_Hearthpulse_Archetypes::link_for_deck(array('чистый паладин'), 'standard');
hs_integration_assert(
    $card_link['matched'] === true && $card_link['url'] === 'https://hearthpulse.net/standard/archetypes/standard/pure-paladin/',
    'Russian archetype name does not resolve to its HearthPulse page'
);
$card_link = Unified_HS_Hearthpulse_Archetypes::link_for_deck(array('Черновик', 'Pure Paladin'), 'standard');
hs_integration_assert($card_link['matched'] === true && $card_link['label'] === 'Чистый Паладин', 'fallback name (deck title) is not used');
$card_link = Unified_HS_Hearthpulse_Archetypes::link_for_deck(array('Чистый Паладин'), 'wild');
hs_integration_assert(
    $card_link['matched'] === false && $card_link['url'] === 'https://hearthpulse.net/standard/archetypes/?format=wild',
    'archetype missing from the wild index must link to the wild archetype list'
);
$card_link = Unified_HS_Hearthpulse_Archetypes::link_for_deck(array('Сломанный'), 'standard');
hs_integration_assert($card_link['matched'] === false, 'invalid HearthPulse slugs must be ignored');
hs_integration_assert(Unified_HS_Hearthpulse_Archetypes::link_for_deck(array('Чистый Паладин'), '') === null, 'non constructed modes must not get a link');

// An outage keeps the previous index and does not invalidate caches.
$card_api_mode = 'fail';
$card_cache_version = HS_Decks_Manager::get_decks_cache_version();
hs_integration_assert(Unified_HS_Hearthpulse_Archetypes::refresh() === false, 'failed refresh must report failure');
Unified_HS_Hearthpulse_Archetypes::flush_runtime_cache();
$card_link = Unified_HS_Hearthpulse_Archetypes::link_for_deck(array('Рафаам Чернокнижник'), 'wild');
hs_integration_assert($card_link['matched'] === true, 'HearthPulse outage must keep the previous index');
hs_integration_assert(HS_Decks_Manager::get_decks_cache_version() === $card_cache_version, 'failed refresh must not invalidate caches');
$card_api_mode = 'ok';

// Unchanged data must not invalidate caches either.
Unified_HS_Hearthpulse_Archetypes::refresh();
$card_cache_version = HS_Decks_Manager::get_decks_cache_version();
Unified_HS_Hearthpulse_Archetypes::refresh();
hs_integration_assert(HS_Decks_Manager::get_decks_cache_version() === $card_cache_version, 'unchanged index must not invalidate caches');

// Like-based sorts went away with voting; stale links fall back to the newest decks.
$card_read_filters = new ReflectionMethod($card_manager, 'read_deck_feed_filters');
foreach (array('likes', 'dislikes') as $card_sort) {
    $card_filters = $card_read_filters->invoke($card_manager, array(), array('hs_sort' => $card_sort));
    hs_integration_assert($card_filters['sort'] === 'date', 'public feed still accepts the ' . $card_sort . ' sort');
}

// Card rendering.
foreach (array(
    array('voin', 'Воин', 'deck_class'),
    array('mag', 'Маг', 'deck_class'),
    array('standart', 'Стандарт', 'deck_mode'),
    array('volnyj', 'Вольный', 'deck_mode'),
    array('tavern', 'Потасовка', 'deck_mode'),
) as $card_term) {
    if (!term_exists($card_term[0], $card_term[2])) {
        wp_insert_term($card_term[1], $card_term[2], array('slug' => $card_term[0]));
    }
}
if (!term_exists('chistyj-paladin', 'deck_archetype')) {
    wp_insert_term('Чистый Паладин', 'deck_archetype', array('slug' => 'chistyj-paladin'));
}

$card_deck_ids = array();
foreach (array(
    array('Чистый Паладин', 'standart', 'chistyj-paladin'),
    array('Неизвестный архетип', 'volnyj', ''),
    array('Колода потасовки', 'tavern', ''),
) as $card_fixture) {
    $card_deck_id = wp_insert_post(array(
        'post_type' => 'hs_deck',
        'post_status' => 'publish',
        'post_title' => $card_fixture[0],
    ), true);
    hs_integration_assert(!is_wp_error($card_deck_id), 'deck card fixture was not created');
    wp_set_object_terms($card_deck_id, 'voin', 'deck_class');
    wp_set_object_terms($card_deck_id, $card_fixture[1], 'deck_mode');
    if ($card_fixture[2] !== '') {
        wp_set_object_terms($card_deck_id, $card_fixture[2], 'deck_archetype');
    }
    update_post_meta($card_deck_id, '_dust_cost', 27840);
    update_post_meta($card_deck_id, '_deck_likes', 5);
    $card_deck_ids[] = $card_deck_id;
}

// The archetypes module answers with its own page; here a stub knows one Standard archetype by its term.
$card_page_lookups = array();
add_filter('hs_decks_archetype_page', function ($page, $deck) use (&$card_page_lookups) {
    $card_page_lookups[] = $deck;
    $term = get_term_by('slug', 'chistyj-paladin', 'deck_archetype');
    if ($deck['format'] === 'standard' && $term && in_array((int) $term->term_id, $deck['terms'], true)) {
        return array('url' => home_url('/archetypes/pure-paladin/'), 'name' => 'Чистый Паладин', 'art' => home_url('/wp-content/uploads/hs-archetypes/art/X-128.webp'));
    }
    return $page;
}, 10, 2);

$card_render = new ReflectionMethod($card_manager, 'render_deck_card');
$card_without_code = $card_manager->single_deck_shortcode(array('id' => $card_deck_ids[0]));
hs_integration_assert(
    str_contains($card_without_code, 'Чистый Паладин') && !str_contains($card_without_code, 'copy-code-btn') && !str_contains($card_without_code, 'deck-code-input'),
    'an illustrated deck without a code must keep its title and omit the unusable copy control'
);
update_post_meta($card_deck_ids[0], '_deck_code', 'AAECAZ8FBLSBB+XBB53dBwAA');
$card_html = $card_render->invoke($card_manager, $card_deck_ids[0]);

hs_integration_assert(
    strpos($card_html, 'deck-voting') === false && strpos($card_html, 'vote-btn') === false && strpos($card_html, 'Лайк') === false,
    'deck card still renders likes and dislikes'
);
hs_integration_assert(
    (bool) preg_match('#<a class="deck-archetype-link deck-archetype-link--site" href="[^"]*/archetypes/pure-paladin/"><span class="deck-archetype-link-frame"><img class="deck-archetype-link-art" src="[^"]+-128\.webp"#', $card_html)
        && strpos($card_html, '>Об архетипе</span><span class="deck-archetype-link-meta">Чистый Паладин<') !== false,
    'standard deck card does not link to its archetype page on the site'
);
hs_integration_assert(
    stripos($card_html, 'hearthpulse') === false && strpos($card_html, 'target="_blank"') === false,
    'feed cards must not link to HearthPulse or open new tabs'
);
hs_integration_assert(
    isset($card_page_lookups[0]['names'], $card_page_lookups[0]['class']) && in_array('Чистый Паладин', $card_page_lookups[0]['names'], true) && $card_page_lookups[0]['class'] === 'warrior',
    'the archetype lookup gets the deck names and class'
);
hs_integration_assert(
    (bool) preg_match('#<span class="deck-class"><img class="deck-chip-icon" src="[^"]+/assets/images/classes/warrior\.webp"[^>]*>Воин</span>#', $card_html),
    'class chip has no class icon'
);
hs_integration_assert(
    (bool) preg_match('#<span class="deck-mode"><img class="deck-chip-icon" src="[^"]+/assets/images/formats/standard\.webp"[^>]*>Стандарт</span>#', $card_html),
    'format chip has no Standard icon'
);
hs_integration_assert(
    (bool) preg_match('#<span class="deck-dust"><img class="deck-chip-icon" src="[^"]+/assets/images/dust\.webp"[^>]*>27 840 пыли</span>#', $card_html),
    'dust chip has no dust icon'
);
hs_integration_assert(
    (bool) preg_match('#<button type="button" class="copy-code-btn" data-code="[^"]+"><span class="copy-code-icon" aria-hidden="true">.*</span><span class="copy-code-label">Скопировать код</span></button>#s', $card_html),
    'copy button has no icon and visible label'
);

$card_html = $card_render->invoke($card_manager, $card_deck_ids[1]);
hs_integration_assert(
    strpos($card_html, 'deck-archetype-link') === false && stripos($card_html, 'hearthpulse') === false && strpos($card_html, 'formats/wild.webp') !== false,
    'a deck without an archetype page on the site shows no archetype box'
);

$card_html = $card_render->invoke($card_manager, $card_deck_ids[2]);
hs_integration_assert(
    strpos($card_html, 'deck-archetype-link') === false && strpos($card_html, 'formats/tavern.webp') !== false,
    'brawl deck must show the brawl icon and no archetype box'
);

// Copy attribution must not overwrite filter terms. One wild Mage (hero DBF 637).
$copy_fixture = $card_deck_ids[1];
update_post_meta($copy_fixture, '_deck_code', base64_encode("\x00\x01\x01\x01\xfd\x04\x01\x01\x00\x00"));
wp_set_object_terms($copy_fixture, array(), 'deck_class');
$copy_html = $card_render->invoke($card_manager, $copy_fixture);
hs_integration_assert(str_contains($copy_html, 'data-class=""') && str_contains($copy_html, 'data-copy-class="mag"'), 'missing class must resolve from the hero without changing filters');
$group_html = $card_manager->deck_group_shortcode(array('ids' => (string) $copy_fixture));
hs_integration_assert(str_contains($group_html, 'data-copy-class="mag"') && str_contains($group_html, 'data-mode="volnyj"'), 'group copy must include class and mode');
wp_set_object_terms($copy_fixture, 'voin', 'deck_class');
$group_html = $card_manager->deck_group_shortcode(array('ids' => (string) $copy_fixture));
hs_integration_assert(str_contains($group_html, 'data-copy-class="voin"') && str_contains($card_render->invoke($card_manager, $copy_fixture), 'data-copy-class="voin"'), 'group and single cards must respect the same assigned class');
wp_set_object_terms($copy_fixture, array('voin', 'standart'), 'deck_class');
$copy_html = $card_render->invoke($card_manager, $copy_fixture);
hs_integration_assert(str_contains($copy_html, 'data-copy-class="mag"') && preg_match('/data-class="(?:voin,standart|standart,voin)"/', $copy_html), 'mixed legacy labels must not blank the copy class');
update_post_meta($copy_fixture, '_deck_code', 'invalid');
hs_integration_assert(str_contains($card_render->invoke($card_manager, $copy_fixture), 'data-copy-class="unknown"'), 'do not guess a class from ambiguous labels');
wp_set_object_terms($copy_fixture, 'voin', 'deck_class');
hs_integration_assert(str_contains($card_render->invoke($card_manager, $copy_fixture), 'data-copy-class="voin"'), 'a valid single class must not require a decodable code');
$group_html = $card_manager->deck_group_shortcode(array('ids' => (string) $copy_fixture));
hs_integration_assert(str_contains($group_html, 'data-copy-class="voin"') && str_contains($group_html, 'data-mode="volnyj"'), 'group cards must keep assigned class and mode without a valid code');
delete_post_meta($copy_fixture, '_deck_code');

// Own deck page: the theme already prints the title, date and image, so the panel must not repeat them.
update_post_meta($card_deck_ids[0], '_deck_streamer', 'Dmoney');
$card_page_panel = new ReflectionMethod($card_manager, 'render_deck_page_panel');
$card_page_html = $card_page_panel->invoke($card_manager, $card_deck_ids[0]);
hs_integration_assert(strpos($card_page_html, 'class="deck-card deck-single deck-page"') !== false, 'deck page panel is not marked as a deck page');
hs_integration_assert(
    strpos($card_page_html, 'deck-title') === false && strpos($card_page_html, 'deck-image') === false && strpos($card_page_html, 'deck-date') === false,
    'deck page panel repeats the title, image or date printed by the theme'
);
hs_integration_assert(
    strpos($card_page_html, 'class="copy-code-btn" data-code="AAECAZ8FBLSBB+XBB53dBwAA"') !== false
        && strpos($card_page_html, '<noscript><input aria-label="Код колоды"') !== false
        && strpos(preg_replace('#<noscript>.*?</noscript>#s', '', $card_page_html), 'deck-code-input') === false
        && substr_count($card_page_html, 'class="copy-code-btn"') === 1,
    'deck page uses one copy button and reserves the manual field for disabled JavaScript'
);
hs_integration_assert(strpos($card_page_html, '27 840 пыли') !== false, 'deck page panel must show the dust cost');
hs_integration_assert(strpos($card_page_html, '<span class="deck-meta-label">Стример</span> Dmoney') !== false, 'deck page panel must label the streamer');
hs_integration_assert(strpos($card_page_html, 'deck-archetype-link') !== false, 'deck page panel must link to the archetype');
hs_integration_assert(strpos($card_page_html, 'hs-deck-code-block') === false, 'deck page still renders the separate code block');

// Class and format chips link to the filtered feed on the deck page only.
hs_integration_assert(
    (bool) preg_match('#<a class="deck-class deck-chip-link" href="[^"]*/hearthstone-top-decks/voin/"[^>]*>.*?Воин</a>#', $card_page_html)
        && (bool) preg_match('#<a class="deck-mode deck-chip-link" href="[^"]*/hearthstone-top-decks/\?hs_mode=standart"[^>]*>.*?Стандарт</a>#', $card_page_html),
    'deck page chips must link to the feed filtered by class and format'
);
hs_integration_assert(strpos($card_html, 'deck-chip-link') === false, 'feed cards must keep plain chips');

// Related decks: same archetype and format, visible in the feed, never the deck itself.
hs_integration_assert(strpos($card_page_html, 'hs-deck-related') === false, 'related block must stay hidden without other decks');
update_post_meta($card_deck_ids[0], '_hide_from_feed', '0');
$card_related_ids = array();
foreach (array(array('chistyj-paladin', 'standart', '0'), array('chistyj-paladin', 'standart', '0'), array('chistyj-paladin', 'standart', '1'), array('chistyj-paladin', 'volnyj', '0')) as $card_related) {
    $card_related_id = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Чистый Паладин'), true);
    hs_integration_assert(!is_wp_error($card_related_id), 'related deck fixture was not created');
    wp_set_object_terms($card_related_id, 'voin', 'deck_class');
    wp_set_object_terms($card_related_id, $card_related[1], 'deck_mode');
    wp_set_object_terms($card_related_id, $card_related[0], 'deck_archetype');
    update_post_meta($card_related_id, '_hide_from_feed', $card_related[2]);
    $card_related_ids[] = $card_related_id;
}
$card_page_html = $card_page_panel->invoke($card_manager, $card_deck_ids[0]);
hs_integration_assert(
    strpos($card_page_html, '>Другие колоды архетипа «Чистый Паладин»</h2>') !== false
        && (bool) preg_match('#class="hs-deck-related-all" href="[^"]*/deck-archetype/chistyj-paladin/\?hs_mode=standart"#', $card_page_html)
        && strpos($card_page_html, '/archetypes/pure-paladin/"') !== false
        && stripos($card_page_html, 'hearthpulse') === false,
    'related block must name the archetype and link to its local pages, never to HearthPulse'
);
hs_integration_assert(substr_count($card_page_html, 'class="hs-deck-related-item"') === 2, 'related block must list only visible decks of the same archetype and format');

// The archetype term page links its statistics on the site, found by the same lookup; never HearthPulse.
$_GET['hs_mode'] = 'standart';
$card_term_html = $card_manager->archetype_shortcode(array('slug' => 'chistyj-paladin'));
hs_integration_assert(
    (bool) preg_match('#<a class="hs-archetype-page__link hs-archetype-page__link--stats" href="[^"]*/archetypes/pure-paladin/">Статистика архетипа</a>#u', $card_term_html)
        && stripos($card_term_html, 'hearthpulse') === false && strpos($card_term_html, 'target="_blank"') === false,
    'archetype term page must link the site statistics page, never HearthPulse'
);
$_GET['hs_mode'] = 'volnyj';
$card_term_html = $card_manager->archetype_shortcode(array('slug' => 'chistyj-paladin'));
hs_integration_assert(strpos($card_term_html, 'hs-archetype-page__link--stats') === false && stripos($card_term_html, 'hearthpulse') === false, 'archetype term page without a site statistics page has no statistics link');
unset($_GET['hs_mode']);
hs_integration_assert(strpos($card_page_html, 'href="' . esc_url(get_permalink($card_deck_ids[0])) . '"') === false, 'related block must not link to the deck itself');

// Decks with the placeholder archetype fall back to the same class and format.
if (!term_exists('chernovik', 'deck_archetype')) {
    wp_insert_term('Черновик', 'deck_archetype', array('slug' => 'chernovik'));
}
wp_set_object_terms($card_deck_ids[1], 'chernovik', 'deck_archetype');
update_post_meta($card_deck_ids[1], '_hide_from_feed', '0');
$card_page_html = $card_page_panel->invoke($card_manager, $card_deck_ids[1]);
hs_integration_assert(
    strpos($card_page_html, '>Другие колоды: Воин, вольный</h2>') !== false
        && (bool) preg_match('#class="hs-deck-related-all" href="[^"]*/hearthstone-top-decks/voin/\?hs_mode=volnyj"#', $card_page_html)
        && strpos($card_page_html, 'Черновик') === false,
    'placeholder archetype must fall back to decks of the same class and format'
);
foreach ($card_related_ids as $card_related_id) {
    wp_delete_post($card_related_id, true);
}

// The feed shortcode has already run. Single article decks keep their own title,
// copy action and known price regardless of the feed's selected view.
update_post_meta($card_deck_ids[0], '_use_feed_shortcode', '1');
update_post_meta($card_deck_ids[0], '_feed_shortcode', 'Only for the feed');
$card_embed_html = do_shortcode('[hs_deck id="' . (int) $card_deck_ids[0] . '"]');
delete_post_meta($card_deck_ids[0], '_use_feed_shortcode');
delete_post_meta($card_deck_ids[0], '_feed_shortcode');
hs_integration_assert(
    str_contains($card_embed_html, 'class="deck-card deck-single"')
        && !str_contains($card_embed_html, 'Only for the feed')
        && str_contains($card_embed_html, 'class="deck-title"')
        && str_contains($card_embed_html, 'href="' . esc_url(get_permalink($card_deck_ids[0])) . '"')
        && str_contains($card_embed_html, '27 840 пыли')
        && str_contains($card_embed_html, 'data-dust="27840"'),
    'article deck lost its title, link or stored price after the feed'
);

// A deck can become private after the article was published. Even in an
// article that also contains a feed, its old code and proof must stay hidden.
(static function ($code, $manager) {
    $operator = get_current_user_id();
    $editor = wp_insert_user(array('user_login' => 'deck-test-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'editor'));
    hs_integration_assert(!is_wp_error($editor), 'Could not set up a deck editor');
    $account = get_user_by('id', $editor);
    foreach (array('edit_hs_decks', 'edit_published_hs_decks', 'edit_private_hs_decks', 'publish_hs_decks') as $cap) {
        $account->add_cap($cap);
    }
    // An editable shortcode inside a public deck must never populate the shared
    // feed, archive, or AJAX cache with its editor's preview.
    $wrapper = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Публичный контейнер'));
    wp_set_object_terms($wrapper, 'chistyj-paladin', 'deck_archetype');
    wp_set_object_terms($wrapper, 'standart', 'deck_mode');
    update_post_meta($wrapper, '_deck_code', 'AAECAZ8FBLSBB+XBB53dBwAA');
    update_post_meta($wrapper, '_hide_from_feed', '0');
    update_post_meta($wrapper, '_use_feed_shortcode', '1');
    $filters = (new ReflectionMethod($manager, 'read_deck_feed_filters'))->invoke($manager, array(), array());
    $render = new ReflectionMethod($manager, 'render_decks_feed');
    $legacy = new ReflectionMethod($manager, 'get_decks_html');
    $ajax = static function () use ($manager) {
        $post = $_POST;
        $request = $_REQUEST;
        $_POST = $_REQUEST = array('nonce' => wp_create_nonce('hs_decks_nonce'), 'per_page' => 33);
        $stop = static fn() => static function () { throw new RuntimeException('fixture-ajax-complete'); };
        add_filter('wp_doing_ajax', '__return_true');
        add_filter('wp_die_ajax_handler', $stop, PHP_INT_MAX);
        ob_start();
        try {
            $manager->handle_filter_decks_ajax();
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'fixture-ajax-complete') {
                throw $error;
            }
        } finally {
            $response = json_decode(ob_get_clean(), true);
            remove_filter('wp_die_ajax_handler', $stop, PHP_INT_MAX);
            remove_filter('wp_doing_ajax', '__return_true');
            $_POST = $post;
            $_REQUEST = $request;
        }
        hs_integration_assert(!empty($response['success']), 'Missing AJAX feed result');
        return $response['data']['html'];
    };
    $views = static function () use ($manager, $render, $legacy, $filters, $ajax) {
        return array(
            'server' => $render->invoke($manager, $filters, 31)['html'],
            'classic' => $legacy->invoke($manager, array('posts_per_page' => 32)),
            'archive' => $manager->archetype_shortcode(array('slug' => 'chistyj-paladin', 'per_page' => 34)),
            'ajax' => $ajax(),
        );
    };
    $leaks = array();
    foreach (array('hs_deck', 'top_deck_legend') as $type) {
        $temporary = !post_type_exists($type);
        if ($temporary) {
            register_post_type($type, array('public' => true));
        }
        wp_set_current_user($editor);
        $id = wp_insert_post(array('post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Эталон доступа'), true);
        hs_integration_assert(!is_wp_error($id), 'Could not set up a deck for access checks');
        update_post_meta($id, '_deck_code', $code);
        update_post_meta($id, '_use_feed_shortcode', '1');
        update_post_meta($id, '_feed_shortcode', 'Подмена ленты');
        update_post_meta($id, '_show_proof_single', '1');
        update_post_meta($id, '_hide_from_feed', '0');
        update_post_meta($wrapper, '_feed_shortcode', '[hs_deck id="' . $id . '"]');
        wp_set_current_user(0);
        $manager->bump_decks_cache_version();
        $public = $views();
        foreach ($public as $name => $html) {
            hs_integration_assert(str_contains($html, 'data-deck-id="' . $wrapper . '"')
                && str_contains($html, 'Эталон доступа'), "Missing public controls in $name");
        }
        foreach (array('publish', 'draft', 'pending', 'private', 'password', 'archive') as $state) {
            wp_set_current_user($editor);
            wp_update_post(array(
                'ID' => $id,
                'post_status' => in_array($state, array('draft', 'pending', 'private'), true) ? $state : 'publish',
                'post_password' => 'password' === $state ? 'fixture-only' : '',
            ));
            update_post_meta($id, '_hs_deck_archived', 'archive' === $state ? '1' : '0');
            if ('publish' !== $state) {
                $views();
                wp_set_current_user(0);
                foreach ($views() as $name => $html) {
                    if (!str_contains($html, 'data-deck-id="' . $wrapper . '"') || str_contains($html, 'Эталон доступа')
                        || str_contains($html, 'data-deck-id="' . $id . '"')) {
                        $leaks[] = "$type/$name/$state/after-editor";
                    }
                }
            }
            foreach (array(0, $editor) as $visitor) {
                wp_set_current_user($visitor);
                if (!$visitor && 'publish' !== $state) {
                    if ('hs_deck' === $type) {
                        $panel = (new ReflectionMethod($manager, 'render_deck_page_panel'))->invoke($manager, $id);
                        if (str_contains($panel, 'data-code="' . $code . '"') || str_contains($panel, 'Эталон доступа')) {
                            $leaks[] = "$type/single-page/$state/guest";
                        }
                        if ('password' === $state) {
                            add_filter('post_password_required', '__return_false');
                            try {
                                $panel = (new ReflectionMethod($manager, 'render_deck_page_panel'))->invoke($manager, $id);
                                hs_integration_assert(str_contains($panel, 'data-code="' . $code . '"')
                                    && !str_contains(do_shortcode('[hs_deck id="' . $id . '"]'), $code), 'Unlock only the requested single post');
                            } finally {
                                remove_filter('post_password_required', '__return_false');
                            }
                        }
                    }
                    foreach (array('grid', 'list') as $view) {
                        $group = do_shortcode('[hs_deck_group ids="' . $id . '" view="' . $view . '"]');
                        hs_integration_assert(!str_contains($group, $code) && !str_contains($group, 'Эталон доступа'), 'No hidden deck in ' . $view);
                    }
                }
                foreach (array('hs_deck', 'tape-deck') as $tag) {
                    $html = do_shortcode('[' . $tag . ' id="' . $id . '"]');
                    $expected = $visitor || 'publish' === $state;
                    if ($expected ? !str_contains($html, 'data-code="' . $code . '"')
                        : (str_contains($html, $code) || str_contains($html, 'Эталон доступа') || str_contains($html, 'class="deck-card'))) {
                        $leaks[] = $type . '/' . $tag . '/' . $state . '/' . ($visitor ? 'editor' : 'guest');
                    }
                }
            }
        }
        wp_delete_post($id, true);
        if ($temporary) {
            unregister_post_type($type);
        }
    }
    wp_set_current_user($operator);
    wp_delete_post($wrapper, true);
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user($editor);
    hs_integration_assert(!$leaks, 'Published decks only for guests, editable decks for editors: ' . implode(', ', $leaks));
})($list_code, $card_manager);

// IndexPilot removes the deck plugin's competing head callback. Exercise that
// hook and the real list builder together, using only this fixture's callbacks.
(static function ($manager) {
    $load = static function ($class) {
        $file = __DIR__ . '/indexpilot-src/' . str_replace('\\', '/', substr($class, strlen('IndexPilot\\'))) . '.php';
        if (str_starts_with($class, 'IndexPilot\\') && is_readable($file)) {
            require_once $file;
        }
    };
    spl_autoload_register($load);
    $prior = $GLOBALS['wp_query'];
    $main = $GLOBALS['wp_the_query'];
    $get = $_GET;
    $head = $GLOBALS['wp_filter']['wp_head'];
    $GLOBALS['wp_filter']['wp_head'] = new WP_Hook();
    // Keep IndexPilot's actual game module, including current-version selection,
    // without booting its unrelated admin, cron, network and database setup hooks.
    $singleton = new ReflectionProperty(IndexPilot\Plugin::class, 'instance');
    $original = $singleton->getValue();
    $plugin = new IndexPilot\Plugin();
    $singleton->setValue(null, $plugin);
    $module = $plugin->game();
    add_action('indexpilot_schema_graph', array($module, 'schema'), 10, 2);
    $prior_versions = get_option('indexpilot_deck_versions', null);
    $fixtures = array();
    $failures = array();
    $slug = 'public-format-fixture';
    try {
        $inserted = wp_insert_term('Пример режима', 'deck_archetype', array('slug' => $slug));
        $term = get_term($inserted['term_id'], 'deck_archetype');
        foreach (array(
            'previous' => 'standart', 'wild' => 'volnyj', 'standard' => 'standart',
            'few-games' => 'tavern', 'archived' => 'volnyj', 'hidden' => 'volnyj', 'password' => 'volnyj',
        ) as $label => $mode) {
            $id = wp_insert_post(array(
                'post_type' => 'hs_deck', 'post_status' => 'publish',
                'post_title' => 'Режим ' . $label,
                'post_date' => '2025-12-01 10:0' . count($fixtures) . ':00',
                'post_password' => 'password' === $label ? wp_generate_password(12) : '',
            ));
            $fixtures[$label] = $id;
            wp_set_object_terms($id, array((int) $term->term_id), 'deck_archetype');
            wp_set_object_terms($id, $mode, 'deck_mode');
            update_post_meta($id, '_hide_from_feed', 'hidden' === $label ? '1' : '0');
        }
        update_post_meta($fixtures['archived'], '_hs_deck_archived', '1');
        update_post_meta($fixtures['few-games'], '_deck_games', '8');
        update_post_meta($fixtures['standard'], '_deck_games', '10');
        update_option('indexpilot_deck_versions', array('map' => array($fixtures['previous'] => $fixtures['standard'])));
        $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query(array('deck_archetype' => $slug, 'post_type' => 'hs_deck'));
        hs_integration_assert(is_tax('deck_archetype') && class_exists('IndexPilot\Plugin'), 'Missing term or IndexPilot fixture');
        $base = get_term_link($term);
        $context = new IndexPilot\Resolver\Context('term', (int) $term->term_id, 'deck_archetype');
        $crumbs = array(array('name' => 'Главная', 'url' => home_url('/')), array('name' => $term->name, 'url' => $base));
        // Exercise the three public-host filters only in this CLI call. The disposable
        // site's settings, HTTP responses and indexing policy stay unchanged.
        $robots = static function (bool $visible) use ($manager, $context, &$failures) {
            $public = static fn() => '1';
            add_filter('pre_option_blog_public', $public, PHP_INT_MAX);
            try {
                $ip = $manager->filter_indexpilot_robots(array('index', 'nofollow'), $context);
                $wp = $manager->filter_wp_robots(array('index' => true, 'nofollow' => true));
                $aio = $manager->filter_aioseo_robots_meta(array('index' => 'index', 'nofollow' => 'nofollow'));
                $want = $visible ? 'index' : 'noindex';
                if (!in_array($want, $ip, true) || !in_array('nofollow', $ip, true) || empty($wp[$want])
                    || empty($wp['nofollow']) || empty($aio[$want]) || empty($aio['nofollow'])) {
                    $failures[] = 'unexpected robots for ' . ($_GET['hs_mode'] ?? 'default') . ' ' . json_encode(array($ip, $wp, $aio));
                }
            } finally {
                remove_filter('pre_option_blog_public', $public, PHP_INT_MAX);
            }
        };
        $_GET = array();
        $default = apply_filters('indexpilot_canonical', $base, $context);
        // The same shortcode supplies the archive title and a subordinate heading in articles.
        $archive = $GLOBALS['wp_query'];
        $visitor = get_current_user_id();
        wp_set_current_user(0);
        try {
            foreach (array(2 => array('h1', 'h2'), 3 => array('h2', 'h1')) as $size => $headings) {
                foreach ($headings as $heading) {
                    $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = 'h1' === $heading ? $archive : new WP_Query();
                    $html = do_shortcode('[hs_deck_archetype slug="' . $slug . '" per_page="' . $size . '"]');
                    if (!str_contains($html, "<$heading>$term->name</$heading>")) {
                        $failures[] = "incorrect $heading after warming " . $headings[0] . ' as a guest';
                    }
                }
            }
        } finally {
            $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = $archive;
            wp_set_current_user($visitor);
        }
        $sitemap = static function () use ($base) {
            return array_values(array_filter(HS_Manacost_SEO_Sections_Sitemap::archetype_urls(), static fn($u) => str_starts_with($u, $base)));
        };
        $standard = add_query_arg('hs_mode', 'standart', $base);
        $wild = add_query_arg('hs_mode', 'volnyj', $base);
        if ($default !== $standard || $sitemap() !== array($standard)) {
            $failures[] = 'initial sitemap does not use public mode ' . json_encode($sitemap());
        }
        add_action('wp_head', array($manager, 'render_archetype_seo_meta'), 2);
        (new IndexPilot\Compat\ForeignHead())->register();
        ob_start();
        do_action('wp_head');
        $extra = trim(ob_get_clean());
        hs_integration_assert($extra === '', 'The deck manager must leave this head to IndexPilot');
        foreach (array('standart' => 'standard', 'volnyj' => 'wild', 'tavern' => '') as $mode => $label) {
            $_GET = array('hs_mode' => $mode);
            $url = apply_filters('indexpilot_canonical', $base, $context);
            $graph = (new IndexPilot\Schema\GraphBuilder())->build(array(
                'site' => array('url' => home_url('/')),
                'page' => array('type' => 'CollectionPage', 'url' => apply_filters('indexpilot_own_url', $base, $context)),
                'breadcrumbs' => apply_filters('indexpilot_breadcrumbs', $crumbs, $context),
            ));
            do_action('indexpilot_schema_graph', $graph, $context);
            $types = array_count_values(array_column($graph->nodes(), '@type'));
            $trail = $graph->first('BreadcrumbList')['itemListElement'];
            hs_integration_assert(($types['BreadcrumbList'] ?? 0) === 1 && ($types['CollectionPage'] ?? 0) === 1
                && count($trail) === 3 && $trail[2]['item'] === $url && $url === add_query_arg('hs_mode', $mode, $base)
                && !$graph->dangling(), 'One mode-specific page and trail ' . json_encode($types));
            $list = $graph->node($url . '#decks');
            $items = $list['itemListElement'] ?? array();
            $expected = $label ? array(get_permalink($fixtures[$label])) : array();
            if (array_column($items, 'url') !== $expected || ($list['numberOfItems'] ?? 0) !== count($expected)
                || ($label && (1 !== ($types['ItemList'] ?? 0) || $graph->first('CollectionPage')['mainEntity']['@id'] !== $url . '#decks'))) {
                $failures[] = 'public ' . $mode . ' ItemList ' . json_encode(array_column($items, 'url'));
            }
            $robots('' !== $label);
            $feed = $manager->archetype_shortcode(array('slug' => $slug));
            foreach (array('standard', 'wild', 'few-games', 'archived', 'hidden', 'password') as $key) {
                if (str_contains($feed, 'data-deck-id="' . $fixtures[$key] . '"') !== ($key === $label)) {
                    $failures[] = 'visible ' . $mode . ' ' . $key;
                }
            }
        }
        // A warmed XML list must also stop advertising a newly hidden last deck.
        wp_update_post(array('ID' => $fixtures['standard'], 'post_password' => wp_generate_password(12)));
        update_post_meta($fixtures['previous'], '_hs_deck_archived', '1');
        if ($sitemap() !== array($wild)) {
            $failures[] = 'the remaining wild deck must own the archive';
        }
        update_post_meta($fixtures['wild'], '_hide_from_feed', '1');
        $_GET = array();
        $robots(false);
        if ($sitemap()) {
            $failures[] = 'an archive without public decks cannot be listed';
        }
        update_post_meta($fixtures['few-games'], '_deck_games', '10');
        if ($sitemap() !== array(add_query_arg('hs_mode', 'tavern', $base))) {
            $failures[] = 'a deck at the game threshold must restore the archive';
        }
        update_post_meta($fixtures['few-games'], '_deck_games', '9');
        if ($sitemap()) {
            $failures[] = 'falling below the game threshold must unlist the archive';
        }
        update_post_meta($fixtures['few-games'], '_deck_games', '0');
        if ($sitemap() !== array(add_query_arg('hs_mode', 'tavern', $base))) {
            $failures[] = 'decks without statistics must remain eligible';
        }
        wp_set_object_terms($fixtures['few-games'], 'volnyj', 'deck_mode');
        if ($sitemap() !== array($wild) || apply_filters('indexpilot_canonical', $base, $context) !== $wild) {
            $failures[] = 'changing the only public mode must refresh the archive and sitemap together';
        }
    } finally {
        remove_action('indexpilot_schema_graph', array($module, 'schema'), 10);
        $singleton->setValue(null, $original);
        if ($prior_versions === null) {
            delete_option('indexpilot_deck_versions');
        } else {
            update_option('indexpilot_deck_versions', $prior_versions);
        }
        foreach ($fixtures as $id) {
            wp_delete_post($id, true);
        }
        wp_delete_term($term->term_id, 'deck_archetype');
        $GLOBALS['wp_filter']['wp_head'] = $head;
        $GLOBALS['wp_query'] = $prior;
        $GLOBALS['wp_the_query'] = $main;
        $_GET = $get;
        spl_autoload_unregister($load);
    }
    hs_integration_assert(!$failures, implode(' | ', $failures));
})($card_manager);

// Use the feed fixture's known cards and sideboards in a long article. Leave
// 500 kB for the theme and surrounding copy within a 1.8 MB HTML budget.
$article_id = $card_deck_ids[1];
$article_shortcode = '[hs_deck id="' . (int) $article_id . '"]';
update_post_meta($article_id, '_deck_code', $list_code);
update_post_meta($article_id, '_dust_cost', 0);
$article_card_path = static fn($path, $dbf) => 1000 === $dbf ? '/library/test-card/' : $path;
add_filter('hs_deck_card_path', $article_card_path, 20, 2);
$article_html = do_shortcode(str_repeat($article_shortcode, 152));
remove_filter('hs_deck_card_path', $article_card_path, 20);
hs_integration_assert(
    strlen($article_html) <= 1300000
        && substr_count($article_html, 'class="copy-code-btn" data-code="' . $list_code . '"') === 152
        && str_contains($article_html, 'href="/library/test-card/">Карта А</a>')
        && str_contains($article_html, 'Модуль А')
        && str_contains($article_html, 'Музыкант Б')
        && str_contains($article_html, '×3'),
    'article must fit every code and linked card list, including sideboards, before the HTML cutoff (' . strlen($article_html) . ' bytes)'
);
hs_integration_assert(
    !str_contains($article_html, 'data-dust=') && !str_contains($article_html, ' пыли'),
    'missing dust must not be presented as a free deck'
);

// The ten codes and the price labels on the corresponding December 2026 budget diagrams, in reading order.
$article_examples = array(
    array('AAECAZICBN3YB/zuB+X2B6f3Bw31gQfXlwfIrgeqrwfWwAffwAep2Af92QfK5wet9gep+AeggQicgggAAA==', '4 360 пыли'),
    array('AAECAf0EBLKHB4i+B63aB+H2Bw2zhwf5mwfopQeLsQfWsgfWvAeSxAesxgeqyQed2QeT2gf79Qe/jAgAAA==', '3 580 пыли'),
    array('AAECAfHhBALtnweI3QcOkeQEhfYEsvcE1J4G1uUGyIwHupUHopcH0q0H4rEH/78H9sEHrNoHptwHAAA=', '2 400 пыли'),
    array('AAECAR8EmacHmqcHm6cHhesHDamfBM6bB+6fB7TAB9faB9vaB8XwB4D2B5z2B532B572B6SBCNGICAAA', '4 640 пыли'),
    array('AAECAQcE4+YG69YHstgH3fEHDaWFB8eHB+iHB9CyB5XCB5vCB5zCB6ngB/vgB5L3B5v3B4f8B7WLCAAA', '4 640 пыли'),
    array('AAECAea5AwLTngbziQgO4fgF0J4G3v8GtpcH4rEH6LEHkr8Hlb8H1+kH+PwHqf0HvoEI6III+4kIAAA=', '4 480 пыли'),
    array('AAECAea5AwaYoASongbjyAeD2gen9wfziQgM4fgF0J4G3v8GtpcHzpsHm7AHlb8H1+kHqvoHqf0HvoEI+4kIAAA=', '5 000 пыли'),
    array('AAECAaoIBOCdB9DbB4jdB6f3Bw3t5gbIhwfOmweYrAexsAe1wAfJwAfI5Qe16AfX6Qfm/Qe3/gfA/wcAAA==', '4 300 пыли'),
    array('AAECAaoIBNPAB83bB9DbB+D2Bw2vnwTRmwfQnQfwqgf8rQe8sQfLtgfDwAfH2wfK2wfa3we3/gf1/wcAAA==', '4 800 пыли'),
    array('AAECAa0GAqiWB9z7Bw7FlAfkngfSrwebvweyxQevyQeT3wew3wfV4AfZ4Af04Afo8Qfh+gfk+gcAAA==', '4 540 пыли'),
);
foreach ($article_examples as [$article_code, $article_price]) {
    update_post_meta($article_id, '_deck_code', $article_code);
    $article_html = do_shortcode('[tape-deck id="' . (int) $article_id . '"]');
    hs_integration_assert(
        str_contains($article_html, $article_price)
            && str_contains($article_html, 'data-dust="' . str_replace(array(' ', 'пыли'), '', $article_price) . '"')
            && str_contains($article_html, 'data-code="' . $article_code . '"')
            && str_contains($article_html, 'readonly value="' . $article_code . '"'),
        'the article is missing the verified price (' . $article_price . ') or complete code for manual copying'
    );
}
update_post_meta($article_id, '_dust_cost', 4000);
hs_integration_assert(str_contains(do_shortcode($article_shortcode), '4 000 пыли'), 'a saved price must supersede the diagram');
delete_post_meta($article_id, '_dust_cost');
update_post_meta($article_id, '_deck_code', $list_code);
hs_integration_assert(!str_contains(do_shortcode($article_shortcode), ' пыли'), 'changing a deck must retire its diagram price');

// Decks embedded in another section (archetype pages) open their image in the site lightbox, not the feed modal.
$card_image_id = wp_insert_attachment(array('post_title' => 'Disposable deck image', 'post_mime_type' => 'image/png', 'post_status' => 'inherit'));
update_post_meta($card_image_id, '_wp_attached_file', '2026/12/deck-image-fixture.png');
wp_update_attachment_metadata($card_image_id, array('file' => '2026/12/deck-image-fixture.png', 'width' => 1200, 'height' => 800, 'sizes' => array()));
set_post_thumbnail($card_deck_ids[0], $card_image_id);
$card_embedded = apply_filters('hs_decks_embed', '', array('posts' => array($card_deck_ids[0])));
hs_integration_assert(
    (bool) preg_match('#<a class="deck-image-link" href="[^"]*deck-image-fixture\.png" data-hs-lightbox data-caption="[^"]+" aria-label="[^"]+"><img [^>]*src="[^"]*deck-image-fixture\.png"#', $card_embedded)
        && strpos($card_embedded, 'deck-img-clickable') === false,
    'embedded deck image must open in the site lightbox: ' . substr($card_embedded, 0, 300)
);
hs_integration_assert(strpos($card_render->invoke($card_manager, $card_deck_ids[0]), 'deck-img-clickable') !== false, 'feed deck image keeps the feed modal');

// Decks as rows in an article: always the list view, whatever view the reader saved in the feed.
$card_rows = do_shortcode('[hs_deck_group ids="' . implode(',', array_map('intval', $card_deck_ids)) . '" view="list"]');
hs_integration_assert(
    strpos($card_rows, 'class="hs-decks-container-server hs-view-list hs-deck-group-list" data-hs-decks-embed') !== false
        && substr_count($card_rows, 'class="deck-list-row"') === count($card_deck_ids)
        && strpos($card_rows, 'localStorage') === false
        && strpos($card_rows, 'hs-view-deckview') === false,
    'deck rows must keep the list view: ' . substr($card_rows, 0, 300)
);
update_post_meta($card_deck_ids[0], '_hs_deck_archived', '1');
hs_integration_assert(
    !str_contains(do_shortcode('[hs_deck id="' . (int) $card_deck_ids[0] . '"]'), 'data-code='),
    'the article shortcode leaked an archived code'
);
hs_integration_assert(
    substr_count(do_shortcode('[hs_deck_group ids="' . implode(',', array_map('intval', $card_deck_ids)) . '" view="list"]'), 'class="deck-list-row"') === count($card_deck_ids) - 1,
    'an archived deck must not appear among the rows'
);
delete_post_meta($card_deck_ids[0], '_hs_deck_archived');
hs_integration_assert(
    strpos(do_shortcode('[hs_deck_group ids="' . (int) $card_deck_ids[0] . '"]'), 'hs-deck-group-card') !== false,
    'a deck group without a view keeps its grid'
);
$card_embed_wrapped = apply_filters('hs_decks_embed', '', array('posts' => array($card_deck_ids[0]), 'wrap' => 'fixture'));
hs_integration_assert(
    strpos($card_embed_wrapped, 'hs-view-deckview fixture') !== false && strpos($card_embed_wrapped, 'localStorage') !== false,
    'an embed without a view follows the view saved in the feed'
);
delete_post_thumbnail($card_deck_ids[0]);
wp_delete_attachment($card_image_id, true);

remove_filter('pre_http_request', $card_api_stub, 10);
delete_option(Unified_HS_Hearthpulse_Archetypes::OPTION);
Unified_HS_Hearthpulse_Archetypes::flush_runtime_cache();
foreach ($card_deck_ids as $card_deck_id) {
    wp_delete_post($card_deck_id, true);
}
