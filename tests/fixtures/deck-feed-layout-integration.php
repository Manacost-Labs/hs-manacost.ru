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

// Managed feed ad cadence: one slot after every eighth deck (no built-in Boosty fallback).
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

$feed_original_user = get_current_user_id();
add_shortcode('hs_warm_marker', static fn() => '<span>Warm feed marker</span><a href="' . esc_url(home_url('/deck/example/')) . '">Deck</a>');
update_post_meta($feed_deck_ids[0], '_use_feed_shortcode', '1');
update_post_meta($feed_deck_ids[0], '_feed_shortcode', '[hs_warm_marker]');
try {
    hs_integration_assert(!did_action('hs_decks_shortcode_called'), 'cold CLI test already rendered a shortcode');
    hs_integration_assert(!$feed_manager->warm_public_feed('voin'), 'logged-in feed warm accepted');
    wp_set_current_user(0);
    hs_integration_assert(!$feed_manager->warm_public_feed('unknown-class'), 'noncanonical feed accepted');
    hs_integration_assert($feed_manager->warm_public_feed('voin'), 'anonymous feed was not persisted');
    $feed_filters = HS_Decks_Feed_Filters::read(array(), array('hs_class' => 'voin'));
    $feed_render = new ReflectionMethod($feed_manager, 'render_decks_feed');
    $feed_per_page = (int) get_option('hs_decks_per_page', HS_Decks_Manager::DEFAULT_PER_PAGE);
    $feed_cache_key = null;
    $feed_result = $feed_render->invokeArgs($feed_manager, array($feed_filters, $feed_per_page, array(), &$feed_cache_key));
    hs_integration_assert(str_starts_with($feed_cache_key, 'hs_decks_server_'), 'unexpected feed cache namespace');
    hs_integration_assert(get_transient($feed_cache_key) === $feed_result, 'visitor result differs from the server cache');
    hs_integration_assert(!str_contains($feed_result['html'], 'deck-single'), 'CLI cached single-deck markup in a feed');
    hs_integration_assert(str_contains($feed_result['html'], '<span>Warm feed marker</span>'), 'CLI skipped the feed shortcode');
    // Both public hosts share the same transients. The first visitor must not choose the links for both.
    $feed_ajax = new ReflectionMethod($feed_manager, 'get_filter_decks_ajax_cache_key');
    $feed_primary_ajax = $feed_ajax->invoke($feed_manager, $feed_filters, $feed_per_page);
    $feed_mirror = static fn($url) => 'https://mirror.example' . wp_parse_url($url, PHP_URL_PATH);
    add_filter('home_url', $feed_mirror);
    try {
        $feed_other = $feed_render->invoke($feed_manager, $feed_filters, $feed_per_page);
        hs_integration_assert(str_contains($feed_other['html'], 'https://mirror.example/deck/example/'), 'mirror got primary deck links from the shared feed cache');
        hs_integration_assert($feed_primary_ajax !== $feed_ajax->invoke($feed_manager, $feed_filters, $feed_per_page), 'filter responses can leak deck links between hosts');
    } finally {
        remove_filter('home_url', $feed_mirror);
    }
    $feed_again = $feed_render->invoke($feed_manager, $feed_filters, $feed_per_page);
    hs_integration_assert(str_contains($feed_again['html'], home_url('/deck/example/')) && !str_contains($feed_again['html'], 'mirror.example'), 'primary feed now sends readers to the mirror');
} finally {
    wp_set_current_user($feed_original_user);
    remove_shortcode('hs_warm_marker');
    delete_post_meta($feed_deck_ids[0], '_use_feed_shortcode');
    delete_post_meta($feed_deck_ids[0], '_feed_shortcode');
}

// Random rows use the card renderer without the feed form, pagination or promotional slots.
$feed_filter_scans = 0;
$feed_watch_scans = static function ($query) use (&$feed_filter_scans) {
    if ($query->get('post_type') === 'hs_deck' && $query->get('fields') === 'ids' && $query->get('orderby') === 'ID') {
        ++$feed_filter_scans;
    }
};
add_action('pre_get_posts', $feed_watch_scans);
foreach (array('[hs_decks_random count="2" class="voin"]', '[hs_decks random_row="2" class="voin"]') as $feed_random) {
    $feed_row = do_shortcode($feed_random);
    hs_integration_assert(
        str_contains($feed_row, 'data-random-columns="2"')
            && str_contains($feed_row, 'Integration Feed Deck 1')
            && !str_contains($feed_row, 'Integration Feed Deck 2')
            && !str_contains($feed_row, 'hs-decks-filter-form')
            && !str_contains($feed_row, 'hs-load-more')
            && !str_contains($feed_row, 'hs-ad-deck-card'),
        'random rows must only show matching deck cards'
    );
}
remove_action('pre_get_posts', $feed_watch_scans);
hs_integration_assert($feed_filter_scans === 0, 'a random row scanned decks for an unused filter form');

// Sites that still consume the old filter options can continue setting a scan limit.
$feed_limits = array();
$feed_limit_callback = static function ($limit) use (&$feed_limits) {
    $feed_limits[] = $limit;
    return 5;
};
add_filter('hs_decks_tag_scan_max_posts', $feed_limit_callback);
$feed_row_date = gmdate('d.m.Y', time() - DAY_IN_SECONDS * 3);
$feed_dated_row = do_shortcode('[hs_decks_random count="1" class="voin" time="' . $feed_row_date . '"]');
remove_filter('hs_decks_tag_scan_max_posts', $feed_limit_callback);
hs_integration_assert($feed_limits === array(2000) && str_contains($feed_dated_row, 'Integration Feed Deck 1'), 'a legacy tag scan subscriber or the date filter was ignored');
hs_integration_assert(
    str_contains(do_shortcode('[hs_decks_random class="voin" time="01.01.2015,31.12.2015"]'), 'Колоды не найдены'),
    'a random row must respect its date range'
);
update_post_meta($feed_deck_ids[0], '_exclude_from_random', '1');
hs_integration_assert(
    str_contains(do_shortcode('[hs_decks_random count="1" class="voin"]'), 'Колоды не найдены'),
    'random rows must respect the exclusion flag'
);
delete_post_meta($feed_deck_ids[0], '_exclude_from_random');

