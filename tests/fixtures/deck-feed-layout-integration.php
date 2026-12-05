<?php
/** Integration assertions for the server-rendered [hs_decks] feed layout. */

require_once WP_PLUGIN_DIR . '/wp-manacost-decks_old/unified-hs-plugins.php';
// The plugin stays inactive in this site; create the tables its write hooks log into.
Unified_HS_Deck_Activity_Log::install();
Unified_HS_Ad_Tracker::install();

$feed_manager = new HS_Decks_Manager();
if (!post_type_exists('hs_deck')) {
    $feed_manager->register_post_type();
    $feed_manager->register_taxonomies();
}

// Boosty card cadence: one card after every eighth deck.
$feed_ad_after = new ReflectionMethod($feed_manager, 'should_insert_feed_ad_after');
$feed_ad_slots = array();
for ($feed_index = 1; $feed_index <= 24; $feed_index++) {
    if ($feed_ad_after->invoke($feed_manager, $feed_index)) {
        $feed_ad_slots[] = $feed_index;
    }
}
hs_integration_assert($feed_ad_slots === array(8, 16, 24), 'feed ad card is not inserted after every eighth deck');

// Compact pagination window: edges, current ±1, a single skipped page is shown instead of an ellipsis.
$feed_pagination_items = new ReflectionMethod($feed_manager, 'get_feed_pagination_items');
foreach (array(
    array(1, 250, array(1, 2, 'gap', 250)),
    array(4, 250, array(1, 2, 3, 4, 5, 'gap', 250)),
    array(6, 250, array(1, 'gap', 5, 6, 7, 'gap', 250)),
    array(250, 250, array(1, 'gap', 249, 250)),
    array(3, 4, array(1, 2, 3, 4)),
    array(1, 1, array(1)),
) as $feed_case) {
    hs_integration_assert(
        $feed_pagination_items->invoke($feed_manager, $feed_case[0], $feed_case[1]) === $feed_case[2],
        'feed pagination window is wrong for page ' . $feed_case[0] . ' of ' . $feed_case[1]
    );
}

$feed_pagination = new ReflectionMethod($feed_manager, 'render_decks_feed_pagination');
$feed_first_page = $feed_pagination->invoke($feed_manager, 1, 3, 40, 16);
hs_integration_assert(
    (bool) preg_match('/class="hs-page-btn hs-page-step hs-page-prev" data-page="1"\s+disabled/', $feed_first_page),
    'first feed page does not disable the previous-page step'
);
hs_integration_assert(
    strpos($feed_first_page, 'data-page="2" aria-current') === false
        && strpos($feed_first_page, 'class="hs-page-btn active" data-page="1" aria-current="page"') !== false,
    'current feed page is not marked'
);
$feed_last_page = $feed_pagination->invoke($feed_manager, 3, 3, 40, 16);
hs_integration_assert(
    (bool) preg_match('/class="hs-page-btn hs-page-step hs-page-next" data-page="3"\s+disabled/', $feed_last_page),
    'last feed page does not disable the next-page step'
);

// Deck fixtures for card and feed rendering.
add_filter('hs_decks_disable_filtering', '__return_true');
$feed_deck_ids = array();
for ($feed_index = 1; $feed_index <= 9; $feed_index++) {
    $feed_deck_id = wp_insert_post(array(
        'post_type' => 'hs_deck',
        'post_status' => 'publish',
        'post_title' => 'Integration Feed Deck ' . $feed_index,
        'post_date' => gmdate('Y-m-d H:i:s', time() - ($feed_index * HOUR_IN_SECONDS)),
    ), true);
    hs_integration_assert(!is_wp_error($feed_deck_id), 'feed deck fixture was not created');
    update_post_meta($feed_deck_id, '_deck_source_url', 'https://hearthstone-decks.net/integration-feed-source-' . $feed_index . '/');
    update_post_meta($feed_deck_id, '_hide_from_feed', '0');
    $feed_deck_ids[] = $feed_deck_id;
}
if (!term_exists('voin', 'deck_class')) {
    wp_insert_term('Воин', 'deck_class', array('slug' => 'voin'));
}
wp_set_object_terms($feed_deck_ids[0], 'voin', 'deck_class');

$feed_card = new ReflectionMethod($feed_manager, 'render_deck_card');
$feed_card_html = $feed_card->invoke($feed_manager, $feed_deck_ids[0]);
hs_integration_assert(
    strpos($feed_card_html, 'Integration Feed Deck 1') !== false,
    'deck card fixture did not render'
);
hs_integration_assert(
    strpos($feed_card_html, 'integration-feed-source') === false && strpos($feed_card_html, 'deck-source') === false,
    'deck card still links to the deck source'
);

