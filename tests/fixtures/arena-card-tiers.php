<?php
// Arena card tier list: view reading, the hourly job, markup, routing and SEO behind a fake Data API client.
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
function wp_load_alloptions() { $GLOBALS['alloptions_reads'] = ($GLOBALS['alloptions_reads'] ?? 0) + 1; return array_filter($GLOBALS['options'] ?? [], static fn($key): bool => false !== ($GLOBALS['autoload'][$key] ?? null), ARRAY_FILTER_USE_KEY); }
function wp_set_option_autoload($key, $autoload) { $GLOBALS['autoload'][$key] = (bool) $autoload; return true; }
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
function checked($checked, $current, $display = true) { return (string) $checked === (string) $current ? " checked='checked'" : ''; }
function sanitize_text_field($text) { return trim(strip_tags((string) $text)); }
function untrailingslashit($text) { return rtrim((string) $text, '/'); }
function get_query_var($key) { return ''; }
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
require dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-card-tile/tile.php';
$base = dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-arena-card-tiers/';
foreach (['data', 'sync', 'render', 'blocks', 'page', 'seo', 'sitemap'] as $part) {
    require $base . $part . '.php';
}

$view = json_decode((string) file_get_contents(__DIR__ . '/arena-card-tiers/view.json'), true);
$ok = static fn(array $data): array => ['data' => $data, 'fetched_at' => time(), 'stale' => false, 'error' => null];
function reset_state(): void {
    $GLOBALS['options'] = [];
    $GLOBALS['transients'] = [];
    $GLOBALS['purged'] = [];
    $GLOBALS['calls'] = [];
    $GLOBALS['actions'] = [];
    HS_Arena_Card_Tiers_Sync::forget();
}
/** Point the main query at a page key ('' for another page) and forget the built page. */
function visit(string $key, array $get = [], string $uri = ''): void {
    $query = new WP_Query();
    if ('' !== $key) { $query->vars['hs_arena_card_tiers'] = $key; }
    $GLOBALS['wp_query'] = $query;
    $_GET = $get;
    $_SERVER['REQUEST_URI'] = '' !== $uri ? $uri : ('' === $key ? '/' : HS_Arena_Card_Tiers_Page::path($key));
    HS_Arena_Card_Tiers_Page::forget();
}

