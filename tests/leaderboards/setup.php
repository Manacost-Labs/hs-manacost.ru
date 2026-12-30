<?php
/** Disposable WordPress only. Exercise the real client through the HTTP boundary. */
if (wp_get_environment_type() !== 'local' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Requires disposable local WordPress');
}
foreach (['region=EU&name=Alpha', 'name=Alpha&region=EU'] as $query) {
    delete_transient('hs_koloda_' . hash('sha256','https://api.kolodahearthstone.com/v1/leaderboards/player?' . $query));
}
delete_option('hs_leaderboards_disabled');
delete_option('hs_leaderboards_snapshot');
delete_option('hs_leaderboards_decks');
if (in_array('reset', $args, true)) return;
HS_Leaderboards_Sync::schedule();
if ('hourly' !== wp_get_scheduled_event('hs_leaderboards_sync')->schedule) {
    throw new RuntimeException('Missing hourly event');
}
do_action('hs_leaderboards_sync');
if (!HS_Leaderboards_Data::local(HS_Leaderboards_Data::selection([])) || isset(wp_load_alloptions()['hs_leaderboards_snapshot'])) {
    throw new RuntimeException('Missing or autoloaded leaderboard');
}
