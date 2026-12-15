<?php
define( 'ABSPATH', __DIR__ );
function add_shortcode(...$args) {}
function add_filter( $hook, $callback, ...$args ) { $GLOBALS['filters'][ $hook ] = $callback; $GLOBALS['priorities'][ $hook ] = $args[0] ?? 10; }
function status_header( $code ) {}
class WP_Query {
    public function is_main_query() { return true; }
    public function get( $key ) { return 'hs_bg_strategies' === $key; }
}
function get_option( $name, $default ) { return $GLOBALS["options"][$name] ?? $default; }
function add_action( ...$args ) {}
function wp_unslash( $value ) { return $value; }
function sanitize_url( $value ) { return $value; }
function wp_json_file_decode( $file, $opts ) { return json_decode( file_get_contents( $file ), $opts["associative"] ); }
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-bg-strategies.php';
$root = '/battleground/strategies/';
foreach ( [ '', 'murloc-hand.html', 'mech-automaton.html?source=fs', 'undead-attack.html' ] as $suffix ) {
    $_SERVER['REQUEST_URI'] = $root . $suffix;
    $result = HS_BG_Strategies::request( [ 'error' => 404 ] );
    if ( empty( $result['hs_bg_strategies'] ) || isset( $result['error'] ) ) {
        throw new RuntimeException( $suffix );
    }
    if ( HS_BG_Strategies::canonical() !== 'https://hs-manacost.ru' . $root . explode( '?', $suffix )[0] ) {
        throw new RuntimeException( 'Wrong canonical' );
    }
}
foreach ( [ 'unknown.html', 'index.php', '../heroes/', 'murloc-hand.html/', 'a%2fb.html' ] as $suffix ) {
    $_SERVER['REQUEST_URI'] = $root . $suffix;
    if ( HS_BG_Strategies::request( [ 'hs_bg_strategies' => 1, 'p' => 42 ] ) !== [ 'p' => 42 ] ) {
        throw new RuntimeException( $suffix );
    }
}

$optimizers = [ 'rocket_delay_js_exclusions', 'perfmatters_delay_js_exclusions', 'rocket_rucss_external_exclusions', 'perfmatters_rucss_excluded_stylesheets' ];
if ( isset( $GLOBALS['filters']['pre_option_manacost_telegram_strip_hidden'] ) ) {
    throw new RuntimeException( 'Telegram must remain under the site-wide setting off this route' );
}
if ( array_intersect( $optimizers, array_keys( $GLOBALS['filters'] ) ) ) {
    throw new RuntimeException( 'Optimizer rules must stay local to the catalog' );
}
$wp_query = new WP_Query();
HS_BG_Strategies::prepare();
foreach ( $optimizers as $hook ) {
    $filter = $GLOBALS['filters'][ $hook ] ?? null;
    if ( ! $filter || [ 'existing', '/wp-content/mu-plugins/hs-bg-strategies/' ] !== $filter( [ 'existing' ] ) ) {
        throw new RuntimeException( 'Catalog filters and dynamic styles need ' . $hook );
    }
}

