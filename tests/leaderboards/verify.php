<?php
define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
function check($ok, $what) { if (!$ok) throw new RuntimeException($what); }
function add_filter($hook, $callback, $priority = 10, ...$args) { $GLOBALS['hooks'][$hook][$callback[0]] = $priority; }
function add_action(...$args) { add_filter(...$args); }
function do_action($hook, ...$args) { $GLOBALS['done'][] = $hook; }
function apply_filters($key, $value) { return $GLOBALS['filtered'][$key] ?? $value; }
function home_url($path = '') { return 'https://hs-manacost.ru' . $path; }
function plugin_dir_url($file) { return 'https://hs-manacost.ru/wp-content/mu-plugins/' . basename(dirname($file)) . '/'; }
function admin_url($path) { return '/wp-admin/' . $path; }
class HS_Archetypes_Render { public static function section_head(...$parts) { return ''; } }
class HS_Soft_Nav { public static function region($key, $html) { return '<div data-hs-swap="' . $key . '">' . $html . '</div>'; } }
function esc_url($url) { return htmlspecialchars($url); }
function esc_attr($value) { return htmlspecialchars($value); }
function esc_html($value) { return htmlspecialchars($value); }
function wp_unslash($s) { return $s; }
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) {
    check(false === $autoload && in_array($key, ['hs_leaderboards_snapshot', 'hs_leaderboards_decks', 'hs_leaderboards_names', 'hs_leaderboards_players'], true), 'Only own non-autoloaded options');
    $GLOBALS['options'][$key] = $value;
    return true;
}
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['cache'][$key] = $value; }
function delete_transient($key) { unset($GLOBALS['cache'][$key]); }
class WP_Error {
    public function __construct(private string $code = 'koloda_unavailable') {}
    public function get_error_code() { return $this->code; }
}
function is_wp_error($result) { return $result instanceof WP_Error; }
/** Feed posts are covered by the streamers' test; here every indexed deck has left the feed. */
function _prime_post_caches($ids) {}
function get_post($id) { return null; }
function wp_date($format, $time) { return gmdate($format, $time); }
/** Authors of the deck feed, newest first. */
final class Feed_Database {
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public array $rows = [];
    public function get_results($sql, $type) {
        check(str_contains($sql, "post_status = 'publish'") && str_contains($sql, "post_password = ''")
            && 1 === preg_match("~NOT EXISTS .*'_hide_from_feed', '_hs_deck_archived'~", $sql), 'Only decks the feed shows');
        return $this->rows;
    }
}
const ARRAY_A = 'ARRAY_A';
$wpdb = new Feed_Database();
$wpdb->rows = [['id'=>'9','name'=>'Bravo_TV'],['id'=>'8','name'=>'Unknown'],['id'=>'7','name'=>'bravo'],['id'=>'7','name'=>'Bravo']];
class Manacost_Koloda_API {
    public static function get($path, $query = [], $keep = null) {
        $GLOBALS['calls'][] = [$path, $query];
        $data = $GLOBALS['responses'][$path] ?? false;
        return $data === false || $data instanceof WP_Error ? ($data ?: new WP_Error()) : ['data' => ['data' => $data], 'stale' => false];
    }
}
$dir = dirname(__DIR__, 2) . '/wordpress/mu-plugins/';
foreach (['values', 'parse', 'data'] as $module) require_once $dir . 'hs-archetypes/' . $module . '.php';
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
check($options['hs_leaderboards_decks'] === ['bravo'=>[9, 7]], 'Decks are indexed by nickname without channel endings, repeats and placeholders');
// Nicknames of the first thousand: whole boards only, read again after the table has changed.
check($options['hs_leaderboards_names'] === ['standard'=>['EU'=>['at'=>'2026-12-27T11:15:28+00:00','season'=>158,'top'=>['alpha'=>[1,'Alpha'],'bravo'=>[2,'Bravo']]]]], 'Places by nickname');
check($options['hs_leaderboards_players'] === ['standard'=>['bravo'=>['places'=>['EU'=>[2,'Bravo']],'deck'=>[]]]], 'Only players with decks are kept');
check(in_array('hs_leaderboards_places_changed', $done, true), 'Pages with the places are told');
$scans = static fn(): array => array_values(array_filter($GLOBALS['calls'], static fn(array $call): bool => '/v1/leaderboards' === $call[0] && 100 === ($call[1]['limit'] ?? 0)));
$before_scan = count($scans());
$done = [];
HS_Leaderboards_Sync::run();
check(1 === $before_scan && 1 === count($scans()) && !in_array('hs_leaderboards_places_changed', $done, true), 'An unchanged table is not read again');
$names = new ReflectionMethod(HS_Leaderboards_Sync::class, 'names');
$board = $responses['/v1/leaderboards'];
$newer = $options['hs_leaderboards_snapshot'];
$newer['standard']['EU']['table']['snapshot']['captured_at'] = '2026-12-27T17:15:28+00:00';
$kept = $options['hs_leaderboards_names'];
foreach ([false, $board, array_replace($board, ['snapshot'=>['captured_at'=>'2026-12-27T17:15:28+00:00'],'total'=>5])] as $bad) {
    $responses['/v1/leaderboards'] = $bad;
    check($kept === $names->invoke(null, $newer), 'A failed, older or partial scan keeps the saved nicknames');
}
$next = $newer;
$next['standard']['EU']['table']['board']['season_id'] = 159;
$responses['/v1/leaderboards'] = false;
check([] === $names->invoke(null, $next)['standard'], 'Places of a finished season are not called the present ones');
$options['hs_leaderboards_names'] = $kept;
$done = [];
HS_Leaderboards_Page::switched();
check(in_array('hs_leaderboards_places_changed', $done, true), 'Streamer profiles keep links to a disabled section');
$responses['/v1/leaderboards'] = array_replace($board, ['snapshot'=>['captured_at'=>'2026-12-27T17:15:28+00:00'],'total'=>5000,'rows'=>array_map(static fn(int $n): array => ['rank'=>$n,'name'=>'Same','rating'=>null,'previous_rank'=>null], range(7, 106))]);
$before_scan = count($scans());
check($names->invoke(null, $newer)['standard']['EU']['top'] === ['same'=>[7,'Same']] && 10 === count($scans()) - $before_scan, 'The first thousand in ten requests, the best place of a repeated nickname');
$options['hs_leaderboards_names'] = $kept;
$responses['/v1/leaderboards'] = $board;
$wpdb->rows = [];
check(!HS_Leaderboards_Decks::refresh() && $options['hs_leaderboards_decks'], 'A failed feed query keeps the index');

