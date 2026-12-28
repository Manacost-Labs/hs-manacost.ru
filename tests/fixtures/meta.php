<?php
// The same validated snapshots as /archetypes/. No network or production assets in this fixture.
declare(strict_types=1);
define('ABSPATH', '/');
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
$options = $hooks = $purges = [];
function add_filter($hook, $callback, $priority = 10, ...$args) { $GLOBALS['hooks'][$hook][$priority][] = $callback; }
function add_action(...$args) { add_filter(...$args); }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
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
function apply_filters($hook, $value) { return $value; }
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
    return array_values(array_intersect(HS_Manacost_SEO_Sections_Sitemap::section_urls(), [home_url('/meta/'), home_url('/meta/wild/')]));
}
$plugins = __DIR__ . '/../../wordpress/mu-plugins/';
require $plugins . 'hs-archetypes.php';
require $plugins . 'hs-soft-nav.php';
require $plugins . 'hs-card-library/render.php';
check(is_file($plugins . 'hs-meta.php'), 'meta module present');
require $plugins . 'hs-meta.php';
require $plugins . 'hs-manacost-seo-audit/class-sections-sitemap.php';
$renameHooks = ['edited_deck_archetype', 'hs_archetypes_lookup_updated'];
$registered = $hooks;
check(in_array(['HS_Meta_Page', 'pre_handle_404'], $hooks['pre_handle_404'][20], true), 'after Newspaper');
$tables = $hooks['hs_meta_table_paths'][10][0] ?? null;
check(is_callable($tables) && ['standard' => '/meta/', 'wild' => '/meta/wild/'] === $tables([]), 'Expose both public tables to report archives');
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
foreach (['/meta/unknown/', '/meta/wild/unknown/', '/meta/wild/extra/path/'] as $path) {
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
check(!$empty['rows'] && str_contains(HS_Meta_Render::page($empty), 'Нет данных'), 'before sync');
check(!meta_sitemap(), 'no empty list in sitemap');
$hooks = [];
HS_Meta_Seo::register($empty, false);
check(isset($hooks['wp_robots'][1000][0]()['noindex']), 'empty list noindex');
check($hooks['indexpilot_canonical'][20][0]() === 'https://hs-manacost.ru/meta/', 'standard canonical');
check($hooks['indexpilot_own_url'][20][0]() === 'https://hs-manacost.ru/meta/', 'standard graph identity');
$items = [];
foreach ([['mage','Fire Mage','Огненный маг',55,3,200], ['druid','Ramp Druid','Рамп <Друид>',51,5,1200]] as [$class,$en,$name,$wr,$pop,$games]) {
    $slug = HS_Archetypes_Data::slug($en);
    $items[$slug] = compact('name', 'en', 'class', 'slug', 'games', 'wr', 'pop');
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
check(!str_contains($html, '<details') && substr_count($html, 'class="hs-bar"') === 1, 'One open filter panel');
check(str_contains($html, '<select name="rank"') && str_contains($html, '<select name="period"') && str_contains($html, '<select name="min"') && str_contains($html, 'name="sort" value="popularity"') === false, 'Lists of the panel form');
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
$rising = (new ReflectionMethod(HS_Meta_Render::class, 'controls'))->invoke(null, 'standard', HS_Meta_Data::selection(['sort' => 'winrate', 'order' => 'asc']));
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
check($purges === [[home_url('/meta/'), home_url('/meta/wild/')]], 'targeted purge');
foreach ($renameHooks as $event) {
    $purges = [];
    foreach ($registered[$event][10] ?? [] as $callback) { $callback(); }
    check($purges === [[home_url('/meta/'), home_url('/meta/wild/')]], "purge on $event");
}
echo "PASS\n";
