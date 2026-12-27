<?php
define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
function check($ok, $what) { if (!$ok) throw new RuntimeException($what); }
function add_filter($hook, $callback, $priority = 10, ...$args) { $GLOBALS['hooks'][$hook][$callback[0]] = $priority; }
function add_action(...$args) { add_filter(...$args); }
function do_action(...$args) {}
function apply_filters($key, $value) { return $GLOBALS['filtered'][$key] ?? $value; }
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
$responses['/v1/leaderboards/stats'] = ['thresholds'=>[['rank'=>100,'reached'=>true,'rating'=>null]]];
HS_Leaderboards_Sync::run();
$initial = $options['hs_leaderboards_snapshot'];

// Case-insensitive mode/region normalization and whitespace trimming.
$norm = HS_Leaderboards_Data::selection(['mode'=>' WILD ', 'region'=>' us ', 'rank'=>' 49 ']);
check($norm['mode'] === 'wild' && $norm['region'] === 'US' && $norm['rank'] === 49, 'Normalized selection');

$args = HS_Leaderboards_Data::selection(['region'=>[], 'mode'=>'other', 'rank'=>'49']);
$count = count($calls);
$view = HS_Leaderboards_Data::local($args);
$html = HS_Leaderboards_Render::table($args, $view);
check(count($calls) === $count && str_contains($html, 'Alpha') && str_contains($html, '+2'), 'Offline first page with rank change');
check(str_contains($html, '2.5') === false, 'Unrated board');

// Distinguish genuine zero movement from unavailable daily data.
$zero_vs_na = $view;
$zero_vs_na['days'] = ['2026-12-26', '2026-12-27'];
$zero_vs_na['rows'] = [
    ['rank'=>1,'name'=>'Steady','rating'=>null,'previous_rank'=>1],
    ['rank'=>2,'name'=>'Fresh','rating'=>null,'previous_rank'=>null],
];
$delta_html = HS_Leaderboards_Render::table(HS_Leaderboards_Data::selection([]), $zero_vs_na);
check(str_contains($delta_html, 'lb-delta--same') && str_contains($delta_html, 'Без изменений за сутки'), 'Genuine no movement labeled');
check(str_contains($delta_html, 'lb-delta--na') && str_contains($delta_html, 'Нет данных за прошлые сутки'), 'Unavailable delta labeled');

// Single-day active snapshot must not fabricate 0 daily change.
$one_day = $zero_vs_na;
$one_day['days'] = ['2026-12-27'];
$one_day_html = HS_Leaderboards_Render::table(HS_Leaderboards_Data::selection([]), $one_day);
check(!str_contains($one_day_html, 'lb-delta--same') && str_contains($one_day_html, 'lb-delta--na'), 'Single-day board treats delta as unavailable');

// Finalized archive season omits daily-change column and uses as_of_day in caption.
$final_view = $zero_vs_na;
$final_view['board']['final'] = true;
$final_view['snapshot']['as_of_day'] = '2026-11-30';
$final_view['snapshot']['captured_at'] = '2026-12-01T03:48:51+00:00';
$final_html = HS_Leaderboards_Render::table(HS_Leaderboards_Data::selection(['season'=>'157']), $final_view);
check(!str_contains($final_html, 'За сутки') && str_contains($final_html, 'Итоги 30.11.2026'), 'Finalized archive omits daily delta and uses as_of_day');

// Daily movement exists only for a running season; three leaders and streamers stand out.
$filtered['hs_leaderboards_faces'] = ['alpha'=>['best'=>1,'avatar'=>'https://cdn.example/alpha.png'],'steady'=>['best'=>1,'avatar'=>'https://cdn.example/steady.png'],'fresh'=>['best'=>9,'avatar'=>'https://cdn.example/fresh.png']];
$face_html = HS_Leaderboards_Render::table(HS_Leaderboards_Data::selection([]), $zero_vs_na);
check(str_contains($face_html, 'steady.png') && !str_contains($face_html, 'fresh.png'), 'A namesake who never stood this high gets no streamer picture');
check(1 === preg_match('~<span class="hs-avatar"[^>]*>S<img [^>]*steady\.png"[^>]*is-broken[^>]*></span>~', $face_html), 'A picture that does not load leaves the first letter of the name');
check(!str_contains(HS_Leaderboards_Render::table(HS_Leaderboards_Data::selection(['mode'=>'arena']), $zero_vs_na), 'steady.png'), 'Streamer pictures belong to the ladder only');
check(str_contains($face_html, 'lb-top lb-top--1'), 'Leaders are marked');
unset($filtered);

// The bare address shows every region; a region in the link always opens its table.
$_SERVER['REQUEST_URI'] = '/leaderboards/';
check(HS_Leaderboards_Board::url(HS_Leaderboards_Data::selection([])) === '/leaderboards/?region=EU', 'A selected region stays in the link');
check(HS_Leaderboards_Board::season('standard', 158) === 'Декабрь 2026' && HS_Leaderboards_Board::season('wild', 147) === 'Январь 2026' && HS_Leaderboards_Board::season('arena', 9) === 'Сезон 9', 'Ladder seasons are months');
$overview = HS_Leaderboards_Board::overview(HS_Leaderboards_Data::selection([]));
check(str_contains($overview, '<h2>Европа</h2>') && str_contains($overview, 'Вся таблица: Европа') && str_contains($overview, 'Alpha'), 'Overview shows leaders with a way to the table');
check(!str_contains($overview, '<h2>Азия</h2>'), 'A region without data is left out');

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
check(str_contains($search, 'Alpha · EU') && str_contains($search, 'Игроки во всех регионах') && end($calls)[1]['q'] === '%D0%AE%D1%80%D0%B0', 'Encoded search and regional hits');
check(str_contains($search, 'q=%D0%AE%D1%80%D0%B0'), 'Regional hit preserves search context');