$feed_saved_query = $_GET;
foreach (array('likes', 'dislikes') as $feed_legacy_sort) {
    $_GET = array('hs_sort' => $feed_legacy_sort);
    $feed_legacy_html = do_shortcode('[hs_decks deck="2"]');
    hs_integration_assert(
        (bool) preg_match('#<option value="date" selected=[\'"]selected[\'"]>Сначала новые</option>#', $feed_legacy_html)
            && str_contains($feed_legacy_html, 'href="/hearthstone-top-decks/?hs_page=2"')
            && !str_contains($feed_legacy_html, 'hs_sort=' . $feed_legacy_sort),
        'old ' . $feed_legacy_sort . ' links must select newest first and paginate without the retired sort'
    );
}
$_GET = $feed_saved_query;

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
hs_integration_assert(
    (bool) preg_match('#<form [^>]*id="hs-decks-filter-form"[^>]*method="get"[^>]*>(.*?)</form>#s', $feed_html, $filter_form)
        && (bool) preg_match('#<noscript>\s*<button [^>]*type="submit"[^>]*>Применить фильтры</button>\s*</noscript>#', $filter_form[1])
        && !str_contains($filter_form[1], 'name="hs_page"'),
    'Without scripts, applying the chosen deck filters must start at the first page'
);
hs_integration_assert(
    wp_style_is('hs-tool-controls', 'enqueued')
        && in_array('hs-decks-front', wp_styles()->registered['hs-tool-controls']->deps, true),
    'The deck filter controls must load after the feed stylesheet'
);
foreach (array(
    'id="hs-decks-filter-form"',
    'id="deck-search"',
    'id="filter-rank" name="hs_rank"',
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
    'class="hs-chip-row" data-hs-modes',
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
hs_integration_assert(
    str_contains($feed_html, 'id="hs-advanced-toggle" aria-expanded="false" aria-controls="hs-advanced-filters"')
        && (bool) preg_match('#<div class="hs-advanced-filters" id="hs-advanced-filters"[^>]* hidden>.*id="filter-period"#s', $feed_html)
        && (bool) preg_match('#id="hs-filter-reset" hidden>#', $feed_html),
    'the rare filters must start closed, and without a chosen filter there is nothing to reset'
);

hs_integration_assert(
    strpos($feed_html, 'hs-decks-ad-card') === false && strpos($feed_html, 'boosty-feed-banner') === false,
    'feed without a managed ad creative must not render the built-in Boosty card'
);

$feed_managed_ad = static function ($html, $slot) {
    return '<article class="deck-card hs-decks-ad-card hs-ad-deck-card" data-ad-slot="' . absint($slot) . '">Managed</article>';
};
$feed_managed_salt = static function () {
    return 'test-managed-feed-card';
};
$feed_visitor = get_current_user_id();
wp_set_current_user(0);
try {
    add_filter('hs_decks_feed_ad_card_html', $feed_managed_ad, 10, 2);
    add_filter('hs_decks_feed_ad_cache_salt', $feed_managed_salt);
    $feed_with_ad_html = do_shortcode('[hs_decks deck="16"]');
    $feed_without_ad_html = do_shortcode('[hs_decks deck="16" ads="0"]');
    hs_integration_assert(!str_contains($feed_without_ad_html, 'hs-decks-ad-card'), 'a cached ad leaked into an ads="0" feed');
    hs_integration_assert(
        str_contains(do_shortcode('[hs_decks deck="16"]'), 'hs-decks-ad-card'),
        'ads="0" disabled the next public feed'
    );
    add_filter('hs_decks_feed_ads_enabled', '__return_false');
    hs_integration_assert(
        !str_contains(do_shortcode('[hs_decks deck="16"]'), 'hs-decks-ad-card'),
        'a cache hit bypassed the ad visibility filter'
    );
    $feed_ad_offset = strpos($feed_with_ad_html, 'hs-decks-ad-card');
    hs_integration_assert(substr_count($feed_with_ad_html, 'class="deck-card hs-decks-ad-card') === 1, 'nine decks with a managed creative must render exactly one feed ad card');
    hs_integration_assert(
        $feed_ad_offset !== false && substr_count(substr($feed_with_ad_html, 0, $feed_ad_offset), 'data-deck-id="') === 8,
        'managed feed ad card is not placed after the eighth deck'
    );

    // The same query can be displayed on the main feed and on an archive. Pagination must keep its own path.
    $feed_links_filters = HS_Decks_Feed_Filters::read(array(), array());
    $feed_links_key = null;
    $feed_links = $feed_render->invokeArgs($feed_manager, array($feed_links_filters, 2, array(), &$feed_links_key));
    hs_integration_assert(get_transient($feed_links_key) === $feed_links, 'link isolation must run with a populated visitor cache');
    $feed_archive = $feed_render->invoke($feed_manager, $feed_links_filters, 2, array('_pagination_base' => '/deck-archetype/example/'));
    hs_integration_assert(
        str_contains($feed_archive['pagination'], '/deck-archetype/example/?hs_page=2')
            && !str_contains($feed_links['pagination'], '/deck-archetype/example/'),
        'a cache hit redirected archive pagination to the main feed'
    );
} finally {
    remove_filter('hs_decks_feed_ads_enabled', '__return_false');
    remove_filter('hs_decks_feed_ad_card_html', $feed_managed_ad, 10);
    remove_filter('hs_decks_feed_ad_cache_salt', $feed_managed_salt);
    wp_set_current_user($feed_visitor);
}

// Twitch: directory sync through the Data API, link from deck meta or the directory, never guessed from a name.
hs_integration_assert(Unified_HS_Twitch_Directory::sanitize_login(' PizzaHS ') === 'pizzahs', 'twitch login is not normalized');
foreach (array('ab', 'bad login', 'x/../y', str_repeat('a', 26)) as $twitch_bad_login) {
    hs_integration_assert(Unified_HS_Twitch_Directory::sanitize_login($twitch_bad_login) === '', 'invalid twitch login accepted: ' . $twitch_bad_login);
}
$twitch_api_calls = array();
$twitch_api_mode = 'ok';
$twitch_api_stub = function ($preempt, $args, $url) use (&$twitch_api_calls, &$twitch_api_mode) {
    if ($url === 'https://api.kolodahearthstone.com/datasets/hsreplay_streamer_decks') {
        // HSReplay is optional: a failure must not block the HSGuru directory.
        if ($twitch_api_mode === 'fail') {
            return new WP_Error('http_request_failed', 'stubbed outage');
        }
        return array(
            'headers' => array('content-type' => 'application/json'),
            'body' => wp_json_encode(array('data' => array('structured' => array('rows' => array(
                array('streamer' => 'FilFeel', 'streamer_login' => 'filfeel'),
                array('streamer' => 'Evil', 'streamer_login' => 'evil login'),
            ))))),
            'response' => array('code' => 200, 'message' => 'OK'),
            'cookies' => array(),
            'filename' => null,
        );
    }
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
// A login the import sent for a published deck also joins the directory.
update_post_meta($feed_deck_ids[4], '_deck_streamer', 'SiteOnlyStreamer');
update_post_meta($feed_deck_ids[4], '_deck_twitch_login', 'siteonly_tv');
delete_option(Unified_HS_Twitch_Directory::OPTION);
Unified_HS_Twitch_Directory::flush_runtime_cache();
$twitch_cache_before = HS_Decks_Manager::get_decks_cache_version();
hs_integration_assert(Unified_HS_Twitch_Directory::refresh() === true, 'twitch directory refresh failed');
hs_integration_assert(
    count($twitch_api_calls) === 1 && $twitch_api_calls[0] === 'https://api.kolodahearthstone.com/v1/hsguru/streamers?limit=100&offset=0',
    'twitch directory must read one short page'
);
hs_integration_assert(HS_Decks_Manager::get_decks_cache_version() > $twitch_cache_before, 'a new twitch directory must refresh cached feed html');
hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name('pizzahs') === 'pizzahs', 'directory login lookup failed');
hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name('小苏雨') === 'xiaosuyu_hs', 'directory display name lookup failed');
hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name('Broken') === '', 'directory kept an invalid login');
hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name('FilFeel') === 'filfeel', 'HSReplay streamers are missing from the directory');
foreach (array('FilFeelHS', 'filfeel_hs', 'FilFeel-TV') as $twitch_alias) {
    hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name($twitch_alias) === 'filfeel', 'streamer name with a suffix does not match: ' . $twitch_alias);
}
hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name('FilFeelPro') === '', 'an unknown name variant must not match');
hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name('Evil') === '', 'invalid HSReplay login accepted');
hs_integration_assert(Unified_HS_Twitch_Directory::login_for_name('SiteOnlyStreamer') === 'siteonly_tv', 'site deck logins are missing from the directory');
hs_integration_assert(
    Unified_HS_Twitch_Directory::build_compact_index(array('ab_cd' => 'login_one', 'abcd' => 'login_two', 'zeta_x' => 'zeta_x')) === array('zetax' => 'zeta_x'),
    'a compact name shared by different logins must be dropped'
);
// An outage keeps the last good directory.
$twitch_api_mode = 'fail';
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

// Filters: Russian thematic tags only, style row, searchable streamer and archetype fields, readable sources, visible active filters.
foreach (array(
    array('deck_streamer', 'PizzaHS', 'pizzahs'),
    array('deck_custom_tag', 'PizzaHS', 'pizzahs-tag'),
    array('deck_custom_tag', 'randal_22 (Score: 39-16-1)', 'randal-22-score'),
    array('deck_custom_tag', 'Levik', 'levik-tag'),
    array('deck_custom_tag', 'комбо', 'kombo'),
    array('deck_custom_tag', 'милл', 'mill-tag'),
    array('deck_source', 'hsguru.com', 'hsguru-com'),
    array('deck_archetype', 'Coin Rogue', 'coin-rogue'),
) as $feed_term) {
    if (!term_exists($feed_term[2], $feed_term[0])) {
        wp_insert_term($feed_term[1], $feed_term[0], array('slug' => $feed_term[2]));
    }
    wp_set_object_terms($feed_deck_ids[3], $feed_term[2], $feed_term[0], true);
}
$feed_by_name = HS_Decks_Feed_Filters::read(array(), array('hs_streamer' => 'pizzaHS', 'hs_archetype' => 'Coin Rogue'));
hs_integration_assert($feed_by_name['streamer'] === 'pizzahs', 'streamer typed by name does not resolve to its term');
hs_integration_assert($feed_by_name['archetype'] === 'coin-rogue', 'archetype typed by name does not resolve to its term');
$feed_by_slug = HS_Decks_Feed_Filters::read(array(), array('hs_streamer' => 'pizzahs'));
hs_integration_assert($feed_by_slug['streamer'] === 'pizzahs', 'old streamer slug links stopped working');

$_GET = array('hs_streamer' => 'pizzahs', 'hs_games_min' => '20', 'hs_tags' => 'kombo,mill-tag', 'hs_dust_max' => '9000');
$feed_filtered_html = do_shortcode('[hs_decks deck="16"]');
$_GET = array('hs_dust_max' => '7000');
$feed_budget_html = do_shortcode('[hs_decks deck="16"]');
$_GET = array();
hs_integration_assert(
    strpos($feed_filtered_html, 'data-tag="mill-tag"') !== false
        && strpos($feed_filtered_html, 'data-tag="pizzahs-tag"') === false
        && strpos($feed_filtered_html, 'data-tag="levik-tag"') === false
        && strpos($feed_filtered_html, 'data-tag="randal-22-score"') === false,
    'tag filter still lists player names, nicknames or service tags'
);
hs_integration_assert(
    (bool) preg_match('#<div class="hs-filter-chips hs-filter-chips--styles" role="group" aria-labelledby="hs-filter-style-label">#', $feed_filtered_html)
        && strpos($feed_filtered_html, '<button type="button" class="tag-filter-btn hs-style-chip active" data-tag="kombo" aria-pressed="true">Комбо</button>') !== false
        && substr_count($feed_filtered_html, 'data-tag="kombo"') === 1,
    'style row does not show the chosen style once as a pressed toggle'
);
hs_integration_assert(
    (bool) preg_match('#class="hs-style-chip hs-budget-chip" data-dust="7000" aria-pressed="false"#', $feed_filtered_html)
        && (bool) preg_match('#class="hs-style-chip hs-budget-chip active" data-dust="7000" aria-pressed="true"#', $feed_budget_html)
        && str_contains($feed_budget_html, '<noscript><span class="hs-filter-summary">Пыль до 7 000</span></noscript>')
        && str_contains($feed_budget_html, 'data-clear="dust"><span>Пыль до 7 000</span>'),
    'budget toggle does not follow the dust filter'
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
        && strpos($feed_filtered_html, 'data-clear="tag" data-value="mill-tag"><span>Тег: милл</span>') !== false
        && strpos($feed_filtered_html, 'data-clear="dust"><span>Пыль до 9 000</span>') !== false
        && (bool) preg_match('#<noscript><span class="hs-filter-summary">[^<]*Стример: PizzaHS[^<]*Тег: милл[^<]*</span></noscript>#u', $feed_filtered_html)
        && str_contains($feed_filtered_html, '<noscript><a class="hs-filter-link" href="?">Сбросить фильтры</a></noscript>')
        && str_contains($feed_filtered_html, 'data-clear="tag" data-value="kombo"><span>Стиль: Комбо</span>'),
    'the row of chosen filters must name everything from the closed panel'
);