// ---------- View ----------
$read = HS_Arena_Card_Tiers_Data::normalize($view);
check(is_array($read) && $read['fetched_at'] === strtotime($view['fetched_at']) && $read['days'] === 4, 'Collection time and period of the view');
$cards = $read['cards'];
check(count($cards) === 264, 'Every valid card is kept: ' . count($cards));
$tiers = array_column($cards, 'tier');
$order = array_map(static fn(string $tier): int => array_search($tier, HS_Arena_Card_Tiers_Data::TIERS, true), $tiers);
$sorted = $order;
sort($sorted);
check($order === $sorted, 'Best tier first');
$by = array_column($cards, null, 'id');
$classless = array_column(array_filter($view['view']['cards'], static fn(array $row): bool => null === $row['cardClass']), 'id');
$multi = HS_Arena_Card_Tiers_Data::multi_class();
check(count($classless) === 6 && array() === array_filter($classless, static fn(string $id): bool => !isset($multi[$id]) && '' !== $by[$id]['class']), 'Every card without a class is either mapped to its classes or left without one');
check(array() === array_filter($classless, static fn(string $id): bool => 'neutral' === $by[$id]['class']), 'A card without a class is never neutral');
check($by['END_022']['classes'] === ['mage', 'warrior'] && $by['END_022']['class'] === 'mage', 'A dual-class card without a class in the view takes both classes from the map');
check($by['DEEP_031']['classes'] === ['mage', 'warlock'], 'A dual-class card the view gives one class takes both from the map');
check($by[$view['view']['cards'][0]['id']]['classes'] !== [] || 'neutral' === $by[$view['view']['cards'][0]['id']]['class'], 'Single-class cards keep their class');
check(array() === array_filter($cards, static fn(array $card): bool => 'neutral' === $card['class'] && $card['classes'] !== []), 'Neutral cards have no class list');
check($read['unknown'] === 0, 'No unknown cards in the fixture view');
$stray = $view;
$stray['view']['cards'][] = ['id' => 'END_999', 'name' => 'Новая', 'cardClass' => null] + $view['view']['cards'][0];
$stray['view']['cards'][count($stray['view']['cards']) - 1]['id'] = 'END_999';
$stray['view']['cards'][count($stray['view']['cards']) - 1]['cardClass'] = null;
$strayread = HS_Arena_Card_Tiers_Data::normalize($stray);
$straycard = array_values(array_filter($strayread['cards'], static fn(array $card): bool => 'END_999' === $card['id']))[0];
check($strayread['unknown'] === 1 && '' === $straycard['class'] && [] === $straycard['classes'], 'An unmapped card without a class is counted and has no class');
foreach (array_keys(HS_Arena_Card_Tiers_Data::CLASSES) as $key) {
    check(!in_array('END_999', array_column(HS_Arena_Card_Tiers_Data::for_page($strayread['cards'], $key), 'id'), true), 'Unknown card stays off ' . $key);
}
$first = $cards[0];
check(is_float($first['wr']) && is_float($first['pick']) && is_int($first['games']) && in_array($first['type'], array_keys(HS_Arena_Card_Tiers_Data::TYPES), true), 'Figures are numbers: ' . json_encode($first, JSON_UNESCAPED_UNICODE));
check(HS_Arena_Card_Tiers_Data::normalize(['view' => ['type' => 'arena_legendary_groups', 'cards' => []]]) === null && HS_Arena_Card_Tiers_Data::normalize('x') === null, 'Another view or junk is refused');
$odd = $view;
$odd['view']['cards'][0]['win_rate'] = 160;
$odd['view']['cards'][0]['deck_winrate'] = '160%';
$odd['view']['cards'][1]['id'] = '../evil';
$odd['view']['cards'][1]['card_id'] = '../evil';
$odd['view']['cards'][2]['tier'] = 'Z';
$odd['view']['cards'][3]['name'] = '<img src=x onerror=alert(1)>Имя';
$odd['view']['cards'][3]['pick_rate'] = '9,5';
$odd['view']['cards'][3]['cardClass'] = 'PIRATE';
$odd['view']['cards'][]  = $odd['view']['cards'][4];
$oddcards = HS_Arena_Card_Tiers_Data::normalize($odd)['cards'];
check(count($oddcards) === 261, 'Out-of-range win rate, unsafe id, unknown tier and a duplicate are dropped: ' . count($oddcards));
$named = array_values(array_filter($oddcards, static fn(array $card): bool => $card['id'] === $view['view']['cards'][3]['id']))[0];
check($named['name'] === 'Имя' && $named['pick'] === 9.5 && $named['class'] === '' && $named['classes'] === [], 'Markup dropped, decimal comma read, unknown class is not neutral');

// ---------- Page selections ----------
$all = HS_Arena_Card_Tiers_Data::for_page($cards, 'all');
check(array() !== $all && array() === array_filter($all, static fn(array $card): bool => !in_array($card['tier'], ['S', 'A'], true) || HS_Arena_Card_Tiers_Data::few($card)), 'Overview: tiers S and A with enough plays');
$mage = HS_Arena_Card_Tiers_Data::for_page($cards, 'mage');
$neutral = HS_Arena_Card_Tiers_Data::for_page($cards, 'neutral');
check(count($neutral) === 60 && array_unique(array_column($neutral, 'class')) === ['neutral'] && array() === array_intersect($classless, array_column($neutral, 'id')), 'Neutral page: explicitly neutral cards only, no dual-class ones');
check(array() === array_filter($mage, static fn(array $card): bool => 'neutral' !== $card['class'] && !in_array('mage', $card['classes'], true)), 'Class page: only cards the class can be offered');
$mageids = array_column($mage, 'id');
check(in_array('END_022', $mageids, true) && in_array('DEEP_031', $mageids, true) && in_array('DEEP_004', $mageids, true) && !in_array('END_028', $mageids, true), 'Class page: dual-class cards of the class included, others not');
check(in_array('END_022', array_column(HS_Arena_Card_Tiers_Data::for_page($cards, 'warrior'), 'id'), true), 'A dual-class card is on both of its class pages');
check(count($mage) === count(array_filter($cards, static fn(array $card): bool => 'neutral' === $card['class'] || in_array('mage', $card['classes'], true))), 'Class page count');
$counts = HS_Arena_Card_Tiers_Data::tier_counts($cards);
check(array_keys($counts) === ['S', 'A', 'B', 'C', 'D', 'E', 'F'] && array_sum($counts) === count($cards), 'All cards appear once in the ordered tier counts');
$rates = static fn($tier) => array_column(array_filter($cards, static fn($card) => $card['tier'] === $tier && $card['wr'] !== null), 'wr');
check(min($rates('S')) > min($rates('A')), 'Normalized win rates preserve tier boundaries');

