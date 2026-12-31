<?php
/** Integration assertions for the deck feed index: stat sort keys and the mode term. */

require_once WP_PLUGIN_DIR . '/wp-manacost-decks_old/unified-hs-plugins.php';
Unified_HS_Deck_Activity_Log::install();
Unified_HS_Ad_Tracker::install();

$index_manager = new HS_Decks_Manager();
if (!post_type_exists('hs_deck')) {
    $index_manager->register_post_type();
    $index_manager->register_taxonomies();
}
$index_previous_manager = $GLOBALS['hs_decks_manager'] ?? null;
$GLOBALS['hs_decks_manager'] = $index_manager;

foreach (array('standart' => 'Стандарт', 'volnyj' => 'Вольный', 'tavern' => 'Потасовка') as $index_slug => $index_name) {
    if (!term_exists($index_slug, 'deck_mode')) {
        wp_insert_term($index_name, 'deck_mode', array('slug' => $index_slug));
    }
}

$index_standard_code = 'AAECAf0GEsODB4KYB4ilB4mlB4qlB5GlB5OlB5SlB5WlB5alB5elB5qlB9rXB63ZB9vgB6D2B+35B4uGCAuPnwTnoASEmQfemwfenQeNvge32QeN3Aea9gfp+Qf6iQgAAA==';
$index_wild_code = 'AAEBAQcGkbwCle0Dx6QG69YHstgHq+AHDIgO6bADpLYDurYD/9sEvuIElaoF/KgGrcUGqOAHqeAH++AHAAED8bMGx6QG8rMGx6QG7t4Gx6QGAAA=';

$index_ids = array();
$index_new_deck = static function ($title, $hours_ago) use (&$index_ids) {
    $deck_id = wp_insert_post(array(
        'post_type' => 'hs_deck',
        'post_status' => 'publish',
        'post_title' => $title,
        'post_date' => gmdate('Y-m-d H:i:s', time() - ($hours_ago * HOUR_IN_SECONDS)),
    ), true);
    hs_integration_assert(!is_wp_error($deck_id), 'feed index deck fixture was not created');
    update_post_meta($deck_id, '_hide_from_feed', '0');
    $index_ids[] = $deck_id;
    return $deck_id;
};
$index_mode_slugs = static function ($deck_id) {
    $slugs = wp_get_object_terms($deck_id, 'deck_mode', array('fields' => 'slugs'));
    sort($slugs);
    return $slugs;
};
$index_raw_meta = static function ($deck_id, array $meta) {
    foreach ($meta as $key => $value) {
        $GLOBALS['wpdb']->insert($GLOBALS['wpdb']->postmeta, array('post_id' => $deck_id, 'meta_key' => $key, 'meta_value' => $value));
    }
    foreach (array(Unified_HS_Deck_Feed_Index::GAMES_META, Unified_HS_Deck_Feed_Index::WINRATE_META, Unified_HS_Deck_Feed_Index::RANK_META) as $key) {
        $GLOBALS['wpdb']->delete($GLOBALS['wpdb']->postmeta, array('post_id' => $deck_id, 'meta_key' => $key));
    }
    wp_cache_delete($deck_id, 'post_meta');
};

// deckview sends only wins and losses; the sort keys must match the card (27–15 → 42 games, 64.3%).
$index_record_deck = $index_new_deck('Feed Index Record Deck', 1);
update_post_meta($index_record_deck, '_deck_wins', 27);
update_post_meta($index_record_deck, '_deck_losses', 15);
hs_integration_assert(
    get_post_meta($index_record_deck, Unified_HS_Deck_Feed_Index::GAMES_META, true) === '42',
    'games sort key is not derived from wins and losses'
);
hs_integration_assert(
    get_post_meta($index_record_deck, Unified_HS_Deck_Feed_Index::WINRATE_META, true) === '64.3',
    'winrate sort key is not derived from wins and losses'
);

