<?php
// Deterministic card-history boundary. Never loaded outside the disposable site.
if (wp_get_environment_type() !== 'local' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Disposable loopback WordPress required');
}
// The editor box is off on the sites; this suite still covers the dialog behind the switch.
add_filter('hs_card_changes_editor', '__return_true');
add_filter('pre_http_request', static function ($pre, $args, $url) {
    if (preg_match('#^https://api\.kolodahearthstone\.com/api/v1/(cards|constructed-cards)\?(.*)$#', $url, $m)) {
        // Archive card search: recorded responses for the two queries the tests use, an empty list otherwise.
        update_option('hs_cc_fixture_search_calls', (int) get_option('hs_cc_fixture_search_calls', 0) + 1, false);
        if (get_option('hs_cc_fixture_mode') === 'down') return new WP_Error('http_request_failed', 'Fixture outage');
        parse_str($m[2], $q);
        $file = ($m[1] === 'cards' && ($q['q'] ?? '') === 'Жертвенный страж гнева') ? 'search-bg-wrathguard' : (($m[1] === 'constructed-cards' && ($q['q'] ?? '') === 'Матриарх') ? 'search-constructed-matriarch' : '');
        $body = $file !== '' ? file_get_contents(ABSPATH . ".integration/card-changes/$file.json") : '{"data":[],"pagination":{"total":0}}';
        return ['response' => ['code' => 200], 'headers' => ['content-type' => 'application/json; charset=utf-8'], 'body' => $body];
    }
    if (!preg_match('#^https://api\.kolodahearthstone\.com/api/v1/card-history/(constructed_card|card)/([A-Za-z0-9_]+)(?:\?|$)#', $url, $m)) return $pre;
    foreach (['hs_cc_fixture_calls', 'hs_cc_fixture_calls_' . get_current_user_id()] as $counter) update_option($counter, (int) get_option($counter, 0) + 1, false);
    if (get_option('hs_cc_fixture_mode') === 'down') return new WP_Error('http_request_failed', 'Fixture outage');
    $file = ABSPATH . ".integration/card-changes/{$m[1]}-{$m[2]}.json";
    if (!is_readable($file)) return ['response' => ['code' => 404], 'headers' => [], 'body' => ''];
    return ['response' => ['code' => 200], 'headers' => ['content-type' => 'application/json; charset=utf-8'], 'body' => file_get_contents($file)];
}, 10, 3);
// Lets the browser test prove which endpoints reach the provider: it reads the call counter of its user before and
// after. Another user works in the editor at the same time.
add_action('wp_ajax_hs_cc_fixture_calls', static function () {
    if (!current_user_can('edit_posts')) wp_send_json_error(null, 403);
    wp_send_json_success((int) get_option('hs_cc_fixture_calls_' . get_current_user_id(), 0));
});