// ---------- Hourly job ----------
reset_state();
$GLOBALS['api'] = $ok($view);
$stats = HS_Arena_Card_Tiers_Sync::run();
check($stats === ['cards' => 264, 'unknown' => 0, 'changed' => true, 'error' => '', 'skipped' => ''], 'First reading stores the cards: ' . json_encode($stats));
check($GLOBALS['calls'] === [['/demo/view/hsreplay_arena_cards_advanced', [], 300]], 'One read of the view, kept only briefly');
check($GLOBALS['autoload'][HS_Arena_Card_Tiers_Sync::OPTION] === false, 'Stored outside autoload');
$dropped = $GLOBALS['purged'][0] ?? [];
check(count($GLOBALS['purged']) === 1 && in_array('https://hs-manacost.ru/arena/card-tier-list/', $dropped, true) && in_array('https://hs-manacost.com/arena/card-tier-list/mage/', $dropped, true) && in_array('https://hs-manacost.ru/arena/', $dropped, true) && count($dropped) === 28, 'Every page and the Arena overview dropped on both hosts: ' . count($dropped));
check(HS_Arena_Card_Tiers_Sync::stored()['cards'] === $cards && HS_Arena_Card_Tiers_Sync::stored()['days'] === 4, 'Stored cards read back unchanged');
check(end($GLOBALS['actions'])[0] === 'hs_arena_card_tiers_sync_result', 'Result reported for monitoring');
$GLOBALS['purged'] = [];
check(HS_Arena_Card_Tiers_Sync::run()['changed'] === false && $GLOBALS['purged'] === [], 'Same data: no purge');
$older = $view;
$older['fetched_at'] = '2020-01-01T00:00:00+00:00';
$few = $view;
$few['view']['cards'] = array_slice($few['view']['cards'], 0, 50);
foreach ([
    'koloda_http_503' => new WP_Error('koloda_http_503'),
    'malformed' => $ok(['view' => ['type' => 'nope']]),
    'empty' => $ok(['view' => ['type' => 'arena_card_tiers', 'cards' => []]]),
    'too_few' => $ok($few),
    'older' => $ok($older),
] as $code => $answer) {
    $GLOBALS['api'] = $answer;
    $GLOBALS['purged'] = [];
    $stats = HS_Arena_Card_Tiers_Sync::run();
    $kept = HS_Arena_Card_Tiers_Sync::stored();
    check($stats['error'] === $code && $kept['error'] === $code && count($kept['cards']) === 264 && $GLOBALS['purged'] === [], 'Failed reading keeps the list: ' . $code . ' ' . json_encode($stats));
}
$GLOBALS['api'] = $ok($view);
HS_Arena_Card_Tiers_Sync::run();
check(HS_Arena_Card_Tiers_Sync::stored()['error'] === '', 'Recovery clears the error');
$GLOBALS['transients']['hs_arena_card_tiers_sync_lock'] = 1;
check(HS_Arena_Card_Tiers_Sync::run()['skipped'] === 'locked', 'Concurrent run waits for the lock');
unset($GLOBALS['transients']['hs_arena_card_tiers_sync_lock']);
HS_Arena_Card_Tiers_Sync::schedule();
check(isset($GLOBALS['scheduled'][HS_Arena_Card_Tiers_Sync::HOOK]) && $GLOBALS['recurrence'][HS_Arena_Card_Tiers_Sync::HOOK] === 'hourly', 'Hourly job booked');
$GLOBALS['options'][HS_Arena_Card_Tiers_Sync::OPTION]['cards'][] = ['id' => '"><script>', 'tier' => 'S'];
$GLOBALS['options'][HS_Arena_Card_Tiers_Sync::OPTION]['cards'][] = ['id' => 'OK_1', 'tier' => 'A', 'class' => ['mage'], 'wr' => 'x', 'cost' => 500];
$GLOBALS['options'][HS_Arena_Card_Tiers_Sync::OPTION]['cards'][] = 'junk';
HS_Arena_Card_Tiers_Sync::forget();
$damaged = HS_Arena_Card_Tiers_Sync::stored()['cards'];
$last = end($damaged);
check(count($damaged) === 265 && $last['id'] === 'OK_1' && $last['class'] === '' && $last['classes'] === [] && null === $last['wr'] && null === $last['cost'], 'Damaged stored cards are cleaned or skipped');
$GLOBALS['options'][HS_Arena_Card_Tiers_Sync::OPTION]['cards'] = $cards;
HS_Arena_Card_Tiers_Sync::forget();