// Case-insensitive mode/region normalization and whitespace trimming.
$norm = HS_Leaderboards_Data::selection(['mode'=>' WILD ', 'region'=>' us ', 'rank'=>' 49 ']);
check($norm['mode'] === 'wild' && $norm['region'] === 'US' && $norm['rank'] === 49, 'Normalized selection');

$args = HS_Leaderboards_Data::selection(['region'=>[], 'mode'=>'other', 'rank'=>'49']);
$count = count($calls);
$view = HS_Leaderboards_Data::local($args);
$html = HS_Leaderboards_Render::table($args, $view);
check(count($calls) === $count && str_contains($html, 'Alpha') && str_contains($html, '+2'), 'Offline first page with rank change');
check(str_contains($html, '2.5') === false, 'Unrated board');
check(1 === substr_count($html, 'class="lb-deck"') && 1 === preg_match('~>Bravo</a><a class="lb-deck" href="[^"]*player=Bravo[^"]*#lb-decks"[^>]*><span>Колоды</span>~', $html), 'Players with decks lead to them');
check(!str_contains(HS_Leaderboards_Render::table(['mode'=>'arena'] + $args, $view), 'lb-deck'), 'Decks belong to the constructed ladder');
$options['hs_leaderboards_players']['standard']['bravo']['deck'] = ['class'=>'mage','label'=>'Маг <Х>','code'=>'AAE','played'=>1];
$html = HS_Leaderboards_Render::table($args, $view);
check(1 === preg_match('~<a class="lb-deck"[^>]*><img src="[^"]*crests/mage\.webp"[^>]*alt=""[^>]*><span>Маг &lt;Х&gt;</span>~', $html), 'The latest deck is named in the row');
check(str_contains(HS_Leaderboards_Board::overview($args), 'crests/mage.webp') && !str_contains(HS_Leaderboards_Board::overview($args), '<span>Маг'), 'Three narrow tables show only the class');

