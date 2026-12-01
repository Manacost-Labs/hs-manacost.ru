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

foreach (array('standart' => 'Стандарт', 'volnyj' => 'Вольный', 'potasovka' => 'Потасовка') as $index_slug => $index_name) {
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
Unified_HS_Deck_Feed_Index::sync($index_empty_deck);
hs_integration_assert(
    get_post_meta($index_empty_deck, Unified_HS_Deck_Feed_Index::GAMES_META, true) === '0'
        && get_post_meta($index_empty_deck, Unified_HS_Deck_Feed_Index::WINRATE_META, true) === '0',
    'deck without statistics has no zero sort keys'
);

// Sorting by winrate or games returns every deck, highest first; the min filters use the same values.
$index_query_args = new ReflectionMethod($index_manager, 'build_deck_feed_query_args');
$index_feed_ids = static function (array $filters) use ($index_manager, $index_query_args, &$index_ids) {
    $args = $index_query_args->invoke($index_manager, array_merge(array(
        'search' => '', 'class' => '', 'mode' => '', 'period' => 0, 'date_from' => '', 'date_to' => '',
        'archetype' => '', 'streamer' => '', 'source' => '', 'tags' => array(), 'tags_mode' => 'any',
        'dust_max' => 0, 'games_min' => 0, 'winrate_min' => 0, 'sort' => 'date', 'page' => 1,
    ), $filters), 50, array());
    $args['post__in'] = $index_ids;
    $args['fields'] = 'ids';
    $args['posts_per_page'] = 50;
    return array_map('intval', (new WP_Query($args))->posts);
};
hs_integration_assert(
    $index_feed_ids(array('sort' => 'winrate')) === array($index_record_deck, $index_editor_deck, $index_empty_deck),
    'winrate sort does not return every deck by winrate'
);
hs_integration_assert(
    $index_feed_ids(array('sort' => 'games')) === array($index_editor_deck, $index_record_deck, $index_empty_deck),
    'games sort does not return every deck by games'
);
hs_integration_assert(
    $index_feed_ids(array('games_min' => 30, 'winrate_min' => 60)) === array($index_record_deck),
    'games/winrate minimum filters ignore decks that only have wins and losses'
);

// deckview sets the mode term before the deck code meta; the term must follow the code.
$index_mislabeled_deck = $index_new_deck('Feed Index Mislabeled Standard Deck', 4);
wp_set_object_terms($index_mislabeled_deck, 'volnyj', 'deck_mode');
update_post_meta($index_mislabeled_deck, '_deck_code', $index_standard_code);
hs_integration_assert(
    $index_mode_slugs($index_mislabeled_deck) === array('standart'),
    'Standard deck code did not move the deck from Вольный to Стандарт'
);

$index_wild_deck = $index_new_deck('Feed Index Wild Deck', 5);
wp_set_object_terms($index_wild_deck, 'standart', 'deck_mode');
update_post_meta($index_wild_deck, '_deck_code', $index_wild_code);
hs_integration_assert($index_mode_slugs($index_wild_deck) === array('volnyj'), 'Wild deck code did not move the deck to Вольный');

// Brawl and multi-mode decks are editorial choices and stay untouched.
$index_brawl_deck = $index_new_deck('Feed Index Brawl Deck', 6);
wp_set_object_terms($index_brawl_deck, 'potasovka', 'deck_mode');
update_post_meta($index_brawl_deck, '_deck_code', $index_standard_code);
hs_integration_assert($index_mode_slugs($index_brawl_deck) === array('potasovka'), 'brawl deck mode was overwritten');

$index_multi_deck = $index_new_deck('Feed Index Multi Mode Deck', 7);
wp_set_object_terms($index_multi_deck, array('standart', 'volnyj'), 'deck_mode');
update_post_meta($index_multi_deck, '_deck_code', $index_wild_code);
hs_integration_assert($index_mode_slugs($index_multi_deck) === array('standart', 'volnyj'), 'multi-mode deck was overwritten');

// Backfill of old decks: dry run reports without writing, the real run writes and is idempotent.
$index_old_deck = $index_new_deck('Feed Index Old Deck', 8);
wp_set_object_terms($index_old_deck, 'volnyj', 'deck_mode');
foreach (array('_deck_code' => $index_standard_code, '_deck_wins' => 10, '_deck_losses' => 6) as $index_key => $index_value) {
    $GLOBALS['wpdb']->insert($GLOBALS['wpdb']->postmeta, array('post_id' => $index_old_deck, 'meta_key' => $index_key, 'meta_value' => $index_value));
}
foreach (array(Unified_HS_Deck_Feed_Index::GAMES_META, Unified_HS_Deck_Feed_Index::WINRATE_META) as $index_key) {
    $GLOBALS['wpdb']->delete($GLOBALS['wpdb']->postmeta, array('post_id' => $index_old_deck, 'meta_key' => $index_key));
}
wp_cache_delete($index_old_deck, 'post_meta');
hs_integration_assert(get_post_meta($index_old_deck, Unified_HS_Deck_Feed_Index::GAMES_META, true) === '', 'old deck fixture already has sort keys');

$index_dry_run = Unified_HS_Deck_Feed_Index::reindex_posts(array($index_old_deck), true);
hs_integration_assert(
    $index_dry_run['stats'] === 1 && $index_dry_run['modes'] === array($index_old_deck => array('volnyj', 'standart')),
    'dry run does not report the old deck changes'
);
hs_integration_assert(
    get_post_meta($index_old_deck, Unified_HS_Deck_Feed_Index::GAMES_META, true) === ''
        && $index_mode_slugs($index_old_deck) === array('volnyj'),
    'dry run wrote changes'
);
$index_run = Unified_HS_Deck_Feed_Index::reindex_posts(array($index_old_deck), false);
hs_integration_assert(
    $index_run['stats'] === 1
        && get_post_meta($index_old_deck, Unified_HS_Deck_Feed_Index::GAMES_META, true) === '16'
        && get_post_meta($index_old_deck, Unified_HS_Deck_Feed_Index::WINRATE_META, true) === '62.5'
        && $index_mode_slugs($index_old_deck) === array('standart'),
    'reindex did not write the old deck sort keys and mode'
);
$index_again = Unified_HS_Deck_Feed_Index::reindex_posts(array($index_old_deck), false);
hs_integration_assert($index_again['stats'] === 0 && $index_again['modes'] === array(), 'reindex is not idempotent');

foreach ($index_ids as $index_id) {
    wp_delete_post($index_id, true);
}
$GLOBALS['hs_decks_manager'] = $index_previous_manager;