// ---------- Routing ----------
HS_Arena_Card_Tiers_Page::register();
check(HS_Arena_Card_Tiers_Page::match('/arena/card-tier-list/') === 'all' && HS_Arena_Card_Tiers_Page::match('/arena/card-tier-list') === 'all', 'Overview path');
foreach (array_keys(HS_Arena_Card_Tiers_Data::CLASSES) as $key) {
    check(HS_Arena_Card_Tiers_Page::match('/arena/card-tier-list/' . $key . '/') === $key, 'Class path ' . $key);
}
foreach (['/arena/card-tier-list/pirate/', '/arena/card-tier-list/mage/x/', '/arena/card-tier-list/MAGE/', '/arena/', '/arena/card-tier-lists/', '/arena/card-tier-list/../'] as $bad) {
    check(HS_Arena_Card_Tiers_Page::match($bad) === null, 'Not a page: ' . $bad);
}
$_SERVER['REQUEST_URI'] = '/arena/card-tier-list/hunter/?rarity=epic';
check(HS_Arena_Card_Tiers_Page::request(['pagename' => 'arena/card-tier-list/hunter']) === ['hs_arena_card_tiers' => 'hunter'], 'Rewrite match replaced by the page');
$_SERVER['REQUEST_URI'] = '/arena/card-tier-list/pirate/';
check(HS_Arena_Card_Tiers_Page::request(['pagename' => 'x']) === ['pagename' => 'x'], 'Unknown class keeps the normal 404 routing');
$at = array_search(['HS_Arena_Card_Tiers_Page', 'pre_handle_404'], $GLOBALS['hooks']['pre_handle_404'] ?? [], true);
check(false !== $at && $GLOBALS['priorities']['pre_handle_404'][$at] === 20, 'pre_handle_404 runs after Newspaper (priority 20)');
$query = new WP_Query();
$query->vars['hs_arena_card_tiers'] = 'mage';
$query->is_404 = true;
check(HS_Arena_Card_Tiers_Page::pre_handle_404(false, $query) === true && $query->is_404 === false, 'A theme 404 flag is undone for the page');
check(HS_Arena_Card_Tiers_Page::posts_pre_query(null, $query) === [], 'No posts query');
visit('mage', [], '/arena/card-tier-list/mage');
try { HS_Arena_Card_Tiers_Page::prepare(); check(false, 'No redirect'); } catch (Redirected $redirect) { check($redirect->getMessage() === '301 /arena/card-tier-list/mage/', 'Slashless path redirects: ' . $redirect->getMessage()); }
$GLOBALS['options'][HS_Arena_Card_Tiers_Page::DISABLE_OPTION] = 1;
$_SERVER['REQUEST_URI'] = '/arena/card-tier-list/';
check(HS_Arena_Card_Tiers_Page::request(['pagename' => 'x']) === ['pagename' => 'x'], 'Disabled page keeps normal routing');
HS_Arena_Card_Tiers_Sync::schedule();
check(!isset($GLOBALS['scheduled'][HS_Arena_Card_Tiers_Sync::HOOK]) && HS_Arena_Card_Tiers_Sync::run()['skipped'] === 'disabled', 'Disabled: job unscheduled and idle');
unset($GLOBALS['options'][HS_Arena_Card_Tiers_Page::DISABLE_OPTION]);
// The switch: read from autoloaded options only, kept autoloaded, and it drops the booked job.
$GLOBALS['options'][HS_Arena_Card_Tiers_Page::DISABLE_OPTION] = 1;
$GLOBALS['autoload'][HS_Arena_Card_Tiers_Page::DISABLE_OPTION] = false;
check(!HS_Arena_Card_Tiers_Page::disabled(), 'A switch stored outside autoload is not read (no query on every request)');
$GLOBALS['scheduled'][HS_Arena_Card_Tiers_Sync::HOOK] = time();
HS_Arena_Card_Tiers_Page::switched();
check(HS_Arena_Card_Tiers_Page::disabled() && true === $GLOBALS['autoload'][HS_Arena_Card_Tiers_Page::DISABLE_OPTION] && !isset($GLOBALS['scheduled'][HS_Arena_Card_Tiers_Sync::HOOK]), 'Switching keeps the option autoloaded and drops the job');
check(in_array([HS_Arena_Card_Tiers_Page::class, 'switched'], $GLOBALS['hooks']['update_option_' . HS_Arena_Card_Tiers_Page::DISABLE_OPTION] ?? [], true), 'Switch hooks registered');
unset($GLOBALS['options'][HS_Arena_Card_Tiers_Page::DISABLE_OPTION], $GLOBALS['autoload'][HS_Arena_Card_Tiers_Page::DISABLE_OPTION]);
HS_Arena_Card_Tiers_Page::switched();
check(!HS_Arena_Card_Tiers_Page::disabled(), 'Deleting the switch turns the pages on');

