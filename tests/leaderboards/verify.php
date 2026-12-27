<?php
define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
function check($ok, $what) { if (!$ok) throw new RuntimeException($what); }
function add_filter($hook, $callback, $priority = 10, ...$args) { $GLOBALS['hooks'][$hook][$callback[0]] = $priority; }
function add_action(...$args) { add_filter(...$args); }
function do_action(...$args) {}
function apply_filters($key, $value) { return $value; }
function home_url($path = '') { return 'https://hs-manacost.ru' . $path; }
function esc_url($url) { return htmlspecialchars($url); }
function esc_attr($value) { return htmlspecialchars($value); }
function esc_html($value) { return htmlspecialchars($value); }
function wp_unslash($s) { return $s; }
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) {
    check(false === $autoload && $key === 'hs_leaderboards_snapshot', 'Only own non-autoloaded option');
    $GLOBALS['options'][$key] = $value;
    return true;
}
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['cache'][$key] = $value; }
function delete_transient($key) { unset($GLOBALS['cache'][$key]); }
function is_wp_error($result) { return $result === false; }
class Manacost_Koloda_API {
    public static function get($path, $query = [], $keep = null) {
        $GLOBALS['calls'][] = [$path, $query];
        $data = $GLOBALS['responses'][$path] ?? false;
        return $data === false ? false : ['data' => ['data' => $data], 'stale' => false];
    }
}
$dir = dirname(__DIR__, 2) . '/wordpress/mu-plugins/';
if (file_exists($dir.'hs-leaderboards.php')) require $dir.'hs-leaderboards.php';
check(($hooks['pre_handle_404']['HS_Leaderboards_Page'] ?? null) === 20, 'Leaderboard must handle 404 after Newspaper');
$_SERVER['REQUEST_URI'] = '/leaderboards/?mode=wild';
check(HS_Leaderboards_Page::request([]) === ['hs_leaderboards' => 1], 'Own route');
$options['hs_leaderboards_disabled'] = true;
check(!HS_Leaderboards_Page::request([]), 'Disabled page');
unset($options['hs_leaderboards_disabled']);
$_SERVER['REQUEST_URI'] = '/leaderboards/other/';
check(HS_Leaderboards_Page::request(['p'=>3]) === ['p'=>3], 'Unrelated path');
$responses = require __DIR__.'/provider.php';
HS_Leaderboards_Sync::run();
$initial = $options['hs_leaderboards_snapshot'];
$args = HS_Leaderboards_Data::selection(['region'=>[], 'mode'=>'other', 'rank'=>'49']);
$count = count($calls);
$view = HS_Leaderboards_Data::local($args);
$html = HS_Leaderboards_Render::table($args, $view);
check(count($calls) === $count && str_contains($html, 'Alpha') && str_contains($html, '+2'), 'Offline first page with rank change');
check(str_contains($html, '2.5') === false, 'Unrated board');
foreach ([false, [], array_replace($view, ['rows'=>[]]), array_replace($view, ['total'=>3])] as $bad) {
    $responses['/v1/leaderboards'] = $bad;
    HS_Leaderboards_Sync::run();
    check($initial === $options['hs_leaderboards_snapshot'], 'Retain complete snapshot');
}
$args = HS_Leaderboards_Data::selection(['rank'=>'151']);
check($args['page'] === 4, 'Jump to rank');
$args = HS_Leaderboards_Data::selection(['rank'=>'151','q'=>'Юра']);
check($args['page'] === 1 && !$args['rank'], 'Search resets jump');
$responses = require __DIR__.'/provider.php';
$search = HS_Leaderboards_Sync::details($args);
check(str_contains($search, 'Alpha · EU') && end($calls)[1]['q'] === '%D0%AE%D1%80%D0%B0', 'Encoded search and regional hits');
$profile = HS_Leaderboards_Sync::details(HS_Leaderboards_Data::selection(['player'=>'Alpha']));
check(str_contains($profile,'aria-label="Динамика места"'), 'Player rank chart');
check(str_contains($profile,'2026-12-27 · №1') && str_contains($profile,'К месту в таблице'), 'Player details');
$season = $responses['/v1/leaderboards/player']['seasons'][0];
unset($season['best_rank']);
$season['last_rank'] = 55000;
$detail = HS_Leaderboards_Render::profile(HS_Leaderboards_Data::selection(['player'=>'Alpha']), ['seasons'=>[$season]]);
check(!str_contains($detail, 'лучшее место 0') && !str_contains($detail, 'К месту в таблице'), 'No invented rank or inaccessible rank link');
check(str_contains($detail, '№5 → №1'), 'Chart identifies starting and ending position');
$jump = HS_Leaderboards_Render::table(HS_Leaderboards_Data::selection(['rank'=>'49']), $view);
check(str_contains($jump, 'Место 49 отсутствует'), 'Out-of-range jump is announced');
$count = count($calls);
check(HS_Leaderboards_Sync::details(HS_Leaderboards_Data::selection(['season'=>'789'])) === '' && count($calls) === $count, 'Unknown season blocked');
$responses['/v1/leaderboards']['snapshot']['captured_at'] = '2026-11-15T00:00:00Z';
HS_Leaderboards_Sync::run();
check($initial === $options['hs_leaderboards_snapshot'], 'Reject older results');
$responses['/v1/leaderboards']['snapshot']['captured_at'] = '2026-12-28T00:00:00Z';
$responses['/v1/leaderboards']['rows'][0]['name'] = 'Newcomer';
HS_Leaderboards_Sync::run();
check(HS_Leaderboards_Data::local(HS_Leaderboards_Data::selection([]))['rows'][0]['name'] === 'Newcomer', 'Recovery');
echo "PASS\n";
