<?php
// No HTML is served by this fixture. Browser tests run on a disposable WordPress.
define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
function check($ok, $what) { if (!$ok) throw new RuntimeException($what); }
function add_filter($hook, $callback, $priority = 10, ...$args) { $GLOBALS['hooks'][$hook][] = $priority; $GLOBALS['callbacks'][$hook][] = $callback; }
function add_action(...$args) { add_filter(...$args); }
function do_action($hook, ...$args) {
    $GLOBALS['events'][$hook] = $args;
    foreach ($GLOBALS['callbacks'][$hook] ?? [] as $callback) $callback(...$args);
}
function home_url($path = '') { return 'https://' . ($GLOBALS['host'] ?? 'fixture.invalid') . $path; }
function esc_url($url) { return htmlspecialchars($url); }
function esc_attr($value) { return htmlspecialchars($value); }
function esc_html($value) { return htmlspecialchars($value); }
function sanitize_key($value) { return $value; }
function apply_filters($hook, $value) { return $value; }
function plugin_dir_url($file) { return 'http://127.0.0.1/wp-content/mu-plugins/' . basename(dirname($file)) . '/'; }
function wp_date($format, $time) { return gmdate($format, $time); }
function add_query_arg($args, $url) { return $url . ($args ? '?' . http_build_query($args) : ''); }
function rocket_clean_files($urls) { $GLOBALS['purges'][] = $urls; }
function wp_strip_all_tags($s) { return strip_tags($s); }
function wp_unslash($s) { return $s; }
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) {
    check(false === $autoload && str_starts_with($key, 'hs_matchups_'), 'Only owned, non-autoloaded snapshots');
    $GLOBALS['options'][$key] = $value;
    return true;
}
function get_transient($key) { return $GLOBALS['lock'] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['lock'] = $value; }
function delete_transient($key) { unset($GLOBALS['lock']); }
function is_wp_error($result) { return false; }
function wp_clear_scheduled_hook($hook) { $GLOBALS['cleared'] = $hook; }
class Manacost_Koloda_API {
    public static function get($path, ...$args) {
        $GLOBALS['calls'][] = $path;
        return ['data' => $GLOBALS['body'], 'stale' => $GLOBALS['stale'] ?? false];
    }
}
$dir = dirname(__DIR__, 2) . '/wordpress/mu-plugins/';
require $dir . 'hs-soft-nav.php';
require $dir . 'hs-archetypes.php';
require $dir . 'hs-matchups.php';
check(in_array(20, $hooks['pre_handle_404'], true), 'After tagDiv');
foreach (['/matchups/' => 'standard', '/matchups/wild/' => 'wild', '/MATCHUPS' => 'standard'] as $url => $format) {
    $_SERVER['REQUEST_URI'] = $url;
    check(HS_Matchups_Page::request([]) === ['hs_matchups' => $format], 'Format in path');
}
foreach (['/standard/matchups/', '/wild/matchups/', '/article/'] as $url) {
    $_SERVER['REQUEST_URI'] = $url;
    check(HS_Matchups_Page::request(['p' => 3]) === ['p' => 3], 'Unrelated route');
}
$_SERVER['REQUEST_URI'] = '/matchups/extra/';
check(HS_Matchups_Page::request([]) === ['error' => '404'], 'Unknown subpath');
$body = ['state' => 'ok', 'fetched_at' => gmdate('c', time() - 1800), 'data' => ['tables' => [[
    'headers' => ['Winrate', 'Archetype', 'Frost Mage', 'Shadow Priest'],
    'rows' => [['20%', '8%'], ['48', 'Shadow Priest', '35.2', '50'], ['52', 'Frost Mage', '', '64.8']],
]]]];
$defaults = HS_Matchups_Page::selection('standard', ['period' => 'day', 'min_games' => '1000']);
check(!isset($defaults['period']) && !isset($defaults['min_games']), 'Unsupported sample filters removed');
// Only the sitemap and purge assertions need the real hostnames as input.
$host = 'hs-manacost.ru';
check(HS_Matchups_Seo::robots_txt('', true) === '', 'No sitemap before first import');
$catalogue = ['frost-mage' => ['slug' => 'frost-mage', 'games' => 1], 'shadow-priest' => ['slug' => 'shadow-priest', 'games' => 0]];
$options[HS_Archetypes_Data::OPTION] = ['formats' => ['standard' => ['items' => $catalogue], 'wild' => ['items' => array_slice($catalogue, 0, 1)]]];
HS_Archetypes_Data::forget();
check(HS_Matchups_Sync::run()['updated'] === 3, 'Three published matrices');
check($events['hs_matchups_sync_result'][0]['unmatched'] === 1, 'One dropped Wild name, counted once per matrix');
$view = HS_Matchups_Data::view('standard', $defaults);
check(count($view['items']) === 2 && $view['pop']['frost-mage'] === 20.0 && $view['totals']['frost-mage'] === 52.0, 'Only rank-native numbers');
// WP Rocket handles inline backgrounds independently of native image lazy loading.
require_once __DIR__ . '/../../wordpress/plugins/wp-rocket/inc/Dependencies/RocketLazyload/Image.php';
$view['items']['frost-mage'] += ['name' => 'Фрост Маг', 'class' => 'mage'];
$view['items']['shadow-priest'] += ['name' => 'Жрец Тьмы', 'class' => ''];
$html = HS_Matchups_Render::page('standard', $defaults, $view);
check(!str_contains($html, '<ul class="hs-cat-head__stats"></ul>'), 'No empty stats in banner');
$control = '<span style="background-image:url(/control.webp)"></span>';
$input = $html . $control;
$optimized = (new WP_Rocket\Dependencies\RocketLazyload\Image())->lazyloadBackgroundImages($input, $input);
check(str_contains($optimized, 'data-bg="/control.webp"'), 'WP Rocket rewrites an unprotected background');
check(substr_count($html, '/crests/mage.webp') === 3 && substr_count($html, 'hs-arch-crest--none') === 3, 'Crests on both axes and mobile');
check(str_starts_with($optimized, $html), 'WP Rocket leaves the complete matchup markup unchanged');
$view['items']['shadow-priest']['class'] = '../unknown';
check(HS_Matchups_Render::page('standard', $defaults, $view) === $html, 'Unknown classes use the same fallback');
check(str_contains($html, 'data-initial="Ж"'), 'Cyrillic initial without a class');
check(!str_contains($html, 'class="mu-pages"'), 'No paging for a single window');
$large = $view;
for ($i = 3; $i <= 43; ++$i) {
    $slug = 'deck-' . $i;
    $large['items'][$slug] = ['name' => "Колода $i", 'slug' => $slug, 'class' => 'mage'];
    $large['pop'][$slug] = $large['totals'][$slug] = 1.0;
}
$paged = HS_Matchups_Render::page('standard', ['group' => '4', 'row_group' => '2'] + $defaults, $large);
check(str_contains($paged, 'Ваш архетип · строки') && str_contains($paged, '21–40 из 43'), 'Row position');
check(str_contains($paged, 'Соперник · столбцы') && str_contains($paged, '31–40 из 43'), 'Column position');
foreach (['?group=4"', '?group=4&amp;row_group=3"', '?group=3&amp;row_group=2"', '?group=5&amp;row_group=2"'] as $query) {
    check(str_contains($paged, $query), "Independent previous and next links $query");
}
$last = HS_Matchups_Render::page('standard', ['group' => '5', 'row_group' => '3'] + $defaults, $large);
check(substr_count($last, '41–43 из 43') === 2 && str_contains($last, 'Колода 43'), 'Partial final windows');
check(!str_contains($last, 'group=6') && !str_contains($last, 'row_group=4'), 'No next link past last window');
check(count($purges) === 1 && count($purges[0]) === 4, 'Both routes on both hosts');
do_action('hs_archetypes_sync_result', ['updated' => 0]);
check(count($purges) === 1, 'Avoid purging unchanged catalogue');
do_action('hs_archetypes_sync_result', ['updated' => 1]);
check(count($purges) === 2 && $purges[0] === $purges[1], 'Catalogue invalidates both routes');
$map = 'Sitemap: https://hs-manacost.ru/sitemap-matchups.xml';
check(in_array(10010, $hooks['robots_txt'], true) && in_array([HS_Matchups_Seo::class, 'serve_sitemap'], $callbacks['parse_request'], true), 'Sitemap hooks');
check(substr_count(HS_Matchups_Seo::robots_txt($map, true), $map) === 1 && trim(HS_Matchups_Seo::robots_txt('', true)) === $map, 'Advertise once');
check(HS_Matchups_Seo::robots_txt('', false) === '', 'Private robots');
check(substr_count(HS_Matchups_Seo::sitemap_xml(), '<url>') === 1, 'Wild needs a displayable pair');
$options[HS_Archetypes_Data::OPTION]['formats']['wild']['items'] = $catalogue;
HS_Archetypes_Data::forget();
$xml = HS_Matchups_Seo::sitemap_xml();
foreach (['/matchups/', '/matchups/wild/'] as $path) check(str_contains($xml, '<loc>' . home_url($path) . '</loc>'), 'Canonical sitemap entry');
check(substr_count($xml, '<lastmod>') === 2 && !str_contains($xml, '/?'), 'Bare paths and update dates');
foreach (['hs-manacost.com', 'test.hs-manacost.ru'] as $host) {
    check(HS_Matchups_Seo::robots_txt('', true) === '' && HS_Matchups_Seo::sitemap_xml() === '', 'No sitemap on mirror or staging');
}
$host = 'hs-manacost.ru';
foreach (['hs_archetypes_disabled' => 1, 'hs_matchups_disabled' => 1, 'blog_public' => 0] as $option => $value) {
    $options[$option] = $value;
    check(HS_Matchups_Seo::robots_txt('', true) === '' && HS_Matchups_Seo::sitemap_xml() === '', 'No sitemap for ' . $option);
    unset($options[$option]);
}
unset($host);
$before = $options;
$first = $options['hs_matchups_standard_legend'];
check($first['rows']['frost-mage']['shadow-priest'] === 64.8, 'Column order differs from row order');
check($first['pop']['frost-mage'] === 20.0, 'Unlabelled share row');
check(!isset($first['rows']['frost-mage']['frost-mage']), 'No mirror');
check(HS_Matchups_Sync::run()['unchanged'] === 3 && $events['hs_matchups_sync_result'][0]['unmatched'] === 0, 'Recheck even unchanged snapshots after catalogue update');
$good = $body;
foreach (['stale', 'earlier', 'bad', 'empty', 'truncated', 'duplicate', 'wrong', 'missing'] as $case) {
    $body = $good;
    $body['fetched_at'] = gmdate('c', time() - 900);
    $stale = $case === 'stale';
    switch ($case) {
        case 'earlier': $body['fetched_at'] = gmdate('c', time() - 3600); break;
        case 'bad': $body['data']['tables'][0]['rows'][2][3] = 101; break;
        case 'empty': $body['data']['tables'] = []; break;
        case 'truncated': array_pop($body['data']['tables'][0]['rows']); break;
        case 'duplicate': $body['data']['tables'][0]['headers'][3] = 'Frost Mage'; break;
        case 'wrong': $body['data']['source_id'] = 'another'; break;
        case 'missing': unset($body['fetched_at']); break;
    }
    check(HS_Matchups_Sync::run()['failed'] === 3 && $options === $before && !isset($lock), $case);
}
$options['hs_matchups_disabled'] = 1;
$_SERVER['REQUEST_URI'] = '/matchups/';
check(HS_Matchups_Page::request([]) === ['error' => '404'], 'Disabled');
$total = count($calls);
HS_Matchups_Sync::run();
check(count($calls) === $total && $cleared === 'hs_matchups_sync', 'No fetch when disabled');
echo "PASS\n";