// A clean class path would reapply that class on the next GET, including on reset.
$feed_route_class = static fn() => 'voin';
add_filter('hs_decks_route_class', $feed_route_class, 99);
$feed_class_html = do_shortcode('[hs_decks deck="16"]');
remove_filter('hs_decks_route_class', $feed_route_class, 99);
hs_integration_assert(
    (bool) preg_match('#<form [^>]*id="hs-decks-filter-form"[^>]*action="/hearthstone-top-decks/"#', $feed_class_html)
        && str_contains($feed_class_html, '<noscript><a class="hs-filter-link" href="/hearthstone-top-decks/">Сбросить фильтры</a></noscript>'),
    'Class feed reset and native submission must drop the class path'
);

// Auto tags: style from the title and archetype, Reno from a singleton list, budget from dust.
$auto_varint = static function ($value) {
    $out = '';
    do {
        $byte = $value & 0x7f;
        $value >>= 7;
        $out .= chr($value ? $byte | 0x80 : $byte);
    } while ($value);
    return $out;
};
$auto_code = static function (array $singles, array $doubles = array()) use ($auto_varint) {
    $raw = "\0\1" . $auto_varint(2) . $auto_varint(1) . $auto_varint(893) . $auto_varint(count($singles));
    foreach ($singles as $dbf_id) {
        $raw .= $auto_varint($dbf_id);
    }
    $raw .= $auto_varint(count($doubles));
    foreach ($doubles as $dbf_id) {
        $raw .= $auto_varint($dbf_id);
    }
    return base64_encode($raw . $auto_varint(0));
};
foreach (array(
    array('Рено Маг', array(), 0, '', array('рено')),
    array('OTK Paladin', array(), 0, '', array('комбо', 'отк')),
    array('Control Warrior', array(), 5000, '', array('контроль', 'бюджетная')),
    array('Контоль ДК', array(), 0, '', array('контроль')),
    array('Questline Mage', array(), 0, '', array('квестлайн')),
    array('Quest Hunter', array(), 0, '', array('квест')),
    array('Пират Охотник на демонов', array(), 0, '', array('агро')),
    array('Midrange Hunter', array(), 0, '', array('темп')),
    array('Bigger Spell Mage', array(), 0, '', array()),
    array('Faceless Priest', array(), 0, '', array()),
    array('Face Hunter', array(), 0, '', array('агро')),
    array('Coin Rogue', array('Coin Rogue'), 12000, '', array()),
    array('Рогалик', array('Mecha\'thun Druid'), 0, '', array("меха'ктун")),
    array('Coin Rogue', array(), 0, $auto_code(range(1000, 1029)), array('рено')),
    array('Coin Rogue', array(), 0, $auto_code(range(1000, 1027), array(1028)), array()),
) as $auto_case) {
    $auto_tags = Unified_HS_Auto_Tags::tags_for($auto_case[0], $auto_case[1], $auto_case[2], $auto_case[3]);
    hs_integration_assert($auto_tags === $auto_case[4], 'auto tags for ' . $auto_case[0] . ' are ' . implode(', ', $auto_tags));
}

// The same neutral title must produce different tags when only the main deck changes.
// Seed the local card cache, so the real decoder and classifier run without a generator DB.
$style_card = static function ($id, $mana, $type, $mechanics = '', $description = '', $card_id = '') {
    wp_cache_set($id, array(
        'dbf' => $id, 'mana' => (string) $mana, 'type' => $type, 'mechanics' => $mechanics,
        'description' => $description, 'card_id' => $card_id ?: 'TEST_' . $id,
    ), 'hs_deck_card_roles_v1');
};
for ($i = 0; $i < 15; $i++) {
    $style_card(800001 + $i, $i < 5 ? 1 : 2, 'Minion');
    $style_card(810001 + $i, $i < 4 ? 2 : 4, 'MINION');
    $style_card(820001 + $i, $i < 10 ? 3 : 7, 'SPELL', $i < 4 ? 'LIFESTEAL' : '', $i >= 12 ? 'Наносит 5 ед. урона всем существам.' : '');
    $style_card(830001 + $i, 1, 'SPELL', 'COMBO');
    $style_card(840001 + $i, 8, 'MINION');
}
$style_card(850001, 1, 'SPELL', 'QUEST,TRIGGER_VISUAL');
$style_card(850002, 1, 'SPELL', 'SIDE_QUEST', 'Побочная задача: возьмите карту.');
$style_card(850003, 1, 'SPELL', '', '[x]<b>Questline:</b> Play 3 Pirates.');
$style_card(850004, 10, 'MINION', 'DEATHRATTLE', '', 'BOT_424');
$style_card(850005, 5, 'SPELL', '', '', 'LOOT_417');
$style_card(850006, 2, 'SPELL', '', '', 'CS2_236');
$style_card(850007, 1, 'SPELL', '', '', 'CS1_129');
$style_card(850008, 1, 'SPELL', '', '', 'CORE_EX1_161');
$style_card(850009, 7, 'MINION', 'BATTLECRY', '', 'JAIL_430');
$style_card(850010, 6, 'MINION', '', '', 'JAIL_800');
foreach (range(870001, 870020) as $style_id) {
    $style_card($style_id, 6, 'MINION', 'TAUNT');
}
$style_aggro = $auto_code(array(), range(800001, 800015));
$style_control = $auto_code(array(), range(820001, 820015));
$style_spells = $auto_code(array(), range(830001, 830015));
$style_sideboard = base64_encode(base64_decode($style_spells) . "\1\1" . $auto_varint(850001) . $auto_varint(830001) . "\0\0");
foreach (array(
    'early board' => array($style_aggro, array('агро')),
    'midrange board' => array($auto_code(array(), range(810001, 810015)), array('темп')),
    'late game and defense' => array($style_control, array('контроль')),
    'cheap spells and Combo keyword alone' => array($style_spells, array()),
    'expensive cards without defense' => array($auto_code(array(), range(840001, 840015)), array()),
    'sideboard quest' => array($style_sideboard, array()),
    'quest and sidequest' => array($auto_code(array(850001, 850002), range(830001, 830014)), array('квест')),
    'questline only' => array($auto_code(array(850002, 850003), range(830001, 830014)), array('квестлайн')),
    'OTK package' => array($auto_code(array(850004, 850005), range(830001, 830014)), array('комбо', 'отк', "меха'ктун")),
    'OTK with a Core printing' => array($auto_code(array(850004, 850008), range(830001, 830014)), array('комбо', 'отк', "меха'ктун")),
    '40 cards' => array($auto_code(array(), range(870001, 870020)), array('контроль')),
    '20 with Azalina' => array($auto_code(array(850009, 870001), range(870002, 870010)), array('контроль')),
    '20 without Azalina' => array($auto_code(array(), range(870001, 870010)), array()),
    'Mug only minion' => array($auto_code(array(850010, 850002), range(830001, 830014)), array('на силе героя')),
    'Mug condition unmet' => array($auto_code(array(850010, 870001), range(830001, 830014)), array()),
    'two-card combo' => array($auto_code(array(850006, 850007), range(830001, 830014)), array('комбо')),
    'one combo piece' => array($auto_code(array(850006, 850002), range(830001, 830014)), array()),
    'partial dictionary' => array($auto_code(array(), array_merge(range(800001, 800010), range(890001, 890005))), array()),
    'truncated after the last card' => array(base64_encode(substr(base64_decode($style_aggro), 0, -1)), array()),
    'truncated singleton' => array(base64_encode(substr(base64_decode($auto_code(range(860001, 860030))), 0, -1)), array()),
) as $style_case => list($style_code, $style_expected)) {
    $style_actual = Unified_HS_Auto_Tags::tags_for('Сборка', array(), 0, $style_code);
    hs_integration_assert($style_actual === $style_expected, 'composition: ' . $style_case . ' gave ' . implode(', ', $style_actual));
}
hs_integration_assert(
    Unified_HS_Auto_Tags::tags_for('Сборка', array('Control Warrior'), 4000, $style_aggro) === array('контроль', 'бюджетная'),
    'the curve should not override an explicit archetype'
);
$style_post = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Сборка'));
update_post_meta($style_post, '_custom_tags', 'фан');
update_post_meta($style_post, '_deck_code', $style_aggro);
hs_integration_assert(has_term('агро', 'deck_custom_tag', $style_post), 'adding a code did not populate the filter');
wp_set_object_terms($style_post, array('турнир'), 'deck_custom_tag', true);
wp_set_object_terms($style_post, array('Control Warrior'), 'deck_archetype');
hs_integration_assert(
    get_post_meta($style_post, '_deck_auto_tags', true) === 'контроль' && !has_term('агро', 'deck_custom_tag', $style_post)
        && has_term('контроль', 'deck_custom_tag', $style_post) && has_term('фан', 'deck_custom_tag', $style_post),
    'an archetype assigned after the code must override the inferred style'
);
wp_set_object_terms($style_post, array(), 'deck_archetype');
hs_integration_assert(has_term('агро', 'deck_custom_tag', $style_post), 'removing the archetype must restore the inferred style');
hs_integration_assert(has_term('турнир', 'deck_custom_tag', $style_post), 'reclassifying must preserve terms assigned directly');
update_post_meta($style_post, '_deck_code', $style_control);
hs_integration_assert(
    get_post_meta($style_post, '_deck_auto_tags', true) === 'контроль' && !has_term('агро', 'deck_custom_tag', $style_post)
        && has_term('контроль', 'deck_custom_tag', $style_post) && has_term('фан', 'deck_custom_tag', $style_post),
    'replacing the code must update automatic tags and keep manual ones'
);
wp_remove_object_terms($style_post, 'контроль', 'deck_custom_tag');
HS_Decks_Manager::sync_deck_filter_taxonomies($style_post);
hs_integration_assert(has_term('турнир', 'deck_custom_tag', $style_post), 'final import sync dropped a direct term');
hs_integration_assert(has_term('контроль', 'deck_custom_tag', $style_post), 'final import sync did not repair a missing term');
update_post_meta($style_post, '_custom_tags', 'фан, агро');
hs_integration_assert(!has_term('контроль', 'deck_custom_tag', $style_post), 'an inferred style contradicts a manual one');
update_post_meta($style_post, '_custom_tags', 'фан');
hs_integration_assert(has_term('контроль', 'deck_custom_tag', $style_post), 'clearing a manual style must restore the inferred one');
delete_post_meta($style_post, '_deck_code');
hs_integration_assert(
    get_post_meta($style_post, '_deck_auto_tags', true) === '' && get_post_meta($style_post, '_custom_tags', true) === 'фан'
        && !has_term('контроль', 'deck_custom_tag', $style_post) && has_term('фан', 'deck_custom_tag', $style_post),
    'removing the code must keep editorial tags'
);
wp_set_object_terms($style_post, array('агро'), 'deck_custom_tag', true);
update_post_meta($style_post, '_deck_code', $style_aggro);
wp_set_object_terms($style_post, array('Aggro Hunter'), 'deck_archetype');
wp_set_object_terms($style_post, array(), 'deck_archetype');
update_post_meta($style_post, '_deck_code', $style_control);
HS_Decks_Manager::sync_deck_filter_taxonomies($style_post);
hs_integration_assert(
    has_term('агро', 'deck_custom_tag', $style_post) && !has_term('контроль', 'deck_custom_tag', $style_post),
    'an inferred style must not take ownership of a direct style term'
);
wp_set_object_terms($style_post, array('квест', 'бюджетная'), 'deck_custom_tag', true);
update_post_meta($style_post, '_deck_code', $auto_code(array(850001, 850002), range(830001, 830014)));
update_post_meta($style_post, '_dust_cost', 5000);
update_post_meta($style_post, '_deck_code', $style_control);
update_post_meta($style_post, '_dust_cost', 12000);
hs_integration_assert(
    has_term('квест', 'deck_custom_tag', $style_post) && has_term('бюджетная', 'deck_custom_tag', $style_post),
    'matching quest or dust cost must not take ownership of direct terms'
);
wp_delete_post($style_post, true);