// The same record on an older deck: equal values fall back to the newest deck first.
$index_tie_deck = $index_new_deck('Feed Index Tie Deck', 9);
update_post_meta($index_tie_deck, '_deck_wins', 27);
update_post_meta($index_tie_deck, '_deck_losses', 15);

// Editor-entered games/winrate win over the record, exactly as the card shows them.
$index_editor_deck = $index_new_deck('Feed Index Editor Deck', 2);
update_post_meta($index_editor_deck, '_deck_games', 120);
update_post_meta($index_editor_deck, '_deck_winrate', '55.5');
hs_integration_assert(
    get_post_meta($index_editor_deck, Unified_HS_Deck_Feed_Index::GAMES_META, true) === '120'
        && get_post_meta($index_editor_deck, Unified_HS_Deck_Feed_Index::WINRATE_META, true) === '55.5',
    'editor games/winrate are not copied into the sort keys'
);

// A deck without any statistics still sorts (as zero) instead of dropping out of the feed.
$index_empty_deck = $index_new_deck('Feed Index Empty Deck', 3);
hs_integration_assert(
    get_post_meta($index_empty_deck, Unified_HS_Deck_Feed_Index::GAMES_META, true) === '0'
        && get_post_meta($index_empty_deck, Unified_HS_Deck_Feed_Index::WINRATE_META, true) === '0',
    'deck without statistics has no zero sort keys'
);

// Sorting by winrate or games returns every deck, highest first, ties newest first.
$index_query_args = new ReflectionMethod($index_manager, 'build_deck_feed_query_args');
$index_feed_ids = static function (array $filters, array $atts = array()) use ($index_manager, $index_query_args, &$index_ids) {
    $args = $index_query_args->invoke($index_manager, array_merge(array(
        'search' => '', 'class' => '', 'mode' => '', 'period' => 0, 'archetype' => '', 'streamer' => '',
        'source' => '', 'tags' => array(), 'tags_mode' => 'any', 'dust_max' => 0, 'games_min' => 0,
        'winrate_min' => 0, 'rank_max' => 0, 'sort' => 'date', 'page' => 1,
    ), $filters), 50, $atts);
    $args['post__in'] = $index_ids;
    $args['fields'] = 'ids';
    $args['posts_per_page'] = 50;
    return array_map('intval', (new WP_Query($args))->posts);
};
// A selected period takes precedence over a shortcode window. Invalid dates leave the filter alone.
$index_initial_ids = $index_feed_ids(array());
$index_old_window = array('time' => '01.01.2015,31.12.2015');
hs_integration_assert($index_feed_ids(array(), $index_old_window) === array(), 'shortcode window ignored by the normal feed');
hs_integration_assert(
    $index_feed_ids(array('period' => 3), $index_old_window) === $index_initial_ids,
    'an explicit period must override the default shortcode dates'
);
hs_integration_assert(
    $index_feed_ids(array(), array('time' => '01.01.2038,invalid')) === $index_initial_ids,
    'a broken upper bound must not activate a partial range'
);
// Old links and cached filters must keep decks without any historical votes in the result.
foreach (array('likes', 'dislikes') as $index_vote) {
    $index_key = '_deck_' . $index_vote;
    update_post_meta($index_tie_deck, $index_key, 42);
    hs_integration_assert(
        $index_feed_ids(array('sort' => $index_vote)) === array($index_record_deck, $index_editor_deck, $index_empty_deck, $index_tie_deck),
        'legacy ' . $index_vote . ' sort must return every deck newest first'
    );
    hs_integration_assert(get_post_meta($index_tie_deck, $index_key, true) === '42', 'historical votes must stay in post meta');
}
hs_integration_assert(
    $index_feed_ids(array('sort' => 'winrate')) === array($index_record_deck, $index_tie_deck, $index_editor_deck, $index_empty_deck),
    'winrate sort does not return every deck by winrate, ties newest first'
);
hs_integration_assert(
    $index_feed_ids(array('sort' => 'games')) === array($index_editor_deck, $index_record_deck, $index_tie_deck, $index_empty_deck),
    'games sort does not return every deck by games'
);
hs_integration_assert(
    $index_feed_ids(array('games_min' => 30, 'winrate_min' => 64.3)) === array($index_record_deck, $index_tie_deck),
    'games/winrate minimum filters ignore decks that only have wins and losses'
);
hs_integration_assert(
    $index_feed_ids(array('winrate_min' => 64.4)) === array(),
    'winrate minimum filter rounds decimals'
);