$options['hs_leaderboards_players']['standard']['bravo']['deck']['name'] = 'Summoner Mage';
check(str_contains(HS_Leaderboards_Render::table($args, $view), 'Манашторм Маг'), 'Refresh an already cached player deck from Morph');
unset($options['hs_leaderboards_players']['standard']['bravo']['deck']['name']);

// The decks of the leaders are a view of the same board.
$tabs = HS_Leaderboards_Board::controls($args, [158], true);
check(str_contains($tabs, 'href="/leaderboards/?view=decks"') && 1 === preg_match('~<nav aria-label="Раздел">(?!.*data-hs-swap-nav.*Колоды лидеров)~', $tabs), 'A tab with a normal visit');
check(!str_contains(HS_Leaderboards_Board::controls(['mode'=>'arena'] + $args, [9], true), 'Колоды лидеров'), 'No decks in the arena');
$leaders = HS_Leaderboards_Data::selection(['view'=>'decks','mode'=>'wild']);
check($leaders['view'] === 'decks' && HS_Leaderboards_Data::overview(['view'=>'decks','mode'=>'wild']), 'All regions by default');
check(HS_Leaderboards_Data::selection(['view'=>'decks','mode'=>'arena'])['view'] === '' && HS_Leaderboards_Data::selection(['view'=>'decks','q'=>'Al'])['view'] === '' && HS_Leaderboards_Data::selection(['view'=>['decks']])['view'] === '', 'Decks only for a constructed mode without a search');
$tabs = HS_Leaderboards_Board::controls($leaders, [158], true);
check(str_contains($tabs, '?region=US&amp;mode=wild&amp;view=decks"') && str_contains($tabs, '"/leaderboards/?view=decks"') && str_contains($tabs, '?mode=battlegrounds"'), 'The view stays between the ladder modes and regions');
HS_Leaderboards_Page::$overview = true;
$page = HS_Leaderboards_Render::page($leaders, $view);
check(!str_contains($page, 'data-hs-swap=') && str_contains($page, 'Свежих колод игроков из этой таблицы пока нет') && !str_contains($page, 'lb-list'), 'An empty view says so, without the table');
HS_Leaderboards_Page::$overview = false;
$options['hs_leaderboards_players']['standard']['bravo']['deck'] = [];
check(1 === preg_match('~<a href="[^"]*player=Alpha[^"]*">~', $html), 'A player page opens with its own styles, without a soft swap');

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
$filtered['hs_leaderboards_faces'] = ['alpha'=>['best'=>1,'avatar'=>'https://cdn.example/alpha.png'],'steady'=>['best'=>1,'avatar'=>'https://cdn.example/steady.png','url'=>'/streamers/steady/'],'fresh'=>['best'=>9,'avatar'=>'https://cdn.example/fresh.png']];
$face_html = HS_Leaderboards_Render::table(HS_Leaderboards_Data::selection([]), $zero_vs_na);
check(str_contains($face_html, 'steady.png') && !str_contains($face_html, 'fresh.png'), 'A namesake who never stood this high gets no streamer picture');
check(1 === preg_match('~<span class="hs-avatar"[^>]*>S<img [^>]*steady\.png"[^>]*is-broken[^>]*></span>~', $face_html), 'A picture that does not load leaves the first letter of the name');
check(!str_contains(HS_Leaderboards_Render::table(HS_Leaderboards_Data::selection(['mode'=>'arena']), $zero_vs_na), 'steady.png'), 'Streamer pictures belong to the ladder only');
$filtered['hs_leaderboards_faces']['steady']['avatar'] = '';
$face_html = HS_Leaderboards_Render::table(HS_Leaderboards_Data::selection([]), $zero_vs_na);
check(!str_contains($face_html, 'hs-avatar') && str_contains($face_html, 'player=Steady#lb-decks'), 'A streamer without a picture still has decks');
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
check(str_contains($search, 'Alpha') && !str_contains($search, 'В других таблицах') && end($calls)[1]['q'] === '%D0%AE%D1%80%D0%B0', 'Encoded search, no other tables while this one answers');
check(str_contains($search, 'q=%D0%AE%D1%80%D0%B0'), 'A found player preserves search context');