$feed_html = do_shortcode('[hs_decks deck="16"]');
foreach (array(
    'id="hs-decks-filter-form"',
    'id="deck-search"',
    'id="filter-period"',
    'id="filter-sort"',
    'id="filter-games"',
    'id="filter-winrate"',
    'id="filter-dust"',
    'id="filter-archetype"',
    'id="filter-streamer"',
    'id="filter-source"',
    'id="hs-advanced-toggle"',
    'id="hs-filter-reset"',
    'id="hs-filters-count"',
    'type="radio" name="hs_class" value=""',
    'type="radio" name="hs_mode" value=""',
    'id="decks-grid"',
    'id="hs-load-more"',
) as $feed_contract) {
    hs_integration_assert(strpos($feed_html, $feed_contract) !== false, 'feed filter contract is missing ' . $feed_contract);
}
hs_integration_assert(strpos($feed_html, 'integration-feed-source') === false, 'feed cards still link to the deck source');
hs_integration_assert(
    (bool) preg_match('#name="hs_class" value="voin"[^>]*><span class="hs-chip-body"><img class="hs-chip-icon" src="[^"]+/assets/images/classes/warrior\.webp"#', $feed_html),
    'class filter chip has no bundled class icon'
);

$feed_ad_offset = strpos($feed_html, 'hs-decks-ad-card');
hs_integration_assert(substr_count($feed_html, 'class="deck-card hs-decks-ad-card') === 1, 'nine decks must render exactly one feed ad card');
hs_integration_assert(
    $feed_ad_offset !== false && substr_count(substr($feed_html, 0, $feed_ad_offset), 'data-deck-id="') === 8,
    'feed ad card is not placed after the eighth deck'
);

// Twitch: directory sync through the Data API, link from deck meta or the directory, never guessed from a name.
hs_integration_assert(Unified_HS_Twitch_Directory::sanitize_login(' PizzaHS ') === 'pizzahs', 'twitch login is not normalized');
foreach (array('ab', 'bad login', 'x/../y', str_repeat('a', 26)) as $twitch_bad_login) {
    hs_integration_assert(Unified_HS_Twitch_Directory::sanitize_login($twitch_bad_login) === '', 'invalid twitch login accepted: ' . $twitch_bad_login);
}
$twitch_api_calls = array();
$twitch_api_mode = 'ok';
$twitch_api_stub = function ($preempt, $args, $url) use (&$twitch_api_calls, &$twitch_api_mode) {
    if (strpos($url, 'https://api.kolodahearthstone.com/v1/hsguru/streamers') !== 0) {
        return $preempt;
    }
    $twitch_api_calls[] = $url;
    if ($twitch_api_mode === 'fail') {
        return new WP_Error('http_request_failed', 'stubbed outage');
    }
    return array(
        'headers' => array('content-type' => 'application/json'),
        'body' => wp_json_encode(array('data' => array(
            array('display_name' => 'PizzaHS', 'login' => 'pizzahs'),
            array('display_name' => '小苏雨', 'login' => 'xiaosuyu_hs'),
            array('display_name' => 'Broken', 'login' => 'bad login/<x>'),
        ))),
        'response' => array('code' => 200, 'message' => 'OK'),
        'cookies' => array(),
        'filename' => null,
    );
};
add_filter('pre_http_request', $twitch_api_stub, 10, 3);
delete_option(Unified_HS_Twitch_Directory::OPTION);
Unified_HS_Twitch_Directory::flush_runtime_cache();
$twitch_cache_before = HS_Decks_Manager::get_decks_cache_version();
hs_integration_assert(Unified_HS_Twitch_Directory::refresh() === true, 'twitch directory refresh failed');
hs_integration_assert(count($twitch_api_calls) === 1 && strpos($twitch_api_calls[0], 'limit=100') !== false, 'twitch directory must read one short page');
hs_integration_assert(HS_Decks_Manager::get_decks_cache_version() > $twitch_cache_before, 'a new twitch directory must refresh cached feed html');
hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name('pizzahs') === 'pizzahs', 'directory login lookup failed');
hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name('小苏雨') === 'xiaosuyu_hs', 'directory display name lookup failed');
hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name('Broken') === '', 'directory kept an invalid login');
// An outage keeps the last good directory.
$twitch_api_mode = 'fail';
// Drop the fresh API cache so the next refresh really reaches the failing endpoint.
delete_transient('hs_koloda_' . hash('sha256', 'https://api.kolodahearthstone.com/v1/hsguru/streamers?limit=100&offset=0'));
hs_integration_assert(Unified_HS_Twitch_Directory::refresh() === false, 'failed twitch refresh must report failure');
Unified_HS_Twitch_Directory::flush_runtime_cache();
hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name('PizzaHS') === 'pizzahs', 'failed twitch refresh wiped the directory');
remove_filter('pre_http_request', $twitch_api_stub, 10);

