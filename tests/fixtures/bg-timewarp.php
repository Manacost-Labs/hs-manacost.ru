<?php
// Battlegrounds timewarp tier list: payload validation, import job, routing, markup and SEO behind a fake provider.
declare(strict_types=1);

define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);

$options = [];
$autoload = [];
$transients = [];
$purged = [];
$scheduled = [];
$responses = [];
$requests = [];
$optionReads = 0;
$dequeuedStyles = [];
$dequeuedScripts = [];

class WP_Term {
    public function __construct(public string $slug, public string $name) {}
}
class WP_Error {
    public function __construct(public $code = '', public $message = '', public $data = []) {}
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
    public function set_404() { $this->is_404 = true; }
    public function is_404() { return $this->is_404; }
}
// The real client's request rules under another name: the fake provider refuses what the client would refuse.
eval('?>' . str_replace('final class Manacost_Koloda_API {', 'final class Manacost_Koloda_API_Rules {', (string) file_get_contents(__DIR__ . '/../../wordpress/mu-plugins/manacost-koloda-api.php')));
final class Manacost_Koloda_API {
    public static function get(string $path, array $query = [], int $keep = 86400) {
        $GLOBALS['requests'][] = [$path, $query, $keep];
        $rules = static fn(string $name, $value): bool => (new ReflectionMethod('Manacost_Koloda_API_Rules', $name))->invoke(null, $value);
        if (!$rules('valid_path', $path) || !$rules('valid_query', $query)) {
            return new WP_Error('koloda_invalid_request');
        }
        $key = ($query['mmr'] ?? '') . ':' . ($query['period'] ?? '');
        $response = $GLOBALS['responses'][$key] ?? $GLOBALS['responses']['*'] ?? new WP_Error('koloda_unavailable');
        // The provider echoes the slice it answers; a test turns that off to send another slice.
        if (is_array($response) && is_array($response['data']['meta'] ?? null) && ($GLOBALS['echo'] ?? true)) {
            $response['data']['meta']['mmr'] = $query['mmr'] ?? null;
            $response['data']['meta']['period'] = $query['period'] ?? null;
        }
        return $response;
    }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_option($key, $default = false) { $GLOBALS['optionReads']++; return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; $GLOBALS['autoload'][$key] = $autoload; return true; }
function get_category_by_slug($slug) { return 'polya-srazhenij' === $slug ? new WP_Term('polya-srazhenij', 'Поля сражений') : false; }
function get_category_link($term) { return 'https://hs-manacost.ru/category/' . $term->slug . '/'; }
function wp_dequeue_style($handle) { $GLOBALS['dequeuedStyles'][] = $handle; }
function wp_dequeue_script($handle) { $GLOBALS['dequeuedScripts'][] = $handle; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function add_filter($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook][] = $callback; $GLOBALS['priorities'][$hook][] = $args[0] ?? 10; return true; }
function apply_filters($hook, $value, ...$args) { return $value; }
function absint($value) { return abs((int) $value); }
function add_action(...$args) { return true; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($url) { return str_starts_with((string) $url, 'https://') ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8') : ''; }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function home_url($path = '') { return ($GLOBALS['test_home'] ?? 'https://hs-manacost.ru') . $path; }
function plugin_dir_url($file) { return 'https://fixture.invalid/wp-content/mu-plugins/hs-bg-timewarp/'; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args, '', '&', PHP_QUERY_RFC3986); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_strip_all_tags($text) { return trim(strip_tags((string) $text)); }
function wp_unslash($value) { return $value; }
function status_header($code) { $GLOBALS['status'] = $code; }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_event($time, $recurrence, $hook) { $GLOBALS['scheduled'][$hook] = $time; $GLOBALS['recurrence'] = $recurrence; return true; }
function wp_clear_scheduled_hook($hook) { unset($GLOBALS['scheduled'][$hook]); return 1; }
function rocket_clean_files($urls) { $GLOBALS['purged'][] = $urls; }
final class Redirected extends RuntimeException {}
function wp_safe_redirect($location, $status = 302) { throw new Redirected($status . ' ' . $location); }

final class Manacost_Domain_Mirror {
    public static function is_mirror(): bool { return (bool) ($GLOBALS['mirror'] ?? false); }
}

function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-category-archive/view.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-timewarp/data.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-timewarp/card.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-timewarp/sync.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-timewarp/render.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-timewarp/tools.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-timewarp/page.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-timewarp/seo.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-timewarp/tooltip.php';

$payload = json_decode((string) file_get_contents(__DIR__ . '/bg-timewarp/timewarped.json'), true, 64, JSON_THROW_ON_ERROR);
$envelope = static fn(array $body, bool $stale = false): array => ['data' => $body, 'fetched_at' => time(), 'stale' => $stale, 'error' => $stale ? 'koloda_unavailable' : null];

function request(string $uri): void {
    global $wp_query;
    $_SERVER['REQUEST_URI'] = $uri;
    $query = parse_url($uri, PHP_URL_QUERY);
    $_SERVER['QUERY_STRING'] = is_string($query) ? $query : '';
    parse_str($_SERVER['QUERY_STRING'], $_GET);
    $wp_query = new WP_Query();
    $wp_query->vars = (array) HS_BG_Timewarp_Page::request(['pagename' => 'battleground']);
    HS_BG_Timewarp_Page::forget();
}

// --- Provider payload ---------------------------------------------------------
$parsed = HS_BG_Timewarp_Data::parse($payload);
check(null !== $parsed && 203 === count($parsed['rows']) && 203 === count($parsed['cards']), 'A complete slice keeps every card');
check('premium' === $parsed['level'] && strtotime('2026-12-05T17:30:00+00:00') === $parsed['fetched'], 'Level and upstream time are kept');
$first = $parsed['cards'][$parsed['rows'][0]['dbf']];
check('Хрономальный к\'тир' === $first['name'] && 'major' === $first['warp'] && 2 === $first['cost'], 'Card identity is Russian with warp and cost');
check('S' === $parsed['rows'][0]['tier'] && 2.7939 === $parsed['rows'][0]['avg'] && 8 === count($parsed['rows'][0]['dist']), 'Statistics are kept');
$mechs = array_filter($parsed['cards'], static fn(array $card): bool => in_array('MECHANICAL', $card['tribes'], true));
check(count($mechs) > 0, 'Mech minions keep their type');

$broken = $payload;
$broken['data'][0]['card_id'] = '<script>alert(1)</script>';
$broken['data'][1]['pick_rate'] = 140;
$broken['data'][2]['avg_placement'] = 9.5;
$broken['data'][3]['name_ru'] = '<b>Хрономальный</b>   тест';
$broken['data'][4]['minion_types'] = ['MECH', 'EVIL', 'MECHANICAL'];
$broken['data'][5]['tier'] = 'z';
$checked = HS_BG_Timewarp_Data::parse($broken);
check(201 === count($checked['rows']), 'Rows with an unsafe id or an impossible rate are dropped');
check(null === $checked['rows'][0]['avg'], 'An impossible average place is dropped, the row stays');
check('Хрономальный тест' === $checked['cards'][$payload['data'][3]['dbf_id']]['name'], 'Names are plain single-line text');
check(['MECHANICAL'] === $checked['cards'][$payload['data'][4]['dbf_id']]['tribes'], 'Unknown types are dropped and MECH is normalized');
check('' === $checked['rows'][3]['tier'], 'Unknown tiers are dropped');

// A smaller provider answer: the rows given and a matching total.
$sized = static function (array $rows) use ($payload): array {
    $body = $payload;
    $body['data'] = array_values($rows);
    $body['meta']['count'] = count($body['data']);
    return $body;
};
$minor = $sized(array_filter($payload['data'], static fn(array $row): bool => 'minor' === $row['timewarp']));
check(null === HS_BG_Timewarp_Data::parse($minor), 'A slice without major timewarps is partial');
$short = $sized(array_slice($payload['data'], 0, 40));
check(null === HS_BG_Timewarp_Data::parse($short), 'A short slice is partial');
check(null === HS_BG_Timewarp_Data::parse(['data' => 'x']) && null === HS_BG_Timewarp_Data::parse(null), 'Malformed payloads are rejected');
$asked = ['mmr' => 'TOP_50_PERCENT', 'period' => 'LAST_7_DAYS'];
check(null !== HS_BG_Timewarp_Data::parse($payload, $asked), 'The requested slice is accepted');
check(null === HS_BG_Timewarp_Data::parse($payload, ['mmr' => 'TOP_5_PERCENT'] + $asked), 'An answer for another slice is rejected');
$cut = $payload;
$cut['meta']['count'] = 250;
check(null === HS_BG_Timewarp_Data::parse($cut, $asked), 'A list cut by the page limit is rejected');
$untimed = $payload;
unset($untimed['meta']['fetched_at']);
$uncounted = $payload;
unset($uncounted['meta']['count']);
check(null === HS_BG_Timewarp_Data::parse($untimed, $asked) && null === HS_BG_Timewarp_Data::parse($uncounted, $asked), 'A slice without its upstream time or total is rejected');

// --- Card text and mechanics ------------------------------------------------------
check(['DEATHRATTLE', 'TAUNT'] === HS_BG_Timewarp_Card::mechanics(['TAUNT', 'TRIGGER_VISUAL', 'DEATHRATTLE', 'EVIL', ['x']]), 'Known mechanics in a stable order');
check([] === HS_BG_Timewarp_Card::mechanics(null) && '' === HS_BG_Timewarp_Card::text(null), 'Missing mechanics and text');
check('Каждые 3 раза вы получаете 1 кровавый самоцвет и 5 раз.' === HS_BG_Timewarp_Card::text("[x]Каждые 3 |4(раз,раза,раз)\nвы получаете \$1 |4(кровавый самоцвет,кровавых самоцвета,кровавых самоцветов) и #5 |4(раз,раза,раз)."), 'Plural forms and number markers are resolved');
check('Активация (2): удваивает.' === HS_BG_Timewarp_Card::text('<b>Активация (2):</b> <i>удваивает</i>.'), 'Markup is dropped');
check('Обновляете таверну 5 раз. (Еще 5!)' === HS_BG_Timewarp_Card::text('&lt;b&gt;Обновляете&lt;/b&gt; таверну 5 |4(раз,раза,раз). &lt;i&gt;(Еще 5!)&lt;/i&gt;'), 'Entity-encoded markup is dropped too');
check(320 === mb_strlen(HS_BG_Timewarp_Card::text(str_repeat('слово ', 100))), 'Long text is cut');

// --- Tiers -------------------------------------------------------------------
$free = array_map(static fn(array $row): array => ['tier' => '', 'avg' => null] + $row, array_slice($parsed['rows'], 0, 12));
$tiers = HS_BG_Timewarp_Data::by_tier($free);
check(['S', 'A', 'B', 'C', 'D', 'F'] === array_keys($tiers) && 2 === count($tiers['S']), 'Without provider tiers cards are ranked into six steps');
$sorted = HS_BG_Timewarp_Data::sort([['avg' => 4.2, 'pick' => 10.0], ['avg' => 3.1, 'pick' => 5.0], ['avg' => null, 'pick' => 50.0], ['avg' => 3.1, 'pick' => 9.0]]);
check([3.1, 3.1, 4.2, null] === array_column($sorted, 'avg') && 9.0 === $sorted[0]['pick'], 'Best average place first, then pick rate');

// --- Import job --------------------------------------------------------------
$responses = ['*' => $envelope($payload)];
$stats = HS_BG_Timewarp_Sync::run();
check(8 === $stats['updated'] && 0 === $stats['failed'], 'Every slice is imported');
check(8 === count($requests) && '/v1/battlegrounds/timewarped' === $requests[0][0] && 300 === $requests[0][2], 'One short-lived request per slice');
check(['mmr' => 'ALL', 'period' => 'LAST_7_DAYS'] === $requests[0][1], 'Provider values are sent; the default page holds the pool');
check(false === $autoload[HS_BG_Timewarp_Data::OPTION], 'The snapshot is not autoloaded');
check(1 === count($purged) && in_array('https://hs-manacost.com/battleground/timewarp/', $purged[0], true), 'The page and its mirror are purged');
$test_home = 'https://hs-manacost.com';
HS_BG_Timewarp_Page::purge();
check(2 === count($purged[1]) && in_array('https://hs-manacost.ru/battleground/timewarp/', $purged[1], true), 'Cron on the mirror also purges the primary page');
$test_home = 'https://test.hs-manacost.ru';
HS_BG_Timewarp_Page::purge();
check([$test_home . '/battleground/timewarp/'] === $purged[2], 'Staging purges only its own page');
unset($test_home);
check(!isset($transients['hs_bg_timewarp_sync_lock']), 'The lock is released');
$snapshot = HS_BG_Timewarp_Data::snapshot();
check(203 === count($snapshot['cards']) && 8 === count($snapshot['slices']), 'Cards are stored once for all slices');
// Article tooltips ([hs_bg]) read the chronum prices from a small option written with the snapshot.
$costs = $options[HS_BG_Timewarp_Tooltip::OPTION] ?? null;
check(is_array($costs) && count($costs) === count(array_filter($snapshot['cards'], static fn($card) => is_int($card['cost']))) && false === $autoload[HS_BG_Timewarp_Tooltip::OPTION], 'Chronum prices are stored next to the snapshot, not autoloaded');
$priced = (string) array_key_first($costs);
$mark = HS_BG_Timewarp_Tooltip::marker(null, $priced, [], '');
check(is_array($mark) && 'chronum' === $mark['kind'] && str_ends_with($mark['src'], '/assets/chronum-' . $costs[$priced] . '.webp') && str_contains($mark['alt'], 'хронум'), 'A timewarp card shows its chronum price before the name');
check(null === HS_BG_Timewarp_Tooltip::marker(null, $priced, [], 'dark_gift') && null === HS_BG_Timewarp_Tooltip::marker(null, 'BG19_010', [], ''), 'Other kinds and other cards keep their own marker');
check($costs[$priced] === HS_BG_Timewarp_Tooltip::cost($priced . '_G'), 'A golden copy costs the same chronum');
// A dbf-only id ("135876") becomes an integer array key in PHP; it keeps its price.
update_option(HS_BG_Timewarp_Tooltip::OPTION, ['135876' => 2, 'BG37_Giant_524' => 1], false);
$reflection = new ReflectionProperty(HS_BG_Timewarp_Tooltip::class, 'costs');
$reflection->setAccessible(true);
$reflection->setValue(null, null);
check(2 === HS_BG_Timewarp_Tooltip::cost('135876') && 'chronum' === (HS_BG_Timewarp_Tooltip::marker(null, '135876', [], '')['kind'] ?? ''), 'A numeric card id keeps its chronum price');
$reflection->setValue(null, null);
HS_BG_Timewarp_Tooltip::store(HS_BG_Timewarp_Data::snapshot());

$requests = [];
$purged = [];
$stats = HS_BG_Timewarp_Sync::run();
check(0 === $stats['updated'] && 8 === $stats['unchanged'] && [] === $purged, 'An unchanged provider answer writes and purges nothing');

// A price correction can arrive independently of the statistics. Reproduce patch 37.2.2.
$patch = $payload;
$goldrinn = array_search('BG34_Giant_362', array_column($patch['data'], 'card_id'), true);
$geomancer = array_search('BG34_Giant_305', array_column($patch['data'], 'card_id'), true);
check(false !== $goldrinn && false !== $geomancer, 'Patch examples are present in the original sample');
$patch['data'][$goldrinn]['chronum_cost'] = 2;
$patch['data'][$geomancer]['chronum_cost'] = 1;
$responses = ['ALL:CURRENT_BATTLEGROUNDS_PATCH' => $envelope($patch), '*' => $envelope($payload)];
$stats = HS_BG_Timewarp_Sync::run();
check(2 === HS_BG_Timewarp_Tooltip::cost('BG34_Giant_362_G') && 1 === HS_BG_Timewarp_Tooltip::cost('BG34_Giant_305'), 'Patch price corrections reach both tooltips without new stats');
check(1 === $stats['updated'] && 7 === $stats['unchanged'] && 1 === count($purged), 'Price-only import invalidates the page once');
check($snapshot['slices'] === HS_BG_Timewarp_Data::snapshot()['slices'], 'Changing prices preserves every sample and timestamp');
foreach (['/battleground/timewarp/', '/battleground/timewarp/?mmr=top5&period=patch'] as $path) {
    request($path);
    HS_BG_Timewarp_Page::prepare();
    $body = HS_BG_Timewarp_Page::body();
    check(1 === preg_match('~data-card="BG34_Giant_362".*?</li>~s', $body, $tile), 'Goldrinn is visible');
    check(str_contains($tile[0], 'data-cost="2"') && str_contains($tile[0], "2\u{00a0}хронума") && str_contains($tile[0], 'hs-bgt-cost-2"'), 'Tile, price filter and metadata use the same new cost');
    check(1 === preg_match('/data-card="BG34_Giant_305"[^>]+data-cost="1"/', $body), 'Price decreases reach every selection too');
}
$purged = [];
check(8 === HS_BG_Timewarp_Sync::run()['unchanged'] && [] === $purged, 'Replaying conflicting slices does not churn the page cache');

$responses['ALL:CURRENT_BATTLEGROUNDS_PATCH'] = new WP_Error('koloda_http_503');
$stats = HS_BG_Timewarp_Sync::run();
check(1 === $stats['failed'] && 7 === $stats['unchanged'] && [] === $purged && 2 === HS_BG_Timewarp_Tooltip::cost('BG34_Giant_362'), 'A failed patch request cannot demote its saved price behind a conflicting sample at the same time');
$responses['ALL:CURRENT_BATTLEGROUNDS_PATCH'] = $envelope($patch);
check(8 === HS_BG_Timewarp_Sync::run()['unchanged'] && [] === $purged, 'Recovery at the same time does not trigger another purge');

$patch['meta']['fetched_at'] = '2026-12-10T18:00:00+00:00';
$lagging = $payload;
$lagging['meta']['fetched_at'] = '2026-12-10T17:00:00+00:00';
$responses = ['ALL:LAST_7_DAYS' => $envelope($patch), '*' => $envelope($lagging)];
HS_BG_Timewarp_Sync::run();
check(2 === HS_BG_Timewarp_Tooltip::cost('BG34_Giant_362'), 'A later request for an older sample cannot undo the newest price');
$lagging['meta']['fetched_at'] = '2026-12-10T17:30:00+00:00';
$responses = ['TOP_5_PERCENT:CURRENT_BATTLEGROUNDS_PATCH' => $envelope($lagging)];
HS_BG_Timewarp_Sync::run();
check(2 === HS_BG_Timewarp_Tooltip::cost('BG34_Giant_362'), 'A partial refresh respects newer prices in stored slices');
$lagging['meta']['stale'] = true;
$lagging['meta']['fetched_at'] = '2026-12-11T12:00:00+00:00';
$responses = ['*' => $envelope($lagging)];
$purged = [];
check(8 === HS_BG_Timewarp_Sync::run()['failed'] && [] === $purged && 2 === HS_BG_Timewarp_Tooltip::cost('BG34_Giant_362'), 'Stale provider metadata cannot override a current price even with a later timestamp');
$patch['data'][$goldrinn]['chronum_cost'] = -1;
$patch['meta']['fetched_at'] = '2026-12-11T18:00:00+00:00';
$responses = ['*' => $envelope($patch)];
HS_BG_Timewarp_Sync::run();
check(2 === HS_BG_Timewarp_Tooltip::cost('BG34_Giant_362'), 'An invalid price cannot erase a known cost');

// A new card can be missing its price in just one response.
unset($options[HS_BG_Timewarp_Data::OPTION]);
HS_BG_Timewarp_Data::forget();
$pricedPatch = $patch;
$pricedPatch['data'][$goldrinn]['chronum_cost'] = 2;
$pricedPatch['meta']['fetched_at'] = '2026-12-11T17:59:58+00:00';
$responses = ['ALL:CURRENT_BATTLEGROUNDS_PATCH' => $envelope($patch), 'TOP_50_PERCENT:CURRENT_BATTLEGROUNDS_PATCH' => $envelope($pricedPatch), '*' => $envelope($payload)];
HS_BG_Timewarp_Sync::run();
check(2 === HS_BG_Timewarp_Tooltip::cost('BG34_Giant_362'), 'A first import takes the newest valid cost if the leading response lacks a price');
$purged = [];
check(8 === HS_BG_Timewarp_Sync::run()['unchanged'] && [] === $purged, 'Filling a missing price is idempotent');

$responses = ['*' => $envelope($patch)];
unset($options[HS_BG_Timewarp_Data::OPTION]);
HS_BG_Timewarp_Data::forget();
HS_BG_Timewarp_Sync::run();
check(null === HS_BG_Timewarp_Tooltip::cost('BG34_Giant_362'), 'No price is invented without any valid source');
$pricedPatch['meta']['fetched_at'] = $patch['meta']['fetched_at'];
$responses = ['TOP_50_PERCENT:CURRENT_BATTLEGROUNDS_PATCH' => $envelope($pricedPatch)];
$stats = HS_BG_Timewarp_Sync::run();
check(7 === $stats['failed'] && 1 === $stats['updated'] && 0 === $stats['unchanged'] && 2 === HS_BG_Timewarp_Tooltip::cost('BG34_Giant_362'), 'The first known price is usable even if the preferred sample failed');

$future = $payload;
$future['meta']['fetched_at'] = gmdate('c', time() + 2 * DAY_IN_SECONDS);
check(null === HS_BG_Timewarp_Data::parse($future), 'A future sample cannot lock the shared price dictionary');
$corrupt = $snapshot;
$corrupt['slices']['all:patch']['fetched'] = time() + 2 * DAY_IN_SECONDS;
HS_BG_Timewarp_Data::save($corrupt);
HS_BG_Timewarp_Sync::run();
check(2 === HS_BG_Timewarp_Tooltip::cost('BG34_Giant_362'), 'A legacy future sample cannot freeze prices during a partial refresh');
$responses = ['*' => $envelope($pricedPatch)];
HS_BG_Timewarp_Sync::run();
check(strtotime($pricedPatch['meta']['fetched_at']) === HS_BG_Timewarp_Data::snapshot()['slices']['all:patch']['fetched'], 'A valid import repairs the stored time');
HS_BG_Timewarp_Data::save($snapshot);

$before = $snapshot['slices']['top50:week'];
$requests = [];
$purged = [];
$responses = ['TOP_50_PERCENT:LAST_7_DAYS' => new WP_Error('koloda_http_503'), 'ALL:LAST_7_DAYS' => $envelope($payload, true), '*' => $envelope($minor)];
$stats = HS_BG_Timewarp_Sync::run();
check(0 === $stats['updated'] && 8 === $stats['failed'] && [] === $purged, 'Failed, stale and partial slices change nothing');
check($before === HS_BG_Timewarp_Data::snapshot()['slices']['top50:week'], 'The previous slice keeps serving');

$older = $sized(array_slice($payload['data'], 0, 150));
$older['meta']['fetched_at'] = '2026-12-04T17:30:00+00:00';
$older['meta']['stale'] = true;
$responses = ['*' => $envelope($older)];
$stats = HS_BG_Timewarp_Sync::run();
check(0 === $stats['updated'] && 8 === $stats['unchanged'] && [] === $purged, 'An older provider copy does not replace newer statistics');
check($before === HS_BG_Timewarp_Data::snapshot()['slices']['top50:week'], 'The newer slice keeps serving');
$echo = false;
$changed = $sized(array_slice($payload['data'], 0, 150));
$responses = ['*' => $envelope($changed)];
$stats = HS_BG_Timewarp_Sync::run();
// Every answer is labelled top-50%/7 days: only that slice takes it.
check(1 === $stats['updated'] && 7 === $stats['failed'], 'An answer for another slice is not stored under this one');
check(203 === count(HS_BG_Timewarp_Data::snapshot()['slices']['top5:week']['rows']) && 150 === count(HS_BG_Timewarp_Data::snapshot()['slices']['top50:week']['rows']), 'Other slices keep their own statistics');
$echo = true;

$responses = ['*' => $envelope($changed)];
HS_BG_Timewarp_Sync::run();
check(150 === count(HS_BG_Timewarp_Data::snapshot()['cards']), 'Cards no slice refers to are pruned');

$transients['hs_bg_timewarp_sync_lock'] = time();
check('locked' === HS_BG_Timewarp_Sync::run()['skipped'], 'A running import is not doubled');
unset($transients['hs_bg_timewarp_sync_lock']);
$options[HS_BG_Timewarp_Page::DISABLE_OPTION] = true;
check('disabled' === HS_BG_Timewarp_Sync::run()['skipped'], 'The switch stops the import');
$scheduled[HS_BG_Timewarp_Sync::HOOK] = time();
HS_BG_Timewarp_Sync::schedule();
check(!isset($scheduled[HS_BG_Timewarp_Sync::HOOK]), 'The switch clears the job');
unset($options[HS_BG_Timewarp_Page::DISABLE_OPTION]);
HS_BG_Timewarp_Sync::schedule();
check(isset($scheduled[HS_BG_Timewarp_Sync::HOOK]) && 'hourly' === $recurrence, 'The job runs hourly');

// --- Routing ------------------------------------------------------------------
request('/battleground/timewarp/');
check(HS_BG_Timewarp_Page::current() && HS_BG_Timewarp_Page::is_default(), 'The path is the page');
request('/battleground/games/');
check(!HS_BG_Timewarp_Page::current(), 'Other paths are untouched');
request('/battleground/timewarp/extra/');
check(!HS_BG_Timewarp_Page::current(), 'Deeper paths are not the page');
request('/battleground/timewarp?mmr=top20&utm_source=tg');
try {
    HS_BG_Timewarp_Page::prepare();
    check(false, 'The path without a slash redirects');
} catch (Redirected $redirect) {
    check('301 /battleground/timewarp/?mmr=top20&utm_source=tg' === $redirect->getMessage(), 'The redirect keeps the slice and campaign tags');
}
check(['mmr' => 'top50', 'period' => 'week'] === HS_BG_Timewarp_Page::selection(['mmr' => '<x>', 'period' => ['patch']]), 'Unknown slices fall back to the default');
check('https://hs-manacost.ru/battleground/timewarp/' === HS_BG_Timewarp_Page::url(), 'The default slice has no query string');
check('https://hs-manacost.ru/battleground/timewarp/?mmr=all&period=patch' === HS_BG_Timewarp_Page::url('all', 'patch'), 'Other slices have their arguments');
$options[HS_BG_Timewarp_Page::DISABLE_OPTION] = true;
request('/battleground/timewarp/');
check(!HS_BG_Timewarp_Page::current(), 'The switch removes the page');
unset($options[HS_BG_Timewarp_Page::DISABLE_OPTION]);

// --- Markup ------------------------------------------------------------------
$evil = $payload;
$evil['data'][0]['name_ru'] = 'Злой "карта" & \'знак\' <img src=x onerror=alert(1)>';
$responses = ['*' => $envelope($evil)];
HS_BG_Timewarp_Sync::run();
$options[HS_BG_Timewarp_Data::OPTION]['slices']['top50:week']['fetched'] = time();
request('/battleground/timewarp/');
HS_BG_Timewarp_Page::prepare();
$html = HS_BG_Timewarp_Page::body();
check(200 === $status, 'The page answers 200');
check(str_contains($html, '<h1 class="hs-cat-head__title">Хрономальные карты</h1>') && 1 === substr_count($html, '<h1'), 'One page heading');
check(str_starts_with($html, '<div class="hs-cat td-container-wrap"><section class="hs-cat-head hs-cat-head--wide">') && strpos($html, '</section>') < strpos($html, '<main '), 'Wide category header precedes the tier list');
check(str_contains($html, '<span class="hs-bgt-card__name">Злой &quot;карта&quot; &amp; &#039;знак&#039;</span>'), 'Names are escaped in text');
check(str_contains($html, 'data-caption="Злой &quot;карта&quot; &amp; &#039;знак&#039; · тир S'), 'Names are escaped in captions');
check(!str_contains($html, 'onerror'), 'Markup in names is dropped');
check(203 === preg_match_all('/<li class="hs-bgt-card( is-low)?"/', $html), 'Every card has a tile');
check(11 === substr_count($html, '<li class="hs-bgt-card is-low"'), 'Cards with fewer than 1000 games are marked');
check(2 === substr_count($html, 'data-hs-bgt-table data-caption=') && !str_contains($html, '<table'), 'Tables are built by the script on demand');
check(2 === substr_count($html, 'class="hs-bgt-tiers gallery" data-hs-bgt-tiers'), 'Each timewarp is one lightbox gallery');
check(str_contains($html, 'data-card="BG37_Giant_526" data-en="Timewarped K&#039;Thir" data-type="minion" data-cost="2" data-tribes="ABERRATION" data-mech="BACON_ACTIVATE_TOOLTIP"'), 'Tiles carry their filters');
check(str_contains($html, 'data-tier="S" data-rank="1" data-avg="2.7939" data-top1="33.41" data-pick="56.98" data-pop="0.61" data-games="9427" data-dist="33.41,22.46,14.32,11.05,7.19,5.1,4.38,2.08"'), 'Tiles carry their statistics and rank');
check(str_contains($html, "data-meta=\"Существо · Аберрация · 2\u{00A0}хронума\"") && str_contains($html, 'data-text="Активация (0): вы сбрасываете все карты в руке.'), 'Tiles carry their description and plain text');
check(strlen($html) < 340000, 'The page stays light: ' . strlen($html));
preg_match_all('/data-hs-bgt-tier="([A-Z])"/', $html, $order);
check(['S', 'A', 'B', 'C', 'D', 'F'] === array_values(array_unique($order[1])) && 'S' === $order[1][0], 'Tiers run from S to F');
check(str_contains($html, '<div class="hs-bgt-tier__label"><img class="hs-bgt-tier__letter" src="https://fixture.invalid/wp-content/mu-plugins/hs-bg-timewarp/assets/tier-s.webp" alt="" width="80" height="80" decoding="async" data-no-lazy="1"></div>') && str_contains($html, 'assets/tier-f.webp') && !str_contains($html, 'hs-bgt-tier__range'), 'Tier column shows only the tier letter image');
check(substr_count($html, 'loading="eager"') === 17 && substr_count($html, 'width="256" height="256" loading="eager"') === 16, 'Only the banner and the first rows load eagerly');
// WP Rocket's own lazy-load pass, in the mode the page asks for: the banner and the first rows
// load at once, the other card art keeps the browser's lazy loading, nothing waits for a script.
require_once __DIR__ . '/../../wordpress/plugins/wp-rocket/inc/Dependencies/RocketLazyload/Image.php';
HS_BG_Timewarp_Page::register();
// AIOSEO rebuilds robots.txt at 10000 and keeps only its own Sitemap lines: ours must come after it.
check(min($GLOBALS['priorities']['robots_txt'] ?? array(0)) > 10000, 'The robots.txt sitemap line is added after AIOSEO rebuilds the file');
// Newspaper's tagdiv_pre_handle_404 (10) answers false for any URL that url_to_postid() resolves (an attachment
// slugged like the page is enough): ours must have the last word.
check(min($GLOBALS['priorities']['pre_handle_404'] ?? array(0)) > 10, 'The page answers pre_handle_404 after the theme');
check(in_array([HS_BG_Timewarp_Page::class, 'native_lazyload'], $hooks['rocket_use_native_lazyload_images'] ?? [], true), 'The page registers its WP Rocket lazy-load mode');
check(true === HS_BG_Timewarp_Page::native_lazyload(false), 'The page asks WP Rocket for native lazy loading');
$rocket = (new WP_Rocket\Dependencies\RocketLazyload\Image())->lazyloadImages($html, $html, HS_BG_Timewarp_Page::native_lazyload(false));
preg_match_all('/<img [^>]*hs-cat-head__art[^>]*>|<span class="hs-bgt-card__art"><img [^>]*>/', $rocket, $optimized);
$lazy = array_filter($optimized[0], static fn(string $image): bool => str_contains($image, 'loading="lazy"'));
$eager = array_filter($optimized[0], static fn(string $image): bool => str_contains($image, 'loading="eager"'));
check(204 === count($optimized[0]) && 187 === count($lazy) && 17 === count($eager), 'After WP Rocket: 17 images load at once, 187 lazily: ' . count($eager) . '/' . count($lazy));
check(!str_contains($rocket, 'data-lazy-src') && !str_contains($rocket, 'rocket-lazyload'), 'No image waits for the lazy-load script');
preg_match_all('/<img [^>]*>/', $html, $images);
check([] === array_filter($images[0], static fn(string $image): bool => !str_contains($image, ' data-no-lazy="1"') && !str_contains($image, 'loading="lazy"')), 'Every image is either immediate or natively lazy');
check(str_contains($html, 'data-hs-bgt-tools>') && !str_contains($html, 'data-hs-bgt-tools hidden'), 'Filters keep their place before the script');
check(str_contains($html, 'data-hs-bgt-warp="minor" aria-pressed="true"'), 'Minor timewarps are chosen first');
check(str_contains($html, 'data-hs-bgt-tribe="MECHANICAL" aria-pressed="false" title="Механизмы"><img src="https://fixture.invalid/wp-content/mu-plugins/hs-bg-timewarp/assets/tribe-mech.webp" alt=""'), 'Minion types are in-game icons with names');
check(str_contains($html, 'data-hs-bgt-cost="3" aria-pressed="false" title="3' . "\u{00A0}" . 'хронума"><img src="https://fixture.invalid/wp-content/mu-plugins/hs-bg-timewarp/assets/chronum-3.webp"'), 'Prices are in-game chronum icons');
check(str_contains($html, '<select data-hs-bgt-type><option value="">Все карты</option><option value="minion">Существа (') && str_contains($html, '<option value="spell">Заклинания ('), 'Card type list');
check(str_contains($html, '<select data-hs-bgt-mech><option value="">Все механики</option>') && str_contains($html, '<option value="DEATHRATTLE">Предсмертный хрип ('), 'Mechanic list from the cards');
check(!str_contains(mb_strtolower($html), 'hsreplay') && !str_contains($html, 'hs-bgt-about') && !str_contains($html, 'Как читать'), 'No provider name and no reading guide');
check(str_contains($html, '<span class="is-active" aria-current="true">Топ-50%</span>'), 'The chosen slice is marked');
check(str_contains($html, 'href="https://hs-manacost.ru/battleground/timewarp/?mmr=top20" rel="nofollow"') && str_contains($html, '>Топ-5%</a>'), 'Other slices are linked');
check(str_contains($html, 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/512x/BG37_Giant_526.png" data-hs-lightbox'), 'Tiles open the full card');
check(str_contains($html, '<img src="https://art.hearthstonejson.com/v1/256x/BG37_Giant_526.webp" alt="" width="256" height="256"') && !str_contains($html, '/256x/BG37_Giant_526.png'), 'Tiles show light WebP art, not the rendered card');
check(str_contains($html, '<img class="hs-cat-head__art" src="https://fixture.invalid/wp-content/mu-plugins/hs-bg-timewarp/assets/banner-820.webp"') && str_contains($html, 'banner-1640.webp 1640w') && str_contains($html, 'sizes="(max-width: 767px) 100vw, 78vw"'), 'Banner shows the Battlegrounds art with category image sizes');
check(str_contains($html, '<nav class="hs-cat-head__crumbs" aria-label="Вы здесь">') && str_contains($html, 'https://hs-manacost.ru/category/polya-srazhenij/') && str_contains($html, '<span aria-current="page">Хрономальные карты</span>'), 'Visible breadcrumbs match the schema trail');
check(str_contains($html, '<nav class="hs-bgt-related"') && str_contains($html, 'https://hs-manacost.ru/battleground/games/') && str_contains($html, 'https://hs-manacost.ru/battleground/video/'), 'Related Battlegrounds sections are linked');
check(1 === preg_match('/<img class="hs-cat-head__art"[^>]* loading="eager" fetchpriority="high"[^>]* data-no-lazy="1">/', $html), 'Banner art is the first image to load');
check(str_contains($html, '<ul class="hs-cat-head__stats"><li>Топ-50%, 7 дней</li><li>203 карты</li><li>' . "1,5\u{00A0}млн" . ' выборов</li><li>обновлено '), 'Banner states the sample and its size in one line');
check(str_contains($html, '<span class="hs-bgt-card__cost hs-bgt-cost-2" aria-hidden="true"></span>'), 'Chronum price is the in-game gem');
check(!str_contains($html, 'hs-bgt-notice'), 'Fresh premium data needs no note');

$options[HS_BG_Timewarp_Data::OPTION]['slices']['top50:week']['level'] = 'free';
$options[HS_BG_Timewarp_Data::OPTION]['slices']['top50:week']['fetched'] = time() - 3 * DAY_IN_SECONDS;
HS_BG_Timewarp_Page::forget();
HS_BG_Timewarp_Page::prepare();
$html = HS_BG_Timewarp_Page::body();
check(str_contains($html, 'Статистика давно не обновлялась') && str_contains($html, 'тиры рассчитаны по частоте выбора'), 'Outdated and free data are explained');

unset($options[HS_BG_Timewarp_Data::OPTION]['slices']['all:patch']);
request('/battleground/timewarp/?mmr=all&period=patch');
HS_BG_Timewarp_Page::prepare();
$html = HS_BG_Timewarp_Page::body();
check(str_contains($html, 'Для этой выборки статистики пока нет') && 0 === substr_count($html, 'class="hs-bgt-card"'), 'A missing slice says so');
unset($options[HS_BG_Timewarp_Data::OPTION]);
request('/battleground/timewarp/');
HS_BG_Timewarp_Page::prepare();
check(str_contains(HS_BG_Timewarp_Page::body(), 'загружается') && str_contains(HS_BG_Timewarp_Page::body(), 'hs-cat-head__title'), 'The first visit before an import says data is loading');
check(['noindex' => true, 'follow' => true] === HS_BG_Timewarp_Seo::robots(['index' => true]), 'A page without statistics is not indexed');
$responses = ['*' => $envelope($payload)];
HS_BG_Timewarp_Sync::run();

// --- Performance: font preload, unused asset dequeue, snapshot memoization ----
ob_start();
HS_BG_Timewarp_Page::preload();
$preload = (string) ob_get_clean();
check(str_contains($preload, 'rel="preload" as="font" type="font/woff2"') && str_contains($preload, 'assets/belwe-subset.woff2') && str_contains($preload, 'crossorigin'), 'Belwe font subset is preloaded on the timewarp page');

$dequeuedStyles = [];
$dequeuedScripts = [];
HS_BG_Timewarp_Page::dequeue_unused();
check(in_array('dlm-frontend', $dequeuedStyles, true) && in_array('khs-poll-style', $dequeuedStyles, true) && in_array('manacost-smart-sidebar', $dequeuedStyles, true), 'Unused styles are dequeued on the timewarp page');
check(in_array('dlm-xhr', $dequeuedScripts, true) && in_array('khs-poll-script', $dequeuedScripts, true) && in_array('tdSmartSidebar', $dequeuedScripts, true), 'Unused scripts are dequeued on the timewarp page');

HS_BG_Timewarp_Data::forget();
$optionReads = 0;
HS_BG_Timewarp_Data::snapshot();
HS_BG_Timewarp_Data::snapshot();
HS_BG_Timewarp_Data::slice('top50', 'week');
check(1 === $optionReads, 'Snapshot option is read once per request: ' . $optionReads);

// --- SEO ---------------------------------------------------------------------
request('/battleground/timewarp/?mmr=top20&utm_source=tg');
check('https://hs-manacost.ru/battleground/timewarp/' === HS_BG_Timewarp_Seo::canonical('https://hs-manacost.ru/'), 'Every slice points to the default one');
check(['noindex' => true, 'follow' => true] === HS_BG_Timewarp_Seo::robots(['index' => true, 'max-image-preview' => 'large']), 'Other slices are not indexed');
request('/battleground/timewarp/?utm_source=tg');
check(['index' => true] === HS_BG_Timewarp_Seo::robots(['index' => true]), 'The default slice keeps the site directives');
check(str_contains((string) HS_BG_Timewarp_Seo::title('Манакост'), 'Хрономальные карты'), 'Own title');
$desc = (string) HS_BG_Timewarp_Seo::description('Главная');
check(str_starts_with($desc, 'Тир-лист хрономальных карт') && str_contains($desc, '203 карт') && mb_strlen($desc) <= 155, 'Description counts cards and never truncates: ' . mb_strlen($desc));
$head = HS_BG_Timewarp_Seo::social_head('<meta property="og:title" content="Манакост"><meta property="og:image" content="https://hs-manacost.ru/logo.png"><meta property="og:image:width" content="512"><meta property="og:image:height" content="512"><meta name="twitter:description" content="Главная"><meta name="twitter:image" content="https://hs-manacost.ru/logo.png">');
check(str_contains($head, 'content="Хрономальные карты на Полях сражений') && !str_contains($head, 'Главная') && str_contains($head, 'banner-1640.webp') && str_contains($head, 'property="og:image:width" content="1640"') && str_contains($head, 'property="og:image:height" content="630"') && str_contains($head, 'property="og:image:alt"'), 'Social tags replace site logo with banner and alt');
$headAdded = HS_BG_Timewarp_Seo::social_head('<meta property="og:title" content="Манакост"><!-- /IndexPilot -->');
check(str_contains($headAdded, '<meta property="og:image" content="https://fixture.invalid/wp-content/mu-plugins/hs-bg-timewarp/assets/banner-1640.webp">') && str_contains($headAdded, '<meta name="twitter:image"'), 'Social image tags are inserted when absent');

// Schema graph: breadcrumbs, banner image, dateModified and S-tier ItemList.
$graph = new class {
    public array $nodes = [
        'https://hs-manacost.ru/#webpage' => [
            '@type' => 'CollectionPage',
            '@id'   => 'https://hs-manacost.ru/#webpage',
            'url'   => 'https://hs-manacost.ru/',
        ],
    ];
    public function nodes(): array { return array_values($this->nodes); }
    public function add(array $node): void { $this->nodes[(string) $node['@id']] = $node; }
};
HS_BG_Timewarp_Seo::graph($graph);
$webpage = $graph->nodes['https://hs-manacost.ru/#webpage'];
check('https://hs-manacost.ru/battleground/timewarp/' === $webpage['url'], 'WebPage schema uses canonical URL');
check('https://hs-manacost.ru/battleground/timewarp/#breadcrumb' === ($webpage['breadcrumb']['@id'] ?? ''), 'WebPage links BreadcrumbList');
check('https://hs-manacost.ru/battleground/timewarp/#primaryimage' === ($webpage['primaryImageOfPage']['@id'] ?? ''), 'WebPage links banner ImageObject');
check('https://hs-manacost.ru/battleground/timewarp/#tierlist' === ($webpage['mainEntity']['@id'] ?? ''), 'Default slice links ItemList');
check('2026-12-05T17:30:00+00:00' === ($webpage['dateModified'] ?? ''), 'WebPage carries upstream dateModified');
$crumbNode = $graph->nodes['https://hs-manacost.ru/battleground/timewarp/#breadcrumb'] ?? [];
check('BreadcrumbList' === ($crumbNode['@type'] ?? '') && 3 === count($crumbNode['itemListElement'] ?? []), 'BreadcrumbList has 3 items');
$imageNode = $graph->nodes['https://hs-manacost.ru/battleground/timewarp/#primaryimage'] ?? [];
check('ImageObject' === ($imageNode['@type'] ?? '') && 1640 === ($imageNode['width'] ?? 0) && str_ends_with((string) ($imageNode['url'] ?? ''), 'banner-1640.webp'), 'Primary image node is banner-1640.webp');
$listNode = $graph->nodes['https://hs-manacost.ru/battleground/timewarp/#tierlist'] ?? [];
check('ItemList' === ($listNode['@type'] ?? '') && ($listNode['numberOfItems'] ?? 0) > 0 && ($listNode['numberOfItems'] ?? 0) === count($listNode['itemListElement'] ?? []), 'ItemList counts match its S-tier items');

// Non-default slice replaces home #primaryimage in place and omits ItemList.
request('/battleground/timewarp/?mmr=top20');
$sliceGraph = new class {
    public array $nodes = [
        'https://hs-manacost.ru/#primaryimage' => [
            '@type' => 'ImageObject',
            '@id'   => 'https://hs-manacost.ru/#primaryimage',
            'url'   => 'https://hs-manacost.ru/logo.png',
        ],
        'https://hs-manacost.ru/#webpage' => [
            '@type' => 'CollectionPage',
            '@id'   => 'https://hs-manacost.ru/#webpage',
            'url'   => 'https://hs-manacost.ru/',
        ],
    ];
    public function nodes(): array { return array_values($this->nodes); }
    public function add(array $node): void { $this->nodes[(string) $node['@id']] = $node; }
};
HS_BG_Timewarp_Seo::graph($sliceGraph);
check('https://hs-manacost.ru/#primaryimage' === ($sliceGraph->nodes['https://hs-manacost.ru/#webpage']['primaryImageOfPage']['@id'] ?? '') && str_ends_with((string) ($sliceGraph->nodes['https://hs-manacost.ru/#primaryimage']['url'] ?? ''), 'banner-1640.webp'), 'Existing home #primaryimage is replaced in place without an orphan node');
check(!isset($sliceGraph->nodes['https://hs-manacost.ru/#webpage']['mainEntity']) && !isset($sliceGraph->nodes['https://hs-manacost.ru/battleground/timewarp/#tierlist']), 'Non-default slice omits ItemList schema');
request('/battleground/timewarp/?utm_source=tg');

// Sitemap XML & robots.txt integration.
$xml = HS_BG_Timewarp_Seo::sitemap_xml();
check(str_contains($xml, '<loc>https://hs-manacost.ru/battleground/timewarp/</loc>') && str_contains($xml, '<lastmod>2026-12-05T17:30:00+00:00</lastmod>'), 'Sitemap XML contains canonical URL and lastmod');
$robots = HS_BG_Timewarp_Seo::robots_txt("User-agent: *\nSitemap: https://hs-manacost.ru/sitemap.xml\n", true);
check(str_contains($robots, 'Sitemap: https://hs-manacost.ru/sitemap-timewarp.xml'), 'Public robots.txt advertises timewarp sitemap');
check($robots === HS_BG_Timewarp_Seo::robots_txt($robots, true), 'Robots.txt sitemap line is not duplicated');
check(!str_contains(HS_BG_Timewarp_Seo::robots_txt("User-agent: *\n", false), 'sitemap-timewarp.xml'), 'Private site robots.txt does not advertise sitemap');
// The line is added after Manacost_Domain_Mirror's robots filter, so our own mirror check is the first guard.
$GLOBALS['mirror'] = true;
check(!str_contains(HS_BG_Timewarp_Seo::robots_txt("User-agent: *\n", true), 'sitemap-timewarp.xml'), 'The mirror (.com) does not advertise the sitemap');
$GLOBALS['mirror'] = false;
$options['blog_public'] = '0';
check(!str_contains(HS_BG_Timewarp_Seo::robots_txt("User-agent: *\n", true), 'sitemap-timewarp.xml'), 'Noindex blog_public=0 omits sitemap');
unset($options['blog_public']);
$options[HS_BG_Timewarp_Page::DISABLE_OPTION] = true;
check(!str_contains(HS_BG_Timewarp_Seo::robots_txt("User-agent: *\n", true), 'sitemap-timewarp.xml'), 'Disabled page omits sitemap');
unset($options[HS_BG_Timewarp_Page::DISABLE_OPTION]);
$savedSnapshot = $options[HS_BG_Timewarp_Data::OPTION];
unset($options[HS_BG_Timewarp_Data::OPTION]);
HS_BG_Timewarp_Data::forget();
check(!str_contains(HS_BG_Timewarp_Seo::robots_txt("User-agent: *\n", true), 'sitemap-timewarp.xml'), 'Empty snapshot omits sitemap');
$options[HS_BG_Timewarp_Data::OPTION] = $savedSnapshot;
HS_BG_Timewarp_Data::forget();

request('/');
ob_start();
HS_BG_Timewarp_Page::preload();
check('' === (string) ob_get_clean(), 'Other pages do not preload Belwe');
$dequeuedStyles = [];
$dequeuedScripts = [];
HS_BG_Timewarp_Page::dequeue_unused();
check([] === $dequeuedStyles && [] === $dequeuedScripts, 'Other pages keep their assets');
check('Манакост' === HS_BG_Timewarp_Seo::title('Манакост') && ['index' => true] === HS_BG_Timewarp_Seo::robots(['index' => true]), 'Other pages are untouched');

echo "PASS\n";