// ---------- Markup ----------
$GLOBALS['categories'] = ['arena-hearthstone' => new WP_Term('Арена', 'arena-hearthstone')];
$stored = HS_Arena_Card_Tiers_Sync::stored();
$state = HS_Arena_Card_Tiers_Render::state([], 'all');
$html = HS_Arena_Card_Tiers_Render::page('all', $stored, $state);
// The card links carry no rel: rel="nofollow" on the hundreds of tiles of a class page made the swap
// between pages force a long layout in Chrome far more often (arena-card-tiers perf gate, after #572).
check(substr_count($html, 'class="hs-alg-tile') > 0 && 0 === preg_match('/<a class="hs-alg-tile[^>]*\srel=/', $html), 'Tier list card links carry no rel attribute');
check(substr_count($html, '<h1') === 1 && str_contains($html, '<h1 class="hs-cat-head__title">Тир-лист карт Арены Hearthstone</h1>'), 'One heading');
check(str_contains($html, '<main id="hs-arena-card-tiers"') && strpos($html, 'hs-tool-head') < strpos($html, 'td-main-content-wrap'), 'Band above the Newspaper content frame');
check(substr_count($html, '<tr data-t=') === count($all) && !str_contains($html, ' hidden><td'), 'Overview rows, all shown');
check(substr_count($html, '<li class="hs-ctl-class">') === 12, 'Class overview: eleven classes and the neutral cards');
check(substr_count($html, 'aria-current="page"') === 2 && str_contains($html, '<a href="/arena/card-tier-list/" aria-current="page"'), 'Switcher marks the overview');
foreach (array_keys(HS_Arena_Card_Tiers_Data::CLASSES) as $key) {
    check(str_contains($html, 'href="/arena/card-tier-list/' . $key . '/"'), 'Switcher links ' . $key);
}
check(str_contains($html, 'статистика за 4 дня') && !str_contains($html, 'hs-ctl-legend') && !str_contains($html, 'Что значат цифры'), 'Period in the band without collapsed legend details');
check(!preg_match('/hearthpulse|hsreplay|firestone|heartharena|источник|по данным/iu', $html), 'No data source on the page');
check(substr_count($html, 'height="59" decoding="async" loading="eager" data-no-lazy="1"') === 8 && str_contains($html, 'height="59" decoding="async" loading="lazy"'), 'First rows load at once, the rest lazily');
check(preg_match_all('/<img (?![^>]*\bwidth=)/', $html) === 0, 'Every image has its size');
check(substr_count($html, 'aria-sort=') === 1 && str_contains($html, '<th scope="col" aria-sort="descending" title="Доля побед колод'), 'Default sort marked on its column');

