<?php
// Standalone fake WordPress HTTP/cache boundary; production plugin runs unchanged.
define('ABSPATH', '/');
$scenario = $argv[1];
if ($scenario === 'disabled' || $scenario === 'download_disabled') {
    define('MANACOST_KOLODA_API_ENABLED', false);
}
$tmp = sys_get_temp_dir() . '/koloda-api-test-' . getmypid();
@mkdir($tmp);
register_shutdown_function(static function () use ($tmp) { array_map('unlink', glob($tmp . '/*') ?: []); @rmdir($tmp); });
function get_temp_dir() { return $GLOBALS['tmp'] . '/'; }
function wp_delete_file($file) { @unlink($file); }
$cache = [];
$calls = [];
$events = [];
$response = ['response' => ['code' => 200], 'headers' => ['content-type' => 'application/json'], 'body' => '{"data":[{"card_id":"TEST_001"}]}'];
class WP_Error {
    public function __construct(public $code, public $message = '', public $data = []) {}
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function __($text, $domain = '') { return $text; }
function get_transient($key) { return $GLOBALS['cache'][$key]['value'] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['cache'][$key] = ['value' => $value, 'ttl' => $ttl]; return true; }
function delete_transient($key) { unset($GLOBALS['cache'][$key]); return true; }
function wp_safe_remote_get($url, $args) {
    $GLOBALS['calls'][] = [$url, $args];
    if (!empty($args['stream']) && is_array($GLOBALS['response'])) {
        file_put_contents($args['filename'], substr($GLOBALS['response']['body'], 0, $args['limit_response_size']));
    }
    return $GLOBALS['response'];
}
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_remote_retrieve_response_code($r) { return $r['response']['code']; }
function wp_remote_retrieve_header($r, $name) { return $r['headers'][$name] ?? ''; }
function add_query_arg($query, $url) { return $url . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ''); }
function do_action($hook, ...$args) { $GLOBALS['events'][] = [$hook, $args]; }
function check($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }
require dirname(__DIR__, 2) . '/wordpress/mu-plugins/manacost-koloda-api.php';
check(count($calls) === 0, 'Loading must not fetch data');
if ($scenario === 'catalogues') {
    foreach ([
        ['/datasets/hsguru_fun_decks', []],
        ['/v1/leaderboards/seasons', []],
        ['/v1/leaderboards', ['region'=>'EU','mode'=>'standard','season'=>100,'offset'=>0,'limit'=>50]],
        ['/v1/leaderboards/players', ['q'=>'Test','limit'=>8]],
        ['/v1/hsguru/streamers', ['days'=>30,'decks'=>8,'sort'=>'active','limit'=>100]],
        ['/v1/hsguru/streaming-now', ['limit'=>60]],
        ['/v1/hsguru/streamers/example/decks', ['limit'=>200,'offset'=>0]],
    ] as [$route, $params]) {
        check(!is_wp_error(Manacost_Koloda_API::get($route, $params)), $route);
    }
    $count = count($calls);
    foreach ([
        ['/datasets/hsguru_fun_decks', ['page'=>1]],
        ['/v1/leaderboards/seasons', ['q'=>'foo']],
        ['/v1/leaderboards/players', ['q'=>'a&limit=1']],
        ['/v1/leaderboards', ['region'=>'x']],
        ['/v1/hsguru/streamers/../decks', []],
        ['/v1/hsguru/streamers', ['limit'=>101]],
        ['/v1/hsguru/streamers/example/decks', ['limit'=>201]],
        ['/v1/hsguru/streaming-now', ['decks'=>1]],
    ] as [$route, $params]) {
        check(is_wp_error(Manacost_Koloda_API::get($route, $params)), $route);
    }
    check(count($calls) === $count, 'Invalid catalogue requests stay local');
    echo "PASS\n"; exit;
}
if (str_starts_with($scenario, 'download')) {
    $replay = '/v1/battlegrounds/matches/ba83a873-08af-4f1a-adba-b77182c76f73/replay';
    $zip = "PK\x03\x04" . str_repeat('z', 60);
    $response = ['response' => ['code' => 200], 'headers' => ['content-type' => 'application/zip'], 'body' => $zip];
    switch ($scenario) {
        case 'download_success':
            $file = Manacost_Koloda_API::download($replay, 1024);
            check(is_string($file) && file_get_contents($file) === $zip, 'Archive is saved to a temporary file');
            [$url, $args] = $calls[0];
            check($url === 'https://api.kolodahearthstone.com' . $replay, 'Host is fixed');
            check($args['stream'] === true && $args['limit_response_size'] === 1025 && $args['redirection'] === 0 && $args['sslverify'] && $args['timeout'] <= 20, 'Bounded streamed GET');
            check(!isset($args['headers']['Cookie']) && !isset($args['headers']['Authorization']), 'No site credentials forwarded');
            unlink($file);
            break;
        case 'download_invalid':
            foreach (['/v1/battlegrounds/matches/ba83a873/replay', '/v1/battlegrounds/matches', '/api/v1/cards', $replay . '/../meta', 'https://localhost' . $replay] as $bad) {
                check(is_wp_error(Manacost_Koloda_API::download($bad, 1024)), 'Only replay archives are downloadable');
            }
            check(is_wp_error(Manacost_Koloda_API::download($replay, 0)) && is_wp_error(Manacost_Koloda_API::download($replay, 99999999)), 'Size limit is bounded');
            check(count($calls) === 0, 'Invalid downloads cause no HTTP');
            break;
        case 'download_disabled':
            check(is_wp_error(Manacost_Koloda_API::download($replay, 1024)) && count($calls) === 0, 'Disable switch stops downloads');
            break;
        case 'download_wrong_type':
        case 'download_not_zip':
        case 'download_too_large':
        case 'download_transport':
        case 'download_server_error':
            if ($scenario === 'download_wrong_type') { $response['headers']['content-type'] = 'text/html'; }
            if ($scenario === 'download_not_zip') { $response['body'] = '<html>not a zip</html>'; }
            if ($scenario === 'download_too_large') { $response['body'] = "PK\x03\x04" . str_repeat('a', 2000); }
            if ($scenario === 'download_transport') { $response = new WP_Error('http_request_failed', 'private transport diagnostic'); }
            if ($scenario === 'download_server_error') { $response['response']['code'] = 503; }
            $result = Manacost_Koloda_API::download($replay, 1024);
            check(is_wp_error($result) && !str_contains($result->message, 'private'), 'Controlled error');
            break;
        case 'download_rate_limit':
            $response['response']['code'] = 429;
            $response['headers']['retry-after'] = '120';
            check(is_wp_error(Manacost_Koloda_API::download($replay, 1024)), 'Rate limit is an error');
            check(is_wp_error(Manacost_Koloda_API::download($replay, 1024)) && count($calls) === 1, 'Cooldown prevents retries');
            check(is_wp_error(Manacost_Koloda_API::get('/v1/arena/classes', ['limit' => 1])) && count($calls) === 1, '429 applies to JSON resources too');
            break;
    }
    check((glob($tmp . '/*') ?: []) === [], 'No temporary archive is left behind');
    echo "PASS\n";
    exit;
}
foreach (['/v1/battlegrounds/matches', '/v1/battlegrounds/matches/ba83a873-08af-4f1a-adba-b77182c76f73', '/datasets/hsreplay_arena_legendaries', '/demo/view/hsreplay_arena_cards_advanced', '/datasets/hsreplay_battlegrounds_comps', '/datasets/firestone_bg_composition_strategies', '/v1/battlegrounds/firestone/compositions', '/v1/battlegrounds/firestone/composition-strategies'] as $allowed) {
    if ($scenario === 'success') {
        $probe = Manacost_Koloda_API::get($allowed, ['complete' => 'true', 'limit' => 30]);
        check(!is_wp_error($probe), 'Match archive routes are readable');
    }
}
if ($scenario === 'success') {
    foreach (['legend', 'wild_legend', 'diamond_4to1'] as $rank) {
        $path = '/datasets/hsguru_matchups_' . $rank;
        check(!is_wp_error(Manacost_Koloda_API::get($path)), 'Published matrix');
        check(is_wp_error(Manacost_Koloda_API::get($path, ['period' => 'past_day'])), 'No invented dataset filters');
    }
    check(is_wp_error(Manacost_Koloda_API::get('/datasets/hsguru_matchups_wild_diamond_4to1')), 'Unknown matrix');
}
foreach (['/v1/battlegrounds/timewarped', '/v1/battlegrounds/timewarped/slices', '/v1/battlegrounds/heroes/stats', '/v1/battlegrounds/heroes/stats/slices'] as $allowed) {
    if ($scenario === 'success') {
        $probe = Manacost_Koloda_API::get($allowed, ['mmr' => 'TOP_50_PERCENT', 'period' => 'LAST_7_DAYS'], 300);
        check(!is_wp_error($probe), 'Timewarped statistics routes are readable');
    }
}
if ($scenario === 'success') {
    $query = ['format' => 'standard', 'card' => 'BE_044', 'base' => 'top'];
    check(!is_wp_error(Manacost_Koloda_API::get('/v1/hsreplay/assemble/cards', ['format' => 'wild'])), 'Assemble catalogue is readable');
    check(!is_wp_error(Manacost_Koloda_API::get('/v1/hsreplay/assemble', $query)), 'Assemble choices are readable');
    $query['base'] = '121051';
    check(!is_wp_error(Manacost_Koloda_API::get('/v1/hsreplay/assemble', $query)), 'Selected base is readable');
    foreach (['/v1/arena/classes', '/v1/hsreplay/assemble/cards', '/v1/hsreplay/assemble/other'] as $bad) {
        check(is_wp_error(Manacost_Koloda_API::get($bad, $query)), 'Selection is limited to the exact detail route');
    }
    foreach ([['base' => '../'], ['card' => ['BE_044']], ['format' => 'arena'], ['base' => 0], ['other' => 1]] as $bad) {
        check(is_wp_error(Manacost_Koloda_API::get('/v1/hsreplay/assemble', $bad + $query)), 'Reject invalid selection');
    }
    $slice = ['format' => 'brawl', 'rank' => 'top_5k', 'period' => 'patch_37.2.2', 'coin' => 'on_coin', 'opponent_class' => 'MAGE', 'region' => 'EU', 'mode' => 'fresh', 'min_games' => '10'];
    check(!is_wp_error(Manacost_Koloda_API::get('/v1/hsguru/meta/slice', $slice)), 'Meta slice is readable');
    foreach ([['format' => 'arena'], ['rank' => 'top_9000'], ['period' => '../x'], ['period' => ['past_day']], ['coin' => ''], ['opponent_class' => 'mage'], ['region' => 'XX'], ['mode' => 'raw'], ['min_games' => '1'], ['limit' => '9']] as $bad) {
        check(is_wp_error(Manacost_Koloda_API::get('/v1/hsguru/meta/slice', $bad + $slice)), 'Reject an unknown filter of the slice');
    }
    check(is_wp_error(Manacost_Koloda_API::get('/v1/hsguru/meta/slice', array_diff_key($slice, ['region' => 1]))), 'A slice names every filter');
    check(is_wp_error(Manacost_Koloda_API::get('/v1/hsguru/meta/slice/x', $slice)), 'No other route below the slice');
    // Every value of the meta page passes the client: a filter added in one place only would look like an outage.
    require dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-archetypes/values.php';
    require dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-meta/source.php';
    $first = static fn(array $entries): array => array_values(array_filter(array_column($entries, 0)));
    $values = ['format' => $first(HS_Meta_Source::FORMATS), 'rank' => $first(HS_Meta_Source::RANKS), 'period' => [...$first(HS_Meta_Source::PERIODS), 'black_empire', 'arcane_seal_nerf'],
        'coin' => $first(HS_Meta_Source::COINS), 'region' => $first(HS_Meta_Source::REGIONS), 'mode' => $first(HS_Meta_Source::MODES),
        'opponent_class' => ['any', ...array_map('strtoupper', array_keys(HS_Meta_Source::OPPONENTS))]];
    check(array_map('count', $values) === ['format' => 3, 'rank' => 9, 'period' => 9, 'coin' => 3, 'region' => 6, 'mode' => 2, 'opponent_class' => 12], 'The filters of the page are counted');
    foreach ($values as $name => $list) {
        foreach ($list as $value) {
            check(!is_wp_error(Manacost_Koloda_API::get('/v1/hsguru/meta/slice', [$name => $value] + $slice)), "The client accepts $name=$value");
        }
    }
}
if ($scenario === 'success') {
    foreach (['hsreplay_cards_legend_7d', 'hsreplay_cards_diamond_7d', 'hsreplay_cards_wild_legend_7d', 'hsreplay_cards_wild_diamond_7d'] as $dataset) {
        check(!is_wp_error(Manacost_Koloda_API::get('/datasets/' . $dataset, [], 300)), 'Card library statistics datasets are readable');
    }
}
if ($scenario === 'dataset_size') {
    // Whole-format card statistics exceed the ordinary limit; other resources keep it.
    $response['body'] = '{"data":"' . str_repeat('a', 3 * 1048576) . '"}';
    check(!is_wp_error(Manacost_Koloda_API::get('/datasets/hsreplay_cards_wild_diamond_7d', [], 300)), 'Large card statistics dataset is accepted');
    check(is_wp_error(Manacost_Koloda_API::get('/api/v1/cards', ['page' => 3], 300)), 'Other resources keep the 2 MB limit');
    check([] === array_filter(array_keys($cache), static fn($key) => !str_ends_with($key, '_error')), 'Large datasets are never cached as a transient');
    check(20 === $calls[count($calls) - 2][1]['timeout'] && 5 === end($calls)[1]['timeout'], 'Datasets get a longer timeout');
    $response['body'] = '{"data":"' . str_repeat('a', 9 * 1048576) . '"}';
    check(!is_wp_error(Manacost_Koloda_API::get('/datasets/hsreplay_cards_wild_legend_7d', [], 300)), 'Datasets have headroom above the current Wild size');
    $response['body'] = '{"data":"' . str_repeat('a', 12582913) . '"}';
    $large = Manacost_Koloda_API::get('/datasets/hsreplay_cards_legend_7d', [], 300);
    check(is_wp_error($large) && 'koloda_too_large' === $large->get_error_code(), 'An exceeded dataset limit has its own error code');
    echo "PASS\n"; exit;
}
if ($scenario === 'invalid_path') {
    check(is_wp_error(Manacost_Koloda_API::get('/v1/battlegrounds/matches/ba83a873-08af-4f1a-adba-b77182c76f73/replay')), 'Binary replay is not a JSON route');
    check(is_wp_error(Manacost_Koloda_API::get('/v1/battlegrounds/timewarped/126235')), 'Only the timewarped list and slices are readable');
    check(is_wp_error(Manacost_Koloda_API::get('/v1/battlegrounds/heroes/stats/134502')) && is_wp_error(Manacost_Koloda_API::get('/v1/battlegrounds/heroes/statsx')), 'Only the hero statistics list and slices are readable');
}
if ($scenario === 'success') {
    Manacost_Koloda_API::get('/api/v1/cards', ['page' => 7], 300);
    Manacost_Koloda_API::get('/api/v1/cards', ['page' => 8], 1);
    Manacost_Koloda_API::get('/api/v1/cards', ['page' => 9]);
    $ttl = static fn(string $url) => $cache['hs_koloda_' . hash('sha256', $url)]['ttl'] ?? null;
    check($ttl('https://api.kolodahearthstone.com/api/v1/cards?page=7') === 300, 'Short keep lifetime');
    check($ttl('https://api.kolodahearthstone.com/api/v1/cards?page=8') === 300, 'Keep lifetime is at least the fresh window');
    check($ttl('https://api.kolodahearthstone.com/api/v1/cards?page=9') === 86400, 'Default keep lifetime is a day');
}
$calls = [];
$path = '/api/v1/constructed-cards';
$query = ['per_page' => 1, 'page' => 1];
$seed = in_array($scenario, ['warm', 'query_order', 'query_isolation', 'stale', 'recovery'], true);
if ($seed) {
    $first = Manacost_Koloda_API::get($path, $query);
    check(!is_wp_error($first), 'Seed succeeds');
    if (in_array($scenario, ['stale', 'recovery'], true)) {
        foreach ($cache as &$entry) {
            if (isset($entry['value']['fresh_until'])) { $entry['value']['fresh_until'] = time() - 1; }
        }
        unset($entry);
    }
}
switch ($scenario) {
    case 'empty': $response['body'] = '{"data":[]}'; break;
    case 'query_order': $query = ['page' => 1, 'per_page' => 1]; break;
    case 'query_isolation': $query['page'] = 2; break;
    case 'invalid_path':
        foreach (['https://localhost/', '/admin/api-tokens', '/v1/auth/token', '/api/v1/cards/../meta', '/api/v1/cards%2f..', '/api/v1/cards?foo=bar', '/datasets', '/datasets/hsreplay_battlegrounds_compositions', '/v1/battlegrounds/firestone/anything', '/datasets/hsreplay_arena', '/datasets/hsreplay_arena_legendaries/../x', '/admin/datasets/hsreplay_arena_legendaries', '/demo/view/hsreplay_arena_cards', '/demo/view/hsreplay_arena_cards_advanced/x', '/demo/view', '/demo/hsreplay_arena_cards_advanced', '/datasets/hsreplay_cards_legend_14d', '/datasets/hsreplay_cards_platinum_7d', '/datasets/hsreplay_cards_wild_legend_7d/x'] as $bad) {
            check(is_wp_error(Manacost_Koloda_API::get($bad)), 'Reject unsafe path');
        }
        check(count($calls) === 0, 'Unsafe paths cause no HTTP'); echo "PASS\n"; exit;
    case 'invalid_query': $query = ['api_key' => 'do-not-send']; break;
    case 'pagination': $query = ['per_page' => 10001]; break;
    case 'timeout': case 'dns': case 'tls': case 'stale': case 'cooldown': case 'recovery':
        $response = new WP_Error('http_request_failed', 'private transport diagnostic'); break;
    case 'unauthorized': $response['response']['code'] = 401; break;
    case 'forbidden': $response['response']['code'] = 403; break;
    case 'not_found': $response['response']['code'] = 404; break;
    case 'redirect': $response['response']['code'] = 302; break;
    case 'rate_limit': case 'retry_date':
        $response['response']['code'] = 429;
        $response['headers']['retry-after'] = $scenario === 'retry_date' ? gmdate('D, d M Y H:i:s', time() + 120) . ' GMT' : '120';
        break;
    case 'server_error': $response['response']['code'] = 503; break;
    case 'malformed': $response['body'] = '{broken'; break;
    case 'wrong_type': $response['headers']['content-type'] = 'text/html'; break;
    case 'too_large': $response['body'] = str_repeat('a', 2097153); break;
}
$result = Manacost_Koloda_API::get($path, $query);
if (in_array($scenario, ['success', 'empty', 'warm', 'query_order', 'query_isolation', 'stale', 'recovery'], true)) {
    check(!is_wp_error($result), 'Returns data');
    check($result['stale'] === in_array($scenario, ['stale', 'recovery'], true), 'Freshness is explicit');
    if ($scenario === 'empty') { check($result['data']['data'] === [], 'Empty results are valid'); }
    if (in_array($scenario, ['warm', 'query_order'], true)) { check(count($calls) === 1, 'Warm cache avoids HTTP'); }
    if ($scenario === 'query_isolation') { check(count($calls) === 2, 'Pages have separate cache'); }
} else {
    check(is_wp_error($result), 'Returns controlled error');
    check(!str_contains($result->message, 'private'), 'No transport diagnostic leaks');
}
if (in_array($scenario, ['disabled', 'invalid_query', 'pagination'], true)) {
    check(count($calls) === 0, 'Disabled/invalid requests cause no HTTP');
}
if (in_array($scenario, ['cooldown', 'rate_limit', 'retry_date'], true)) {
    $second = Manacost_Koloda_API::get($path, $query);
    check(is_wp_error($second) && count($calls) === 1, 'Cooldown prevents retries');
    if ($scenario !== 'cooldown') {
        $other = Manacost_Koloda_API::get('/v1/arena/classes', ['limit' => 1]);
        check(is_wp_error($other) && count($calls) === 1, '429 applies across resources');
        check($result->get_error_data()['retry_after'] >= 119, 'Honours Retry-After');
    }
}
if ($scenario === 'recovery') {
    foreach ($cache as $key => $entry) {
        if ($entry['value'] instanceof WP_Error) { unset($cache[$key]); }
    }
    $response = ['response' => ['code' => 200], 'headers' => ['content-type' => 'application/json'], 'body' => '{"data":[{"card_id":"RECOVERED"}]}'];
    $result = Manacost_Koloda_API::get($path, $query);
    check(!$result['stale'] && $result['data']['data'][0]['card_id'] === 'RECOVERED', 'Recovers after cooldown');
}
foreach ($calls as [$url, $args]) {
    check(str_starts_with($url, 'https://api.kolodahearthstone.com/'), 'Host is fixed');
    check($args['redirection'] === 0 && $args['timeout'] <= 5 && $args['sslverify'], 'Bounded secure HTTP');
    check(!isset($args['headers']['Cookie']) && !isset($args['headers']['Authorization']), 'No site credentials forwarded');
}
echo "PASS\n";