update_post_meta($feed_deck_ids[0], '_deck_streamer', 'PizzaHS');
update_post_meta($feed_deck_ids[1], '_deck_streamer', 'OtsunaTV');
update_post_meta($feed_deck_ids[1], '_deck_twitch_login', 'OtsunaTV');
update_post_meta($feed_deck_ids[2], '_deck_streamer', 'Domi2004');
$twitch_directory_card = $feed_card->invoke($feed_manager, $feed_deck_ids[0]);
hs_integration_assert(
    (bool) preg_match('#<a class="deck-streamer-twitch" href="https://www\.twitch\.tv/pizzahs" target="_blank" rel="noopener noreferrer nofollow"><svg class="deck-twitch-icon"[^>]*aria-hidden="true"#', $twitch_directory_card)
        && strpos($twitch_directory_card, '<span class="deck-streamer-name">PizzaHS</span>') !== false
        && strpos($twitch_directory_card, 'канал на Twitch (откроется в новой вкладке)') !== false,
    'directory streamer has no accessible twitch link'
);
hs_integration_assert(
    strpos($feed_card->invoke($feed_manager, $feed_deck_ids[1]), 'href="https://www.twitch.tv/otsunatv"') !== false,
    'deck twitch meta does not link the channel'
);
$twitch_unknown_card = $feed_card->invoke($feed_manager, $feed_deck_ids[2]);
hs_integration_assert(
    strpos($twitch_unknown_card, 'Domi2004') !== false && strpos($twitch_unknown_card, 'twitch.tv') === false,
    'an unknown player must not get a guessed twitch link'
);

// Filters: thematic tags only, searchable streamer and archetype fields, readable sources, visible active filters.
foreach (array(
    array('deck_streamer', 'PizzaHS', 'pizzahs'),
    array('deck_custom_tag', 'PizzaHS', 'pizzahs-tag'),
    array('deck_custom_tag', 'randal_22 (Score: 39-16-1)', 'randal-22-score'),
    array('deck_custom_tag', 'комбо', 'kombo'),
    array('deck_source', 'hsguru.com', 'hsguru-com'),
    array('deck_archetype', 'Coin Rogue', 'coin-rogue'),
) as $feed_term) {
    if (!term_exists($feed_term[2], $feed_term[0])) {
        wp_insert_term($feed_term[1], $feed_term[0], array('slug' => $feed_term[2]));
    }
    wp_set_object_terms($feed_deck_ids[3], $feed_term[2], $feed_term[0], true);
}
$feed_filter_read = new ReflectionMethod($feed_manager, 'read_deck_feed_filters');
$feed_by_name = $feed_filter_read->invoke($feed_manager, array(), array('hs_streamer' => 'pizzaHS', 'hs_archetype' => 'Coin Rogue'));
hs_integration_assert($feed_by_name['streamer'] === 'pizzahs', 'streamer typed by name does not resolve to its term');
hs_integration_assert($feed_by_name['archetype'] === 'coin-rogue', 'archetype typed by name does not resolve to its term');
$feed_by_slug = $feed_filter_read->invoke($feed_manager, array(), array('hs_streamer' => 'pizzahs'));
hs_integration_assert($feed_by_slug['streamer'] === 'pizzahs', 'old streamer slug links stopped working');

$_GET = array('hs_streamer' => 'pizzahs', 'hs_games_min' => '20', 'hs_tags' => 'kombo');
$feed_filtered_html = do_shortcode('[hs_decks deck="16"]');
$_GET = array();
hs_integration_assert(
    strpos($feed_filtered_html, 'data-tag="kombo"') !== false
        && strpos($feed_filtered_html, 'data-tag="pizzahs-tag"') === false
        && strpos($feed_filtered_html, 'data-tag="randal-22-score"') === false,
    'tag filter still lists player names or service tags'
);
hs_integration_assert(
    (bool) preg_match('#<input type="search" id="filter-streamer" name="hs_streamer" list="hs-streamer-options" value="PizzaHS"#', $feed_filtered_html)
        && strpos($feed_filtered_html, '<option value="PizzaHS" data-slug="pizzahs"></option>') !== false,
    'streamer filter is not a searchable field with the selected name'
);
hs_integration_assert(
    strpos($feed_filtered_html, 'list="hs-archetype-options"') !== false
        && strpos($feed_filtered_html, '<option value="Coin Rogue" data-slug="coin-rogue"></option>') !== false,
    'archetype filter is not a searchable field'
);
hs_integration_assert(
    (bool) preg_match('#<option value="hsguru-com"[^>]*>HSGuru</option>#', $feed_filtered_html),
    'source filter shows a domain instead of the source name'
);
hs_integration_assert(
    (bool) preg_match('#<div class="hs-active-filters" id="hs-active-filters" role="group" aria-label="Выбранные фильтры">#', $feed_filtered_html)
        && strpos($feed_filtered_html, 'data-clear="streamer"><span>Стример: PizzaHS</span>') !== false
        && strpos($feed_filtered_html, 'data-clear="games"><span>Игр от 20</span>') !== false
        && strpos($feed_filtered_html, 'data-clear="tag" data-value="kombo"><span>Тег: комбо</span>') !== false,
    'active advanced filters are not listed'
);
hs_integration_assert(
    (bool) preg_match('#<div class="hs-active-filters" id="hs-active-filters" role="group" aria-label="Выбранные фильтры" hidden></div>#', $feed_html),
    'active filter row must stay hidden without advanced filters'
);

remove_filter('hs_decks_disable_filtering', '__return_true');
foreach ($feed_deck_ids as $feed_deck_id) {
    wp_delete_post($feed_deck_id, true);
}
delete_option(Unified_HS_Twitch_Directory::OPTION);
Unified_HS_Twitch_Directory::flush_runtime_cache();