$auto_deck_id = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Рено Маг'), true);
update_post_meta($auto_deck_id, '_hide_from_feed', '0');
update_post_meta($auto_deck_id, '_custom_tags', 'фан');
update_post_meta($auto_deck_id, '_dust_cost', 4000);
HS_Decks_Manager::sync_deck_filter_taxonomies($auto_deck_id);
$auto_terms = wp_get_object_terms($auto_deck_id, 'deck_custom_tag', array('fields' => 'names'));
sort($auto_terms);
hs_integration_assert(get_post_meta($auto_deck_id, '_deck_auto_tags', true) === 'рено, бюджетная', 'auto tags are not stored apart from manual tags');
hs_integration_assert(get_post_meta($auto_deck_id, '_custom_tags', true) === 'фан', 'auto tags changed the manual tags');
hs_integration_assert($auto_terms === array('бюджетная', 'рено', 'фан'), 'tag filter terms are not manual plus auto tags');
$auto_card = $feed_card->invoke($feed_manager, $auto_deck_id);
hs_integration_assert(
    strpos($auto_card, '<span class="deck-tag">фан</span>') !== false && strpos($auto_card, '<span class="deck-tag">рено</span>') !== false,
    'deck card does not show auto tags'
);
// Backfill: a dry run writes nothing, a real run restores the auto tags.
delete_post_meta($auto_deck_id, '_deck_auto_tags');
hs_integration_assert(
    has_term('фан', 'deck_custom_tag', $auto_deck_id) && !has_term('рено', 'deck_custom_tag', $auto_deck_id),
    'clearing automatic metadata should only clear its own filter terms'
);
ob_start();
Unified_HS_Auto_Tags::cli_backfill(array(), array('dry-run' => true));
$auto_cli_log = ob_get_clean();
hs_integration_assert(get_post_meta($auto_deck_id, '_deck_auto_tags', true) === '', 'auto tag dry run wrote meta');
ob_start();
Unified_HS_Auto_Tags::cli_backfill(array(), array('batch' => 2));
ob_end_clean();
hs_integration_assert(get_post_meta($auto_deck_id, '_deck_auto_tags', true) === 'рено, бюджетная', 'auto tag backfill did not store the tags');
unset($auto_cli_log);

// Production transliterates slugs on save, including in WP_Term_Query. Older
// tags still use encoded Cyrillic slugs, which are also sent by the buttons.
$feed_reno = get_term_by('name', 'рено', 'deck_custom_tag');
$feed_transliterate = static function ($slug, $raw, $context) use ($feed_reno) {
    if ($context === 'save' && rawurldecode($slug) === 'комбо') {
        return 'kombo';
    }
    return $context === 'save' && $slug === $feed_reno->slug ? 'reno' : $slug;
};
add_filter('sanitize_title', $feed_transliterate, 99, 3);
$feed_needle = 'data-deck-id="' . $auto_deck_id . '"';
foreach (array(
    array($feed_reno->slug, 'any', true),
    array('рено', 'any', true),
    array($feed_reno->slug . ',фан', 'all', true),
    array($feed_reno->slug . ',missing-style', 'all', false),
    array($feed_reno->slug . ',missing-style', 'any', true),
    array('missing-style', 'any', false),
) as list($feed_requested_tags, $feed_tag_mode, $feed_expected)) {
    $_GET = array('hs_tags' => $feed_requested_tags, 'hs_tags_mode' => $feed_tag_mode);
    $feed_by_tags = do_shortcode('[hs_decks deck="16"]');
    hs_integration_assert(
        (strpos($feed_by_tags, $feed_needle) !== false) === $feed_expected,
        'wrong result for the style filter ' . $feed_requested_tags . ' (' . $feed_tag_mode . ')'
    );
    if ($feed_expected) {
        hs_integration_assert(
            strpos($feed_by_tags, 'data-tag="' . $feed_reno->slug . '" aria-pressed="true"') !== false,
            'the selected style must keep its stored slug'
        );
    }
}
// Cyr2Lat is active on AJAX requests but can be absent on a front-end GET.
foreach (array(true, false) as $feed_transliteration_enabled) {
    if (!$feed_transliteration_enabled) {
        remove_filter('sanitize_title', $feed_transliterate, 99);
    }
    $_GET = array('hs_tags' => 'комбо');
    $feed_combo = do_shortcode('[hs_decks deck="16"]');
    hs_integration_assert(
        strpos($feed_combo, 'data-deck-id="' . $feed_deck_ids[3] . '"') !== false
            && strpos($feed_combo, 'data-tag="kombo" aria-pressed="true"') !== false
            && str_contains($feed_combo, '<noscript><span class="hs-filter-summary">Стиль: Комбо</span></noscript>')
            && str_contains($feed_combo, 'data-clear="tag" data-value="kombo"')
            && strpos($feed_combo, 'id="hs-tags-value" value="kombo"') !== false,
        'Cyrillic links to a Latin slug must preserve the active style and the next request'
    );
}
$_GET = array();
wp_delete_post($auto_deck_id, true);
hs_integration_assert(
    (bool) preg_match('#<div class="hs-active-filters" id="hs-active-filters" role="group" aria-label="Выбранные фильтры" hidden></div>#', $feed_html),
    'active filter row must stay hidden without advanced filters'
);

