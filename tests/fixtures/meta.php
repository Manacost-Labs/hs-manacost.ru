<?php
// The same validated snapshots as /archetypes/. No network or production assets in this fixture.
declare(strict_types=1);
define('ABSPATH', '/');
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
$options = $hooks = $purges = [];
// The meta slice endpoint: answers by format, or by format and mode, or null for an outage.
final class Manacost_Koloda_API {
    public static array $asked = [], $answers = [], $catalogues = [], $pages = [];
    public static function get(string $path, array $query, int $keep) {
        if ($path === '/v1/hsguru/archetypes') {
            check($query['period'] === 'past_30_days' && $query['has_decks'] === 'true' && !isset($query['q']), 'One monthly catalogue for all the rare archetypes');
            self::$pages[] = [$query['format'], $query['offset']];
            return self::$catalogues[$query['format']][$query['offset']] ?? new WP_Error();
        }
        check($path === '/v1/hsguru/meta/slice', 'Only the slice endpoint is read');
        self::$asked[] = $query;
        $answer = self::$answers[$query['format'] . ' ' . $query['mode']] ?? self::$answers[$query['format']] ?? null;
        if (null === $answer) { return new WP_Error(); }
        return ['data' => ['data' => ($answer['data'] ?? []) + $query, 'meta' => ['fetched_at' => $answer['at']]]];
    }
}
class WP_Error {}
function is_wp_error($error) { return $error instanceof WP_Error; }
/** Dimensions of the provider: value => has data beside the other filters. */
function dimensions(array $values) {
    return array_map(static fn($list) => array_map(static fn($value, $ready) => ['value' => $value, 'available' => $ready], array_keys($list), $list), $values);
}
function deck($name, $wr, $pop, $games) { return ['archetype' => $name, 'winrate' => $wr, 'games' => $games, 'popularity' => $pop, 'turns' => 9.1, 'duration_minutes' => 7.2, 'climbing_speed' => 0.4]; }
function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; $GLOBALS['autoload'][$key] = $autoload; return true; }
function wp_json_file_decode($file, $options = []) { return json_decode((string) file_get_contents($file), !empty($options['associative'])); }
function nocache_headers() { $GLOBALS['nocache'] = ($GLOBALS['nocache'] ?? 0) + 1; }
function add_filter($hook, $callback, $priority = 10, ...$args) { $GLOBALS['hooks'][$hook][$priority][] = $callback; }
function add_action(...$args) { add_filter(...$args); }
function get_option($key, $default = false) { $GLOBALS['reads'][$key] = ($GLOBALS['reads'][$key] ?? 0) + 1; return $GLOBALS['options'][$key] ?? $default; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function wp_upload_dir() { return ['baseurl' => '/wp-content/uploads']; }
function set_url_scheme($url) { return $url; }
function wp_unslash($value) { return $value; }
function wp_parse_url(...$args) { return parse_url(...$args); }
function home_url($path = '') { return 'https://fixture.invalid' . $path; }
function plugin_dir_url($file) { return 'https://fixture.invalid/wp-content/mu-plugins/' . basename(dirname($file)) . '/'; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return esc_html($text); }
function esc_url($text) { return esc_html($text); }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function apply_filters($hook, $value, ...$args) {
    // The one filter between the two sections; the page registers it in register().
    return 'hs_archetypes_page_item' === $hook ? HS_Meta_Archetypes::page_item($value, ...$args) : $value;
}
function sanitize_key($value) { return preg_replace('/[^a-z0-9-]/', '', $value); }
function wp_date($pattern, $timestamp) { return gmdate($pattern, $timestamp); }
function wp_strip_all_tags($text) { return strip_tags($text); }
function rocket_clean_files($urls) { $GLOBALS['purges'][] = $urls; }
function check($ok, $name) { if (!$ok) { fwrite(STDERR, "FAIL $name\n"); exit(1); } }
class MetaRedirect extends RuntimeException {}
function wp_safe_redirect($target, $status = 302) { throw new MetaRedirect($target, $status); }
function check_redirect($from, $to) {
    global $wp_query;
    $_SERVER['REQUEST_URI'] = $from;
    parse_str(parse_url($from, PHP_URL_QUERY) ?? '', $_GET);
    $wp_query = new class(HS_Meta_Page::request([])) {
        function __construct(private array $vars) {}
        function get($key) { return $this->vars[$key] ?? ''; }
    };
    try {
        HS_Meta_Page::prepare();
        check(false, "expected redirect for $from");
    } catch (MetaRedirect $redirect) {
        check($redirect->getCode() === 301 && $redirect->getMessage() === $to, "$from should redirect to $to");
    } finally {
        $_GET = [];
    }
}
function meta_sitemap() {
    return array_values(array_intersect(HS_Manacost_SEO_Sections_Sitemap::section_urls(), array_map('home_url', ['/meta/', '/meta/wild/'])));
}
$plugins = __DIR__ . '/../../wordpress/mu-plugins/';
require $plugins . 'hs-archetypes.php';
require_once $plugins . 'hs-card-tile/deck.php';
require $plugins . 'hs-soft-nav.php';
require $plugins . 'hs-card-library/render.php';
check(is_file($plugins . 'hs-meta.php'), 'meta module present');
require $plugins . 'hs-meta.php';
require $plugins . 'hs-manacost-seo-audit/class-sections-sitemap.php';
$renameHooks = ['edited_deck_archetype', 'hs_archetypes_lookup_updated'];
$registered = $hooks;
check(in_array(['HS_Meta_Page', 'pre_handle_404'], $hooks['pre_handle_404'][20], true), 'after Newspaper');
check($hooks['hs_archetypes_page_item'][10] === [['HS_Meta_Archetypes', 'page_item']], 'The archetype section asks for rare archetypes');
$tables = $hooks['hs_meta_table_paths'][10][0] ?? null;
check(is_callable($tables) && ['standard' => '/meta/', 'wild' => '/meta/wild/'] === $tables([]), 'Expose the public tables to report archives');
foreach (['hs_meta_disabled', 'hs_archetypes_disabled'] as $option) {
    $options[$option] = true;
    check([] === $tables([]), "Hide table links when $option is enabled");
    unset($options[$option]);
}
foreach (['/meta/' => 'standard', '/meta/wild/' => 'wild', '/standard/meta/' => 'standard',
          '/standard/meta/wild' => 'wild', '/META' => 'standard'] as $path => $format) {
    $_SERVER['REQUEST_URI'] = $path;
    check(HS_Meta_Page::request([])['hs_meta'] === $format, "route $path");
}
$_SERVER['REQUEST_URI'] = '/category/meta-game/';
check(HS_Meta_Page::request(['old']) === ['old'], 'leave unrelated paths alone');
foreach (['/meta/unknown/', '/meta/wild/unknown/', '/meta/wild/extra/path/', '/meta/brawl/'] as $path) {
    $_SERVER['REQUEST_URI'] = $path;
    check(HS_Meta_Page::request(['attachment' => 'unknown']) === ['error' => '404'], "404 for $path");
}
check_redirect('/META?rank=top&sort=invalid', '/meta/?rank=top');
check_redirect('/meta/?format=wild&period=week', '/meta/wild/?period=week');
check_redirect('/standard/meta/wild/', '/meta/wild/');
$_SERVER['REQUEST_URI'] = '/meta/';
$options['hs_meta_disabled'] = true;
check(HS_Meta_Page::request([]) === ['error' => '404'], 'disabled');
unset($options['hs_meta_disabled']);
$filters = HS_Meta_Data::selection(['class' => ['mage'], 'period' => 'invalid', 'rank' => 'bot', 'sort' => '../']);
check(HS_Meta_Page::url('standard', $filters) === '/meta/', 'allowlisted defaults');
$empty = HS_Meta_Data::view('standard', $filters);
check(!$empty['rows'] && $empty['failed'] && str_contains(HS_Meta_Render::page($empty), 'временно недоступна'), 'before sync');
check(!meta_sitemap(), 'no empty list in sitemap');
$hooks = [];
HS_Meta_Seo::register($empty, false);
check(isset($hooks['wp_robots'][1000][0]()['noindex']), 'empty list noindex');
check($hooks['indexpilot_canonical'][20][0]() === 'https://hs-manacost.ru/meta/', 'standard canonical');
check($hooks['indexpilot_own_url'][20][0]() === 'https://hs-manacost.ru/meta/', 'standard graph identity');
$items = [];
foreach ([['mage','Fire Mage','Огненный маг',55,3,200], ['druid','Ramp Druid','Рамп <Друид>',51,5,1200]] as [$class,$en,$name,$wr,$pop,$games]) {
    $slug = HS_Archetypes_Data::slug($en);
    $items[$slug] = compact('name', 'en', 'class', 'slug', 'games', 'wr', 'pop') + ['turns' => null, 'mins' => null, 'climb' => null];
    $raw[] = ['archetype' => $en, 'winrate' => $wr, 'games' => $games, 'popularity' => $pop, 'climbing_speed' => -0.5];
}
unset($raw[0]['climbing_speed']);
$options['hs_archetypes_index'] = ['version' => 2, 'formats' => ['wild' => ['items' => $items, 'patch' => 'patch_37']]];
$slice = HS_Archetypes_Data::parse_slice(['meta' => ['fetched_at' => '2026-12-10T01:00:00Z'],
    'data' => ['format' => 'wild', 'rank' => 'legend', 'period' => 'past_week', 'items' => $raw]], 'wild', 'legend');
$options[HS_Archetypes_Data::slice_option('wild', 'legend', 'week')] = $slice;
HS_Archetypes_Data::forget();
$args = ['rank' => 'legend', 'period' => 'week', 'sort' => 'popularity'];
$mages = HS_Archetypes_Data::rows('wild', 'legend', 'week', 'mage');
check(array_column($mages, 'class') === ['mage'], 'Class filtering during slice assembly');
check(count(HS_Archetypes_Data::rows('wild', 'legend', 'week')) === 2, 'Class filtering leaves shared slice intact');
$view = HS_Meta_Data::view('wild', HS_Meta_Data::selection($args));
check(array_column($view['rows'], 'class') === ['druid', 'mage'], 'sort by popularity');
foreach (['asc', 'desc'] as $order) {
    $sorted = HS_Meta_Data::view('wild', HS_Meta_Data::selection(['sort' => 'climb', 'order' => $order] + $args));
    check(array_column($sorted['rows'], 'climb') === [-0.5, null], "missing values last ($order)");
}
check_redirect('/standard/meta/wild/ramp-druid/', '/archetypes/wild/ramp-druid/');
check_redirect('/standard/meta/standard/ramp-druid/', '/meta/');
check_redirect('/standard/meta/wild/not-in-catalogue/', '/meta/wild/');
$options[HS_Archetypes_Assets::ART_OPTION] = [
    'sig' => ['wild:fire-mage' => 'EX1_001'],
    'files' => ['EX1_001' => ['at' => 42, 'avif' => true]],
];
$html = HS_Meta_Render::page($view);
check(!str_contains($html, '<ul class="hs-cat-head__stats"></ul>'), 'No empty stats in banner');
check(substr_count($html, 'class="hs-bar"') === 1 && str_contains($html, '<details class="hs-bar__more"><summary>'), 'One panel, the rare filters stay folded on phones');
preg_match_all('/<select name="([a-z]+)"/', $html, $lists);
check($lists[1] === ['rank', 'period', 'sort', 'vs', 'coin', 'region', 'data', 'min'], 'Lists of the panel form');
check(str_contains($html, '<option value="legend" selected') && str_contains($html, 'name="sort" value="popularity"') === false, 'The form shows the active choice');
check(str_contains($html, '/archetypes/wild/ramp-druid/') && str_contains($html, 'Рамп &lt;Друид&gt;'), 'link and escaping');
check(str_contains($html, 'data-hs-swap="meta"') && str_contains($html, 'data-hs-swap-nav'), 'soft navigation');
check(!preg_match('/hs_tooltip_img|hearthpulse|hsguru|[?&]format=|https:\/\/hs-manacost\.ru\/wp-content/i', $html), 'clean render');
check(str_contains($html, '/uploads/hs-archetypes/art/EX1_001-128.webp?ver=42') && str_contains($html, 'crests/mage.webp'), 'signature art and class crest');
check(str_contains($html, '/hs-manacost-category-archive/art/card-druid.webp') && str_contains($html, 'crests/druid.webp') && !str_contains($html, 'hs-arch-thumb--crest'), 'An archetype without its own art shows the hero of its class');
check($view['filters']['view'] === 'table' && str_contains($html, 'hm-table--popularity') && str_contains($html, 'hm-place'), 'An address that sorts opens the table');
// The tier list opens first: one letter per band of winrate, the same rows, no sorting left in its addresses.
$tierList = HS_Meta_Data::view('wild', HS_Meta_Data::selection(['rank' => 'legend', 'period' => 'week']));
$tiers = HS_Meta_Render::page($tierList);
check($tierList['filters']['view'] === 'tiers' && !str_contains($tiers, '<table'), 'Tier list by default');
check(preg_match_all('/hm-tier hm-tier--([a-z])/', $tiers, $letters) === 2 && $letters[1] === ['a', 'c'], 'Only tiers with archetypes, the best first');
check(strpos($tiers, 'Огненный маг') < strpos($tiers, 'Рамп') && str_contains($tiers, 'alt="Тир A"') && str_contains($tiers, '55–57%'), 'Archetypes under their letter');
check(str_contains($tiers, '/meta/wild/?view=table&amp;rank=legend&amp;period=week'), 'The table is the neighbouring button');
check(array_keys(HS_Meta_Data::tiers([['wr' => 57.0], ['wr' => 56.9], ['wr' => 52.0], ['wr' => 50.0], ['wr' => 49.9], ['wr' => null]])) === ['S', 'A', 'B', 'C', 'D'], 'Tier borders');
check(HS_Meta_Page::url('standard', HS_Meta_Data::selection(['view' => 'tiers', 'sort' => 'games'])) === '/meta/', 'A tier list keeps no order');
// Another column of the phone list starts with its own direction: names from A, numbers from the largest.
check(HS_Meta_Data::selection(['sort' => 'name'])['order'] === 'asc' && HS_Meta_Data::selection(['sort' => 'name', 'order' => 'desc'])['order'] === 'desc', 'Names run from A unless asked otherwise');
check(array_intersect_key(HS_Meta_Data::selection(['sort' => 'games-asc']), ['sort' => 1, 'order' => 1]) === ['sort' => 'games', 'order' => 'asc'], 'The list sends a direction with its column');
foreach (['asc', 'desc'] as $order) {
    parse_str((string) parse_url(HS_Meta_Page::url('standard', HS_Meta_Data::selection(['sort' => 'name', 'order' => $order])), PHP_URL_QUERY), $query);
    check(HS_Meta_Data::selection($query)['order'] === $order, "The address of names keeps its direction ($order)");
}
$rising = (new ReflectionMethod(HS_Meta_Render::class, 'controls'))->invoke(null, ['format' => 'standard', 'filters' => HS_Meta_Data::selection(['sort' => 'winrate', 'order' => 'asc']), 'options' => []]);
check((bool) preg_match('/<option value="winrate-asc"[^>]*selected/', $rising) && str_contains($rising, '<option value="games"') && !str_contains($rising, 'name="order"'), 'Another column does not inherit the direction');
$options[HS_Archetypes_Assets::ART_OPTION]['files']['EX1_001']['tile'] = true;
(new ReflectionProperty(HS_Archetypes_Assets::class, 'art'))->setValue(null, null);
check(str_contains(HS_Meta_Render::page($tierList), 'EX1_001-128.webp?ver=42 1x') && str_contains(HS_Meta_Render::page($tierList), 'EX1_001-256.webp?ver=42 2x'), 'Large portraits are sharp on dense screens');
foreach (['class' => 'mage', 'min' => '1000'] as $key => $value) {
    $filtered = HS_Meta_Data::view('wild', HS_Meta_Data::selection([$key => $value] + $args));
    check(array_column($filtered['rows'], 'class') === [$key === 'class' ? 'mage' : 'druid'], "filter $key");
}
$hooks = [];
HS_Meta_Seo::register($view, false);
check(!isset($hooks['wp_robots']), 'populated clean list can be indexed');
HS_Meta_Seo::register($view, true);
check(isset($hooks['wp_robots'][1000][0]()['noindex']), 'filtered noindex');
check($hooks['indexpilot_canonical'][20][0]() === 'https://hs-manacost.ru/meta/wild/', 'wild canonical');
check($hooks['indexpilot_own_url'][20][0]() === 'https://hs-manacost.ru/meta/wild/', 'wild graph identity');
$options[HS_Archetypes_Data::slice_option('wild', 'legend', 'patch')] = $slice;
HS_Archetypes_Data::forget();
$old = HS_Meta_Data::view('wild', HS_Meta_Data::selection(['rank' => 'legend']));
check(!$old['rows'], 'stale patch guard');
$options[HS_Archetypes_Data::slice_option('wild', 'diamond', 'patch')] = $slice;
HS_Archetypes_Data::forget();
check(!meta_sitemap(), 'stale or filtered slices cannot put a list in the sitemap');
foreach (['wild', 'standard'] as $format) {
    $options['hs_archetypes_index']['formats'][$format] = ['items' => $items, 'patch' => 'patch_37'];
    $options[HS_Archetypes_Data::slice_option($format, 'diamond', 'patch')] = ['period' => 'patch_37'] + $slice;
    HS_Archetypes_Data::forget();
    $expected = $format === 'wild' ? [home_url('/meta/wild/')] : [home_url('/meta/'), home_url('/meta/wild/')];
    check(meta_sitemap() === $expected, "sitemap after $format sync");
}
// A high raw win rate from a tiny sample must not lead the default table.
$key = HS_Archetypes_Data::slice_option('standard', 'diamond', 'patch');
$options[$key]['rows']['fire-mage']['pop'] = 0.0;
$options[$key]['rows']['ramp-druid']['pop'] = 0.5;
HS_Archetypes_Data::forget();
$default = HS_Meta_Data::view('standard', HS_Meta_Data::selection([]));
check(array_column($default['rows'], 'class') === ['druid'], 'only 0.5% and above by default');
check(str_contains(HS_Meta_Render::page($default), '<option value="100">Игр от 100'), '100 games is an explicit choice');
$manual = HS_Meta_Data::selection(['min' => '100']);
check(HS_Meta_Page::url('standard', $manual) === '/meta/?min=100', 'explicit minimum stays in URL');
check(array_column(HS_Meta_Data::view('standard', $manual)['rows'], 'class') === ['mage', 'druid'], 'manual minimum overrides popularity');
$options[$key]['rows']['ramp-druid']['pop'] = 0.49;
HS_Archetypes_Data::forget();
check(!HS_Meta_Data::view('standard', HS_Meta_Data::DEFAULTS)['rows'], 'never fall back to a tiny sample');
check(meta_sitemap() === [home_url('/meta/wild/')], 'no indexable page when every sample is tiny');
$options['hs_meta_disabled'] = true;
check(!meta_sitemap(), 'disabled lists excluded from sitemap');
unset($options['hs_meta_disabled']);
HS_Meta_Page::synced(['updated' => 0]);
check(!$purges, 'unchanged sync');
HS_Meta_Page::synced(['updated' => 1]);
$lists = [array_map('home_url', ['/meta/', '/meta/wild/'])];
check($purges === $lists, 'targeted purge');
foreach ($renameHooks as $event) {
    $purges = [];
    foreach ($registered[$event][10] ?? [] as $callback) { $callback(); }
    check($purges === $lists, "purge on $event");
}

// --- Filters of the slice endpoint ---------------------------------------------------
$api = Manacost_Koloda_API::class;
$choice = ['vs' => 'mage', 'coin' => 'second', 'region' => 'asia', 'data' => 'fresh', 'rank' => 'top100', 'period' => '6h', 'min' => '10'];
check(array_diff_assoc(HS_Meta_Data::selection($choice), HS_Meta_Data::DEFAULTS) == $choice, 'Every new filter is accepted');
foreach (['vs' => 'MAGE', 'coin' => 'on_coin', 'region' => ['EU'], 'data' => 'aggregated', 'rank' => 'top_100', 'period' => 'patch_99', 'min' => '99'] as $filter => $value) {
    check(HS_Meta_Data::selection([$filter => $value]) == HS_Meta_Data::DEFAULTS, "Unknown value of $filter is ignored");
}

// An outage before the first import: a message for people, nothing for search engines and caches.
$options['hs_meta_slices'] = [];
$outage = HS_Meta_Data::view('standard', HS_Meta_Data::selection($choice));
check($outage['failed'] && str_contains(HS_Meta_Render::page($outage), 'Статистика временно недоступна') && str_contains(HS_Meta_Render::page($outage), 'href="/meta/">Сбросить фильтры</a>'), 'An outage is not an empty sample');
check(!HS_Meta_Source::refresh() && !$options['hs_meta_slices'], 'An outage stores nothing');
function status_header($code) {}
/** Build a page as WordPress does: its markup and whether caches may keep it. */
function open_page(string $format, array $query = []): array {
    global $wp_query, $hooks;
    $_SERVER['REQUEST_URI'] = HS_Meta_Page::PATHS[$format] . ($query ? '?' . http_build_query($query) : '');
    $_GET = $query;
    $wp_query = new class($format) {
        function __construct(private string $format) {}
        function get($name) { return 'hs_meta' === $name ? $this->format : ''; }
    };
    $GLOBALS['nocache'] = 0;
    $hooks = [];
    HS_Meta_Source::forget(); // Another request.
    HS_Meta_Page::prepare();
    $_GET = [];
    $rocket = $hooks['do_rocket_generate_caching_files'][10][0] ?? null;
    check(($rocket === '__return_false') === ($GLOBALS['nocache'] === 1), 'Headers and WP Rocket agree on the cache');
    return ['html' => HS_Meta_Page::body(), 'cached' => $rocket === null];
}
$snapshot = $options[$key];
unset($options[$key]); // The archetype import has no Standard yet.
HS_Archetypes_Data::forget();
foreach (['wild' => ['vs' => 'mage'], 'standard' => []] as $format => $query) {
    $api::$asked = [];
    $page = open_page($format, $query);
    check(count($api::$asked) === 1, "An outage is asked about once ($format)");
    check(!$page['cached'] && str_contains($page['html'], 'временно недоступна'), "The message of an outage is not cached ($format)");
    check(!isset($transients['hs_meta_warm_standard']), 'A finished attempt frees the next one');
}

// The clean page of every format is stored with the import.
$now = strtotime('2026-12-30T10:00:00Z');
$at = static fn(int $time): string => gmdate('Y-m-d\TH:i:s\Z', $time);
$known = dimensions([
    'rank' => ['all' => true, 'diamond_to_legend' => true, 'top_100' => false, 'top_9000' => true],
    'period' => ['patch_37' => true, 'patch_36.6' => true, 'black_empire_ban' => true, 'black_empire' => true, 'brawl' => true, '' => false, 'past_3_hours' => false, 'past_week' => true],
    'coin' => ['any_player' => true, 'going_first' => true, 'on_coin' => false], 'opponent_class' => ['any' => true, 'MAGE' => true, 'DRUID' => false],
    'region' => ['any' => true, 'EU' => true, 'CN' => false], 'mode' => ['aggregated' => true, 'fresh' => true],
]);
$answer = static fn(int $time, array $decks): array => ['at' => $at($time), 'data' => ['available' => true, 'items' => $decks, 'dimensions' => $known]];
$decks = [deck('Fire Mage', 58, 12, 900), deck('Ramp Druid', 51, 9, 30), deck('STD Ramp Druid', 53, 3, 800), deck('XL Deckless Warlock', 56, 2, 700), deck('Tiny Rogue', 90, 0.1, 9), deck('', 50, 1, 500)];
foreach (['standard', 'wild'] as $format) { $api::$answers[$format] = $answer($now, $decks); }
// Before the hourly task: a page with a snapshot asks nobody, a page without one asks for itself alone.
$api::$asked = [];
check(str_contains(open_page('wild')['html'], 'Рамп') && !$api::$asked, 'The snapshot answers without a request');
$purges = [];
$transients['hs_meta_warm_standard'] = 1;
check(!open_page('standard')['cached'] && !$api::$asked && !$purges, 'A parallel visitor does not wait for the same answer');
unset($transients['hs_meta_warm_standard']);
$page = open_page('standard', ['class' => 'mage']);
check($page['cached'] && str_contains($page['html'], 'Огненный маг') && array_column($api::$asked, 'format') === ['standard'], 'The first visitor reads one slice');
check($purges === $lists && array_keys($options['hs_meta_slices']) === ['standard'], 'Pages kept without numbers are dropped once they arrive');
open_page('standard');
check(!HS_Meta_Source::warm('standard', HS_Meta_Data::DEFAULTS) && count($api::$asked) === 1, 'The next visitor reads the option');
check(!isset($options['hs_meta_slices']['standard']['options']['period']['']), 'A period without a name is skipped');
$options['hs_meta_slices'] = [];
$api::$answers['standard'] = ['at' => null, 'data' => ['available' => false, 'items' => [], 'dimensions' => $known]];
$purges = [];
$page = open_page('standard');
check(!$purges, 'An empty slice is not stored and purges nothing');
check($page['cached'] && str_contains($page['html'], 'Нет данных') && isset($hooks['wp_robots'][1000]) && !$options['hs_meta_slices'], 'A slice the source has not collected is empty, not an outage');
$api::$answers['standard'] = $answer($now, $decks);
$options[$key] = $snapshot;
HS_Archetypes_Data::forget();

$purges = [];
HS_Meta_Page::synced(['updated' => 0]);
check($purges === $lists && $autoload['hs_meta_slices'] === false, 'New numbers purge the lists and stay out of autoload');
check(array_map(static fn($slice) => count($slice['rows']), $options['hs_meta_slices']) === ['standard' => 4, 'wild' => 4], 'Rows without a name or below ten games are dropped');
HS_Meta_Page::synced(['updated' => 0]);
check($purges === $lists, 'The same numbers purge nothing');
$stored = $options['hs_meta_slices'];
foreach ([['wild', $answer($now - 60, $decks)], ['wild', null], ['wild', ['at' => $at($now + 60), 'data' => ['rank' => 'legend'] + $answer($now, $decks)['data']]], ['wild', ['at' => $at($now + 60), 'data' => ['available' => false] + $answer($now, [])['data']]]] as [$format, $bad]) {
    $api::$answers[$format] = $bad;
    check(!HS_Meta_Source::refresh() && $options['hs_meta_slices'] === $stored, 'An older, failed, foreign or empty answer keeps the stored numbers');
}
$api::$answers['wild'] = $answer($now, $decks);

// The newer source wins: the archetype snapshot is from 10 December here.
$api::$asked = [];
HS_Meta_Source::forget();
$reads = [];
$newer = HS_Meta_Data::view('standard', HS_Meta_Data::DEFAULTS);
HS_Meta_Render::page($newer);
check($reads['hs_meta_slices'] === 1, 'The option is read once for a page');
check($newer['fetched'] === $now && array_column($newer['rows'], 'en')[0] === 'Fire Mage' && !$api::$asked, 'A fresher slice replaces the snapshot without a request');
$options[$key]['fetched'] = $now + 60;
$options[$key]['rows']['ramp-druid']['pop'] = 5.0;
HS_Archetypes_Data::forget();
check(HS_Meta_Data::view('standard', HS_Meta_Data::DEFAULTS)['fetched'] === $now + 60, 'A fresher snapshot is not replaced');
check(array_column(HS_Meta_Data::view('standard', HS_Meta_Data::selection(['min' => '10']))['rows'], 'games') === [900, 700, 800, 30], 'Small samples come from the slice, the snapshot starts from a hundred');

// Another combination asks for exactly that slice; the threshold and the class do not split the cached answer.
$filtered = HS_Meta_Data::view('standard', HS_Meta_Data::selection(['class' => 'druid', 'min' => '20', 'period' => 'patch'] + $choice));
check($api::$asked === [['format' => 'standard', 'min_games' => '10', 'rank' => 'top_100', 'period' => 'patch_37', 'coin' => 'on_coin', 'opponent_class' => 'MAGE', 'region' => 'AP', 'mode' => 'fresh']], 'One request with the names of the provider');
check(array_column($filtered['rows'], 'games') === [800, 30], 'Class and threshold are applied to the slice');
$page = HS_Meta_Render::page($filtered);
foreach (['Топ-100', 'Против мага', 'Второй ход', 'Азия', 'Свежие данные'] as $fact) {
    check(str_contains(strstr($page, '<main', true), $fact), "$fact is named in the head");
}
check((bool) preg_match('/<details class="hs-bar__more" open>/', $page), 'Active rare filters are unfolded');
check(str_contains($page, 'name="class" value="druid"'), 'The form keeps the class');

// Values without data beside the other filters are visible and cannot be chosen; the active one always can.
$panel = HS_Meta_Render::page($newer);
foreach (['value="top100" disabled>Топ-100', 'value="3h" disabled>3 часа', 'value="second" disabled>Второй ход', 'value="druid" disabled>Против друида', 'value="china" disabled>Китай', 'value="mage">Против мага', 'value="fresh">Свежие данные'] as $option) {
    check(str_contains($panel, '<option ' . $option), "Option $option");
}
check(!preg_match('/<option[^>]* selected disabled/', $page) && str_contains($page, '<option value="top100" selected>'), 'The active choice is never disabled');
check(str_contains($panel, '<option value="patch_36.6">') && str_contains($panel, '<option value="black_empire_ban">') && str_contains($panel, '<option value="black_empire">Чёрная империя') && !str_contains($panel, 'value="brawl"') && !str_contains($panel, 'value="patch_37"'), 'Earlier patches and events follow the windows, the current one is not repeated');
check(true === $options['hs_meta_slices']['wild']['options']['period']['patch'], 'A nameless period of the provider is not the current patch');
check(HS_Meta_Data::selection(['period' => 'patch_36.6'])['period'] === 'patch_36.6', 'An earlier patch can be chosen');
$kept = $options['hs_meta_slices'];
$options['hs_meta_slices']['standard']['options']['rank']['all'] = false;
HS_Meta_Source::forget();
check(HS_Meta_Data::view('standard', HS_Meta_Data::DEFAULTS)['options']['rank']['all'], 'A rank of the snapshot can be chosen before the slice reaches it');
$options['hs_meta_slices'] = $kept;
HS_Meta_Source::forget();

// Every archetype leads to its page, also one with too few games for the catalogue.
$small = HS_Meta_Data::selection(['min' => '10']);
$paths = static fn(): array => array_column(HS_Meta_Data::view('standard', $small)['rows'], 'path', 'en');
$pages = ['Fire Mage' => '/archetypes/fire-mage/', 'XL Deckless Warlock' => '/archetypes/xl-deckless-warlock/', 'STD Ramp Druid' => '/archetypes/std-ramp-druid/', 'Ramp Druid' => '/archetypes/ramp-druid/'];
check(array_column($newer['rows'], 'path', 'en') === $pages, 'Pages of the archetypes');
$rare = $options['hs_meta_rare'];
check(array_keys($rare['standard']['rows']) === ['std-ramp-druid', 'xl-deckless-warlock'] && false === $autoload['hs_meta_rare'], 'Only archetypes outside the catalogue are kept, out of autoload');
/** Route an archetype address as WordPress does. */
function archetype_request(string $path): array {
    $_SERVER['REQUEST_URI'] = $path;
    return HS_Archetypes_Page::request(['attachment' => 'old']);
}
foreach (['standard' => '/archetypes/', 'wild' => '/archetypes/wild/'] as $format => $base) {
    check(array_values(archetype_request($base . 'xl-deckless-warlock/')) === ['detail', $format, 'xl-deckless-warlock'], "A rare archetype has a page ($format)");
}
check(archetype_request('/archetypes/no-such-deck/') === ['error' => '404'], 'An unknown archetype has none');
$item = HS_Archetypes_Data::page_item('standard', 'xl-deckless-warlock');
check($item['name'] === 'Ренатал Чернокнижник без колоды' && $item['class'] === 'warlock' && $item['games'] === 700 && $item['wr'] === 56.0, 'The page has its numbers');
check(!HS_Archetypes_Data::indexable(['games' => 5000] + $item) && HS_Archetypes_Data::indexable(HS_Archetypes_Data::page_item('standard', 'ramp-druid')), 'Only a page of the catalogue can be indexed');
check(!isset(HS_Archetypes_Data::items('standard')['xl-deckless-warlock']), 'The lists and the sitemap of the archetypes do not change');
$sections = [];
$detail = HS_Archetypes_Render::detail('standard', 'xl-deckless-warlock', $sections);
foreach (['<h1', 'Ренатал Чернокнижник без колоды', 'Все ранги', '30 дней', '>56,0%<', '>700<'] as $part) {
    check(str_contains($detail, $part), "The page of a rare archetype shows $part");
}
check(!$sections && !str_contains($detail, 'Патч 37') && !preg_match('/hearthpulse|hsguru|phoenix/i', $detail), 'It has no empty sections, foreign period or source name');
check(str_contains(HS_Archetypes_Render::detail('standard', 'ramp-druid', $sections), 'атч 37') && !str_contains(HS_Archetypes_Render::detail('standard', 'ramp-druid', $sections), '30 дней'), 'A page of the catalogue keeps its period');
$options['hs_meta_disabled'] = true;
check(archetype_request('/archetypes/xl-deckless-warlock/') === ['error' => '404'] && archetype_request('/archetypes/ramp-druid/')['hs_archetypes'] === 'detail', 'The switch of the meta removes its pages only');
unset($options['hs_meta_disabled']);
// A rare page can have real builds even if its archetype is absent from the patch catalogue.
$aggro = deck('Aggro DK', 62.5, 0, 152);
$api::$answers['standard'] = $answer($now, [...$decks, $aggro]);
$code = base64_encode(pack('C*', 0, 1, 2, 1, 241, 225, 4, 0, 15, ...[...range(1, 15), 0]));
$build = ['archetype' => 'Aggro DK', 'deck_code' => $code, 'class' => 'DK', 'games' => 28, 'win_rate' => 54.0];
$monthly = static fn(array $rows, int $count, string $period = 'past_30_days'): array => ['data' => [
    'criteria' => ['period' => $period], 'meta' => ['fetched_at' => $at($now), 'count' => $count], 'data' => $rows
]];
$monthlyRows = array_map(static fn($n) => ['archetype' => "Sample $n Mage", 'games' => 999, 'decks' => [$build]], range(1, 1500));
$monthlyRows[0]['archetype'] = 'XL Deckless Warlock';
$monthlyRows[1499] = ['archetype' => 'Aggro DK', 'games' => 999, 'decks' => [
    ['class' => 'mage'] + $build, ['deck_code' => 'bad'] + $build, $build, $build
]];
$offsets = [0, 20, ...range(40, 1440, 100)];
foreach ($offsets as $offset) {
    $api::$catalogues['standard'][$offset] = $monthly(array_slice($monthlyRows, $offset, $offset < 40 ? 20 : 100), 1500);
}
$purges = $api::$pages = [];
HS_Meta_Source::refresh();
$before = [$api::$asked, $api::$pages];
$item = HS_Archetypes_Data::page_item('standard', 'aggro-dk');
check(array_column($item['decks'] ?? [], 'code') === [$code] && $item['games'] === 152 && $item['wr'] === 62.5, 'Join the exact valid monthly builds only and keep the original statistics');
check($api::$pages === [...array_map(static fn($offset) => ['standard', (string) $offset], $offsets), ['wild', '0']], 'One paginated scan per format, independent of the number of rare pages');
check(empty(HS_Archetypes_Data::page_item('standard', 'xl-deckless-warlock')['decks']), 'No other archetype inherits the build');
$detail = HS_Archetypes_Render::detail('standard', 'aggro-dk', $sections);
check($sections['decks'] === 1 && str_contains($detail, $code) && str_contains($detail, '30 дней') && !HS_Archetypes_Data::indexable($item), 'Render a copyable rare deck without promoting the page into the catalogue');
check($before === [$api::$asked, $api::$pages] && $purges === [[home_url('/archetypes/aggro-dk/')]], 'No API on a page view and invalidate only changed deck pages');
$purges = [];
$last = $api::$catalogues['standard'][1440];
$api::$catalogues['standard'][1440] = $monthly([], 1500);
HS_Meta_Source::refresh();
check(!$purges && HS_Archetypes_Data::page_item('standard', 'aggro-dk')['decks'][0]['code'] === $code, 'An early empty page cannot retire builds');
$api::$catalogues['standard'][1440] = $last;
$api::$catalogues['standard'][0]['data']['meta']['count'] = 1501;
HS_Meta_Source::refresh();
check(!$purges && HS_Archetypes_Data::page_item('standard', 'aggro-dk')['decks'][0]['code'] === $code, 'Refuse an oversized partial catalogue');
$api::$catalogues['standard'][0]['data']['meta']['count'] = 1500;
$api::$catalogues['standard'][20] = $monthly([], 0, 'past_day');
HS_Meta_Source::refresh();
check(!$purges && HS_Archetypes_Data::page_item('standard', 'aggro-dk')['decks'][0]['code'] === $code, 'Keep prior builds when one page is for another period');
$api::$catalogues['standard'] = [0 => $monthly([], 0)];
HS_Meta_Source::refresh();
check(empty(HS_Archetypes_Data::page_item('standard', 'aggro-dk')['decks']) && $purges === [[home_url('/archetypes/aggro-dk/')]], 'A successful empty catalogue clears retired builds');
$api::$catalogues = [];
$api::$answers['standard'] = $answer($now, $decks);
// Both modes of the widest sample are read: the fresh one adds the decks of the last hours.
$api::$asked = [];
HS_Meta_Source::refresh();
check(array_map(static fn($query) => [$query['rank'], $query['period'], $query['mode'], $query['region'], $query['opponent_class']], array_slice($api::$asked, 2)) === array_merge(...array_fill(0, 2, [['all', 'past_30_days', 'aggregated', 'any', 'any'], ['all', 'past_30_days', 'fresh', 'any', 'any']])), 'The widest sample of every format');
$api::$answers['standard'] = null;
HS_Meta_Source::refresh();
check($options['hs_meta_rare'] === $rare && $paths() === $pages, 'An outage takes no page away');
$api::$answers['standard'] = $answer($now - 60, []);
HS_Meta_Source::refresh();
check($options['hs_meta_rare'] === $rare, 'Neither does an older or empty answer');
$api::$answers['standard'] = null;
$api::$answers['standard aggregated'] = $answer($now, array_slice($decks, 0, 3));
HS_Meta_Source::refresh();
check($options['hs_meta_rare'] === $rare, 'Nor an outage of the fresh mode alone');
$api::$answers['standard fresh'] = ['at' => null, 'data' => ['available' => false, 'items' => [], 'dimensions' => $known]];
HS_Meta_Source::refresh();
check(array_keys($options['hs_meta_rare']['standard']['rows']) === ['std-ramp-druid'], 'An empty fresh mode does not hold back the usual numbers');
unset($api::$answers['standard aggregated'], $api::$answers['standard fresh']);
$api::$answers['standard'] = $answer($now, $decks);
HS_Meta_Source::refresh();
unset($options['hs_meta_rare']);
HS_Meta_Source::forget();
check(array_filter($paths()) === ['Fire Mage' => '/archetypes/fire-mage/', 'Ramp Druid' => '/archetypes/ramp-druid/'], 'Before the first import a rare archetype is not a dead link');
$unlinked = HS_Meta_Data::view('standard', $small);
foreach (['XL Warlock' => 'Ренатал Чернокнижник', 'STD Warrior' => 'Воин', 'XL DK' => 'Ренатал Рыцарь смерти', 'XL Deckless Warlock' => 'Ренатал Чернокнижник без колоды', 'Drilling Rogue' => 'Drilling Rogue'] as $english => $name) {
    check(HS_Meta_Archetypes::find('wild', $english)['name'] === $name, "Name of $english");
}
foreach (['tiers', 'table'] as $look) {
    $markup = HS_Meta_Render::page(['filters' => ['view' => $look] + $unlinked['filters']] + $unlinked);
    check(str_contains($markup, 'Ренатал Чернокнижник без колоды') && !str_contains($markup, 'href=""') && !preg_match('/hearthpulse|hsguru|phoenix|потасов/iu', $markup), "No empty links or source names in $look");
}
$options['hs_meta_rare'] = $rare;
HS_Meta_Source::forget();
$hooks = [];
HS_Meta_Seo::register($unlinked, false);
$graph = new class { public array $nodes = []; function add($node) { $this->nodes[] = $node; } function nodes() { return []; } };
$hooks['indexpilot_schema_graph'][20][0]($graph);
check(array_column($graph->nodes[1]['mainEntity']['itemListElement'], 'url') === ['https://hs-manacost.ru/archetypes/fire-mage/', 'https://hs-manacost.ru/archetypes/ramp-druid/'], 'The graph lists archetypes with a page only');
check(meta_sitemap() === array_map('home_url', ['/meta/', '/meta/wild/']), 'Both lists are in the sitemap');

// The catalogue moves to the next balance change while the provider is down: old numbers are not the current patch.
foreach (['standard', 'wild'] as $format) { $options['hs_archetypes_index']['formats'][$format]['patch'] = 'patch_38'; }
HS_Archetypes_Data::forget();
HS_Meta_Source::forget();
$api::$answers = [];
check(!meta_sitemap(), 'A page about the previous patch leaves the sitemap');
$page = open_page('standard');
check(!$page['cached'] && str_contains($page['html'], 'временно недоступна') && !str_contains($page['html'], 'Огненный маг'), 'The previous patch is not shown as the current one');
$api::$answers['standard'] = $answer($now - 60, $decks);
$page = open_page('standard');
check($page['cached'] && str_contains($page['html'], 'Огненный маг') && $options['hs_meta_slices']['standard']['period'] === 'patch_38', 'The first numbers of the new patch replace the old ones, whatever their time');
echo "PASS\n";