// 1-character search must NOT call /v1/leaderboards/players (upstream returns 422).
$before_short = count($calls);
$short_search = HS_Leaderboards_Sync::details(HS_Leaderboards_Data::selection(['q'=>'Л']));
$short_calls = array_slice($calls, $before_short);
check(count($short_calls) === 1 && $short_calls[0][0] === '/v1/leaderboards', '1-char search skips /players 422 endpoint');
check(str_contains($short_search, 'по запросу «Л»'), 'Search caption identifies active query');

// Without a region the search goes through all tables, a region that does not answer says so.
$found_args = HS_Leaderboards_Data::selection(['q'=>'Al']);
check(HS_Leaderboards_Data::overview(['q'=>'Al','region'=>'']) && !HS_Leaderboards_Data::overview(['q'=>'Al','region'=>'US']), 'A search without a region covers all of them');
$saved_boards = $options['hs_leaderboards_snapshot'];
$options['hs_leaderboards_snapshot']['standard']['AP'] = $saved_boards['standard']['EU'];
$before_found = count($calls);
$found = HS_Leaderboards_Sync::details($found_args, true);
check(['EU', 'AP'] === array_map(static fn(array $call): string => $call[1]['region'], array_slice($calls, $before_found)), 'One request for each saved region');
check(1 === preg_match('/href="\/leaderboards\/\?q=Al"[^>]*>Все регионы/', HS_Leaderboards_Board::controls(HS_Leaderboards_Data::selection(['q'=>'Al','region'=>'US']), [158], false)), 'The way to all regions keeps the search');
$phone = static fn(int $total): string => HS_Leaderboards_Board::found($found_args, ['EU'=>['total'=>$total] + $responses['/v1/leaderboards']]);
check(!str_contains($phone(10), 'Все найденные') && str_contains($phone(25), 'lb-more--phone') && str_contains($phone(26), 'Все найденные') && !str_contains($phone(26), 'lb-more--phone'), 'The way to the rest appears only when rows are hidden');
check(str_contains($found, '<h2>Европа</h2>') && str_contains($found, '<h2>Азия</h2>') && str_contains($found, 'Не удалось загрузить') && str_contains($found, 'player=Alpha'), 'Found players by region');
$board = $responses['/v1/leaderboards'];
$responses['/v1/leaderboards'] = array_replace($board, ['total'=>0, 'rows'=>[]]);
$options['hs_leaderboards_snapshot'] = $saved_boards;
$none = HS_Leaderboards_Sync::details($found_args, true);
check(str_contains(HS_Leaderboards_Sync::details(HS_Leaderboards_Data::selection(['q'=>'A&"B']), true), 'A&amp;&quot;B'), 'The search is escaped in the answer');
$options['hs_leaderboards_snapshot']['standard']['AP'] = $saved_boards['standard']['EU'];
check('' === HS_Leaderboards_Sync::details($found_args, true), 'Nobody in one region and no answer from another is a retry');
$options['hs_leaderboards_snapshot'] = $saved_boards;
check(str_contains($none, 'игроков не найдено') && str_contains($none, 'В других таблицах') && str_contains($none, 'Alpha · Европа'), 'Nobody in the present tables leads to the others');
$responses['/v1/leaderboards'] = false;
check('' === HS_Leaderboards_Sync::details($found_args, true), 'No answer at all is a retry');
$responses['/v1/leaderboards'] = $board;
$options['hs_leaderboards_snapshot'] = [];
check(str_contains(HS_Leaderboards_Sync::details($found_args, true), 'не найдено'), 'A mode without data');
$options['hs_leaderboards_snapshot'] = $saved_boards;
HS_Leaderboards_Page::$overview = true;
$everywhere = HS_Leaderboards_Render::page($found_args, []);
HS_Leaderboards_Page::$overview = false;
$options['hs_leaderboards_snapshot'] = ['standard'=>['US'=>$saved_boards['standard']['EU']]];
HS_Leaderboards_Page::$overview = true;
$partial = HS_Leaderboards_Render::page($found_args, []);
HS_Leaderboards_Page::$overview = false;
$options['hs_leaderboards_snapshot'] = $saved_boards;
check(str_contains($partial, 'data-ladder=') && str_contains($partial, 'type="search"'), 'The search does not need the table of Europe');
check(str_contains($everywhere, 'data-ladder=') && !preg_match('/data-ladder="[^"]*region/', $everywhere) && !str_contains($everywhere, 'name="region"'), 'The page asks for all regions');