// List view: one row per deck with card portraits by mana cost, tooltips and the mana curve.
if (!function_exists('hs_smart_tooltip_get_dictionary')) {
    function hs_smart_tooltip_get_dictionary($force = false) {
        unset($force);
        $art = 'https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/';
        return array('by_id' => array(
            '1000' => array('img' => $art . 'LIST_A.png', 'rarity' => 'common', 'name' => 'Карта А'),
            '1001' => array('img' => $art . 'LIST_B.png', 'rarity' => 'rare', 'name' => 'Карта Б'),
            '1002' => array('img' => $art . 'LIST_C.png', 'rarity' => 'epic', 'name' => 'Карта В'),
            '1003' => array('img' => $art . 'LIST_D.png', 'rarity' => 'legendary', 'name' => 'Легенда'),
            '102983' => array('img' => $art . 'LIST_Z.png', 'rarity' => 'legendary', 'name' => 'Зиллиакс Делюкс 3000'),
            '1004' => array('img' => $art . 'LIST_M1.png', 'rarity' => 'common', 'name' => 'Модуль А'),
            '1005' => array('img' => $art . 'LIST_M2.png', 'rarity' => 'common', 'name' => 'Модуль Б'),
            // Косметический облик Зиллиакса в сайдборде: то же имя, что у владельца.
            '110446' => array('img' => $art . 'LIST_ZS.png', 'rarity' => 'legendary', 'name' => 'Зиллиакс Делюкс 3000'),
            '90749' => array('img' => $art . 'LIST_E.png', 'rarity' => 'legendary', 'name' => 'Музыкальный менеджер E.T.C.'),
            '1006' => array('img' => $art . 'LIST_G1.png', 'rarity' => 'common', 'name' => 'Музыкант А'),
            '1007' => array('img' => $art . 'LIST_G2.png', 'rarity' => 'rare', 'name' => 'Музыкант Б'),
        ));
    }
    function hs_smart_tooltip_resolve_card_id($by_id, $key) {
        return isset($by_id[$key]) ? $key : '';
    }
    function hs_smart_tooltip_normalize_entry($entry) {
        return array_merge(array('img' => '', 'rarity' => 'common', 'name' => '', 'set_icon' => ''), (array) $entry);
    }
}
// The generator omits a free card. The local catalog knows its cost.
set_transient('hs_decks_card_mana_v1', array(1001 => 3, 1002 => 7, 1003 => 9, 102983 => 5, 1004 => 2, 1005 => 1, 90749 => 4, 1006 => 2, 1007 => 3), HOUR_IN_SECONDS);
$catalog_cost = static fn($cost, $dbf, $id) => 1000 === $dbf && 'LIST_A' === $id ? 0 : $cost;
add_filter('hs_deck_card_cost', $catalog_cost, 20, 3);
$list_varint = static function ($value) {
    $out = '';
    do {
        $byte = $value & 0x7f;
        $value >>= 7;
        $out .= chr($value ? $byte | 0x80 : $byte);
    } while ($value);
    return $out;
};
// Сайдборд HearthSim: x1 — пары «карта, владелец» (два модуля и облик Зиллиакса),
// x2 — пары (музыкант E.T.C. ×2), xN — тройки «карта, число, владелец» (музыкант ×3).
$list_bytes = "\0\1" . $list_varint(2) . $list_varint(1) . $list_varint(893)
    . $list_varint(4) . $list_varint(1003) . $list_varint(1002) . $list_varint(102983) . $list_varint(90749)
    . $list_varint(2) . $list_varint(1001) . $list_varint(1000) . $list_varint(0)
    . $list_varint(1)
    . $list_varint(3) . $list_varint(1004) . $list_varint(102983) . $list_varint(1005) . $list_varint(102983) . $list_varint(110446) . $list_varint(102983)
    . $list_varint(1) . $list_varint(1006) . $list_varint(90749)
    . $list_varint(1) . $list_varint(1007) . $list_varint(3) . $list_varint(90749);
$list_code = base64_encode($list_bytes);
$list_main_cards = array(1003 => 1, 1002 => 1, 102983 => 1, 90749 => 1, 1001 => 2, 1000 => 2);
$list_decoded = Unified_HS_Deckstring_Helper::decode($list_code);
hs_integration_assert(
    !is_wp_error($list_decoded) && $list_decoded['cards'] === $list_main_cards
        && $list_decoded['sideboards'] === array(102983 => array(1004 => 1, 1005 => 1, 110446 => 1), 90749 => array(1006 => 2, 1007 => 3)),
    'deckstring sideboard was not decoded separately from the main deck'
);
// Обрезанный сайдборд отбрасывается целиком, основная колода остаётся.
$list_truncated = Unified_HS_Deckstring_Helper::decode(base64_encode(substr($list_bytes, 0, -2)));
hs_integration_assert(
    !is_wp_error($list_truncated) && $list_truncated['cards'] === $list_main_cards && $list_truncated['sideboards'] === array(),
    'truncated sideboard must be dropped without touching the main deck'
);
update_post_meta($feed_deck_ids[5], '_deck_code', $list_code);
update_post_meta($feed_deck_ids[5], '_dust_cost', 9600);
update_post_meta($feed_deck_ids[5], '_deck_streamer', 'PizzaHS');
update_post_meta($feed_deck_ids[5], '_deck_winrate', '58.3');
$list_card = $feed_card->invoke($feed_manager, $feed_deck_ids[5]);
$feed_with_tiles = $feed_card->invoke($feed_manager, $feed_deck_ids[5], true, true, false, false, false, true);
remove_filter('hs_deck_card_cost', $catalog_cost, 20);
// Deckview uploaded an English parchment before WordPress translated the title.
// Exercise the feed and non-feed paths without creating any attachment files.
$preview_id = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Воин с пушками'), true);
hs_integration_assert(!is_wp_error($preview_id), 'Preview fixture was not created');
update_post_meta($preview_id, '_deck_code', $list_code);
update_post_meta($preview_id, '_hide_from_feed', '0');
$preview_path = 'deck-' . substr(hash('sha256', $list_code), 0, 12) . '.jpg';
$preview_thumbnail = static fn($id, $post) => $post->ID === $preview_id ? PHP_INT_MAX : $id;
$preview_image = static function ($image, $id) use (&$preview_path) {
    return $id === PHP_INT_MAX ? array(home_url('/uploads/' . $preview_path), 600, 640, false) : $image;
};
$preview_html = static fn() => $feed_card->invoke($feed_manager, $preview_id, true, true, false, false, false, true);
add_filter('post_thumbnail_id', $preview_thumbnail, 10, 2);
add_filter('image_downsize', $preview_image, 10, 2);
try {
    hs_integration_assert(!str_contains($preview_html(), 'data-deckview-ru'), 'An original Russian cover was replaced');
    $preview_name = static fn($title, $id) => (int) $id === $preview_id ? 'Воин на броне' : $title;
    add_filter('hs_decks_card_title', $preview_name, 20, 2);
    hs_integration_assert(str_contains($preview_html(), 'data-deckview-ru="1"'), 'The cover still shows the name the card no longer has');
    remove_filter('hs_decks_card_title', $preview_name, 20);
    update_post_meta($preview_id, Unified_HS_Archetype_Translations::SOURCE_META, 'Cannon Warrior');
    $translated_preview = $preview_html();
    hs_integration_assert(
        str_contains($translated_preview, 'data-deckview-ru="1"') && str_contains($translated_preview, $preview_path),
        'An imported preview must be eligible for a Russian render and retain its original fallback'
    );
    hs_integration_assert(!str_contains($feed_card->invoke($feed_manager, $preview_id), 'data-deckview-ru'), 'Non-feed cover was replaced');
    update_post_meta($preview_id, '_hide_from_feed', '0');
    wp_set_object_terms($preview_id, 'voin', 'deck_class');
    wp_set_current_user(0);
    try {
        foreach (array(
            array("Lo'Gosh Warrior", '', "Ло'Гош Воин"),
            array("К'Тун Охотник на демонов", "Void C'Thun DH", "К'Тун Охотник на демонов Бездны"),
            array('Cannon Warrior', '', 'Воин с Главным канониром'),
        ) as [$stored_title, $source_title, $public_title]) {
            wp_update_post(wp_slash(array('ID' => $preview_id, 'post_title' => $stored_title)));
            if ($source_title !== '') {
                update_post_meta($preview_id, Unified_HS_Archetype_Translations::SOURCE_META, wp_slash($source_title));
                update_post_meta($preview_id, Unified_HS_Archetype_Translations::AUTO_TITLE_META, wp_slash($stored_title));
            } else {
                delete_post_meta($preview_id, Unified_HS_Archetype_Translations::SOURCE_META);
                delete_post_meta($preview_id, Unified_HS_Archetype_Translations::AUTO_TITLE_META);
            }
            $feed_manager->bump_decks_cache_version();
            hs_integration_assert($feed_manager->warm_public_feed('voin'), 'Cannot warm the translated feed');
            $warm_key = null;
            $warm = $feed_render->invokeArgs($feed_manager, array($feed_filters, $feed_per_page, array(), &$warm_key));
            hs_integration_assert(
                get_transient($warm_key) === $warm && str_contains($warm['html'], $preview_path)
                    && str_contains($warm['html'], esc_html(wptexturize($public_title)))
                    && str_contains($warm['html'], 'data-deckview-ru="1"')
                    && get_the_title($preview_id) === wptexturize($stored_title)
                    && get_post_field('post_title', $preview_id, 'raw') === $stored_title,
                'CLI must warm the formatted Russian card and leave the import title unchanged for ' . $stored_title
            );
        }
    } finally {
        wp_set_current_user($feed_original_user);
    }
    update_post_meta($preview_id, '_hide_from_feed', '1');
    hs_integration_assert(!str_contains($preview_html(), 'data-deckview-ru'), 'A hidden deck was sent for rendering');
    update_post_meta($preview_id, '_hide_from_feed', '0');
    $preview_path = 'deck-000000000000.jpg';
    hs_integration_assert(!str_contains($preview_html(), 'data-deckview-ru'), 'A cover for a different code was replaced');
    $preview_path = 'editor.jpg';
    hs_integration_assert(!str_contains($preview_html(), 'data-deckview-ru'), 'An editorial cover was replaced');
    $preview_path = 'deck-' . substr(hash('sha256', $list_code), 0, 12) . '-2.jpg';
    hs_integration_assert(str_contains($preview_html(), 'data-deckview-ru'), 'A WordPress filename suffix hid the imported image');
    wp_update_post(array('ID' => $preview_id, 'post_password' => wp_generate_password()));
    update_post_meta($preview_id, '_hide_from_feed', '0');
    hs_integration_assert(!str_contains($preview_html(), 'data-deckview-ru'), 'A password-protected deck was sent for rendering');
} finally {
    remove_filter('image_downsize', $preview_image, 10);
    remove_filter('post_thumbnail_id', $preview_thumbnail);
    wp_delete_post($preview_id, true);
}
hs_integration_assert(
    str_contains($feed_with_tiles, 'data-winrate="58.3"')
        && str_contains($feed_with_tiles, 'Винрейт')
        && str_contains($feed_with_tiles, '58,3%')
        && !str_contains($feed_with_tiles, 'WINRATE'),
    'Display Russian win rates without changing the numeric filter value'
);
$feed_tiles = new ReflectionMethod($feed_manager, 'render_feed_tiles');
hs_integration_assert(
    $feed_tiles->invoke($feed_manager, array(), 'Empty') === ''
        && $feed_tiles->invoke($feed_manager, array('cards' => array(array('dbf_id' => 1000)), 'incomplete' => true), 'Partial') === '',
    'Empty or incomplete tile lists must not hide the saved cover'
);
hs_integration_assert(
    str_contains($feed_with_tiles, '<span class="hs-alg-tile__cost">0</span><span class="hs-alg-tile__name">Карта А</span>'),
    'A zero-cost card is missing its mana in Pictures'
);
hs_integration_assert(
    str_contains($feed_with_tiles, 'class="deck-image deck-image--cards"')
        && str_contains($feed_with_tiles, 'data-tile-rows="' . count($list_main_cards) . '"')
        && substr_count($feed_with_tiles, 'class="hs-alg-tile__name"') === count($list_main_cards)
        && substr_count($feed_with_tiles, '<li class="hs-card-tooltip" data-image="') === count($list_main_cards)
        && str_contains($feed_with_tiles, 'data-image-raw="https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/LIST_D.png"')
        && str_contains($feed_with_tiles, 'data-card="LIST_D"')
        && str_contains($feed_with_tiles, 'src="https://art.hearthstonejson.com/v1/tiles/LIST_D.webp"')
        && str_contains($feed_with_tiles, 'data-fallback="https://art.hearthstonejson.com/v1/256x/LIST_D.jpg"')
        && !str_contains($list_card, 'deck-image--cards'),
    'Only the feed needs a separate Pictures view with one tile per main deck card'
);
hs_integration_assert(
    strpos($feed_with_tiles, 'class="legend-foot"') < strpos($feed_with_tiles, 'class="copy-code-btn"')
        && strpos($feed_with_tiles, 'class="copy-code-btn"') < strpos($feed_with_tiles, 'deck-image--cards'),
    'The copy button must come before the card links, as the reader sees them'
);