// The place in Legend: both stored formats sort as numbers, a deck without a place comes last.
update_post_meta($index_record_deck, '_deck_peak', '#100 Legend');
update_post_meta($index_tie_deck, '_deck_peak', '9');
update_post_meta($index_editor_deck, '_deck_peak', '101');
hs_integration_assert(
    $index_feed_ids(array('sort' => 'rank')) === array($index_tie_deck, $index_record_deck, $index_editor_deck, $index_empty_deck),
    'the best place must come first, and a deck without a place last'
);
hs_integration_assert(
    $index_feed_ids(array('rank_max' => 100)) === array($index_record_deck, $index_tie_deck),
    'the top 100 must include the hundredth place only'
);
delete_post_meta($index_tie_deck, '_deck_peak');
hs_integration_assert(
    $index_feed_ids(array('rank_max' => 100)) === array($index_record_deck)
        && get_post_meta($index_tie_deck, Unified_HS_Deck_Feed_Index::RANK_META, true) === (string) Unified_HS_Deck_Feed_Index::NO_RANK,
    'a deck that lost its place must leave the top 100'
);

// deckview sets the mode term before the deck code meta; the term must follow the code.
$index_mislabeled_deck = $index_new_deck('Feed Index Mislabeled Standard Deck', 4);
wp_set_object_terms($index_mislabeled_deck, 'volnyj', 'deck_mode');
update_post_meta($index_mislabeled_deck, '_deck_code', $index_standard_code);
hs_integration_assert(
    $index_mode_slugs($index_mislabeled_deck) === array('standart'),
    'Standard deck code did not move the deck from Вольный to Стандарт'
);

// An editor's later choice survives an ordinary save that does not change the code.
wp_set_object_terms($index_mislabeled_deck, 'volnyj', 'deck_mode');
wp_update_post(array('ID' => $index_mislabeled_deck, 'post_title' => 'Feed Index Mislabeled Standard Deck (edited)'));
hs_integration_assert($index_mode_slugs($index_mislabeled_deck) === array('volnyj'), 'saving a deck overrode the editor mode choice');

$index_wild_deck = $index_new_deck('Feed Index Wild Deck', 5);
wp_set_object_terms($index_wild_deck, 'standart', 'deck_mode');
update_post_meta($index_wild_deck, '_deck_code', $index_wild_code);
hs_integration_assert($index_mode_slugs($index_wild_deck) === array('volnyj'), 'Wild deck code did not move the deck to Вольный');

// Brawl and multi-mode decks are editorial choices and stay untouched.
$index_brawl_deck = $index_new_deck('Feed Index Brawl Deck', 6);
wp_set_object_terms($index_brawl_deck, 'tavern', 'deck_mode');
update_post_meta($index_brawl_deck, '_deck_code', $index_standard_code);
hs_integration_assert($index_mode_slugs($index_brawl_deck) === array('tavern'), 'brawl deck mode was overwritten');

$index_multi_deck = $index_new_deck('Feed Index Multi Mode Deck', 7);
wp_set_object_terms($index_multi_deck, array('standart', 'volnyj'), 'deck_mode');
update_post_meta($index_multi_deck, '_deck_code', $index_wild_code);
hs_integration_assert($index_mode_slugs($index_multi_deck) === array('standart', 'volnyj'), 'multi-mode deck was overwritten');

