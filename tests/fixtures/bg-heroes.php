<?php
// Battlegrounds heroes tier list: payload validation, import job, routing, markup and SEO behind a fake provider.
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

class WP_Error {
    public function __construct(public $code = '', public $message = '', public $data = []) {}
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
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
        if (isset($GLOBALS['transients']['hs_koloda_rate_limit'])) {
            return Manacost_Koloda_API_Rules::get($path, $query, $keep);
        }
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
function get_option($key, $default = false) { $GLOBALS['option_reads'][$key] = ($GLOBALS['option_reads'][$key] ?? 0) + 1; return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) {
    if ($key === HS_BG_Heroes_Data::OPTION && isset($GLOBALS['discard_write'])) {
        return $GLOBALS['discard_write'];
    }
    $GLOBALS['options'][$key] = $value;
    $GLOBALS['autoload'][$key] = $autoload;
    return true;
}
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function add_filter($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook][] = $callback; $GLOBALS['priorities'][$hook][] = $args[0] ?? 10; return true; }
function apply_filters($hook, $value, ...$args) { return $value; }
function absint($value) { return abs((int) $value); }
function add_action($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook][] = $callback; return true; }
function do_action($hook, ...$args) { $GLOBALS['events'][$hook][] = $args; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($url) { return str_starts_with((string) $url, 'https://') ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8') : ''; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function home_url($path = '') { return 'https://hs-manacost.ru' . $path; }
function plugin_dir_url($file) { return str_replace(dirname(__DIR__, 2) . '/wordpress/mu-plugins', 'https://fixture.invalid/wp-content/mu-plugins', dirname($file)) . '/'; }
function wp_enqueue_style($handle, $url) { $GLOBALS['styles'][$handle] = $url; }
function wp_enqueue_script($handle, ...$args) {}
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args, '', '&', PHP_QUERY_RFC3986); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_strip_all_tags($text) { return trim(strip_tags((string) $text)); }
function wp_unslash($value) { return $value; }
function status_header($code) { $GLOBALS['status'] = $code; }
function wp_next_scheduled($hook, $args = []) {
    if (!$args) return $GLOBALS['scheduled'][$hook] ?? false;
    $job = $GLOBALS['single'][$hook] ?? null;
    return $args === ($job['args'] ?? null) ? $job['at'] : false;
}
function wp_schedule_event($time, $recurrence, $hook) { $GLOBALS['scheduled'][$hook] = $time; $GLOBALS['recurrence'] = $recurrence; return true; }
function wp_schedule_single_event($time, $hook, $args = []) {
    $GLOBALS['single'][$hook] = ['at' => $time, 'args' => $args];
    ++$GLOBALS['bookings'];
    return true;
}
function wp_clear_scheduled_hook($hook, $args = []) {
    if (!$args) {
        unset($GLOBALS['scheduled'][$hook]);
    } elseif (wp_next_scheduled($hook, $args)) {
        unset($GLOBALS['single'][$hook]);
    }
    return 1;
}
function rocket_clean_files($urls) { $GLOBALS['purged'][] = $urls; }
final class Redirected extends RuntimeException {}
// The mirror host (hs-manacost.com): a test switches it on.
final class Manacost_Domain_Mirror {
    public static function is_mirror(): bool { return (bool) ($GLOBALS['mirror'] ?? false); }
}
function wp_safe_redirect($location, $status = 302) { throw new Redirected($status . ' ' . $location); }

function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-games/replay.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-games/filters.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-games/page.php';
class HS_BG_Games_Sync {
    public static array $tables = [];
    public static function feed() { return ['games' => self::$tables]; }
}
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-heroes/data.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-heroes/hero.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-heroes/sync.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-heroes/render.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-heroes/tools.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-heroes/page.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-bg-heroes/seo.php';

$payload = json_decode((string) file_get_contents(__DIR__ . '/bg-heroes/hero-stats.json'), true, 64, JSON_THROW_ON_ERROR);
$envelope = static fn(array $body, bool $stale = false): array => ['data' => $body, 'fetched_at' => time(), 'stale' => $stale, 'error' => $stale ? 'koloda_unavailable' : null];
$total = count($payload['data']);

function request(string $uri): void {
    global $wp_query;
    $_SERVER['REQUEST_URI'] = $uri;
    $query = parse_url($uri, PHP_URL_QUERY);
    $_SERVER['QUERY_STRING'] = is_string($query) ? $query : '';
    parse_str($_SERVER['QUERY_STRING'], $_GET);
    $wp_query = new WP_Query();
    $wp_query->vars = (array) HS_BG_Heroes_Page::request(['pagename' => 'battleground']);
    HS_BG_Heroes_Page::forget();
}

// --- Provider payload ---------------------------------------------------------
check($total >= 100, 'The fixture holds a whole hero pool');
$parsed = HS_BG_Heroes_Data::parse($payload);
check(null !== $parsed && $total === count($parsed['rows']) && $total === count($parsed['heroes']), 'A complete slice keeps every hero');
check('premium' === $parsed['level'] && strtotime('2026-12-05T17:30:00+00:00') === $parsed['fetched'], 'Level and upstream time are kept');
$first = $parsed['heroes'][$parsed['rows'][0]['dbf']];
check('BG36_HERO_000' === $first['id'] && "Дест'агат" === $first['name'] && "Drest'agath" === $first['en'], 'Hero identity is Russian with the English name');
check('Инкубация' === $first['power']['name'] && 'Вы сбрасываете карту и получаете случайную аберрацию.' === $first['power']['text'] && 1 === $first['power']['cost'], 'The hero power is kept as plain Russian text');
$row = $parsed['rows'][0];
check('S' === $row['tier'] && 3.576 === $row['avg'] && 20.52 === $row['top1'] && 68.32 === $row['top4'] && 44.42 === $row['pick'] && 12 === $row['armor'] && 8 === count($row['dist']), 'Statistics are kept');
check(3 === count($row['keys']) && 'Зловещий слизнюк' === $parsed['minions'][$row['keys'][0]]['name'] && 5 === $parsed['minions'][$row['keys'][0]]['tech'] && ['ABERRATION'] === $parsed['minions'][$row['keys'][0]]['tribes'], 'Key minions are kept once in their own dictionary');
check(['ABERRATION'] === $row['build']['tribes'], 'The best build keeps its minion types');

$broken = $payload;
$broken['data'][0]['hero_id'] = '<script>alert(1)</script>';
$broken['data'][1]['pick_rate'] = 140;
$broken['data'][2]['avg_placement'] = 9.5;
$broken['data'][3]['name_ru'] = '<b>Герой</b>   тест';
$broken['data'][4]['key_minions'][0] = ['id' => 'BG_TEST_001', 'dbf_id' => 999001, 'name_en' => 'Test', 'name_ru' => 'Тест', 'tech_level' => 9, 'races' => ['MECH', 'EVIL', 'MECHANICAL']];
$broken['data'][4]['key_minions'][1]['id'] = 'bad id';
$broken['data'][5]['tier'] = 'z';
$broken['data'][6]['armor'] = -3;
$broken['data'][7]['hero_power']['id'] = '../x';
$broken['data'][8]['best_composition'] = ['id' => 9, 'tribes' => []];
$checked = HS_BG_Heroes_Data::parse($broken);
check($total - 3 === count($checked['rows']), 'Rows with an unsafe id, an impossible rate or place are dropped');
check('Герой тест' === $checked['heroes'][$payload['data'][3]['dbf_id']]['name'], 'Names are plain single-line text');
$rows = array_column($checked['rows'], null, 'dbf');
check(['MECHANICAL'] === $checked['minions'][999001]['tribes'] && null === $checked['minions'][999001]['tech'], 'Unknown types and impossible tavern tiers are dropped, MECH is normalized');
check(2 === count($rows[$payload['data'][4]['dbf_id']]['keys']), 'A key minion with an unsafe id is skipped');
check('' === $rows[$payload['data'][5]['dbf_id']]['tier'], 'Unknown tiers are dropped');
check(null === $rows[$payload['data'][6]['dbf_id']]['armor'], 'Impossible armor is dropped, the row stays');
check(null === $checked['heroes'][$payload['data'][7]['dbf_id']]['power'], 'A hero power with an unsafe id is dropped, the hero stays');
$guess = array_count_values(array_merge(...array_column($payload['data'][8]['key_minions'], 'races')));
arsort($guess);
check([array_key_first($guess)] === $rows[$payload['data'][8]['dbf_id']]['build']['tribes'], 'A build without types takes the main type of the key minions');

// A smaller provider answer: the rows given and a matching total.
$sized = static function (array $rows) use ($payload): array {
    $body = $payload;
    $body['data'] = array_values($rows);
    $body['meta']['count'] = count($body['data']);
    return $body;
};
$short = $sized(array_slice($payload['data'], 0, 40));
check(null === HS_BG_Heroes_Data::parse($short), 'A short slice is partial');
check(null === HS_BG_Heroes_Data::parse(['data' => 'x']) && null === HS_BG_Heroes_Data::parse(null), 'Malformed payloads are rejected');
$asked = ['mmr' => 'TOP_50_PERCENT', 'period' => 'LAST_7_DAYS'];
check(null !== HS_BG_Heroes_Data::parse($payload, $asked), 'The requested slice is accepted');
check(null === HS_BG_Heroes_Data::parse($payload, ['mmr' => 'TOP_5_PERCENT'] + $asked), 'An answer for another slice is rejected');
$cut = $payload;
$cut['meta']['count'] = $total + 20;
check(null === HS_BG_Heroes_Data::parse($cut, $asked), 'A list cut by the page limit is rejected');
$untimed = $payload;
unset($untimed['meta']['fetched_at']);
$uncounted = $payload;
unset($uncounted['meta']['count']);
check(null === HS_BG_Heroes_Data::parse($untimed, $asked) && null === HS_BG_Heroes_Data::parse($uncounted, $asked), 'A slice without its upstream time or total is rejected');
$future = $payload;
$future['meta']['fetched_at'] = gmdate('c', time() + 3 * 3600);
check(null === HS_BG_Heroes_Data::parse($future, $asked), 'A slice dated in the future is rejected (it would freeze the slice)');

// --- Hero power text ------------------------------------------------------------
check('' === HS_BG_Heroes_Hero::text(null), 'Missing text');
check('Каждые 3 раза вы получаете 1 кровавый самоцвет и 5 раз.' === HS_BG_Heroes_Hero::text("[x]Каждые 3 |4(раз,раза,раз)\nвы получаете \$1 |4(кровавый самоцвет,кровавых самоцвета,кровавых самоцветов) и #5 |4(раз,раза,раз)."), 'Plural forms and number markers are resolved');
check('Пассивно: удваивает.' === HS_BG_Heroes_Hero::text('<b>Пассивно:</b> <i>удваивает</i>.'), 'Markup is dropped');
check('Обновляете таверну 5 раз.' === HS_BG_Heroes_Hero::text('&lt;b&gt;Обновляете&lt;/b&gt; таверну 5 |4(раз,раза,раз).'), 'Entity-encoded markup is dropped too');
check(320 === mb_strlen(HS_BG_Heroes_Hero::text(str_repeat('слово ', 100))), 'Long text is cut');

// --- Tiers -------------------------------------------------------------------
$untiered = array_map(static fn(array $row): array => ['tier' => ''] + $row, array_slice($parsed['rows'], 0, 12));
$tiers = HS_BG_Heroes_Data::by_tier($untiered);
check(['S', 'A', 'B', 'C', 'D', 'F'] === array_keys($tiers) && 2 === count($tiers['S']), 'Without provider tiers heroes are ranked into six steps');
$sorted = HS_BG_Heroes_Data::sort([['avg' => 4.2, 'pick' => 10.0], ['avg' => 3.1, 'pick' => 5.0], ['avg' => 3.1, 'pick' => 9.0]]);
check([3.1, 3.1, 4.2] === array_column($sorted, 'avg') && 9.0 === $sorted[0]['pick'], 'Best average place first, then pick rate');

// --- Import job --------------------------------------------------------------
$responses = ['*' => $envelope($payload)];
$stats = HS_BG_Heroes_Sync::run();
check(8 === $stats['updated'] && 0 === $stats['failed'], 'Every slice is imported');
check(8 === count($requests) && '/v1/battlegrounds/heroes/stats' === $requests[0][0] && 300 === $requests[0][2], 'One short-lived request per slice');
check(['mmr' => 'ALL', 'period' => 'LAST_7_DAYS'] === $requests[0][1], 'Provider values are sent; the default page holds the pool');
check(false === $autoload[HS_BG_Heroes_Data::OPTION], 'The snapshot is not autoloaded');
check(1 === count($purged) && in_array('https://hs-manacost.com/battleground/heroes/', $purged[0], true), 'The page and its mirror are purged');
check(!isset($transients['hs_bg_heroes_sync_lock']), 'The lock is released');
$snapshot = HS_BG_Heroes_Data::snapshot();
check($total === count($snapshot['heroes']) && count($snapshot['minions']) > 20 && 8 === count($snapshot['slices']), 'Heroes and key minions are stored once for all slices');

$requests = [];
$purged = [];
$stats = HS_BG_Heroes_Sync::run();
check(0 === $stats['updated'] && 8 === $stats['unchanged'] && [] === $purged, 'An unchanged provider answer writes and purges nothing');

// A rejected option write must not be reported or purged as a successful refresh.
$recent = $payload;
$recent['meta']['fetched_at'] = gmdate('c', time() - HOUR_IN_SECONDS);
$responses = ['*' => $envelope($recent)];
foreach ([false, true] as $discard_write) {
    $stats = HS_BG_Heroes_Sync::run();
    check(true === $stats['write_failed'] && 0 === $stats['updated'] && 8 === $stats['failed'] && [] === $purged, 'A refused or unreadable write cannot count as a refresh');
    check($snapshot === HS_BG_Heroes_Data::snapshot(), 'A failed write leaves every previous sample available');
}
unset($discard_write);

$provider_stale = $recent;
$provider_stale['meta']['stale'] = true;
$responses = ['*' => $envelope($provider_stale)];
$stats = HS_BG_Heroes_Sync::run();
check(8 === $stats['failed'] && [] === $purged && $snapshot === HS_BG_Heroes_Data::snapshot(), 'A newer provider fallback never replaces the last good statistics');

$before = $snapshot['slices']['top50:week'];
$requests = [];
$purged = [];
$responses = ['TOP_50_PERCENT:LAST_7_DAYS' => new WP_Error('koloda_http_503'), 'ALL:LAST_7_DAYS' => $envelope($payload, true), '*' => $envelope($short)];
$stats = HS_BG_Heroes_Sync::run();
check(0 === $stats['updated'] && 8 === $stats['failed'] && [] === $purged, 'Failed, stale and partial slices change nothing');
check($before === HS_BG_Heroes_Data::snapshot()['slices']['top50:week'], 'The previous slice keeps serving');

$older = $sized(array_slice($payload['data'], 0, 80));
$older['meta']['fetched_at'] = '2026-12-04T17:30:00+00:00';
$older['meta']['stale'] = true;
$responses = ['*' => $envelope($older)];
$stats = HS_BG_Heroes_Sync::run();
check(0 === $stats['updated'] && 8 === $stats['unchanged'] && [] === $purged, 'An older provider copy does not replace newer statistics');
check($before === HS_BG_Heroes_Data::snapshot()['slices']['top50:week'], 'The newer slice keeps serving');
$echo = false;
$changed = $sized(array_slice($payload['data'], 0, 80));
$responses = ['*' => $envelope($changed)];
$stats = HS_BG_Heroes_Sync::run();
// Every answer is labelled top-50%/7 days: only that slice takes it.
check(1 === $stats['updated'] && 7 === $stats['failed'], 'An answer for another slice is not stored under this one');
check($total === count(HS_BG_Heroes_Data::snapshot()['slices']['top5:week']['rows']) && 80 === count(HS_BG_Heroes_Data::snapshot()['slices']['top50:week']['rows']), 'Other slices keep their own statistics');
$echo = true;

$responses = ['*' => $envelope($changed)];
HS_BG_Heroes_Sync::run();
$keys = [];
foreach ($changed['data'] as $item) {
    foreach ($item['key_minions'] as $minion) {
        $keys[$minion['dbf_id']] = true;
    }
}
check(80 === count(HS_BG_Heroes_Data::snapshot()['heroes']) && count($keys) === count(HS_BG_Heroes_Data::snapshot()['minions']), 'Heroes and minions no slice refers to are pruned');

$transients['hs_bg_heroes_sync_lock'] = time();
check('locked' === HS_BG_Heroes_Sync::run()['skipped'], 'A running import is not doubled');
unset($transients['hs_bg_heroes_sync_lock']);
// A booked job costs no query on ordinary requests: the switch is not read while the job exists.
$scheduled[HS_BG_Heroes_Sync::HOOK] = time();
$GLOBALS['option_reads'] = [];
HS_BG_Heroes_Sync::schedule();
check(0 === ($GLOBALS['option_reads'][HS_BG_Heroes_Page::DISABLE_OPTION] ?? 0), 'A booked job does not read the switch on every request');
$options[HS_BG_Heroes_Page::DISABLE_OPTION] = true;
check('disabled' === HS_BG_Heroes_Sync::run()['skipped'], 'The switch stops the import');
check(!isset($scheduled[HS_BG_Heroes_Sync::HOOK]), 'A switched-off job removes itself on its next run');
HS_BG_Heroes_Sync::schedule();
check(!isset($scheduled[HS_BG_Heroes_Sync::HOOK]), 'A switched-off job is not booked again');
unset($options[HS_BG_Heroes_Page::DISABLE_OPTION]);
HS_BG_Heroes_Sync::schedule();
check(isset($scheduled[HS_BG_Heroes_Sync::HOOK]) && 'hourly' === $recurrence, 'The job runs hourly');

// --- Routing ------------------------------------------------------------------
request('/battleground/heroes/');
check(HS_BG_Heroes_Page::current() && HS_BG_Heroes_Page::is_default(), 'The path is the page (not the old attachment it used to guess)');
HS_BG_Heroes_Page::enqueue();
check(str_ends_with($styles['hs-category-archive'], '/hs-manacost-category-archive/category-archive.css')
    && str_ends_with($styles['hs-bg-heroes'], '/hs-bg-heroes/heroes.css'), 'The shared masthead and hero list keep their assets without the category plugin');
$GLOBALS['option_reads'] = [];
request('/battleground/timewarp/');
check(!HS_BG_Heroes_Page::current(), 'Other paths are untouched');
check(0 === ($GLOBALS['option_reads'][HS_BG_Heroes_Page::DISABLE_OPTION] ?? 0), 'Other pages never read the switch');
request('/battleground/heroes/extra/');
check(!HS_BG_Heroes_Page::current(), 'Deeper paths are not the page');
request('/battleground/heroes?mmr=top20&utm_source=tg');
try {
    HS_BG_Heroes_Page::prepare();
    check(false, 'The path without a slash redirects');
} catch (Redirected $redirect) {
    check('301 /battleground/heroes/?mmr=top20&utm_source=tg' === $redirect->getMessage(), 'The redirect keeps the slice and campaign tags');
}
check(['mmr' => 'top50', 'period' => 'week'] === HS_BG_Heroes_Page::selection(['mmr' => '<x>', 'period' => ['patch']]), 'Unknown slices fall back to the default');
check('https://hs-manacost.ru/battleground/heroes/' === HS_BG_Heroes_Page::url(), 'The default slice has no query string');
check('https://hs-manacost.ru/battleground/heroes/?mmr=all&period=patch' === HS_BG_Heroes_Page::url('all', 'patch'), 'Other slices have their arguments');
$options[HS_BG_Heroes_Page::DISABLE_OPTION] = true;
request('/battleground/heroes/');
check(!HS_BG_Heroes_Page::current(), 'The switch removes the page');
unset($options[HS_BG_Heroes_Page::DISABLE_OPTION]);

// --- Markup ------------------------------------------------------------------
$evil = $payload;
$evil['data'][0]['name_ru'] = 'Злой "герой" & \'знак\' <img src=x onerror=alert(1)>';
$evil['data'][0]['key_minions'][0] = ['id' => 'BG_TEST_002', 'dbf_id' => 999002, 'name_en' => 'Evil', 'name_ru' => '</script><b>"мин"</b>', 'tech_level' => 3, 'races' => ['BEAST']];
$responses = ['*' => $envelope($evil)];
HS_BG_Heroes_Sync::run();
$options[HS_BG_Heroes_Data::OPTION]['slices']['top50:week']['fetched'] = time();
request('/battleground/heroes/');
HS_BG_Heroes_Page::prepare();
$html = HS_BG_Heroes_Page::body();
check(200 === $status, 'The page answers 200');
check(!str_contains($html, 'Топ-4 показывает') && !str_contains($html, '?hero='), 'No SEO explanation prose above hero tier list');
HS_BG_Games_Sync::$tables = [['hero' => 'BG36_HERO_000'], ['hero' => 'BG36_HERO_000_SKIN_1'], ['hero' => 'BG37_HERO_999']];
HS_BG_Heroes_Page::forget();
HS_BG_Heroes_Page::prepare();
$examples = HS_BG_Heroes_Page::body();
check(!str_contains($examples, 'Финальные столы по героям') && !str_contains($examples, '?hero=BG36_HERO_000'), 'No SEO details link dump at bottom of hero tier list');
HS_BG_Games_Sync::$tables = [];
check(str_contains($html, '<h1 class="hs-cat-head__title">Тир-лист героев</h1>') && 1 === substr_count($html, '<h1'), 'One page heading');
check(str_starts_with($html, '<div class="hs-cat td-container-wrap hs-tool-head"><section class="hs-cat-head hs-cat-head--own">') && strpos($html, '</section>') < strpos($html, '<main '), 'Wide category header precedes the tier list');
check(str_contains($html, '<span class="hs-bgh-card__name">Злой &quot;герой&quot; &amp; &#039;знак&#039;</span>'), 'Names are escaped in text');
check(str_contains($html, 'data-name="Злой &quot;герой&quot; &amp; &#039;знак&#039;"'), 'Names are escaped in attributes');
check(!str_contains($html, 'onerror') && !str_contains($html, '</script>') && str_contains($html, '&quot;n&quot;:&quot;\&quot;мин\&quot;&quot;'), 'Markup in names is dropped and key minions travel as escaped JSON');
check($total === substr_count($html, '<li class="hs-bgh-card"'), 'Every hero has a tile');
check($total === substr_count($html, '<button type="button" class="hs-bgh-card__link" data-hs-bgh-open aria-haspopup="dialog">'), 'Every tile opens the hero window');
check(!str_contains($html, 'data-hs-lightbox') && !str_contains($html, 'gallery'), 'Portraits never go to the site lightbox (their white margins would show)');
check(1 === substr_count($html, 'data-hs-bgh-table data-caption=') && !str_contains($html, '<table'), 'The table is built by the script on demand');
check(str_contains($html, 'data-hero="BG36_HERO_000" data-name="Злой') && str_contains($html, 'data-en="Drest&#039;agath" data-tier="S" data-rank="1" data-avg="3.576" data-top1="20.52" data-top4="68.32" data-pick="44.42" data-armor="12" data-dist="20.52,18.93,16.06,12.81,9.7,8.77,7.03,6.2" data-power="BG36_HERO_000p" data-power-name="Инкубация"'), 'Tiles carry their statistics, rank and hero power');
check(str_contains($html, 'data-build="ABERRATION"'), 'Tiles carry their best build');
check(str_contains($html, '<span class="hs-bgh-card__armor" title="Броня: 12">12</span>'), 'Armor sits on the portrait');
check(strlen($html) < 340000, 'The page stays light: ' . strlen($html));
preg_match_all('/data-hs-bgh-tier="([A-Z])"/', $html, $order);
check('S' === $order[1][0] && array_values(array_unique($order[1])) === array_values(array_intersect(['S', 'A', 'B', 'C', 'D', 'F'], $order[1])), 'Tiers run from S down');
check(str_contains($html, '<div class="hs-bgh-tier__label"><img class="hs-bgh-tier__letter" src="https://fixture.invalid/wp-content/mu-plugins/hs-bg-heroes/assets/tier-s.webp" alt="" width="80" height="80" decoding="async" data-no-lazy="1"></div>'), 'Tier column shows only the tier letter image');
check(substr_count($html, 'loading="eager"') === 17 && substr_count($html, 'width="256" height="256" loading="eager"') === 16, 'Only the banner and the first rows load eagerly');
// WP Rocket's own lazy-load pass, in the mode the page asks for.
require_once __DIR__ . '/../../wordpress/plugins/wp-rocket/inc/Dependencies/RocketLazyload/Image.php';
HS_BG_Heroes_Page::register();
// AIOSEO rebuilds robots.txt at 10000 and keeps only its own Sitemap lines: ours must come after it.
check(min($GLOBALS['priorities']['robots_txt'] ?? array(0)) > 10000, 'The robots.txt sitemap line is added after AIOSEO rebuilds the file');
// Newspaper's tagdiv_pre_handle_404 (10) answers false for any URL that url_to_postid() resolves, and on
// production /battleground/heroes/ resolves to the old attachment «heroes»: ours must have the last word.
check(min($GLOBALS['priorities']['pre_handle_404'] ?? array(0)) > 10, 'The page answers pre_handle_404 after the theme');
check(in_array([HS_BG_Heroes_Page::class, 'native_lazyload'], $hooks['rocket_use_native_lazyload_images'] ?? [], true), 'The page registers its WP Rocket lazy-load mode');
check(!in_array([HS_BG_Heroes_Page::class, 'preload_font'], $hooks['wp_head'] ?? [], true), 'The category heading needs no extra font');
check(true === HS_BG_Heroes_Page::native_lazyload(false), 'The page asks WP Rocket for native lazy loading');
$rocket = (new WP_Rocket\Dependencies\RocketLazyload\Image())->lazyloadImages($html, $html, HS_BG_Heroes_Page::native_lazyload(false));
preg_match_all('/<img [^>]*hs-cat-head__art[^>]*>|<span class="hs-bgh-card__art"><img [^>]*>/', $rocket, $optimized);
$lazy = array_filter($optimized[0], static fn(string $image): bool => str_contains($image, 'loading="lazy"'));
$eager = array_filter($optimized[0], static fn(string $image): bool => str_contains($image, 'loading="eager"'));
check($total + 1 === count($optimized[0]) && $total - 16 === count($lazy) && 17 === count($eager), 'After WP Rocket: 17 images load at once, the rest lazily: ' . count($eager) . '/' . count($lazy));
check(!str_contains($rocket, 'data-lazy-src') && !str_contains($rocket, 'rocket-lazyload'), 'No image waits for the lazy-load script');
preg_match_all('/<img [^>]*>/', $html, $images);
check([] === array_filter($images[0], static fn(string $image): bool => !str_contains($image, ' data-no-lazy="1"') && !str_contains($image, 'loading="lazy"')), 'Every image is either immediate or natively lazy');
check(str_contains($html, 'data-hs-bgh-tools>') && !str_contains($html, 'data-hs-bgh-tools hidden'), 'Filters keep their place before the script');
check(str_contains($html, 'data-hs-bgh-tribe="ABERRATION" aria-pressed="false" title="Аберрации: ') && str_contains($html, 'assets/tribe-aberration.webp'), 'Best builds are in-game type icons with hero counts');
check(str_contains($html, '<select data-hs-bgh-armor><option value="">Любая броня</option>'), 'Armor list');
check(str_contains($html, 'placeholder="Герой, сила героя или существо"'), 'Search covers heroes, hero powers and minions');
check(!str_contains(mb_strtolower($html), 'hsreplay') && !str_contains($html, 'Как читать'), 'No provider name and no reading guide');
check(str_contains($html, '<span class="is-active" aria-current="true">Топ-50%</span>'), 'The chosen slice is marked');
check(str_contains($html, 'href="https://hs-manacost.ru/battleground/heroes/?mmr=top20" rel="nofollow"') && str_contains($html, '>Топ-5%</a>'), 'Other slices are linked');
check(str_contains($html, '<img src="https://art.hearthstonejson.com/v1/256x/BG36_HERO_000.webp" alt="" width="256" height="256"'), 'Tiles show light WebP portraits');
check(str_contains($html, '<img class="hs-cat-head__art" src="https://fixture.invalid/wp-content/mu-plugins/hs-manacost-category-archive/heads/bg-heroes-960.webp?ver=') && str_contains($html, ' 1680w" sizes="' . HS_Section_Masthead::HEAD_SIZES . '" width="960" height="260"'), 'Banner shows its own picture in two sizes');
check(1 === preg_match('/<img class="hs-cat-head__art"[^>]* loading="eager" fetchpriority="high"[^>]* data-no-lazy="1">/', $html), 'Banner art is the first image to load');
check(str_contains($html, '<nav class="hs-cat-head__crumbs" aria-label="Вы здесь">') && str_contains($html, 'href="https://hs-manacost.ru/">Главная</a>') && str_contains($html, 'href="https://hs-manacost.ru/category/polya-srazhenij/">Поля сражений</a>') && str_contains($html, '<span aria-current="page">Герои</span>'), 'Breadcrumbs lead home and to the Battlegrounds category');
check(str_contains($html, '<ul class="hs-cat-head__stats"><li>Топ-50%, 7 дней</li><li>' . $total . ' героев</li><li>обновлено '), 'Banner states the sample and its size in one line');
check(str_contains($html, 'href="https://hs-manacost.ru/battleground/strategies/">Тир-лист стратегий</a>'), 'Strategies remain reachable independently of the site header');
check(str_contains($html, 'href="https://hs-manacost.ru/battleground/timewarp/">Хрономальные карты</a>') && str_contains($html, 'href="https://hs-manacost.ru/battleground/games/">Финальные столы</a>'), 'Other Battlegrounds pages are linked');
check(!str_contains($html, 'hs-bgh-notice'), 'Fresh premium data needs no note');

$options[HS_BG_Heroes_Data::OPTION]['slices']['top50:week']['level'] = 'free';
$options[HS_BG_Heroes_Data::OPTION]['slices']['top50:week']['fetched'] = time() - 3 * DAY_IN_SECONDS;
HS_BG_Heroes_Page::forget();
HS_BG_Heroes_Page::prepare();
$html = HS_BG_Heroes_Page::body();
check(1 === substr_count($html, 'устаревшие данные от <time ') && !str_contains($html, 'обновлено ') && !str_contains($html, 'давно не обновлялась'), 'Outdated data is marked once, next to its date in the masthead');
check(1 === substr_count($html, 'class="hs-bgh-notice"') && str_contains($html, 'тиры рассчитаны по среднему месту'), 'Free data is still explained');

unset($options[HS_BG_Heroes_Data::OPTION]['slices']['all:patch']);
request('/battleground/heroes/?mmr=all&period=patch');
HS_BG_Heroes_Page::prepare();
$html = HS_BG_Heroes_Page::body();
check(str_contains($html, 'Для этой выборки статистики пока нет') && 0 === substr_count($html, 'class="hs-bgh-card"'), 'A missing slice says so');
unset($options[HS_BG_Heroes_Data::OPTION]);
request('/battleground/heroes/');
HS_BG_Heroes_Page::prepare();
check(str_contains(HS_BG_Heroes_Page::body(), 'загружается') && str_contains(HS_BG_Heroes_Page::body(), 'hs-cat-head__title'), 'The first visit before an import says data is loading');
check(['noindex' => true, 'follow' => true] === HS_BG_Heroes_Seo::robots(['index' => true]), 'A page without statistics is not indexed');
check(!str_contains(HS_BG_Heroes_Seo::robots_txt('User-agent: *', true), 'sitemap-heroes'), 'An empty page is not in robots.txt');
$responses = ['*' => $envelope($payload)];
HS_BG_Heroes_Sync::run();

// --- SEO ---------------------------------------------------------------------
request('/battleground/heroes/?mmr=top20&utm_source=tg');
check('https://hs-manacost.ru/battleground/heroes/' === HS_BG_Heroes_Seo::canonical('https://hs-manacost.ru/'), 'Every slice points to the default one');
check(['noindex' => true, 'follow' => true] === HS_BG_Heroes_Seo::robots(['index' => true, 'max-image-preview' => 'large']), 'Other slices are not indexed');
request('/battleground/heroes/?utm_source=tg');
check(['index' => true] === HS_BG_Heroes_Seo::robots(['index' => true]), 'The default slice keeps the site directives');
check(str_contains((string) HS_BG_Heroes_Seo::title('Манакост'), 'Тир-лист героев'), 'Own title');
$description = (string) HS_BG_Heroes_Seo::description('');
check(str_starts_with($description, 'Тир-лист ' . $total . ' героев Полей сражений') && mb_strlen($description) <= 160, 'Description counts the heroes and is never truncated: ' . mb_strlen($description));
$head = HS_BG_Heroes_Seo::social_head('<meta property="og:title" content="Манакост"><meta name="twitter:description" content="Главная"><meta property="og:image" content="https://hs-manacost.ru/logo.png">');
check(str_contains($head, 'content="Тир-лист героев Полей сражений') && !str_contains($head, 'Главная') && str_contains($head, 'assets/banner-1640.webp') && str_contains($head, 'og:image:alt'), 'Social tags describe the page with the hero banner');
$graph = new class {
    public array $list = [];
    public function nodes(): array {
        $own = home_url('/');
        foreach ($GLOBALS['hooks']['indexpilot_own_url'] ?? [] as $callback) {
            $own = $callback($own, null);
        }
        return [['@id' => $own . '#webpage', 'url' => $own]];
    }
    public function add(array $node): void { $this->list[] = $node; }
};
HS_BG_Heroes_Seo::graph($graph);
$items = array_values(array_filter($graph->list, static fn(array $node): bool => 'ItemList' === ($node['@type'] ?? '')));
$shown = array_column(array_merge(...array_values(HS_BG_Heroes_Data::by_tier(HS_BG_Heroes_Data::slice('top50', 'week')['heroes']))), 'name');
check(1 === count($items) && array_slice($shown, 0, 10) === array_column($items[0]['itemListElement'], 'name'), 'The best-heroes list in the schema follows the visible tier list');
$page = array_values(array_filter($graph->list, static fn(array $node): bool => str_ends_with((string) ($node['@id'] ?? ''), '#webpage')));
check('https://hs-manacost.ru/battleground/heroes/' === $page[0]['url'] && isset($page[0]['breadcrumb'], $page[0]['dateModified'], $page[0]['primaryImageOfPage']), 'The page node gets its URL, breadcrumbs, data time and banner');
check($page[0]['@id'] === $page[0]['url'] . '#webpage', 'The tier list owns its graph node');
$crumbs = HS_BG_Heroes_Seo::breadcrumbs('x');
check(['Главная', 'Поля сражений', 'Герои'] === array_column($crumbs['itemListElement'], 'name') && 'https://hs-manacost.ru/battleground/heroes/' === $crumbs['itemListElement'][2]['item'], 'Breadcrumb schema matches the visible crumbs');
$xml = HS_BG_Heroes_Seo::sitemap_xml();
check(str_contains($xml, '<loc>https://hs-manacost.ru/battleground/heroes/</loc>') && str_contains($xml, '<lastmod>2026-12-05T17:30:00+00:00</lastmod>') && false !== simplexml_load_string($xml), 'The sitemap lists the page with its data time');
check(str_contains(HS_BG_Heroes_Seo::robots_txt("User-agent: *\nDisallow:", true), 'Sitemap: https://hs-manacost.ru/sitemap-heroes.xml') && !str_contains(HS_BG_Heroes_Seo::robots_txt('User-agent: *', false), 'sitemap-heroes'), 'robots.txt names the sitemap only on a public site');
$options['blog_public'] = '0';
check(!str_contains(HS_BG_Heroes_Seo::robots_txt('User-agent: *', true), 'sitemap-heroes'), 'A non-public site (staging) does not advertise it');
unset($options['blog_public']);
$mirror = true;
check(!str_contains(HS_BG_Heroes_Seo::robots_txt('User-agent: *', true), 'sitemap-heroes'), 'The mirror (.com) does not advertise the sitemap');
$mirror = false;
$robots = HS_BG_Heroes_Seo::robots_txt("User-agent: *\nSitemap: https://hs-manacost.ru/sitemap.xml\n", true);
check($robots === HS_BG_Heroes_Seo::robots_txt($robots, true), 'The robots.txt sitemap line is not duplicated');
$options[HS_BG_Heroes_Page::DISABLE_OPTION] = true;
check(!str_contains(HS_BG_Heroes_Seo::robots_txt('User-agent: *', true), 'sitemap-heroes'), 'A switched-off page is not advertised in robots.txt');
unset($options[HS_BG_Heroes_Page::DISABLE_OPTION]);
request('/');
check('Манакост' === HS_BG_Heroes_Seo::title('Манакост') && ['index' => true] === HS_BG_Heroes_Seo::robots(['index' => true]), 'Other pages are untouched');

// Older imports could store the provider's stale flag. The same sample can later be verified fresh.
$responses = ['*' => $envelope($recent)];
HS_BG_Heroes_Sync::run();
$options[HS_BG_Heroes_Data::OPTION]['slices']['top50:week']['stale'] = true;
request('/battleground/heroes/');
HS_BG_Heroes_Page::prepare();
check(str_contains(HS_BG_Heroes_Page::body(), 'устаревшие данные от <time '), 'A stored provider warning is visible even for a recent sample');
$purged = [];
$stats = HS_BG_Heroes_Sync::run();
HS_BG_Heroes_Page::forget();
HS_BG_Heroes_Page::prepare();
check(1 === $stats['updated'] && 1 === count($purged) && !str_contains(HS_BG_Heroes_Page::body(), 'hs-bgh-notice'), 'An explicitly fresh copy clears a previous provider warning once');
check(strtotime($recent['meta']['fetched_at']) === HS_BG_Heroes_Data::slice('top50', 'week')['fetched'], 'Recovery preserves the upstream sample time');
check(8 === HS_BG_Heroes_Sync::run()['unchanged'] && 1 === count($purged), 'An identical successful retry does not purge again');

// Coinciding imports can exhaust the shared quota at the same minute every hour.
HS_BG_Heroes_Sync::register();
$hourly = HS_BG_Heroes_Sync::HOOK;
$callback = $hooks[$hourly][0];
$next = $scheduled[$hourly] = time() + HOUR_IN_SECONDS;
$single = [];
$bookings = 0;
$responses = ['*' => new WP_Error('koloda_http_503')];
$callback();
check([] === $single, 'A recent snapshot waits for the next regular run');

$options[HS_BG_Heroes_Data::OPTION] = $snapshot;
$purged = [];
$requests = [];
$transients['hs_koloda_rate_limit'] = new WP_Error('koloda_http_429', 'Private error text', ['upstream_status' => 429, 'retry_after' => 900]);
$start = time();
$callback();
check(1 === count($requests), 'Stop the pass on a shared 429 without touching the seven remaining client cache entries');
check(1 === $bookings && $single[$hourly]['at'] >= $start + 900 && $single[$hourly]['at'] < $next, 'One delayed recovery respects the shared Retry-After');
check($next === $scheduled[$hourly] && [] === $purged && $snapshot === HS_BG_Heroes_Data::snapshot(), 'A rate limit changes neither the hourly schedule nor the visible snapshot');
$result = end($events['hs_bg_heroes_sync_result'])[0];
check(8 === $result['failed'] && 0 === $result['updated'] && !str_contains(json_encode($result), 'Private error text'), 'The cron result reports failures without upstream details');
$callback();
check(1 === $bookings, 'The same failure cannot book a second recovery');
$retry = $single[$hourly]['args'];
unset($single[$hourly]);
$callback(...$retry);
check([] === $single && [] === $purged, 'A second failure keeps the warning and cannot chain another recovery');
// Expire the client cooldown and let the next hourly job refresh seven slices.
$transients = [];
$responses = ['*' => $envelope($recent), 'TOP_50_PERCENT:LAST_7_DAYS' => new WP_Error('koloda_unavailable')];
$callback();
check(isset($single[$hourly]) && 1 === count($purged), 'Only a missing or overdue slice needs recovery after a partial refresh');
$requests = [];
$responses = ['*' => $envelope($recent)];
unset($single[$hourly]);
$callback(...$retry);
check(1 === count($requests) && 'TOP_50_PERCENT' === $requests[0][1]['mmr'] && 'LAST_7_DAYS' === $requests[0][1]['period'], 'Recovery skips the seven already refreshed samples');
check(2 === count($purged) && 8 === count(array_filter(HS_BG_Heroes_Data::snapshot()['slices'], static fn($s) => $s['fetched'] === strtotime($recent['meta']['fetched_at']))), 'All eight samples recover with the real provider date');
$requests = [];
$callback(...$retry);
check([] === $requests && [] === $single && 2 === count($purged), 'A late retry does nothing after recovery');

// A later shared limit applies to a previous failed slice even when the rate-limited sample is recent.
unset($options[HS_BG_Heroes_Data::OPTION]['slices']['all:week']);
$responses = ['ALL:LAST_7_DAYS' => new WP_Error('koloda_http_503'), '*' => new WP_Error('koloda_http_429', '', ['retry_after' => HOUR_IN_SECONDS])];
$callback();
check([] === $single, 'A limit later in the pass supersedes the earlier 503 retry delay');
$responses = ['ALL:LAST_7_DAYS' => new WP_Error('koloda_http_503'), '*' => $envelope($recent)];
$callback();
check(isset($single[$hourly]) && 2 === count($purged), 'A 503 on a missing slice gets one deferred attempt without invalidating unchanged slices');
unset($single[$hourly]);

$options[HS_BG_Heroes_Data::OPTION] = $snapshot;
$requests = [];
$responses = ['*' => $envelope($recent), 'TOP_50_PERCENT:LAST_7_DAYS' => new WP_Error('koloda_http_429', '', ['retry_after' => 600])];
$callback();
$result = end($events['hs_bg_heroes_sync_result'])[0];
check(3 === count($requests) && 2 === $result['updated'] && 6 === $result['failed'], 'A mid-pass limit keeps completed samples and stops all further client requests');
check(isset($single[$hourly]) && 3 === count($purged), 'A partial save invalidates the page once and schedules one recovery');
unset($single[$hourly]);
$options[HS_BG_Heroes_Data::OPTION] = $snapshot;
foreach (['koloda_disabled', 'koloda_http_401', 'koloda_http_403', 'koloda_invalid_request'] as $code) {
    $responses = ['*' => new WP_Error($code)];
    $callback();
    check([] === $single, 'No retries on an administrative switch or a permanent request failure');
}
$responses = ['*' => new WP_Error('koloda_http_429', '', ['retry_after' => HOUR_IN_SECONDS])];
$callback();
check([] === $single, 'A cooldown lasting until the next regular run needs no extra event');
$responses = ['*' => $envelope($recent)];
$discard_write = false;
$callback();
unset($discard_write);
check(isset($single[$hourly]) && end($events['hs_bg_heroes_sync_result'])[0]['write_failed'], 'A discarded write is visible and gets one recovery chance');
$transients['hs_bg_heroes_sync_lock'] = time();
$requests = [];
$callback(...$retry);
check([] === $requests && 'locked' === end($events['hs_bg_heroes_sync_result'])[0]['skipped'], 'Recovery respects an in-progress import');
unset($transients['hs_bg_heroes_sync_lock']);
$options[HS_BG_Heroes_Page::DISABLE_OPTION] = true;
$callback(...$retry);
check([] === $requests && [] === $single && !isset($scheduled[$hourly]), 'Switching off before the retry clears both bookings without a request');

echo "PASS\n";