// The feed card opens with the place of the player. Importers write it as "18" or "#18 Legend".
$legend_card = static fn() => $feed_card->invoke($feed_manager, $feed_deck_ids[5], true, true, false, false, false, true);
foreach (array('18' => array(18, 2), '#18 Legend' => array(18, 2), '7' => array(7, 1), '#12038 Legend' => array(12038, 5), '#2,710 Legend' => array(2710, 4)) as $legend_peak => list($legend_place, $legend_digits)) {
    update_post_meta($feed_deck_ids[5], '_deck_peak', $legend_peak);
    $legend_html = $legend_card();
    hs_integration_assert(
        str_contains($legend_html, '<span class="legend-place legend-place--d' . $legend_digits . '"><b>' . $legend_place . '</b></span>')
            && str_contains($legend_html, '<p class="legend-caption">место в Легенде')
            && str_contains($legend_html, '<div class="deck-list-row"><div class="deck-list-main"><span class="legend-place legend-place--d' . $legend_digits . ' deck-list-place"><b>' . $legend_place . '</b><span class="screen-reader-text"> место в Легенде</span>'),
        'the medal of the feed card is wrong for ' . $legend_peak
    );
}
delete_post_meta($feed_deck_ids[5], '_deck_peak');
hs_integration_assert(
    str_contains($legend_card(), 'class="legend-place legend-place--none"') && !str_contains($legend_card(), 'место в Легенде'),
    'a deck without a place must not promise one'
);
hs_integration_assert(
    str_contains($legend_card(), '<a class="deck-streamer-twitch" href="https://www.twitch.tv/pizzahs"') && !str_contains($legend_card(), 'legend-channel'),
    'the name of a player without a profile must open the channel'
);
$legend_profile = static fn($url, $name) => $name === 'PizzaHS' ? home_url('/leaderboards/player/pizzahs/') : $url;
add_filter('hs_deck_player_url', $legend_profile, 99, 2);
hs_integration_assert(
    (bool) preg_match('#<a class="legend-channel" href="https://www\.twitch\.tv/pizzahs" target="_blank" rel="noopener noreferrer nofollow"><svg.*?</a><a class="legend-player" href="[^"]+/leaderboards/player/pizzahs/">PizzaHS<#s', $legend_card()),
    'a player with a profile must keep both links'
);
// The streamer has no profile here, the second name does: the link must carry the name of its own player.
update_post_meta($feed_deck_ids[5], '_deck_streamer', 'Another Streamer');
update_post_meta($feed_deck_ids[5], '_deck_player', 'PizzaHS');
$legend_html = $legend_card();
hs_integration_assert(
    (bool) preg_match('#<span class="legend-player">(?:(?!</p>).)*Another Streamer(?:(?!</p>).)*<a class="legend-player" href="[^"]+/leaderboards/player/pizzahs/">PizzaHS<#s', $legend_html)
        && substr_count($legend_html, '/leaderboards/player/pizzahs/') === 1,
    'the profile link must name the player it opens'
);
$legend_same = static fn($url, $name) => $name === 'Another Streamer' ? home_url('/leaderboards/player/pizzahs/') : $url;
add_filter('hs_deck_player_url', $legend_same, 99, 2);
hs_integration_assert(substr_count($legend_card(), '/leaderboards/player/pizzahs/') === 1, 'two spellings of a name must not repeat the link');
remove_filter('hs_deck_player_url', $legend_same, 99);
delete_post_meta($feed_deck_ids[5], '_deck_player');
update_post_meta($feed_deck_ids[5], '_deck_streamer', 'PizzaHS');
remove_filter('hs_deck_player_url', $legend_profile, 99);
delete_post_meta($feed_deck_ids[5], '_deck_streamer');
hs_integration_assert(str_contains($legend_card(), 'legend-player--unknown">Игрок без имени<'), 'an unnamed player is not explained');
update_post_meta($feed_deck_ids[5], '_deck_streamer', 'PizzaHS');