// Backfill of old decks: dry run writes nothing, the real run writes once. Without the
// generator set base an old "Standard" format byte is not trusted (cards may have rotated).
$index_old_wild_deck = $index_new_deck('Feed Index Old Wild Deck', 8);
wp_set_object_terms($index_old_wild_deck, 'standart', 'deck_mode');
$index_raw_meta($index_old_wild_deck, array('_deck_code' => $index_wild_code, '_deck_wins' => 10, '_deck_losses' => 6));
$index_old_standard_deck = $index_new_deck('Feed Index Old Standard Deck', 10);
wp_set_object_terms($index_old_standard_deck, 'volnyj', 'deck_mode');
$index_raw_meta($index_old_standard_deck, array('_deck_code' => $index_standard_code));
$index_old_ids = array($index_old_wild_deck, $index_old_standard_deck);

$index_dry_run = Unified_HS_Deck_Feed_Index::reindex_posts($index_old_ids, true);
hs_integration_assert(
    $index_dry_run['stats'] === 2
        && $index_dry_run['modes'] === array($index_old_wild_deck => array('standart', 'volnyj'))
        && $index_dry_run['unvalidated'] === 1,
    'dry run does not report the old deck changes'
);
hs_integration_assert(
    get_post_meta($index_old_wild_deck, Unified_HS_Deck_Feed_Index::GAMES_META, true) === ''
        && $index_mode_slugs($index_old_wild_deck) === array('standart'),
    'dry run wrote changes'
);
$index_run = Unified_HS_Deck_Feed_Index::reindex_posts($index_old_ids, false);
hs_integration_assert(
    $index_run['stats'] === 2
        && get_post_meta($index_old_wild_deck, Unified_HS_Deck_Feed_Index::GAMES_META, true) === '16'
        && get_post_meta($index_old_wild_deck, Unified_HS_Deck_Feed_Index::WINRATE_META, true) === '62.5'
        && $index_mode_slugs($index_old_wild_deck) === array('volnyj')
        && $index_mode_slugs($index_old_standard_deck) === array('volnyj'),
    'reindex did not write the old deck sort keys and Wild mode, or trusted an unvalidated Standard byte'
);
$index_again = Unified_HS_Deck_Feed_Index::reindex_posts($index_old_ids, false);
hs_integration_assert($index_again['stats'] === 0 && $index_again['modes'] === array(), 'reindex is not idempotent');

// The feed accepts ten games inclusive and keeps decks with no record.
$index_min_games_shown = $index_new_deck('Feed Index Ten Games Deck', 11);
update_post_meta($index_min_games_shown, '_deck_wins', 6);
update_post_meta($index_min_games_shown, '_deck_losses', 4);
$index_min_games_hidden = $index_new_deck('Feed Index Nine Games Deck', 12);
update_post_meta($index_min_games_hidden, '_deck_wins', 6);
update_post_meta($index_min_games_hidden, '_deck_losses', 3);
$index_above_min = $index_new_deck('Feed Index Eleven Games Deck', 13);
update_post_meta($index_above_min, '_deck_games', 11);
$index_filter_decks = new ReflectionMethod($index_manager, 'filter_decks');
$index_filter_decks->setAccessible(true);
hs_integration_assert(
    array_map('intval', $index_filter_decks->invoke($index_manager, array($index_min_games_shown, $index_min_games_hidden, $index_above_min, $index_empty_deck)))
        === array($index_min_games_shown, $index_above_min, $index_empty_deck),
    'feed must hide nine games, show ten or more and preserve decks without statistics'
);

// Deleting a deck must not leave recreated sort keys behind.
foreach ($index_ids as $index_id) {
    wp_delete_post($index_id, true);
}
$index_id_list = implode(',', array_map('intval', $index_ids));
hs_integration_assert(
    (int) $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->postmeta} WHERE post_id IN ({$index_id_list})") === 0,
    'deleted decks left post meta behind'
);
$GLOBALS['hs_decks_manager'] = $index_previous_manager;