// Hits from the other tables surface active mode/rank from existing current payload.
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
check(str_contains($empty_q, 'По запросу «Nobody»') && str_contains($empty_q, 'Показать всю таблицу') && str_contains($empty_q, 'Искать во всех регионах'), 'Empty search offers reset link');

$responses = require __DIR__.'/provider.php';
$count = count($calls);
$shell = HS_Leaderboards_Render::page(HS_Leaderboards_Data::selection(['player'=>'Alpha', 'q'=>'Al']), []);
check(count($calls) === $count, 'The player page itself sends no requests');
check(str_contains($shell, 'data-ladder=') && str_contains($shell, 'data-remember="Alpha"') && !str_contains($shell, 'lb-list'), 'Player page waits for the career and has no table under it');
check(1 === preg_match('/href="\/leaderboards\/\?q=Al"[^>]*>К результатам/', $shell), 'Return link keeps the search of all regions');
check(1 === preg_match('/region=EU[^"]*page=2[^"]*"[^>]*>К результатам/', HS_Leaderboards_Render::page(HS_Leaderboards_Data::selection(['player'=>'Alpha', 'q'=>'Al', 'page'=>'2', 'region'=>'EU']), [])), 'Return link keeps the page of one region');
check(!str_contains($shell, 'data-hs-swap'), 'A player page is left by a normal visit');
check(str_contains($shell, 'на сайте пока нет') && str_contains($shell, 'view=decks') && !str_contains($shell, 'name="region"'), 'Without decks the page leads to the decks of others, the search goes through all regions');

$career = HS_Leaderboards_Sync::details(HS_Leaderboards_Data::selection(['player'=>'Alpha']));
check(str_contains($career, '<dt>Сейчас</dt><dd>№1</dd>') && str_contains($career, '<dt>Лучшее место</dt><dd>№1</dd>'), 'Main numbers');
check(str_contains($career, 'Место по дням') && str_contains($career, '<div data-lb-panel="158">') && str_contains($career, '<div data-lb-panel="157" hidden>'), 'The latest daily chart is open from the start');
check(str_contains($career, 'role="img"') && str_contains($career, 'Декабрь 2026: с №5 до №1'), 'The chart is described in words');
check(str_contains($career, '27 December · №1') && str_contains($career, 'Места по дням списком'), 'Every point is also text');
check(str_contains($career, 'Рядом в таблице') && str_contains($career, '>Bravo</a>'), 'Neighbours in the table');
check(!str_contains($career, 'Место в конце сезона'), 'Two seasons need no history chart');

