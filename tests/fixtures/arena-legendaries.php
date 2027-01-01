<?php
// Arena legendary groups: dataset reading, the hourly job, markup, routing and SEO behind a fake Data API client.
declare(strict_types=1);

define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

$options = [];
$transients = [];
$purged = [];
$actions = [];
$calls = [];
$scheduled = [];

class WP_Error {
    public function __construct(public $code, public $message = '', public $data = []) {}
    public function get_error_code() { return $this->code; }
}
class WP_Query {
    public array $vars = [];
    public bool $is_home = true;
    public bool $is_archive = false;
    public bool $is_404 = false;
    public bool $is_singular = false;
    public bool $is_page = false;
    public function __construct(public bool $main = true) {}
    public function is_main_query() { return $this->main; }
    public function get($key) { return $this->vars[$key] ?? ''; }
    public function is_404() { return $this->is_404; }
}
/** Data API client double: answers from $GLOBALS['api'] and records each call. */
final class Manacost_Koloda_API {
    public static function get(string $path, array $query = [], int $keep = 86400) {
        $GLOBALS['calls'][] = [$path, $query, $keep];
        $answer = $GLOBALS['api'];
        return is_callable($answer) ? $answer() : $answer;
    }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; $GLOBALS['autoload'][$key] = $autoload; return true; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function wp_using_ext_object_cache() { return false; }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_event($time, $recurrence, $hook) { $GLOBALS['scheduled'][$hook] = $time; $GLOBALS['recurrence'][$hook] = $recurrence; return true; }
function wp_clear_scheduled_hook($hook) { unset($GLOBALS['scheduled'][$hook]); return 1; }
function wp_schedule_single_event($time, $hook) { $GLOBALS['scheduled'][$hook] = $time; return true; }
function add_filter($hook, $callback, ...$rest) { $GLOBALS['hooks'][$hook][] = $callback; $GLOBALS['priorities'][$hook][] = $rest[0] ?? 10; return true; }
function apply_filters($hook, $value, ...$args) { return $value; }
function absint($value) { return abs((int) $value); }
function add_action($hook, $callback, ...$rest) { $GLOBALS['hooks'][$hook][] = $callback; return true; }
function do_action($hook, ...$args) { $GLOBALS['actions'][] = [$hook, $args]; }
// Like core: existing entities are not encoded twice.
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8', false); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8', false); }
function esc_url($url) { return preg_match('#^(https://|/)#', (string) $url) ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8', false) : ''; }
function selected($selected, $current, $display = true) { return (string) $selected === (string) $current ? " selected='selected'" : ''; }
function wp_strip_all_tags($text) { return trim(strip_tags((string) $text)); }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function wp_get_environment_type() { return $GLOBALS['environment'] ?? 'production'; }
function home_url($path = '') { return 'https://' . ($GLOBALS['home_host'] ?? 'hs-manacost.ru') . $path; }
function plugin_dir_url($file) { return str_replace(dirname(__DIR__, 2) . '/wordpress/mu-plugins', 'https://fixture.invalid/wp-content/mu-plugins', dirname($file)) . '/'; }
class WP_Term { public function __construct(public string $name, public string $slug) {} }
function get_category_by_slug($slug) { return $GLOBALS['categories'][$slug] ?? false; }
function get_category_link($term) { return 'https://hs-manacost.ru/category/gajdy-hearthstone/' . $term->slug . '/'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_unslash($value) { return $value; }
function wp_json_encode($data, $flags = 0) { return json_encode($data, $flags); }
function rocket_clean_files($urls) { $GLOBALS['purged'][] = $urls; }
final class Redirected extends RuntimeException {}
function wp_safe_redirect($location, $status = 302) { throw new Redirected($status . ' ' . $location); }
function status_header($code) { $GLOBALS['status'] = $code; }
function check($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }

require_once dirname(__DIR__, 2) . '/wordpress/mu-plugins/common-card-data/renders.php';
require_once dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-card-tile/tile.php';
$base = dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-arena-legendaries/';
foreach (['data', 'sync', 'render', 'page', 'seo'] as $part) {
    require $base . $part . '.php';
}

$dataset = json_decode((string) file_get_contents(__DIR__ . '/arena-legendaries/dataset.json'), true);
$ok = static fn(array $data): array => ['data' => $data, 'fetched_at' => time(), 'stale' => false, 'error' => null];
function reset_state(): void {
    $GLOBALS['options'] = [];
    $GLOBALS['transients'] = [];
    $GLOBALS['purged'] = [];
    $GLOBALS['calls'] = [];
    $GLOBALS['actions'] = [];
}

// ---------- Dataset ----------
$read = HS_Arena_Legendaries_Data::normalize($dataset);
check(is_array($read) && $read['fetched_at'] === strtotime('2026-12-05T17:00:05+00:00'), 'Collection time of the dataset');
$groups = $read['groups'];
$ids = array_column($groups, 'id');
check(count($groups) === 7, 'Seven valid groups; a bad id, a group without figures, a non-row and a duplicate are dropped: ' . implode(',', $ids));
check(!in_array('../evil', $ids, true) && !in_array('NO_STATS_1', $ids, true), 'Unsafe id and empty figures rejected');
check($ids[0] === 'BE_287', 'Most picked first');
$picks = array_map(static fn(array $group) => $group['stats']['all'][1], $groups);
$sorted = $picks;
rsort($sorted);
check($picks === $sorted, 'Sorted by pick rate');
$guun = $groups[0];
check($guun['name'] === "Г'уун" && $guun['class'] === 'death-knight', 'Name and class of a class legendary');
check($guun['stats']['all'] === [60.75, 94.7, 2.53, 54.0] && $guun['stats']['death-knight'][2] === 11.03, 'Figures of the whole Arena and of the class');
check(array_keys($guun['stats']) === ['all', 'death-knight'], 'Only the buckets the group has');
check(array_column($guun['cards'], 'cost') === [2, 2, 4] && $guun['cards'][2]['rarity'] === 'EPIC', 'Included cards cheapest first with rarity');
$by = array_column($groups, null, 'id');
$finley = array_values(array_filter($groups, static fn($g) => $g['name'] === 'Сэр Финли Бесстрашный'))[0];
check(array_keys($finley['stats']) === ['all', 'paladin', 'shaman'], 'A dual-class legendary has two class buckets');
$neutral = array_values(array_filter($groups, static fn($g) => $g['class'] === 'neutral'));
check(count($neutral) >= 1 && count($neutral[0]['stats']) === 12, 'Neutral legendary has every class bucket');
$cthun = array_values(array_filter($groups, static fn($g) => str_starts_with($g['name'], "К'Тун")))[0];
check(in_array(2, array_column($cthun['cards'], 'count'), true), 'Copies of an included card');
$token = array_values(array_filter($groups, static fn($g) => in_array('', array_column($g['cards'], 'rarity'), true)));
check(count($token) === 1, 'A token without rarity keeps an empty rarity');
check(HS_Arena_Legendaries_Data::normalize(['data' => ['structured' => ['type' => 'arena_classes', 'groups' => []]]]) === null, 'Another dataset is refused');
$fallback = HS_Arena_Legendaries_Data::normalize(['data' => ['structured' => ['type' => 'arena_legendary_groups', 'groups' => [
    ['legendary_card' => [], 'key_card' => ['card_id' => 'KEY_1', 'name' => 'Ключ', 'cardClass' => 'MAGE'], 'cards' => [], 'by_class' => ['all' => ['winrate' => '51%']]],
]]]]);
check(array_column($fallback['groups'], 'id') === ['KEY_1'] && $fallback['groups'][0]['class'] === 'mage', 'An empty legendary_card falls back to a valid key_card');
check(HS_Arena_Legendaries_Data::normalize('nope') === null && HS_Arena_Legendaries_Data::normalize(null) === null, 'Junk is refused');
$odd = $dataset;
$odd['data']['structured']['groups'][0]['by_class']['all']['winrate'] = '160%';
$odd['data']['structured']['groups'][0]['by_class']['all']['pick_rate'] = '9,5';
$odd['data']['structured']['groups'][0]['by_class']['__proto__'] = ['winrate' => '1%'];
$odd['data']['structured']['groups'][0]['legendary_card']['name'] = '<img src=x onerror=alert(1)>Г\'уун';
$first = array_values(array_filter(HS_Arena_Legendaries_Data::normalize($odd)['groups'], static fn($g) => $g['id'] === 'BE_287'))[0];
check($first['stats']['all'][0] === null && $first['stats']['all'][1] === 9.5, 'Out-of-range figures become empty, decimal commas are read');
check(!isset($first['stats']['__proto__']) && $first['name'] === "Г'уун", 'Unknown buckets and markup in names are dropped');

// ---------- Hourly job ----------
reset_state();
$GLOBALS['api'] = $ok($dataset);
$stats = HS_Arena_Legendaries_Sync::run();
check($stats === ['groups' => 7, 'changed' => true, 'error' => '', 'skipped' => ''], 'First reading stores the groups: ' . json_encode($stats));
check($GLOBALS['calls'] === [['/datasets/hsreplay_arena_legendaries', [], 300]], 'One read of the dataset, kept only briefly');
check($GLOBALS['autoload'][HS_Arena_Legendaries_Sync::OPTION] === false, 'Stored outside autoload');
check(count($GLOBALS['purged']) === 1 && in_array('https://hs-manacost.ru/arena/legendary-groups/', $GLOBALS['purged'][0], true) && in_array('https://hs-manacost.com/arena/legendary-groups/', $GLOBALS['purged'][0], true), 'Cached page dropped on both hosts');
check(in_array('https://hs-manacost.ru/arena/', $GLOBALS['purged'][0], true) && in_array('https://hs-manacost.com/arena/', $GLOBALS['purged'][0], true), 'Groups refresh both hub hosts');
$stored = HS_Arena_Legendaries_Sync::stored();
check($stored['groups'] === $groups, 'Stored groups read back unchanged');
check(end($GLOBALS['actions'])[0] === 'hs_arena_legendaries_sync_result', 'Result reported for monitoring');

$GLOBALS['purged'] = [];
$stats = HS_Arena_Legendaries_Sync::run();
check($stats['changed'] === false && $GLOBALS['purged'] === [], 'Same data: no purge');

foreach ([
    'koloda_http_503' => new WP_Error('koloda_http_503'),
    'malformed' => $ok(['data' => ['structured' => ['type' => 'nope']]]),
    'empty' => $ok(['data' => ['structured' => ['type' => 'arena_legendary_groups', 'groups' => []]]]),
] as $code => $answer) {
    $GLOBALS['api'] = $answer;
    $GLOBALS['purged'] = [];
    $stats = HS_Arena_Legendaries_Sync::run();
    $kept = HS_Arena_Legendaries_Sync::stored();
    check($stats['error'] === $code && $kept['error'] === $code && count($kept['groups']) === 7 && $GLOBALS['purged'] === [], 'Failed reading keeps the list: ' . $code);
}
$GLOBALS['api'] = $ok($dataset);
HS_Arena_Legendaries_Sync::run();
check(HS_Arena_Legendaries_Sync::stored()['error'] === '', 'Recovery clears the error');

$GLOBALS['transients']['hs_arena_legendaries_sync_lock'] = 1;
check(HS_Arena_Legendaries_Sync::run()['skipped'] === 'locked', 'Concurrent run waits for the lock');
unset($GLOBALS['transients']['hs_arena_legendaries_sync_lock']);

HS_Arena_Legendaries_Sync::schedule();
check(isset($GLOBALS['scheduled'][HS_Arena_Legendaries_Sync::HOOK]) && $GLOBALS['recurrence'][HS_Arena_Legendaries_Sync::HOOK] === 'hourly', 'Hourly job booked');

// Damaged stored data never breaks the page.
$GLOBALS['options'][HS_Arena_Legendaries_Sync::OPTION]['groups'][] = ['id' => '"><script>', 'stats' => ['all' => [1, 2, 3, 4]]];
$GLOBALS['options'][HS_Arena_Legendaries_Sync::OPTION]['groups'][] = ['id' => 'OK_1', 'stats' => ['all' => ['x', 2, 3, 4], 'evil' => [1, 2, 3, 4]], 'class' => 'pirate', 'cards' => 'nope'];
$GLOBALS['options'][HS_Arena_Legendaries_Sync::OPTION]['groups'][] = 'junk';
$GLOBALS['options'][HS_Arena_Legendaries_Sync::OPTION]['groups'][] = ['id' => 'ARRAY_CLASS', 'stats' => ['all' => [1, 2, 3, 4]], 'class' => ['mage']];
$damaged = HS_Arena_Legendaries_Sync::stored()['groups'];
$array_class = array_pop($damaged);
check($array_class['id'] === 'ARRAY_CLASS' && $array_class['class'] === 'neutral', 'A non-string stored class falls back to neutral instead of a fatal error');
$GLOBALS['api'] = $ok($dataset);
check(HS_Arena_Legendaries_Sync::run()['error'] === '', 'The hourly job still runs over a damaged stored list and repairs it');
$GLOBALS['options'][HS_Arena_Legendaries_Sync::OPTION]['groups'][] = ['id' => '"><script>', 'stats' => ['all' => [1, 2, 3, 4]]];
$GLOBALS['options'][HS_Arena_Legendaries_Sync::OPTION]['groups'][] = ['id' => 'OK_1', 'stats' => ['all' => ['x', 2, 3, 4], 'evil' => [1, 2, 3, 4]], 'class' => 'pirate', 'cards' => 'nope'];
$damaged = HS_Arena_Legendaries_Sync::stored()['groups'];
$last = end($damaged);
check(count($damaged) === 8 && $last['id'] === 'OK_1' && $last['class'] === 'neutral' && $last['cards'] === [] && array_keys($last['stats']) === ['all'] && $last['stats']['all'][0] === null, 'Damaged stored groups are cleaned or skipped');
$GLOBALS['options'][HS_Arena_Legendaries_Sync::OPTION]['groups'] = $groups;

// ---------- Markup ----------
$GLOBALS['categories'] = ['arena-hearthstone' => new WP_Term('Арена', 'arena-hearthstone')];
$html = HS_Arena_Legendaries_Render::page($groups, $read['fetched_at']);
check(substr_count($html, '<h1') === 1 && str_contains($html, '<h1 class="hs-cat-head__title">Легендарные группы на Арене</h1>'), 'One page heading, in the band');
check(str_contains($html, '<main id="hs-arena-legendaries" class="hs-alg"') && strpos($html, 'hs-tool-head') < strpos($html, 'td-main-content-wrap'), 'Heading band above the content frame, like the category pages');
check(str_contains($html, '<nav class="hs-cat-head__crumbs" aria-label="Вы здесь"><a href="https://hs-manacost.ru/">Главная</a><span class="hs-cat-head__sep" aria-hidden="true">›</span><a href="https://hs-manacost.ru/arena/">Арена</a><span class="hs-cat-head__sep" aria-hidden="true">›</span><span aria-current="page">Легендарные группы</span></nav>'), 'Crumbs through the Arena overview');
$band = HS_Section_Masthead::head_images('arena-legendaries');
check(str_contains($html, 'class="hs-cat-head__art" src="' . $band[960] . '" srcset="' . $band[960] . ' 960w, ' . $band[1680] . ' 1680w"'), 'The page has its own head picture');
check(!str_contains($html, 'каждый час'), 'No promise of hourly updates: the Data API refreshes the dataset twice a day');
check(str_contains($html, '<li>7 групп</li>') && str_contains($html, 'обновлено <time datetime="2026-12-05T17:00:05+00:00">5 December, 17:00</time>'), 'Group count and collection time in the band');
check(substr_count($html, '<li class="hs-alg-group"') === 7 && substr_count($html, '<h2 class="hs-alg-group__name"') === 7, 'Seven groups, each with its name as a visible heading');
check(strpos($html, 'id="hs-alg-BE_287"') < strpos($html, 'id="hs-alg-' . $groups[1]['id'] . '"'), 'Most picked first in the markup');
$own = static fn(string $id, int $width): string => HS_Card_Renders::url($id, $width);
check(str_starts_with($own('BE_287', 256), 'https://api.hs-manacost.ru/v1/renders/BE_287/normal_256.webp?v=') && str_contains($html, 'src="' . $own('BE_287', 256) . '" alt="Г&#039;уун, Рыцарь смерти"'), 'Russian card render with its name and class');
check(str_contains($html, 'href="' . $own('BE_287', 512) . '" data-hs-lightbox'), 'The card opens full size in the lightbox');
check(str_contains($html, 'class="hs-alg-tile hs-alg-tile--epic" href="' . $own('BE_283', 512) . '" rel="nofollow" data-hs-lightbox data-card="BE_283"') && !str_contains($html, 'hs_tooltip_img') && !str_contains($html, 'data-fallback'), 'Included card tile with rarity, preview and lightbox; no proxy fallback');
check(str_contains(HS_Card_Tile::html('ZZZ_404', 'Карта', 1, 'common'), 'href="https://art.hearthstonejson.com/v1/render/latest/ruRU/512x/ZZZ_404.png"') && HS_Arena_Legendaries_Render::render('ZZZ_404', 256) === 'https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/ZZZ_404.png', 'A card our server does not have keeps the public render');
check(in_array('BE_283', HS_Arena_Legendaries_Sync::tile_ids(['X_1']), true) && 'X_1' === HS_Arena_Legendaries_Sync::tile_ids(['X_1'])[0], 'The tiles of the groups are listed for the art job');
check(str_contains($html, 'src="https://art.hearthstonejson.com/v1/tiles/BE_283.webp"'), 'Tile art');
check(str_contains($html, '<span class="hs-alg-tile__cost">4</span><span class="hs-alg-tile__name">Кровавое отродье</span>'), 'Cost and name on the tile');
foreach ([0, 1, 10, 11, 99, null] as $cost) {
    $sampleCard = $guun['cards'][0];
    $sampleCard['cost'] = $cost;
    $panel = HS_Arena_Legendaries_Render::panel([$sampleCard], false);
    check(str_contains($panel, '<span class="hs-alg-tile__cost">' . $cost . '</span>'), 'Tile keeps zero, multi-digit and unknown costs');
}
check(str_contains($html, '<span class="hs-alg-tile__count"><span class="screen-reader-text">, копий: </span>2</span>'), 'Copies on the tile');
check(str_contains($html, '<dt>Побед</dt><dd data-metric="winrate" class="is-good">60,8%</dd></div><div class="hs-alg-stat"><dt>Частота выбора</dt><dd data-metric="pick">94,7%</dd></div></dl>'), 'Win rate and pick rate of the whole Arena, good ones marked');
check(!str_contains($html, 'data-metric="offer"') && !str_contains($html, 'data-metric="score"') && !str_contains($html, 'Оценка') && !str_contains($html, 'Частота предложения'), 'No offer rate or score on the page');
check(str_contains($html, '<dd data-metric="winrate" class="is-weak">0,0%</dd>'), 'Weak win rate marked');
$items = array_slice(explode('<li class="hs-alg-group"', $html), 1);
check(count($items) === 7 && implode('', array_map(static fn(string $item): string => str_contains($item, 'loading="lazy"') ? 'L' : 'E', $items)) === 'EEELLLL', 'The first row (three groups) loads its images right away, the rest lazily');
check(substr_count($items[0], 'loading="eager" data-no-lazy="1"') === 5 && !str_contains($items[0], 'loading="lazy"') && substr_count($items[5], 'loading="lazy"') === 5 && !str_contains($items[5], 'data-no-lazy'), 'Immediate images are marked for WP Rocket, lazy ones never carry data-no-lazy');
check(str_contains($html, 'class="hs-alg-group__art" src="https://art.hearthstonejson.com/v1/256x/BE_287.webp" alt="" width="256" height="256" decoding="async" fetchpriority="low"'), 'The faded backdrop is a light WebP that never competes with the main images');
check(substr_count($html, ' data-hs-skeleton="card"') === count($items), 'A group shows the shape of its card while the picture is on its way');
check(str_contains($html, 'loading="eager" fetchpriority="high" decoding="async" data-no-lazy="1">') && substr_count($html, 'fetchpriority="high"') === 1, 'Only the heading art has high priority');
preg_match_all('/<img [^>]*>/', $html, $images);
check([] === array_filter($images[0], static fn(string $image): bool => !str_contains($image, ' data-no-lazy="1"') && !str_contains($image, 'loading="lazy"')), 'Every image is either immediate or natively lazy');
check(preg_match('/data-stats="([^"]+)"/', $html, $match) === 1 && json_decode(html_entity_decode($match[1]), true) === ['all' => [6075, 9470], 'death-knight' => [6075, 9470]], 'Only the shown figures go to the script, as whole hundredths, for the whole Arena and the class');
ini_set('serialize_precision', '17');
check(!str_contains(HS_Arena_Legendaries_Render::page($groups, 0), '.70000000'), 'No float noise in the script data with the server precision');
ini_set('serialize_precision', '-1');
check(str_contains($html, 'data-search="г&#039;уун гематург кровь вампира кровавое отродье"'), 'Search text in lower case');
check(str_contains($html, 'data-marks="{&quot;winrate&quot;:[50,45]}"'), 'Win rate marks shared with the script');
check(str_contains($html, 'placeholder="Найти карту: Г&#039;уун, Радж"'), 'Search examples are the two most picked');
check(substr_count($html, 'class="hs-alg-class"') === 11 && preg_match('~data-class="death-knight" aria-pressed="false" title="Рыцарь смерти"><img src="https://fixture\.invalid/wp-content/mu-plugins/hs-arena-legendaries/classes/deathknight\.webp\?ver=[0-9a-f]{8}"~u', $html), 'Eleven class buttons with icons, versioned by their file');
check(substr_count($html, 'data-controls>') === 2 && !str_contains($html, 'data-controls hidden'), 'Controls keep their place from the first paint, so the list never jumps');
check(str_contains($html, '<div class="hs-alg-search"><label>') && str_contains($html, 'aria-keyshortcuts="/"></label><button type="button" class="hs-alg-search__clear" data-clear hidden title="Очистить поиск">'), 'Search with a shortcut and its own clear button, outside the label so the field keeps its name');
check(str_contains($html, '<button type="button" class="hs-alg-reset" data-reset>Сбросить фильтры</button>'), 'Nothing found offers a reset');
check(str_contains($html, '<nav class="hs-links"') && str_contains($html, '>Ещё по Арене</h2>') && str_contains($html, '<a href="https://hs-manacost.ru/arena-decks/">Колоды для Арены</a>') && str_contains($html, '<a href="https://hs-manacost.ru/category/gajdy-hearthstone/arena-hearthstone/">Гайды по Арене</a>'), 'Links to the Arena decks and guides after the list');
check(str_contains($html, "<select data-sort><option value=\"pick\" selected='selected'>Частота выбора</option><option value=\"winrate\">Процент побед</option></select>"), 'Sorting by pick rate (default) or win rate');
check(str_contains($html, 'Всего групп: <b>7</b>'), 'Group count');
check(!str_contains($html, 'hs-alg-legend') && !str_contains($html, 'Что значат цифры'), 'No collapsed legend details block');
check(!str_contains(strtolower($html), 'hsreplay'), 'No third-party brand in the page');
$evil = $groups;
$evil[0]['name'] = '<script>alert(1)</script> & "x"';
$evil[0]['cards'][0]['name'] = '"><img src=x>';
$escaped = HS_Arena_Legendaries_Render::page($evil, 0);
check(!str_contains($escaped, '<script>alert') && !str_contains($escaped, '"><img src=x>') && str_contains($escaped, '&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;x&quot;'), 'Names escaped');
check(!str_contains($escaped, 'обновлено'), 'No collection time when unknown');
$empty = HS_Arena_Legendaries_Render::page([], 0);
check(str_contains($empty, 'Статистика загружается') && str_contains($empty, 'href="https://hs-manacost.ru/arena-decks/"') && str_contains($empty, 'hs-cat-head__title') && !str_contains($empty, 'hs-cat-head__stats') && !str_contains($empty, 'hs-alg-grid') && !str_contains($empty, 'data-controls'), 'Empty state: band without counters, a way to the Arena decks, no controls');
$GLOBALS['categories'] = [];
$bare = HS_Arena_Legendaries_Render::page($groups, 0);
check(str_contains($bare, '<a href="https://hs-manacost.ru/arena/">Арена</a>') && !str_contains($bare, 'Гайды по Арене'), 'Without the rubric: the same crumbs and no link to its guides');
check(HS_Arena_Legendaries_Render::figure(50.15) === '50,2%' && HS_Arena_Legendaries_Render::figure(66.55) === '66,6%', 'Half up like the script (50.15 is 50.1499… as a float)');
check(HS_Arena_Legendaries_Render::figure(52.049) === '52,0%' && HS_Arena_Legendaries_Render::figure(null) === '—', 'Figure format');
foreach ([[1, 'группа'], [3, 'группы'], [7, 'групп'], [11, 'групп'], [21, 'группа'], [133, 'группы']] as [$number, $word]) {
    check(HS_Arena_Legendaries_Render::plural($number, 'группа', 'группы', 'групп') === $word, 'Plural for ' . $number);
}

// ---------- Portions ----------
check(!str_contains($html, 'hs-alg-more') && !str_contains($html, '<template'), 'A list of one portion has neither «Показать ещё» nor page numbers');
$many = [];
for ($number = 1; $number <= 53; $number++) {
    $many[] = ['id' => 'MANY_' . $number, 'name' => 'Группа ' . $number] + $groups[$number % 7];
}
/** Numbers of the groups in a piece of markup. */
$numbers = static function (string $markup): array {
    preg_match_all('/<h2 class="hs-alg-group__name" id="hs-alg-MANY_(\d+)"/', $markup, $found);
    return array_map('intval', $found[1]);
};
/** Splits a page into the printed groups and the ones waiting in the templates. */
$split = static function (string $page) use ($numbers): array {
    $waiting = ['before' => [], 'after' => []];
    $shown = preg_replace_callback('~<template data-groups="(before|after)">(.*?)</template>~s', static function (array $found) use (&$waiting, $numbers): string {
        $waiting[$found[1]] = $numbers($found[2]);
        return '';
    }, $page);
    return ['shown' => $numbers((string) $shown), 'markup' => (string) $shown] + $waiting;
};
$link = 'https://hs-manacost.ru/arena/legendary-groups/';
$seen = [];
foreach ([1 => [1, 24], 2 => [25, 48], 3 => [49, 53]] as $page => [$from, $to]) {
    $parts = $split(HS_Arena_Legendaries_Render::page($many, 0, $page));
    check($parts['shown'] === range($from, $to), 'Portion ' . $page . ' prints its own groups');
    check(array_merge($parts['before'], $parts['shown'], $parts['after']) === range(1, 53), 'Portion ' . $page . ' keeps every other group for the filters, in order');
    check(str_contains($parts['markup'], $page > 1 ? '<ol class="hs-alg-grid" data-grid start="' . $from . '">' : '<ol class="hs-alg-grid" data-grid>'), 'Portion ' . $page . ' continues the numbering of the list');
    check(str_contains($parts['markup'], '<span aria-current="page">' . $page . '</span>') && substr_count($parts['markup'], ' rel="prev"') === ($page > 1 ? 1 : 0), 'Portion ' . $page . ' is the current number');
    foreach ([1 => $link, 2 => $link . '?page=2', 3 => $link . '?page=3'] as $number => $address) {
        check($number === $page || preg_match('~<a href="' . preg_quote($address, '~') . '"[^>]*>' . $number . '</a>~', $parts['markup']) === 1, 'Portion ' . $page . ' links to portion ' . $number);
    }
    check(str_contains($parts['markup'], '<a class="hs-alg-more__btn" href="' . $link . '?page=' . ($page + 1) . '" rel="next" data-next>Показать ещё</a>') === ($page < 3) && ($page < 3 || !str_contains($parts['markup'], 'data-next')), 'Portion ' . $page . ': «Показать ещё» is a link to the next portion, absent on the last');
    check(str_contains($parts['markup'], '>' . [1 => 'Показано 24 из 53', 2 => 'Показаны 25–48 из 53', 3 => 'Показаны 49–53 из 53'][$page] . '</p>'), 'Portion ' . $page . ' says what is on the page');
    $rows = array_slice(explode('<li class="hs-alg-group"', $parts['markup']), 1);
    check(str_contains($rows[0], 'loading="eager"') && str_contains($rows[2], 'loading="eager"') && !str_contains($rows[3], 'loading="eager"'), 'The first row of portion ' . $page . ' loads at once');
    $seen = array_merge($seen, $parts['shown']);
}
check($seen === range(1, 53), 'Following the links shows every group exactly once');
check(HS_Arena_Legendaries_Seo::item_list('#x', $many, 2)['itemListElement'][0] === ['@type' => 'ListItem', 'position' => 25, 'name' => 'Группа 25'] && count(HS_Arena_Legendaries_Seo::item_list('#x', $many, 3)['itemListElement']) === 5, 'The schema lists the groups of its own portion with their places');

// ---------- Routing ----------
check(HS_Arena_Legendaries_Page::matches('/arena/legendary-groups/') && HS_Arena_Legendaries_Page::matches('/arena/legendary-groups'), 'Page path');
check(!HS_Arena_Legendaries_Page::matches('/arena/') && !HS_Arena_Legendaries_Page::matches('/arena/legendary-groups/page/2/') && !HS_Arena_Legendaries_Page::matches('/legendary-groups/'), 'Other paths are not the page');
$_SERVER['REQUEST_URI'] = '/arena/legendary-groups/?utm_source=tg';
check(HS_Arena_Legendaries_Page::request(['name' => 'legendary-groups', 'category_name' => 'arena']) === ['hs_arena_legendaries' => 1], 'Request mapped to the page');
$_SERVER['REQUEST_URI'] = '/arena/';
check(HS_Arena_Legendaries_Page::request(['attachment' => 'arena']) === ['attachment' => 'arena'], 'Other requests are untouched');
$_SERVER['REQUEST_URI'] = '/?hs_arena_legendaries=1';
check(HS_Arena_Legendaries_Page::request(['hs_arena_legendaries' => 1]) === [], 'A query parameter cannot open the page');
$GLOBALS['wp_query'] = new WP_Query();
$GLOBALS['wp_query']->vars = ['hs_arena_legendaries' => 1];
HS_Arena_Legendaries_Page::parse_query($GLOBALS['wp_query']);
check(!$GLOBALS['wp_query']->is_home && !$GLOBALS['wp_query']->is_404, 'Neither home nor 404');
check(HS_Arena_Legendaries_Page::posts_pre_query(null, $GLOBALS['wp_query']) === [] && HS_Arena_Legendaries_Page::pre_handle_404(false, $GLOBALS['wp_query']) === true, 'No posts query and no 404');
check(HS_Arena_Legendaries_Page::current(), 'Current page');
$_SERVER['REQUEST_URI'] = '/arena/legendary-groups?utm_source=tg';
$_SERVER['QUERY_STRING'] = 'utm_source=tg';
try { HS_Arena_Legendaries_Page::prepare(); check(false, 'Redirect expected'); } catch (Redirected $redirect) { check($redirect->getMessage() === '301 /arena/legendary-groups/?utm_source=tg', 'Slashless path redirects with campaign tags'); }
$_SERVER['REQUEST_URI'] = '/arena/legendary-groups/';
$_SERVER['QUERY_STRING'] = '';
$GLOBALS['calls'] = [];
HS_Arena_Legendaries_Page::prepare();
check($GLOBALS['status'] === 200 && str_contains(HS_Arena_Legendaries_Page::body(), 'hs-alg-grid'), 'Page built');
check($GLOBALS['calls'] === [], 'A page view never calls the Data API');
check(HS_Arena_Legendaries_Page::template('/theme/index.php') === $base . 'template.php', 'Own template');
check(HS_Arena_Legendaries_Page::body_class(['home', 'blog']) === ['hs-arena-legendaries-page'], 'Body class');
check(HS_Arena_Legendaries_Page::lightbox(false) === true, 'Lightbox loads on the page');
check(HS_Arena_Legendaries_Page::resource_hints([], 'preconnect') === ['https://art.hearthstonejson.com'], 'Early connection to the card art');
check(in_array('/wp-content/mu-plugins/hs-arena-legendaries/legendaries.js', HS_Arena_Legendaries_Page::exclude_script([]), true), 'Filter script not delayed');
$GLOBALS['hooks'] = [];
HS_Arena_Legendaries_Page::register();
check(in_array([HS_Arena_Legendaries_Page::class, 'native_lazyload'], $GLOBALS['hooks']['rocket_use_native_lazyload_images'] ?? [], true) && in_array([HS_Arena_Legendaries_Page::class, 'above_the_fold'], $GLOBALS['hooks']['rocket_above_the_fold_optimization'] ?? [], true), 'The page registers its WP Rocket image modes');
check(HS_Arena_Legendaries_Page::native_lazyload(false) === true && HS_Arena_Legendaries_Page::above_the_fold(true) === false, 'Native lazy loading and no measured above-the-fold pass on the page');
// WP Rocket builds its performance-hint list when it boots, before the request is known, and adds the
// stored above-the-fold preload in its page buffer at priority 17: the page removes it afterwards.
foreach (['rocket_buffer', 'rocket_performance_hints_buffer'] as $buffer) {
    $at = array_search([HS_Arena_Legendaries_Page::class, 'drop_rocket_preloads'], $GLOBALS['hooks'][$buffer] ?? [], true);
    check(false !== $at && $GLOBALS['priorities'][$buffer][$at] > 17, 'Stale WP Rocket image preloads are removed after WP Rocket adds them: ' . $buffer);
}
$rocketHead = '<head><link rel="preload" data-rocket-preload as="style" href="https://hs-manacost.ru/fonts.css" rel="preload">' . "\n"
    . '<link rel="preload" data-rocket-preload as="image" href="https://art.hearthstonejson.com/v1/256x/BE_287.jpg" fetchpriority="high">' . "\n"
    . '<link rel="preload" as="image" href="https://fixture.invalid/wp-content/mu-plugins/hs-manacost-category-archive/heads/arena-legendaries-960.webp" fetchpriority="high">' . "\n</head>";
$dropped = HS_Arena_Legendaries_Page::drop_rocket_preloads($rocketHead);
check(!str_contains($dropped, 'BE_287.jpg') && str_contains($dropped, 'as="style"') && str_contains($dropped, 'arena-legendaries-960.webp'), 'Only WP Rocket image preloads go: fonts and the page own heading art preload stay');
// WP Rocket's own lazy-load pass, in the mode the page asks for.
require_once dirname(__DIR__, 2) . '/wordpress/plugins/wp-rocket/inc/Dependencies/RocketLazyload/Image.php';
$rocket = (new WP_Rocket\Dependencies\RocketLazyload\Image())->lazyloadImages($html, $html, HS_Arena_Legendaries_Page::native_lazyload(false));
preg_match_all('/<img [^>]*>/', $rocket, $optimized);
$lazy = array_filter($optimized[0], static fn(string $image): bool => str_contains($image, 'loading="lazy"'));
$eager = array_filter($optimized[0], static fn(string $image): bool => str_contains($image, 'loading="eager"'));
check(count($optimized[0]) === 45 && count($lazy) === 18 && count($eager) === 27, 'After WP Rocket: the heading art, class icons and the first row load at once, the rest lazily: ' . count($eager) . '/' . count($lazy) . '/' . count($optimized[0]));
check(!str_contains($rocket, 'data-lazy-src') && !str_contains($rocket, '<noscript>'), 'No image waits for the lazy-load script or carries a noscript copy');
ob_start();
HS_Arena_Legendaries_Page::head();
$head = (string) ob_get_clean();
check(str_contains($head, '<link rel="preload" as="image" href="' . $band[960] . '" imagesrcset="' . $band[960] . ' 960w, ' . $band[1680] . ' 1680w" imagesizes="' . HS_Section_Masthead::HEAD_SIZES . '" fetchpriority="high">'), 'Heading art preloaded with the same set and sizes as the image');
check(str_contains($head, '<noscript><style>#hs-arena-legendaries [data-controls]{display:none!important}</style></noscript>'), 'Without JavaScript the controls are hidden');

// ---------- SEO ----------
check(HS_Arena_Legendaries_Seo::title('x') === 'Легендарные группы на Арене Hearthstone — процент побед и частота выбора | Манакост', 'Title');
$description = (string) HS_Arena_Legendaries_Seo::description('x');
check(str_starts_with($description, 'Легендарные группы Арены Hearthstone') && str_ends_with($description, 'Обновляется ежедневно.'), 'Description promises daily, not hourly, updates');
check(mb_strlen($description) <= 150, 'Description fits search results and IndexPilot without clipping: ' . mb_strlen($description));
check(HS_Arena_Legendaries_Seo::canonical('https://hs-manacost.ru/') === 'https://hs-manacost.ru/arena/legendary-groups/', 'Self canonical');
check(HS_Arena_Legendaries_Seo::robots(['index' => true, 'follow' => true]) === ['index' => true, 'follow' => true], 'Page with groups is indexable');
$head = '<meta property="og:title" content="Hearthstone">' . "\n" . '<meta property="og:description" content="Главная">' . "\n" . '<meta name="twitter:title" content="Hearthstone">' . "\n" . '<meta name="description" content="Лента">';
$corrected = HS_Arena_Legendaries_Seo::social_head($head);
check(substr_count($corrected, 'content="Легендарные группы на Арене Hearthstone — процент побед') === 2 && !str_contains($corrected, 'Главная') && str_contains($corrected, '<meta name="description" content="Лента">'), 'Social title and description replace the home page ones');
$art = 'https://fixture.invalid/wp-content/mu-plugins/hs-manacost-category-archive/heads/arena-legendaries-1680.webp';
$share = 'https://fixture.invalid/wp-content/mu-plugins/hs-arena-legendaries/share.jpg';
check(is_file($base . 'share.jpg') && getimagesize($base . 'share.jpg')[0] === 838 && getimagesize($base . 'share.jpg')[1] === 439 && getimagesize($base . 'share.jpg')['mime'] === 'image/jpeg', 'Link preview picture: JPEG, 1.91:1, the size the tags declare');
$logo = '<meta property="og:image" content="https://hs-manacost.ru/logo.png">' . "\n" . '<meta property="og:image:width" content="512">' . "\n" . '<meta property="og:image:height" content="512">' . "\n" . '<meta name="twitter:image" content="https://hs-manacost.ru/logo.png">';
$pictured = HS_Arena_Legendaries_Seo::social_head($logo);
check(!str_contains($pictured, 'logo.png') && substr_count($pictured, $share) === 2 && str_contains($pictured, 'og:image:width" content="838"') && str_contains($pictured, 'og:image:height" content="439"') && substr_count($pictured, '<meta property="og:image:alt" content="Легендарные группы на Арене Hearthstone">') === 1, 'The heading art replaces the site logo as the page picture, with its size and alt text');
check(HS_Arena_Legendaries_Seo::social_head($pictured) === $pictured, 'Correcting the head twice changes nothing');
$bare = HS_Arena_Legendaries_Seo::social_head('<meta property="og:title" content="x">' . "\n" . '<!-- /IndexPilot -->');
check(str_contains($bare, '<meta property="og:image" content="' . $share . '">') && strpos($bare, 'twitter:image') < strpos($bare, '<!-- /IndexPilot'), 'Without a site picture the page picture is added inside the SEO block');
check(str_contains($bare, '<meta name="twitter:card" content="summary_large_image">'), 'and shown large on X/Twitter');
$small = HS_Arena_Legendaries_Seo::social_head('<meta property="og:title" content="x">' . "\n" . '<meta name="twitter:card" content="summary">');
check(str_contains($small, '<meta name="twitter:card" content="summary_large_image">') && substr_count($small, 'twitter:card') === 1, 'A small X/Twitter card becomes a large one');
final class Fixture_Graph {
    public array $nodes = [];
    public function add(array $node): void { $this->nodes[(string) $node['@id']] = $node; }
    public function nodes(): array { return array_values($this->nodes); }
}
$graph = new Fixture_Graph();
$graph->add(['@id' => 'https://hs-manacost.ru/#webpage', '@type' => 'WebPage', 'url' => 'https://hs-manacost.ru/', 'primaryImageOfPage' => ['@id' => 'https://hs-manacost.ru/#primaryimage']]);
$graph->add(['@id' => 'https://hs-manacost.ru/#website', '@type' => 'WebSite', 'url' => 'https://hs-manacost.ru/']);
$graph->add(['@id' => 'https://hs-manacost.ru/#primaryimage', '@type' => 'ImageObject', 'url' => 'https://hs-manacost.ru/logo.png']);
$GLOBALS['categories'] = ['arena-hearthstone' => new WP_Term('Арена', 'arena-hearthstone')];
HS_Arena_Legendaries_Seo::schema_graph($graph, null);
$webpage = $graph->nodes['https://hs-manacost.ru/#webpage'];
check($webpage['url'] === 'https://hs-manacost.ru/arena/legendary-groups/' && $webpage['@type'] === 'CollectionPage' && $graph->nodes['https://hs-manacost.ru/#website']['url'] === 'https://hs-manacost.ru/', 'Schema page node points at the page, as a collection');
check($webpage['dateModified'] === '2026-12-05T17:00:05+00:00' && $webpage['breadcrumb'] === ['@id' => 'https://hs-manacost.ru/arena/legendary-groups/#breadcrumb'] && $webpage['mainEntity'] === ['@id' => 'https://hs-manacost.ru/arena/legendary-groups/#groups'], 'Page node: collection time, crumbs and the list of groups');
$crumbs = $graph->nodes['https://hs-manacost.ru/arena/legendary-groups/#breadcrumb'];
check($crumbs['@type'] === 'BreadcrumbList' && array_column($crumbs['itemListElement'], 'name') === ['Главная', 'Арена', 'Легендарные группы'] && end($crumbs['itemListElement'])['item'] === 'https://hs-manacost.ru/arena/legendary-groups/', 'Breadcrumbs match the visible crumbs');
$list = $graph->nodes['https://hs-manacost.ru/arena/legendary-groups/#groups'];
check($list['@type'] === 'ItemList' && $list['numberOfItems'] === 7 && $list['itemListElement'][0] === ['@type' => 'ListItem', 'position' => 1, 'name' => "Г'уун"], 'The groups as listed, most picked first');
check($webpage['primaryImageOfPage'] === ['@id' => 'https://hs-manacost.ru/arena/legendary-groups/#primaryimage'] && $graph->nodes['https://hs-manacost.ru/arena/legendary-groups/#primaryimage']['url'] === $art && $graph->nodes['https://hs-manacost.ru/arena/legendary-groups/#primaryimage']['width'] === 1680, 'Primary image is the heading art, a node of the page');
check($graph->nodes['https://hs-manacost.ru/#primaryimage']['url'] === 'https://hs-manacost.ru/logo.png', "The home page's image node keeps meaning the logo");
$references = [];
array_walk_recursive($graph->nodes, static function ($value, $key) use (&$references) { if ($key === '@id') { $references[] = $value; } });
check([] === array_diff($references, array_keys($graph->nodes)), 'Every schema reference resolves, so IndexPilot prints the graph');
$GLOBALS['categories'] = [];

// A further portion has its own address, title and description; anything else is the first one.
$GLOBALS['options'][HS_Arena_Legendaries_Sync::OPTION]['groups'] = $many;
foreach (['2' => 2, '3' => 3, '4' => 1, '1' => 1, '0' => 1, '-2' => 1, '2abc' => 1, '1.5' => 1, '' => 1] as $asked => $number) {
    $_GET['page'] = (string) $asked;
    HS_Arena_Legendaries_Page::forget();
    check(HS_Arena_Legendaries_Page::number() === $number, 'Portion of «' . $asked . '»');
    check(HS_Arena_Legendaries_Seo::canonical('x') === $link . ($number > 1 ? '?page=' . $number : ''), 'Canonical of «' . $asked . '»');
}
$_GET['page'] = ['2'];
check(HS_Arena_Legendaries_Page::number() === 1, 'A list in the address is the first portion');
$_GET['page'] = '2';
check(HS_Arena_Legendaries_Seo::title('x') === 'Легендарные группы на Арене Hearthstone — страница 2 | Манакост', 'Own title of a further portion');
$description = (string) HS_Arena_Legendaries_Seo::description('x');
check(str_starts_with($description, 'Страница 2 из 3. ') && mb_strlen($description) <= 150, 'Own description of a further portion, short enough');
check(HS_Arena_Legendaries_Seo::robots(['index' => true]) === ['index' => true], 'A further portion is indexable');
HS_Arena_Legendaries_Page::prepare();
check($split(HS_Arena_Legendaries_Page::body())['shown'] === range(25, 48), 'The page prints the portion of the address');
unset($_GET['page']);
HS_Arena_Legendaries_Page::forget();
$GLOBALS['options'][HS_Arena_Legendaries_Sync::OPTION]['groups'] = $groups;

// IndexNow: the page is offered when its statistics change, at most once a day, only from the public primary host.
final class Fixture_IndexNow_Queue { public array $urls = []; public function add(string $url): void { $this->urls[] = $url; } }
final class Fixture_IndexNow { public Fixture_IndexNow_Queue $box; public function __construct(public bool $on = true) { $this->box = new Fixture_IndexNow_Queue(); } public function enabled(): bool { return $this->on; } public function queue(): Fixture_IndexNow_Queue { return $this->box; } }
$notifier = new Fixture_IndexNow();
$now = 1796500000;
unset($GLOBALS['scheduled']['indexpilot_indexnow_send']);
check(HS_Arena_Legendaries_Seo::notify($notifier, $now) === true && $notifier->box->urls === ['https://hs-manacost.ru/arena/legendary-groups/'] && isset($GLOBALS['scheduled']['indexpilot_indexnow_send']), 'Changed statistics queue the page and the IndexPilot sender');
check($GLOBALS['options'][HS_Arena_Legendaries_Seo::INDEXNOW_OPTION] === $now && $GLOBALS['autoload'][HS_Arena_Legendaries_Seo::INDEXNOW_OPTION] === false, 'Last notification kept, not autoloaded');
check(HS_Arena_Legendaries_Seo::notify($notifier, $now + 12 * 3600) === false && count($notifier->box->urls) === 1, 'Not again within a day (the dataset refreshes twice a day)');
check(HS_Arena_Legendaries_Seo::notify($notifier, $now + 86400 - 30) === true && count($notifier->box->urls) === 2, 'Again the next day, even when the hourly job runs a few seconds early');
check(HS_Arena_Legendaries_Seo::notify(new Fixture_IndexNow(false), $now + 3 * 86400) === false, 'Nothing when IndexNow is off in IndexPilot');
check(HS_Arena_Legendaries_Seo::notify(null, $now + 3 * 86400) === false, 'Nothing without IndexPilot');
$GLOBALS['home_host'] = 'hs-manacost.com';
check(HS_Arena_Legendaries_Seo::notify($notifier, $now + 3 * 86400) === false, 'Never from the mirror');
$GLOBALS['home_host'] = 'hs-manacost.ru';
$GLOBALS['options']['blog_public'] = '0';
check(HS_Arena_Legendaries_Seo::notify($notifier, $now + 3 * 86400) === false, 'Never from a closed site');
unset($GLOBALS['options']['blog_public']);
$GLOBALS['environment'] = 'staging';
check(HS_Arena_Legendaries_Seo::notify($notifier, $now + 3 * 86400) === false, 'Never from staging, whatever its host');
unset($GLOBALS['environment']);
check(HS_Arena_Legendaries_Seo::notify($notifier, $now + 3 * 86400) === true, 'The public primary host still offers it');
$GLOBALS['options'][HS_Arena_Legendaries_Sync::OPTION]['groups'] = [];
check(HS_Arena_Legendaries_Seo::robots(['index' => true]) === ['noindex' => true, 'follow' => true], 'Empty page is not indexed');
check(HS_Arena_Legendaries_Seo::aioseo_robots(['noindex' => '']) === ['noindex' => 'noindex', 'nofollow' => ''], 'Same for AIOSEO');

// ---------- Switch ----------
$GLOBALS['options'][HS_Arena_Legendaries_Page::DISABLE_OPTION] = 1;
check(!HS_Arena_Legendaries_Page::current() && HS_Arena_Legendaries_Seo::title('Как было') === 'Как было', 'Disabled page leaves other pages alone');
check(HS_Arena_Legendaries_Page::drop_rocket_preloads($rocketHead) === $rocketHead, "Other pages keep WP Rocket's image preloads");
check(HS_Arena_Legendaries_Page::request(['name' => 'legendary-groups']) === ['name' => 'legendary-groups'], 'Disabled page is not routed');
check(HS_Arena_Legendaries_Sync::run()['skipped'] === 'disabled', 'Disabled job does nothing');
HS_Arena_Legendaries_Sync::schedule();
check(!isset($GLOBALS['scheduled'][HS_Arena_Legendaries_Sync::HOOK]), 'Disabling the page unschedules the job');

echo "PASS\n";