// Only Deckview's own pictures have the strip with the name. The dark ones came before 19 November 2026.
$legend_picture = new ReflectionMethod($feed_manager, 'legend_picture_class');
foreach (array(
    array('deck-0123456789ab.jpg', 1748, '2026-12-30 10:00:00', ' is-titled is-parchment'),
    array('deck-0123456789ab-2.jpg', 1748, '2026-04-04 10:00:00', ' is-titled'),
    array('deck-0123456789ab.jpg', 1748, '2026-02-01 10:00:00', ''),
    array('deck-0123456789ab.jpg', 900, '2026-12-30 10:00:00', ''),
    array('editor-cover.jpg', 1748, '2026-12-30 10:00:00', ''),
) as list($legend_file, $legend_width, $legend_date, $legend_class)) {
    $legend_image = wp_insert_attachment(array('post_title' => 'Legend picture', 'post_mime_type' => 'image/jpeg', 'post_date' => $legend_date, 'post_status' => 'inherit'), '2026/12/' . $legend_file);
    wp_update_attachment_metadata($legend_image, array('width' => $legend_width, 'height' => 1812, 'file' => '2026/12/' . $legend_file));
    hs_integration_assert($legend_picture->invoke($feed_manager, $legend_image) === $legend_class, 'wrong frame for ' . $legend_file . ' of ' . $legend_date);
    wp_delete_post($legend_image, true);
}
$list_row_start = strpos($list_card, '<div class="deck-list-row">');
hs_integration_assert($list_row_start !== false, 'feed card has no list view row');
$list_row = substr($list_card, $list_row_start);
hs_integration_assert(
    (bool) preg_match('#Карта А.*Карта Б.*Музыкальный менеджер E\.T\.C\..*Зиллиакс Делюкс 3000.*Карта В.*Легенда#s', $list_row),
    'list view cards are not ordered by mana cost'
);
hs_integration_assert(
    substr_count($list_row, '<span class="deck-list-card-badge"><span aria-hidden="true">×2</span><span class="screen-reader-text">, 2 копии</span></span>') === 3
        && (bool) preg_match('#deck-list-card-badge--legendary"><svg[^>]*aria-hidden="true"[^>]*>.*?</svg><span class="screen-reader-text">, легендарная</span>#s', $list_row)
        && strpos($list_row, '<span class="deck-list-card-art" data-cost="9">') !== false
        && strpos($list_row, 'class="deck-list-card-face hs-card-tooltip hs-rarity-legendary" data-image="') !== false
        && (bool) preg_match('#<img class="deck-list-card-img" src="https://art\\.hearthstonejson\\.com/v1/256x/LIST_D\\.webp" alt="Легенда" width="40" height="40" loading="lazy"#', $list_row),
    'list view cards miss copies, legendary mark, tooltip or lazy art'
);
hs_integration_assert(
    strpos($list_row, 'aria-label="Кривая маны — 0: 2, 1: 0, 2: 0, 3: 2, 4: 1, 5: 1, 6: 0, 7+: 2"') !== false,
    'list view mana curve is wrong or counts sideboard cards'
);
hs_integration_assert(
    (bool) preg_match('#<li class="deck-list-card deck-list-card--owner">(?:(?!</li>).)*alt="Зиллиакс Делюкс 3000"(?:(?!</li>).)*'
        . '<span class="deck-list-sideboard">'
        . '<span class="deck-list-sideboard-label" aria-hidden="true">Модули</span><span class="screen-reader-text">Модули для «Зиллиакс Делюкс 3000»:</span>'
        . '((?:(?!</li>).)*)</span></li><li class="deck-list-card">(?:(?!</li>).)*alt="Карта В"#s', $list_row, $list_modules)
        && (bool) preg_match('#alt="Модуль Б".*alt="Модуль А"#s', $list_modules[1])
        && substr_count($list_modules[1], '<img ') === 2,
    'Zilliax modules are not grouped right after their owner card, or the cosmetic skin is shown as a module'
);
hs_integration_assert(
    (bool) preg_match('#<li class="deck-list-card deck-list-card--owner">(?:(?!</li>).)*alt="Музыкальный менеджер E\.T\.C\."(?:(?!</li>).)*'
        . '<span class="deck-list-sideboard"><span class="deck-list-sideboard-label" aria-hidden="true">Группа</span>'
        . '((?:(?!</li>).)*)</span></li>#s', $list_row, $list_band)
        && (bool) preg_match('#alt="Музыкант А".*×2.*alt="Музыкант Б".*×3#s', $list_band[1])
        && substr_count($list_row, 'class="deck-list-sideboard"') === 2,
    'E.T.C. band is not grouped with its owner or loses copy counts'
);
hs_integration_assert(
    strpos($list_row, '<dt>Стример</dt>') !== false && strpos($list_row, 'class="copy-code-btn" data-code="' . esc_attr($list_code) . '"') !== false
        && strpos($list_row, '9 600<span class="screen-reader-text"> пыли</span>') !== false,
    'list view row misses streamer, dust or copy button'
);
preg_match_all('/class="hs-view-btn" data-view="([^"]+)" aria-pressed="([^"]+)"/', $feed_html, $view_buttons);
hs_integration_assert(
    str_contains($feed_html, 'class="hs-view-toggle hs-decks-view-switch" role="group" aria-label="Вид колод"')
        && str_contains($feed_html, 'hs-decks-container-server hs-view-deckview')
        && $view_buttons[1] === ['deckview', 'cards', 'list']
        && $view_buttons[2] === ['true', 'false', 'false']
        && str_contains($feed_html, 'hs-decks-view-v3'),
    'feed has no view toggle or early view script'
);
delete_transient('hs_decks_card_mana_v1');

// The public page owns the H1. An embedded feed never gets a page heading.
hs_integration_assert(!str_contains($feed_html, '<h1'), 'embedded feed has a page heading');
$feed_page_id = wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish',
    'post_title' => 'Integration decks', 'post_name' => 'hearthstone-top-decks', 'post_content' => '[hs_decks deck="16"]'));
$previous_query = $GLOBALS['wp_query'];
$previous_main = $GLOBALS['wp_the_query'];
$previous_post = $GLOBALS['post'] ?? null;
$previous_uri = $_SERVER['REQUEST_URI'] ?? '';
$_SERVER['REQUEST_URI'] = '/hearthstone-top-decks/';
$GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query(array('page_id' => $feed_page_id));
the_post();
$public_feed = do_shortcode(get_the_content());
hs_integration_assert(substr_count($public_feed, '<h1') === 1 && str_contains($public_feed, 'Топ колоды игроков Легенды</h1>'), 'server feed lacks its own H1');
hs_integration_assert(strpos($public_feed, '<h1') < strpos($public_feed, 'id="hs-decks-filter-form"')
    && !str_contains($public_feed, 'hs-decks-feed-heading')
    && !str_contains($public_feed, 'hs-decks-leaders')
    && !str_contains($public_feed, 'hs-decks-method')
    && !str_contains($public_feed, 'Как читать статистику')
    && str_contains($public_feed, 'data-deck-id="')
    && str_contains($public_feed, 'id="hs-load-more"')
    && strpos($public_feed, 'id="hs-load-more"') > strrpos($public_feed, 'data-deck-id="')
    && str_contains($public_feed, 'data-feed-updated='), 'heading and feed update must surround real cards without SEO prose blocks');
hs_integration_assert(!str_contains(do_shortcode('[hs_decks]'), '<h1'), 'second shortcode duplicates the H1');
$GLOBALS['wp_query'] = $previous_query;
$GLOBALS['wp_the_query'] = $previous_main;
$GLOBALS['post'] = $previous_post;
$_SERVER['REQUEST_URI'] = $previous_uri;
wp_delete_post($feed_page_id, true);