function wp_date($format, $time) { return gmdate($format, $time); }
function home_url($path = '') { return $GLOBALS['host'] . $path; }
function esc_url($url) { return htmlspecialchars($url, ENT_QUOTES); }
function expect_strategy($condition, $why) { if (!$condition) throw new RuntimeException($why); }
$primary = 'https://hs-manacost.ru';
$GLOBALS['host'] = $primary;
$map = $GLOBALS['filters']['robots_txt'] ?? null;
expect_strategy(is_callable($map), 'Missing strategy sitemap registration');
expect_strategy($GLOBALS['priorities']['robots_txt'] > 10000, 'Append after AIOSEO rebuilds robots.txt');
$robots = $map('User-agent: *', true);
expect_strategy(substr_count($map($robots, true), $primary . '/sitemap-bg-strategies.xml') === 1, 'One sitemap directive');
foreach (['https://test.hs-manacost.ru', 'https://hs-manacost.com'] as $host) {
    $GLOBALS['host'] = $host;
    expect_strategy($map('private', true) === 'private', 'No secondary sitemap');
}
$GLOBALS['host'] = $primary;
$GLOBALS['options']['blog_public'] = '0';
expect_strategy($map('private', true) === 'private', 'Respect blog_public');
$GLOBALS['options']['blog_public'] = '1';
expect_strategy($map('private', false) === 'private', 'Respect robots_txt');
$rows = HS_BG_Strategies::catalog()['rows'];
$urls = [$primary . $root];
foreach ($rows as $slug => $row) $urls[] = $primary . $root . $slug . '.html';
preg_match_all('~<loc>([^<]+)</loc>~', HS_BG_Strategies_SEO::sitemap_xml(), $matches);
expect_strategy($matches[1] === $urls, 'All canonical URLs only');
foreach (array_merge([''], array_keys($rows)) as $slug) {
    $_SERVER['REQUEST_URI'] = $root . ($slug ? $slug . '.html?source=fs' : '');
    HS_BG_Strategies::request([]);
    HS_BG_Strategies::prepare();
    $title = $GLOBALS['filters']['indexpilot_title']();
    $desc = $GLOBALS['filters']['indexpilot_description']();
    if ($slug) {
        expect_strategy(str_contains($title, $rows[$slug]['title']) && str_contains($title, 'Поля сражений'), 'Search title: ' . $title);
    } else {
        expect_strategy(str_starts_with($title, 'Сборки Полей сражений Hearthstone') && str_contains($title, 'декабрь 2026'), 'Title reflects bundled snapshot');
        expect_strategy(HS_BG_Strategies_SEO::listing_title(['hs'=>strtotime('2027-01-03 UTC')]) === 'Сборки Полей сражений Hearthstone — тир-лист, январь 2027', 'Use publication month, not request time');
    }
    expect_strategy(str_contains($desc, $slug ? $rows[$slug]['desc'] : 'Firestone'), 'Missing strategy details');
    $graph = [
        ['@type'=>'WebSite', '@id'=>$primary.'/#website', 'url'=>$primary.'/'],
        ['@type'=>'ImageObject', '@id'=>$primary.'/#primaryimage', 'url'=>'logo.png'],
        ['@type'=>'CollectionPage', '@id'=>$primary.'/#webpage', 'url'=>$primary.'/', 'name'=>$title, 'isPartOf'=>['@id'=>$primary.'/#website']],
    ];
    $result = HS_BG_Strategies_SEO::graph($graph);
    $url = HS_BG_Strategies::canonical();
    $nodes = array_column($result, null, '@id');
    $page = $nodes[$url.'#webpage'];
    expect_strategy($page['url'] === $url && $page['name'] === $title && $nodes[$primary.'/#website'] === $graph[0], 'Page identity');
    expect_strategy(str_ends_with($nodes[$page['primaryImageOfPage']['@id']]['url'], HS_BG_Strategies::BANNER), 'Strategy banner');
    $crumbs = $nodes[$page['breadcrumb']['@id']]['itemListElement'];
    expect_strategy(end($crumbs)['item'] === $url && count($crumbs) === ($slug ? 4 : 3), 'Breadcrumb trail');
    if (!$slug) {
        $items = $page['mainEntity']['itemListElement'];
        $expected = array_merge(...array_values(Manacost\BGStrategies\tiers($rows, 'hs')));
        expect_strategy(array_column($items, 'name') === array_column($expected, 'title'), 'Visible HSReplay order');
    } else {
        expect_strategy($page['@type'] === 'WebPage' && !isset($page['mainEntity']), 'No ranking on detail');
    }
    expect_strategy(HS_BG_Strategies_SEO::graph([$graph[0]]) === [$graph[0]], 'Unrelated graph intact');
}