// Several seasons, modes and regions.
$day = static fn(string $date, int $rank, $rating = null): array => ['day'=>$date, 'rank'=>$rank, 'rating'=>$rating];
$modes = HS_Leaderboards_Player::seasons(['seasons'=>[
    ['mode'=>'wild','season_id'=>157,'last_rank'=>12,'best_rank'=>10],
    ['mode'=>'standard','season_id'=>99,'last_rank'=>5,'best_rank'=>5],
    ['mode'=>'standard','season_id'=>157,'last_rank'=>8,'best_rank'=>4,'in_latest_snapshot'=>false,'series'=>[$day('2026-11-02', 9), $day('2026-11-01', 4)]],
    ['mode'=>'standard','season_id'=>158,'last_rank'=>55000,'best_rank'=>0,'is_latest'=>true,'series'=>[$day('2026-12-01', 7), $day('bad', 1), $day('2026-12-02', 0), $day('2026-12-03', 3)]],
    ['mode'=>'chess','season_id'=>1,'last_rank'=>1], ['mode'=>'standard','season_id'=>1,'last_rank'=>0], 'broken',
]]);
check(array_column($modes['standard'], 'season_id') === [158, 157, 99] && !isset($modes['chess']), 'Valid seasons, newest first');
check($modes['standard'][0]['best'] === 55000 && 2 === count($modes['standard'][0]['days']), 'No invented place or day');
$hits = [
    ['region'=>'EU','name'=>'Alpha','current'=>[['mode'=>'standard','rank'=>1]]],
    ['region'=>'US','name'=>'Alpha','current'=>[['mode'=>'standard','rank'=>49]]],
    ['region'=>'AP','name'=>'Alphabet','current'=>[['mode'=>'standard','rank'=>2]]],
];
$full = HS_Leaderboards_Player::career(HS_Leaderboards_Data::selection(['player'=>'Alpha','season'=>'157']), $modes, $hits, [], true);
check(str_contains($full, 'Америка №49') && !str_contains($full, 'Азия'), 'Only the exact nickname joins the regions');
check(str_contains($full, 'mode=wild') && str_contains($full, 'Вольный'), 'Other modes are one click away');
check(str_contains($full, 'несколько игроков'), 'Shared nickname is named');
check(str_contains($full, 'data-lb-season="157" aria-pressed="true"') && str_contains($full, 'data-lb-panel="158" hidden'), 'The season of the link is open');
$history = explode('<div class="lb-side">', explode('class="lb-history"', $full)[1])[0];
check(str_contains($history, 'Место в конце сезона') && 3 === substr_count($history, 'data-tip=') && 1 === substr_count($history, '<polyline'), 'Final places of all seasons; a missed season breaks the line');
check(!str_contains($full, 'rank=55000') && !str_contains($full, 'season=99') && !str_contains($full, 'Рядом в таблице'), 'No links to tables that are not saved');

// Ratings use their own scale.
$rated = HS_Leaderboards_Player::seasons(['seasons'=>[['mode'=>'battlegrounds','season_id'=>20,'rated'=>true,'last_rank'=>1,'best_rank'=>1,'last_rating'=>20047,'is_latest'=>true,'series'=>[$day('2026-12-01', 9, 9200), $day('2026-12-02', 1, 20047)]]]]);
$rated = HS_Leaderboards_Player::career(HS_Leaderboards_Data::selection(['mode'=>'battlegrounds','player'=>'Alpha']), $rated, [], [], false);
check(str_contains($rated, 'Рейтинг по дням') && 1 === preg_match('~<dt>Рейтинг</dt><dd>20\D+047</dd>~', $rated), 'Rating chart and number');

$partial = HS_Leaderboards_Player::seasons(['seasons'=>[['mode'=>'battlegrounds','season_id'=>20,'rated'=>true,'last_rank'=>1,'series'=>[$day('2026-12-01', 9), $day('2026-12-02', 1, 20047)]]]]);
$partial = HS_Leaderboards_Player::career(HS_Leaderboards_Data::selection(['mode'=>'battlegrounds','player'=>'Alpha']), $partial, [['region'=>'EU','name'=>'Alpha','current'=>[['mode'=>['broken'],'rank'=>[]], 'broken']]], [], false);
check(str_contains($partial, 'Место по дням') && !str_contains($partial, 'Рейтинг по дням'), 'Without all ratings the chart and its title are about places');

// A refusal is «no such player»; silence is a retry.
$responses['/v1/leaderboards/player'] = new WP_Error('koloda_http_404');
$responses['/v1/leaderboards/players'] = [['region'=>'US','name'=>'Alpha','current'=>[]]];
$none = HS_Leaderboards_Sync::details(HS_Leaderboards_Data::selection(['player'=>'Alpha']));
check(str_contains($none, 'такого игрока нет') && str_contains($none, 'region=US'), 'Unknown player with a way to the right region');
$responses['/v1/leaderboards/player'] = false;
check('' === HS_Leaderboards_Sync::details(HS_Leaderboards_Data::selection(['player'=>'Alpha'])), 'An unanswered request is not «no data»');
$responses = require __DIR__.'/provider.php';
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