// Changing the seventeenth deck's visibility must change both page 2 and its canonical immediately.
(static function (HS_Decks_Manager $manager): void {
    $ids = [];
    $scope = static function (WP_Query $query) use (&$ids): void {
        if ('hs_deck' === $query->get('post_type')) {
            $query->set('post__in', $ids);
        }
    };
    $perPage = 16;
    $limit = static function () use (&$perPage) { return $perPage; };
    $build = new ReflectionMethod($manager, 'build_deck_feed_query_args');
    $page = new ReflectionMethod($manager, 'get_filtered_feed_page_data');
    $failures = [];
    $archetypes = ['Amber', 'Birch', 'Cloud', 'Dune', 'Elm', 'Fjord', 'Grove'];
    $assign = static function (int $id, int $i) use ($archetypes): void {
        wp_set_object_terms($id, 'Pager ' . $archetypes[$i % count($archetypes)], 'deck_archetype');
    };
    $add = static function (int $until) use (&$ids, $assign): void {
        for ($i = count($ids) + 1; $i <= $until; ++$i) {
            $id = wp_insert_post(['post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Boundary ' . $i,
                'post_date' => gmdate('Y-m-d H:i:s', time() - $i * MINUTE_IN_SECONDS)], true);
            hs_integration_assert(!is_wp_error($id), 'boundary deck creation failed');
            $ids[] = $id;
            update_post_meta($id, '_hide_from_feed', '0');
            wp_set_object_terms($id, 'voin', 'deck_class');
            $assign($id, $i - 1);
        }
    };
    $verify = static function (string $case, int $expected) use (&$perPage, $build, $page, $manager, &$failures): void {
        $last = (int) ceil($expected / $perPage);
        $editor = get_current_user_id();
        wp_set_current_user(0);
        foreach (['/hearthstone-top-decks/' => '', '/hearthstone-top-decks/voin/' => 'voin'] as $path => $class) {
            foreach (array_unique([1, $last, $last + 1]) as $number) {
                $state = HS_Manacost_SEO_Decks_Routes::inspect_feed_page($path, ['hs_page' => (string) $number]);
                $selected = HS_Decks_Feed_Filters::read([], ['hs_class' => $class, 'hs_page' => $number]);
                $visible = $page->invoke($manager, $build->invoke($manager, $selected, $perPage), $perPage);
                $size = max(0, min($perPage, $expected - ($number - 1) * $perPage));
                $canonical = home_url($path . ($number > 1 && $size ? '?hs_page=' . $number : ''));
                if ($visible['total'] !== $expected || $visible['pages'] !== $last || count($visible['post_ids']) !== $size
                    || $state['not_found'] !== (0 === $size) || $state['canonical'] !== $canonical) {
                    $failures[] = $case . ' ' . $path . ' page ' . $number . ' of ' . $visible['pages'];
                }
            }
        }
        wp_set_current_user($editor);
    };
    try {
        $add(17);
        add_filter('pre_option_hs_decks_per_page', $limit);
        add_action('pre_get_posts', $scope);
        foreach ([true, false, true, false] as $protected) {
            $saved = wp_update_post(['ID' => $ids[16], 'post_password' => $protected ? wp_generate_password(16, false) : ''], true);
            hs_integration_assert($ids[16] === $saved, 'could not change deck password protection');
            $verify($protected ? 'protected' : 'public', $protected ? 16 : 17);
        }

        // A warmed query must not borrow a previous error and turn page two into a 404.
        $stale = static function ($posts, WP_Query $query) {
            if ('hs_deck' === $query->get('post_type')) {
                $GLOBALS['wpdb']->last_error = 'earlier unrelated request';
            }
            return $posts;
        };
        add_filter('posts_pre_query', $stale, 10, 2);
        try {
            $verify('after an unrelated SQL error', 17);
        } finally {
            remove_filter('posts_pre_query', $stale);
            $GLOBALS['wpdb']->last_error = '';
        }

        // Core only auto-primes full post objects for split queries when result caching is off.
        $first = $build->invoke($manager, HS_Decks_Feed_Filters::read([], []), $perPage);
        wp_cache_delete_multiple($ids, 'posts');
        wp_cache_delete_multiple($ids, 'deck_class_relationships');
        wp_cache_delete_multiple($ids, 'deck_archetype_relationships');
        $repeatReads = 0;
        $countReads = static function ($sql) use (&$repeatReads) {
            global $wpdb;
            if (str_contains($sql, "FROM {$wpdb->posts} WHERE ID IN (")) {
                ++$repeatReads;
            }
            return $sql;
        };
        add_filter('query', $countReads);
        add_filter('split_the_query', '__return_false');
        try {
            $visible = $page->invoke($manager, $first, $perPage);
        } finally {
            remove_filter('split_the_query', '__return_false');
            remove_filter('query', $countReads);
        }
        hs_integration_assert($repeatReads === 0, 'the unsplit feed must reuse the rows it already selected');
        $reads = get_num_queries();
        $cards = array_map('get_post', $visible['post_ids']);
        foreach ($cards as $card) {
            get_the_terms($card, 'deck_class');
            get_the_terms($card, 'deck_archetype');
        }
        hs_integration_assert(count($cards) === $perPage && $reads === get_num_queries(),
            'an unsplit feed must not require separate post or taxonomy queries per card');

        // Deck 17 is outside the first scan, but belongs to the same page as decks 11–16.
        $shortScan = static fn() => 16;
        add_filter('hs_decks_feed_filter_scan_limit', $shortScan);
        $perPage = 10;
        try {
            $verify('one deck past the scan boundary', 17);
        } finally {
            $perPage = 16;
            remove_filter('hs_decks_feed_filter_scan_limit', $shortScan);
        }

        remove_filter('hs_decks_disable_filtering', '__return_true');
        update_post_meta($ids[16], '_deck_games', 1);
        $verify('one game', 16);
        update_post_meta($ids[16], '_deck_games', 10);
        $verify('ten games', 17);
        $assign($ids[14], 13);
        $assign($ids[15], 13);
        $verify('three consecutive builds of one archetype', 16);
        $assign($ids[14], 14);
        $assign($ids[15], 15);
        wp_update_post(['ID' => $ids[16], 'post_title' => 'Boundary 16']);
        $verify('duplicate', 16);
        // The first pass of a two-deck page scans 60 candidates. Page 1 must not link to an empty page 32.
        remove_action('pre_get_posts', $scope);
        $add(63);
        add_action('pre_get_posts', $scope);
        $perPage = 2;
        $verify('beyond the first scan', 62);
        hs_integration_assert(!$failures, 'canonical or pagination disagrees with visible decks on ' . implode(', ', $failures));

        // Equal sort keys must not let two LIMIT windows repeat or omit a deck.
        remove_action('pre_get_posts', $scope);
        $ties = array_slice($ids, 0, 17);
        $when = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);
        foreach ($ties as $id) {
            wp_update_post(['ID' => $id, 'post_date' => $when, 'post_date_gmt' => $when]);
            update_post_meta($id, '_dust_cost', 400);
            update_post_meta($id, '_deck_copies', 3);
        }
        add_filter('hs_decks_feed_filter_scan_limit', $shortScan);
        add_filter('hs_decks_disable_filtering', '__return_true');
        try {
            foreach (['date', 'dust', 'copies'] as $sort) {
                $shown = [];
                foreach ([1, 2] as $number) {
                    $filters = HS_Decks_Feed_Filters::read([], []);
                    $filters['sort'] = $sort;
                    $filters['page'] = $number;
                    $args = $build->invoke($manager, $filters, 10);
                    $args['post__in'] = $ties;
                    $shown = array_merge($shown, $page->invoke($manager, $args, 10)['post_ids']);
                }
                hs_integration_assert($shown === array_reverse($ties), "unstable deck order across pages for $sort");
            }
        } finally {
            remove_filter('hs_decks_feed_filter_scan_limit', $shortScan);
            remove_filter('hs_decks_disable_filtering', '__return_true');
        }

        // The visitor's second page must start exactly where the CLI first page ended.
        // The public title hook runs before wptexturize outside CLI. Keep repeat filtering on.
        $mixed = array_slice($ids, 0, 18);
        wp_update_post(['ID' => $mixed[16], 'post_title' => 'Boundary 17']);
        foreach ([0 => 'Cannon Warrior', 2 => 'Cannon Warrior', 4 => 'Cannon Воин'] as $pos => $name) {
            wp_update_post(['ID' => $mixed[$pos], 'post_title' => $name]);
            wp_set_object_terms($mixed[$pos], [], 'deck_archetype');
        }
        update_post_meta($mixed[4], Unified_HS_Archetype_Translations::SOURCE_META, 'Cannon Warrior');
        update_post_meta($mixed[4], Unified_HS_Archetype_Translations::AUTO_TITLE_META, 'Cannon Воин');
        $args = $build->invoke($manager, HS_Decks_Feed_Filters::read([], []), 16);
        $args['post__in'] = $mixed;
        $args['orderby'] = 'post__in';
        // Repeats go by the name on the card: the third «Cannon Warrior» in a window of six is left out both times.
        $kept = array_values(array_diff($mixed, [$mixed[4]]));
        $first = $page->invoke($manager, $args, 16);
        $public_title = [HS_Archetypes_Labels::class, 'card_title'];
        add_filter('the_title', $public_title, 9, 2);
        try {
            hs_integration_assert(get_the_title($mixed[0]) === get_the_title($mixed[4]), 'Expected matching public translations');
            $args['paged'] = 2;
            $next = $page->invoke($manager, $args, 16);
            hs_integration_assert(
                $first['total'] === 17 && $next['total'] === 17 && array_merge($first['post_ids'], $next['post_ids']) === $kept,
                'Public translation changed the filtered order across a cached first page and a live second page'
            );
        } finally {
            remove_filter('the_title', $public_title, 9);
        }
    } finally {
        remove_action('pre_get_posts', $scope);
        remove_filter('pre_option_hs_decks_per_page', $limit);
        foreach ($ids as $id) {
            wp_delete_post($id, true);
        }
    }
})($feed_manager);

remove_filter('hs_decks_disable_filtering', '__return_true');
foreach ($feed_deck_ids as $feed_deck_id) {
    wp_delete_post($feed_deck_id, true);
}
delete_option(Unified_HS_Twitch_Directory::OPTION);
Unified_HS_Twitch_Directory::flush_runtime_cache();

// Class feeds bypass page caching. Check the actual tags WordPress prints after
// resolving the sidebar controller's dependencies, before any Rocket rewriting.
(static function () {
    $scripts = wp_scripts();
    $styles = wp_styles();
    try {
        $GLOBALS['wp_scripts'] = new WP_Scripts();
        $GLOBALS['wp_styles'] = new WP_Styles();
        // Newspaper registers these independently. tdSmartSidebar reads tdUtil at startup.
        wp_enqueue_script('td-site-min', '/tagdiv_theme.min.js', ['jquery'], false, true);
        wp_enqueue_script('tdSmartSidebar', '/tdSmartSidebar.js', ['jquery'], false, true);
        Manacost_Smart_Sidebar::enqueue_styles();
        // The isolated site disables the guest optimizer globally. Apply just its script policy.
        (new ReflectionMethod(Manacost_Performance_Optimizer::class, 'configure_guest_scripts'))->invoke(null);
        ob_start();
        try {
            wp_scripts()->do_footer_items();
        } finally {
            $tags = new WP_HTML_Tag_Processor(ob_get_clean());
        }
        $expected = ['td-site-min-js', 'tdSmartSidebar-js', 'manacost-smart-sidebar-js'];
        $found = [];
        while ($tags->next_tag('SCRIPT')) {
            $id = $tags->get_attribute('id');
            if (in_array($id, $expected, true)) {
                hs_integration_assert(null !== $tags->get_attribute('defer') && null === $tags->get_attribute('async'), "$id can execute out of order on the guest class feed");
                $found[] = $id;
            }
        }
        hs_integration_assert($found === $expected, 'the class feed must load the theme, native sidebar and controller in order');
    } finally {
        remove_action('init', [$GLOBALS['wp_scripts'], 'init'], 0);
        $GLOBALS['wp_scripts'] = $scripts;
        $GLOBALS['wp_styles'] = $styles;
    }
})();
