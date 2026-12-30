<?php
/** Disposable WordPress only. Exercise the real client through the HTTP boundary. */
if (wp_get_environment_type() !== 'local' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Requires disposable local WordPress');
}
foreach (['region=EU&name=Alpha', 'name=Alpha&region=EU'] as $query) {
    delete_transient('hs_koloda_' . hash('sha256','https://api.kolodahearthstone.com/v1/leaderboards/player?' . $query));
}
delete_option('hs_leaderboards_disabled');
foreach (['snapshot', 'decks', 'names', 'players'] as $option) delete_option('hs_leaderboards_' . $option);
// The decks plugin registers its types from the next request.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$activation = activate_plugin('wp-manacost-decks_old/unified-hs-plugins.php');
if (is_wp_error($activation)) throw new RuntimeException($activation->get_error_message());
if (in_array('reset', $args, true)) return;
flush_rewrite_rules(false);
// A recent deck of a player who stands in the table.
if (!get_posts(['post_type'=>'hs_deck', 'name'=>'alpha-ladder-deck', 'fields'=>'ids'])) {
    if (!term_exists('Рыцарь смерти', 'deck_class')) wp_insert_term('Рыцарь смерти', 'deck_class', ['slug'=>'death-knight']);
    $deck = wp_insert_post(['post_type'=>'hs_deck', 'post_status'=>'publish', 'post_title'=>'Колода Альфы', 'post_name'=>'alpha-ladder-deck', 'meta_input'=>[
        '_deck_player'=>'Alpha_HS', '_deck_code'=>'AAECAfHhBAqWggfDgweCmAfSrgeosQeb1AeE6Ael+ge3gAiLhggKh/YE/fwGgf0GupUHmLAH0MUHi/oH2/oH+/sHvYwIAAA=',
    ]], true);
    if (is_wp_error($deck)) throw new RuntimeException($deck->get_error_message());
    wp_set_object_terms($deck, 'Рыцарь смерти', 'deck_class');
    // A deck saved without the editor form starts hidden.
    update_post_meta($deck, '_hide_from_feed', '0');
}
HS_Leaderboards_Sync::schedule();
if ('hourly' !== wp_get_scheduled_event('hs_leaderboards_sync')->schedule) {
    throw new RuntimeException('Missing hourly event');
}
do_action('hs_leaderboards_sync');
if (!HS_Leaderboards_Data::local(HS_Leaderboards_Data::selection([])) || isset(wp_load_alloptions()['hs_leaderboards_snapshot'])) {
    throw new RuntimeException('Missing or autoloaded leaderboard');
}
foreach (['names', 'players'] as $option) {
    if (!get_option('hs_leaderboards_' . $option) || isset(wp_load_alloptions()['hs_leaderboards_' . $option])) {
        throw new RuntimeException('Missing or autoloaded ' . $option);
    }
}
if ('Колода Альфы' !== (HS_Leaderboards_Places::deck('standard', 'EU', 'Alpha')['label'] ?? '')) {
    throw new RuntimeException('The deck did not reach its player');
}