// 1-character search must NOT call /v1/leaderboards/players (upstream returns 422).
$before_short = count($calls);
$short_search = HS_Leaderboards_Sync::details(HS_Leaderboards_Data::selection(['q'=>'Л']));
$short_calls = array_slice($calls, $before_short);
check(count($short_calls) === 1 && $short_calls[0][0] === '/v1/leaderboards', '1-char search skips /players 422 endpoint');
check(str_contains($short_search, 'по запросу «Л»'), 'Search caption identifies active query');

// Regional hits surface active mode/rank from existing current payload.
$rich_hits = HS_Leaderboards_Render::hits(
    HS_Leaderboards_Data::selection(['mode'=>'standard','region'=>'EU','q'=>'Леший']),
    [['region'=>'EU','name'=>'Леший','current'=>[['mode'=>'battlegrounds','season_id'=>20,'rank'=>6,'rating'=>19093]]]]
);
check(str_contains($rich_hits, 'Поля сражений №6') && str_contains($rich_hits, 'mode=battlegrounds'), 'Hit links to active mode and displays rank');

// Threshold links must not leak stale page or player params, and current season reuses cached thresholds.
$summary_html = HS_Leaderboards_Render::summary(
    HS_Leaderboards_Data::selection(['page'=>'9','player'=>'Alpha','rank'=>'100']),
    ['thresholds'=>[['rank'=>100,'reached'=>true,'rating'=>null]]]
);
check(!str_contains($summary_html, 'page=9') && !str_contains($summary_html, 'player=Alpha') && str_contains($summary_html, 'aria-current="true"'), 'Clean threshold links');
$responses['/v1/leaderboards'] = array_replace($view, ['total'=>200,'rows'=>array_fill(0, 50, $view['rows'][0])]);
$before_p2 = count($calls);
$p2_html = HS_Leaderboards_Sync::details(HS_Leaderboards_Data::selection(['page'=>'2']));
$p2_paths = array_column(array_slice($calls, $before_p2), 0);
check(!in_array('/v1/leaderboards/stats', $p2_paths, true) && str_contains($p2_html, 'Топ-100'), 'Current season page 2 reuses cached thresholds');
check(str_contains($p2_html, 'aria-label="Последняя страница"') && str_contains($p2_html, '2 из 4'), 'Pager includes last page');

// Out-of-range page and empty search offer recovery links.
$oob_view = array_replace($view, ['total'=>200,'rows'=>[]]);
$oob_html = HS_Leaderboards_Render::table(HS_Leaderboards_Data::selection(['page'=>'99']), $oob_view);
check(str_contains($oob_html, 'Страница 99 вне диапазона') && str_contains($oob_html, 'page=4'), 'Out-of-range page provides recovery links');
$empty_q = HS_Leaderboards_Render::table(HS_Leaderboards_Data::selection(['q'=>'Nobody']), array_replace($view, ['total'=>0,'rows'=>[]]));
check(str_contains($empty_q, 'По запросу «Nobody»') && str_contains($empty_q, 'Показать всю таблицу'), 'Empty search offers reset link');

$responses = require __DIR__.'/provider.php';
$profile = HS_Leaderboards_Sync::details(HS_Leaderboards_Data::selection(['player'=>'Alpha']));
check(str_contains($profile,'aria-label="Динамика места"'), 'Player rank chart');
check(str_contains($profile,'2026-12-27 · №1') && str_contains($profile,'К месту в таблице'), 'Player details');
check(str_contains($profile, 'К таблице') && !str_contains($profile, 'player=Alpha&amp;mode'), 'Return link to current table');

// Player profile sorts current mode first, filters dead season links, collapses overflow seasons, and returns to search.
$multi_seasons = [
    ['mode'=>'wild','season_id'=>157,'last_rank'=>12,'best_rank'=>10,'in_latest_snapshot'=>true],
    ['mode'=>'standard','season_id'=>99,'last_rank'=>5,'best_rank'=>5,'in_latest_snapshot'=>true],
    ['mode'=>'standard','season_id'=>157,'last_rank'=>8,'best_rank'=>4,'in_latest_snapshot'=>false],
    ['mode'=>'standard','season_id'=>158,'last_rank'=>1,'best_rank'=>1,'in_latest_snapshot'=>true],
];
for ($i = 140; $i < 149; $i++) {
    $multi_seasons[] = ['mode'=>'wild','season_id'=>$i,'last_rank'=>50,'best_rank'=>50];
}
$sorted_profile = HS_Leaderboards_Render::profile(
    HS_Leaderboards_Data::selection(['mode'=>'standard','region'=>'EU','q'=>'Alpha','player'=>'Alpha']),
    ['seasons'=>$multi_seasons]
);
$pos_std = strpos($sorted_profile, 'Стандарт · Декабрь 2026');
$pos_wild = strpos($sorted_profile, 'Вольный · Ноябрь 2026');
check($pos_std !== false && $pos_wild !== false && $pos_std < $pos_wild, 'Current mode sorted first in player profile');
check(str_contains($sorted_profile, 'К результатам') && str_contains($sorted_profile, 'href="/leaderboards/?region=EU&amp;q=Alpha"'), 'Return link preserves active search');
check(str_contains($sorted_profile, 'Другие сезоны (5)'), 'Overflow seasons grouped cleanly');
check(substr_count($sorted_profile, 'К месту в таблице') === 1, 'Dead or non-latest season jump links omitted');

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