// Exercise the JSON boundary as well as the graph, including the mirror's final rewrite.
class WP_HTML_Tag_Processor {
    public function __construct(public string $body) {}
    public function get_modifiable_text() { return $this->body; }
    public function set_modifiable_text($json) { $this->body = $json; }
}
function wp_json_encode($data, $flags = 0) { return json_encode($data, $flags); }
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function sanitize_text_field($value) { return $value; }
require dirname(__DIR__, 2) . '/wordpress/mu-plugins/manacost-domain-mirror.php';
$_SERVER['HTTP_HOST'] = 'hs-manacost.com';
$GLOBALS['host'] = 'https://hs-manacost.com';
$processor = new WP_HTML_Tag_Processor(json_encode(['@graph'=>$graph]));
HS_BG_Strategies_SEO::schema($processor);
$rewritten = Manacost_Domain_Mirror::rewrite_output($processor->body);
$nodes = json_decode($rewritten, true, 512, JSON_THROW_ON_ERROR)['@graph'];
expect_strategy(in_array($url.'#webpage', array_column($nodes, '@id'), true), 'Primary graph on mirror');
expect_strategy(!str_contains(json_encode($nodes), 'hs-manacost.com'), 'No mirror identifiers');

// Render the real listing with the same provider order as the interactive catalog.
function esc_html($text) { return htmlspecialchars($text, ENT_QUOTES); }
function esc_attr($text) { return esc_html($text); }
function disabled(...$args) {}
function plugin_dir_url($file) { return '/plugins/'; }
function get_header() {}
function get_footer() {}
class HS_BG_Timewarp_Page {
    public static function asset($file) { return '/tier/' . $file; }
}
$_SERVER['REQUEST_URI'] = $root;
HS_BG_Strategies::request([]);
$GLOBALS['options']['hs_bg_strategies_progress'] = ['patch'=>'37.2.1'];
ob_start();
require dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-bg-strategies/template.php';
$html = ob_get_clean();
expect_strategy(str_contains($html, '15-й сезон'), 'Season confirmed for patch family 37.2');
expect_strategy(str_contains($html, 'Патч 37.2.1'), 'Show the known patch');
expect_strategy(str_contains($html, '13.12.2026'), 'Preserve the editorial snapshot date');
expect_strategy(substr_count($html, 'class="build-notes"') === 6, 'Three highlighted builds per provider');
foreach (['hs', 'fs'] as $provider) {
    $ranked = array_merge(...array_values(Manacost\BGStrategies\tiers($rows, $provider)));
    foreach (array_slice($ranked, 0, 3, true) as $slug => $row) {
        $path = $root . $slug . '.html' . ($provider === 'fs' ? '?source=fs' : '');
        $names = array_map(fn($id) => HS_BG_Strategies::catalog()['cards'][$id]['name'], $row['sources'][$provider]['ids']);
        $article = explode('</article>', explode('href="' . $path . '"', $html, 2)[1], 2)[0];
        expect_strategy(str_contains($article, esc_html(implode(', ', $names))), 'Visible key cards for ' . $path);
        expect_strategy(str_contains($article, 'href="' . $path . '#overview"'), 'Example boards for ' . $path);
    }
}
foreach (['', '<bad>', '1..3', str_repeat('1', 30) . '.1'] as $invalid) {
    $GLOBALS['options']['hs_bg_strategies_progress'] = ['patch'=>$invalid];
    ob_start();
    Manacost\BGStrategies\render();
    expect_strategy(!str_contains(ob_get_clean(), '<li>Патч '), 'Omit missing or malformed patches');
}

$GLOBALS['options']['hs_bg_strategies_progress'] = ['patch'=>'38.0.0'];
ob_start();
Manacost\BGStrategies\render();
expect_strategy(!str_contains(ob_get_clean(), '15-й сезон'), 'Never infer season for a new patch family');