$state = HS_Arena_Card_Tiers_Render::state(['rarity' => 'epic', 'cost' => '7', 'q' => 'Ё', 'cards' => 'neutral', 'sort' => 'pick', 'tier' => 'Q', 'type' => '<b>'], 'mage');
check($state === ['q' => 'Ё', 'tier' => '', 'rarity' => 'epic', 'cost' => '7', 'type' => '', 'cards' => 'neutral', 'sort' => 'pick', 'order' => 'desc'], 'Only known filter values survive: ' . json_encode($state, JSON_UNESCAPED_UNICODE));
check(HS_Arena_Card_Tiers_Render::state(['cards' => 'class'], 'all')['cards'] === '', 'Card scope only on class pages');
$html = HS_Arena_Card_Tiers_Render::page('mage', $stored, HS_Arena_Card_Tiers_Render::state(['rarity' => 'common', 'cards' => 'class'], 'mage'));
$shown = preg_match_all('/<tr data-t="[A-F]" data-r="common" data-c="[0-9]*" data-y="[a-z]*" data-k="c"[^>]*?(?<! hidden)>/', $html);
check(substr_count($html, '<tr data-t=') === count($mage) && $shown === substr_count($html, '<tr ') - substr_count($html, ' hidden><td') && str_contains($html, 'Показано: <b>' . $shown . '</b> из ' . count($mage)), 'Filtered rows are hidden on the server: ' . $shown);
$plain = HS_Arena_Card_Tiers_Render::page('mage', $stored, HS_Arena_Card_Tiers_Render::state([], 'mage'));
preg_match('#<tr [^>]*>(?:(?!</tr>).)*?/END_022/normal_512\.webp(?:(?!</tr>).)*</tr>#s', $plain, $dual);
check(isset($dual[0]) && str_contains($dual[0], 'data-k="c"') && substr_count($dual[0], 'class="hs-ctl-crest"') === 2 && str_contains($dual[0], ', Маг и Воин'), 'Dual-class row: class card with both crests and both class names');
check(!str_contains(HS_Arena_Card_Tiers_Render::page('neutral', $stored, HS_Arena_Card_Tiers_Render::state([], 'neutral')), '/END_022/'), 'Dual-class card not on the neutral page');
// Local pictures carry a content version: the edge proxies keep a bare static address for hours.
preg_match_all('#src="(https://fixture\.invalid/wp-content/mu-plugins/[^"]+)"#', $plain . HS_Arena_Card_Tiers_Render::page('all', $stored, HS_Arena_Card_Tiers_Render::state([], 'all')), $local);
$neutral_crest = HS_Arena_Card_Tiers_Render::crest('neutral', 20, false);
$class_crest   = HS_Arena_Card_Tiers_Render::crest('mage', 20, false);
check(count($local[1]) > 0 && array_reduce($local[1], static fn($ok, $url) => $ok && 1 === preg_match('/\?ver=[0-9a-f]{8,16}$/', $url), true), 'Every local picture of the page carries a version: ' . implode(' ', array_unique($local[1])));
check(1 === preg_match('#/hs-arena-card-tiers/neutral\.webp\?ver=' . hash_file('crc32b', dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-arena-card-tiers/neutral.webp') . '"#', $neutral_crest), 'The neutral crest is versioned by its content');
check(1 === preg_match('#/hs-arena-legendaries/classes/mage\.webp\?ver=[0-9a-f]{8}"#', $class_crest), 'Class crests are versioned');
$classonly = HS_Arena_Card_Tiers_Render::page('mage', $stored, HS_Arena_Card_Tiers_Render::state(['cards' => 'class'], 'mage'));
check(1 === preg_match('#<tr [^>]*data-k="c"(?! [^>]*hidden)[^>]*>(?:(?!</tr>).)*?/END_022/normal_512\.webp#s', $classonly), 'The class-card filter keeps dual-class cards');
check(str_contains($html, '<h1 class="hs-cat-head__title">Тир-лист карт Мага на Арене</h1>') && str_contains($html, '<span aria-current="page">Маг</span>'), 'Class heading and crumbs');
check(str_contains($html, 'name="cards" value="class" checked=\'checked\''), 'Scope control reflects the state');
$sortedPick = HS_Arena_Card_Tiers_Render::sorted($mage, 'pick', 'desc');
$picks = array_values(array_filter(array_column($sortedPick, 'pick'), static fn($v) => null !== $v));
$copy = $picks;
rsort($copy);
check($picks === $copy, 'Sort by pick rate');
$names = array_column(HS_Arena_Card_Tiers_Render::sorted($mage, 'name', 'asc'), 'name');
check(mb_strtolower($names[0]) <= mb_strtolower($names[1]), 'Sort by name');

$empty = HS_Arena_Card_Tiers_Render::page('rogue', ['cards' => [], 'fetched_at' => 0, 'days' => 0, 'checked' => 0, 'error' => ''], HS_Arena_Card_Tiers_Render::state([], 'rogue'));
check(str_contains($empty, 'Статистика карт загружается') && !str_contains($empty, '<table'), 'Empty snapshot: a short note, no empty table');

// ---------- SEO ----------
visit('death-knight');
check(HS_Arena_Card_Tiers_Seo::title('x') === 'Тир-лист карт Рыцаря смерти на Арене | Манакост', 'Class title');
foreach (array_merge(['all'], array_keys(HS_Arena_Card_Tiers_Data::CLASSES)) as $key) {
    $title = HS_Arena_Card_Tiers_Seo::page_title($key);
    $description = HS_Arena_Card_Tiers_Seo::page_description($key);
    check(mb_strlen($title) >= 30 && mb_strlen($title) <= 65, 'Title length ' . $key . ': ' . mb_strlen($title));
    check(mb_strlen($description) >= 70 && mb_strlen($description) <= 156, 'Description length ' . $key . ': ' . mb_strlen($description));
}
check(count(array_unique(array_map([HS_Arena_Card_Tiers_Seo::class, 'page_title'], array_merge(['all'], array_keys(HS_Arena_Card_Tiers_Data::CLASSES))))) === 13, 'Unique titles');
check(HS_Arena_Card_Tiers_Seo::canonical('x') === 'https://hs-manacost.ru/arena/card-tier-list/death-knight/', 'Canonical of the class page');
check(HS_Arena_Card_Tiers_Seo::robots(['index' => true, 'follow' => true]) === ['index' => true, 'follow' => true], 'Plain class page is indexable');
visit('death-knight', ['rarity' => 'epic']);
check(HS_Arena_Card_Tiers_Seo::robots(['index' => true, 'follow' => true]) === ['follow' => true, 'noindex' => true], 'Filtered state is noindex, follow');
check(HS_Arena_Card_Tiers_Seo::canonical('x') === 'https://hs-manacost.ru/arena/card-tier-list/death-knight/', 'Filtered state keeps the plain canonical');
visit('death-knight', ['utm_source' => 'tg']);
check(HS_Arena_Card_Tiers_Seo::robots(['index' => true]) === ['index' => true], 'Campaign tags do not change indexing');
visit('');
check(HS_Arena_Card_Tiers_Seo::title('Other') === 'Other' && HS_Arena_Card_Tiers_Seo::canonical('c') === 'c', 'Other pages untouched');
visit('all');
$social = HS_Arena_Card_Tiers_Seo::social([]);
check($social['og:url'] === 'https://hs-manacost.ru/arena/card-tier-list/' && 1 === preg_match('#/hs-arena-card-tiers/share\.jpg\?ver=[0-9a-f]{8}$#', $social['og:image']), 'Social tags of the page');
$head = HS_Arena_Card_Tiers_Seo::social_head('<meta property="og:title" content="Home"><meta property="og:url" content="https://hs-manacost.ru/">');
check(str_contains($head, 'content="https://hs-manacost.ru/arena/card-tier-list/"') && !str_contains($head, 'content="Home"'), 'IndexPilot head fields replaced');
$full = '<meta name="description" content="d"><meta name="robots" content="index, follow"><meta property="og:title" content="t"><meta property="og:description" content="d"><meta property="og:url" content="u"><meta property="og:type" content="website"><meta name="twitter:title" content="t"><meta name="twitter:description" content="d">';
check(HS_Arena_Card_Tiers_Seo::complete_head($full) === $full, 'A complete IndexPilot head is left as it is');
$aioseo = HS_Arena_Card_Tiers_Seo::complete_head('<link rel="canonical" href="https://hs-manacost.ru/arena/card-tier-list/" />');
check(substr_count($aioseo, 'name="description"') === 1 && str_contains($aioseo, 'property="og:url" content="https://hs-manacost.ru/arena/card-tier-list/"') && str_contains($aioseo, 'name="twitter:description"') && !str_contains($aioseo, 'name="robots"'), 'Missing description and social text are added, no robots on an indexable page');
visit('mage', ['tier' => 'S']);
$filtered = HS_Arena_Card_Tiers_Seo::complete_head('<meta name="robots" content="index, follow, max-image-preview:large" />' . "\n" . '<link rel="canonical" href="x">');
check(substr_count($filtered, 'name="robots"') === 1 && str_contains($filtered, '<meta name="robots" content="noindex, follow">'), 'A filtered state gets one noindex, follow rule');
visit('');
check(HS_Arena_Card_Tiers_Seo::complete_head('<title>x</title>') === '<title>x</title>', 'Other pages keep their head');
visit('all');
$crumbs = HS_Arena_Card_Tiers_Seo::breadcrumbs('mage', 'x');
check(array_column($crumbs['itemListElement'], 'name') === ['Главная', 'Арена', 'Тир-лист карт', 'Маг'], 'Breadcrumb schema');
$list = HS_Arena_Card_Tiers_Seo::item_list('x', 'all', $all);
check($list['numberOfItems'] === min(20, count($all)), 'ItemList of the first cards');
$xml = HS_Arena_Card_Tiers_Sitemap::sitemap_xml();
check(substr_count($xml, '<loc>') === 13 && str_contains($xml, '<loc>https://hs-manacost.ru/arena/card-tier-list/neutral/</loc>'), 'Sitemap lists every page with cards');
check(str_contains(HS_Arena_Card_Tiers_Sitemap::robots_txt("User-agent: *\n", true), 'Sitemap: https://hs-manacost.ru/sitemap-arena-card-tiers.xml') && !str_contains(HS_Arena_Card_Tiers_Sitemap::robots_txt('', false), 'Sitemap'), 'Robots.txt advertises the sitemap on a public host only');

if (getenv('HS_CTL_DUMP')) {
    foreach (['all', 'mage'] as $key) {
        visit($key);
        $preview = HS_Arena_Card_Tiers_Render::page($key, $stored, HS_Arena_Card_Tiers_Render::state([], $key));
        file_put_contents(getenv('HS_CTL_DUMP') . '/' . $key . '.html', str_replace('https://hs-manacost.ru/', 'https://fixture.invalid/', $preview));
    }
}
echo "PASS\n";
