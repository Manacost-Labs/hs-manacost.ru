<?php
// Hearthstone expansions page: data and files, markup, routing, tag links, cache purge and SEO, with WordPress doubles.
declare(strict_types=1);

define('ABSPATH', '/');

$options = [];
$purged = [];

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
class WP_Term { public function __construct(public int $term_id, public string $slug, public string $taxonomy = 'post_tag', public int $count = 1) {} }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function add_filter($hook, $callback, ...$rest) { $GLOBALS['hooks'][$hook][] = $callback; return true; }
function add_action($hook, $callback, ...$rest) { $GLOBALS['hooks'][$hook][] = $callback; return true; }
// Like core: existing entities are not encoded twice.
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8', false); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8', false); }
function esc_url($url) { return preg_match('#^(https://|/)#', (string) $url) ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8', false) : ''; }
function home_url($path = '') { return 'https://' . ($GLOBALS['home_host'] ?? 'hs-manacost.ru') . $path; }
function plugin_dir_url($file) { return str_replace(dirname(__DIR__, 2) . '/wordpress/mu-plugins', 'https://hs-manacost.ru/wp-content/mu-plugins', dirname($file)) . '/'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_unslash($value) { return $value; }
function rocket_clean_files($urls) { $GLOBALS['purged'][] = $urls; }
/** Tags of the site double: slug => [id, post count]. get_terms answers like core with slug and hide_empty. */
function get_terms($args) {
    $GLOBALS['term_queries'][] = $args;
    $terms = [];
    foreach ($GLOBALS['tags'] as $slug => [$id, $count]) {
        if (in_array($slug, (array) $args['slug'], true) && (!$args['hide_empty'] || $count > 0)) {
            $terms[] = new WP_Term($id, $slug, 'post_tag', $count);
        }
    }
    return $terms;
}
function get_term_link($term) { return 'https://hs-manacost.ru/tag/' . $term->slug . '/'; }
function get_term($id, $taxonomy) {
    foreach ($GLOBALS['tags'] as $slug => [$tag_id, $count]) {
        if ($tag_id === $id) {
            return new WP_Term($id, $slug, $taxonomy, $count);
        }
    }
    return null;
}
final class Redirected extends RuntimeException {}
function wp_safe_redirect($location, $status = 302) { throw new Redirected($status . ' ' . $location); }
function status_header($code) { $GLOBALS['status'] = $code; }
function check($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }

$base = dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-expansions/';
foreach (['data', 'render', 'page', 'seo'] as $part) {
    require $base . $part . '.php';
}
$GLOBALS['tags'] = ['kataklizm' => [2409, 112], 'temnaya-imperiya' => [4111, 0], 'vedmin-les' => [2042, 86]];

// ---------- Data and files ----------
$sets = HS_Expansions_Data::sets();
check(count($sets) === 39, 'Thirty-nine sets: ' . count($sets));
check(count(array_unique(array_column($sets, 'slug'))) === 39 && count(array_unique(array_column($sets, 'name'))) === 39, 'Slugs and names are unique');
$dates = array_column($sets, 'date');
$sorted = $dates;
rsort($sorted);
check($dates === $sorted, 'Newest first');
check($sets[0]['slug'] === 'reign-of-the-black-empire' && $sets[0]['date'] === '2026-10-20' && end($sets)['slug'] === 'naxxramas' && end($sets)['date'] === '2014-07-22', 'From Reign of the Black Empire back to Naxxramas');
$years = array_keys(HS_Expansions_Data::YEARS);
foreach ($sets as $set) {
    check(1 === preg_match('/^[a-z0-9-]+$/D', $set['slug']), 'Plain file slug: ' . $set['slug']);
    check(isset(HS_Expansions_Data::KINDS[$set['kind']]), 'Known kind: ' . $set['slug']);
    check(in_array($set['year'], $years, true), 'Known year group: ' . $set['slug']);
    // A set's year group is its release year, except January sets, which close the previous Hearthstone year,
    // and the first two years, shown together.
    $released = (int) substr($set['date'], 0, 4);
    $expected = $released <= 2015 ? 2015 : ((int) substr($set['date'], 5, 2) === 1 ? $released - 1 : $released);
    check($set['year'] === $expected, 'Year group of ' . $set['slug']);
    check('' === $set['tag'] || 1 === preg_match('/^[a-z0-9-]+$/D', $set['tag']), 'Plain tag slug: ' . $set['slug']);
    foreach (['art' => 'art', 'logo' => 'logos'] as $key => $dir) {
        $file = $base . $dir . '/' . $set['slug'] . '.webp';
        $size = is_file($file) ? getimagesize($file) : false;
        check(is_array($size) && $size['mime'] === 'image/webp', "WebP $key of " . $set['slug']);
        check([$size[0], $size[1]] === $set[$key], "Recorded $key size matches the file: " . $set['slug']);
        check(filesize($file) <= 80 * 1024, "$key of " . $set['slug'] . ' stays light: ' . filesize($file));
    }
}
check(count(glob($base . 'art/*.webp')) === 39 && count(glob($base . 'logos/*.webp')) === 39, 'No orphaned image files');
check(array_count_values(array_column($sets, 'kind')) === ['expansion' => 34, 'adventure' => 5], 'Thirty-four expansions and five adventures');
check(HS_Expansions_Data::day('2026-03-17') === '17 марта 2026' && HS_Expansions_Data::day('2014-07-02') === '2 июля 2014', 'Russian release day');
check(HS_Expansions_Data::day('2026-13-01') === '' && HS_Expansions_Data::day('март') === '' && HS_Expansions_Data::day("2026-03-17\n") === '', 'Bad days print nothing');
$groups = HS_Expansions_Data::by_year();
check(array_keys($groups) === $years, 'Every year has sets, newest first');
check(array_column($groups[2019], 'slug') === ['galakronds-awakening', 'descent-of-dragons', 'saviors-of-uldum', 'rise-of-shadows'], "Galakrond's Awakening closes the Year of the Dragon");
check(count($groups[2015]) === 5, 'The first two years together');

// ---------- Tag links ----------
$GLOBALS['term_queries'] = [];
$links = HS_Expansions_Page::tag_links();
check(count($GLOBALS['term_queries']) === 1 && $GLOBALS['term_queries'][0]['taxonomy'] === 'post_tag' && $GLOBALS['term_queries'][0]['hide_empty'] === true, 'One tag query for the whole page');
check(count($GLOBALS['term_queries'][0]['slug']) === 38, 'Every named tag is asked for once (Rise of Shadows has none)');
check($links === ['kataklizm' => 'https://hs-manacost.ru/tag/kataklizm/', 'vedmin-les' => 'https://hs-manacost.ru/tag/vedmin-les/'], 'Links only to tags that exist and have posts: ' . json_encode($links));

// ---------- Markup ----------
$html = HS_Expansions_Render::page($links);
check(substr_count($html, '<li class="hs-exp-card">') === 39, 'One card per set');
check(substr_count($html, '<a class="hs-exp-card__in"') === 2 && substr_count($html, '<div class="hs-exp-card__in">') === 37, 'Only sets with a live tag are links');
check(str_contains($html, '<a class="hs-exp-card__in" href="https://hs-manacost.ru/tag/kataklizm/">'), 'Cataclysm links to its tag');
check(!str_contains($html, 'temnaya-imperiya'), 'A tag without posts is not linked');
check(substr_count($html, '<h1') === 1 && str_contains($html, '<h1 class="hs-exp-band__title">Дополнения Hearthstone</h1>'), 'One page heading');
check(substr_count($html, '<section class="hs-exp-year"') === 12 && substr_count($html, '<h2 class="hs-exp-year__title"') === 12, 'Twelve year sections');
check(substr_count($html, '<h3 class="hs-exp-card__name">') === 39, 'Every set is a heading');
check(str_contains($html, 'id="god-2026"') && str_contains($html, '<a href="#god-2026">2026</a>') && str_contains($html, '<a href="#god-2015">2014–2015</a>'), 'Year links lead to the sections');
check(str_contains($html, 'Год Скарабея <span class="hs-exp-year__span">2026</span>'), 'Year title');
check(str_contains($html, 'alt="Затерянный город Ун&#039;Горо"'), 'Logo alt is the escaped set name');
check(str_contains($html, '<time class="hs-exp-card__date" datetime="2026-03-17">17 марта 2026</time>'), 'Machine-readable release day');
check(str_contains($html, '<span class="hs-exp-card__kind">Приключение</span><time class="hs-exp-card__date" datetime="2020-01-21">'), 'Adventure kind');
check(str_contains($html, '<b>34</b> дополнения') && str_contains($html, '<b>5</b> приключений') && str_contains($html, 'с <b>2014</b> года'), 'Counts in the band');
check(str_contains($html, 'src="https://hs-manacost.ru/wp-content/mu-plugins/hs-expansions/art/cataclysm.webp" alt="" width="520" height="320"'), 'Art from the plugin folder, decorative, with its size');
preg_match_all('/<img [^>]*>/', $html, $images);
check(count($images[0]) === 78, 'Art and logo for every set');
$eager = array_filter($images[0], static fn($img) => str_contains($img, 'loading="eager" data-no-lazy="1"'));
$lazy = array_filter($images[0], static fn($img) => str_contains($img, 'loading="lazy"') && !str_contains($img, 'data-no-lazy'));
check(count($eager) === 6 && count($lazy) === 72, 'The first row loads at once, the rest lazily');
check(array_keys($eager) === [0, 1, 2, 3, 4, 5], 'The eager images are the first three cards');
check(!preg_match('/<img(?![^>]*\bwidth="\d+")(?![^>]*\bheight="\d+")/', $html), 'Every image has its size');
check(!str_contains($html, 'http://') && !preg_match('#https://(?!hs-manacost\.ru/)#', $html), 'Nothing from another host');
check(str_starts_with($html, '<main id="hs-expansions" class="hs-exp">') && str_ends_with($html, '</main>'), 'One scoped page block');
check(HS_Expansions_Render::lead_art() === ['url' => 'https://hs-manacost.ru/wp-content/mu-plugins/hs-expansions/art/reign-of-the-black-empire.webp', 'width' => 520, 'height' => 320], 'The newest art is the preloaded image');
$plain = HS_Expansions_Render::card(['slug' => 'cataclysm', 'name' => '<b>Катаклизм</b>', 'kind' => 'unknown', 'date' => 'x', 'art' => [1, 1], 'logo' => [1, 1]], 'javascript:alert(1)', false);
check(str_contains($plain, 'alt="&lt;b&gt;Катаклизм&lt;/b&gt;"') && str_contains($plain, '<a class="hs-exp-card__in" href="">') && !str_contains($plain, 'javascript'), 'Names are escaped and an unsafe link is emptied');

// ---------- Routing ----------
global $wp_query;
$wp_query = new WP_Query();
check(HS_Expansions_Page::matches('/expansions/') && HS_Expansions_Page::matches('/expansions') && !HS_Expansions_Page::matches('/expansions/x/') && !HS_Expansions_Page::matches('/expansions//'), 'Route pattern');
$_SERVER['REQUEST_URI'] = '/expansions/?utm_source=vk';
check(HS_Expansions_Page::request(['name' => 'expansions']) === ['hs_expansions' => 1], 'The path becomes the page');
$_SERVER['REQUEST_URI'] = '/tag/kataklizm/';
check(HS_Expansions_Page::request(['tag' => 'kataklizm', 'hs_expansions' => 1]) === ['tag' => 'kataklizm'], 'Other paths are left alone, the private var is dropped');
check(!HS_Expansions_Page::current(), 'Not current on other pages');
$wp_query->vars['hs_expansions'] = 1;
HS_Expansions_Page::parse_query($wp_query);
check(!$wp_query->is_home && !$wp_query->is_404 && !$wp_query->is_archive && HS_Expansions_Page::current(), 'The page query is neither home nor 404');
check(HS_Expansions_Page::posts_pre_query(null, $wp_query) === [] && HS_Expansions_Page::pre_handle_404(false, $wp_query) === true, 'No posts query and no 404');
check(HS_Expansions_Page::posts_pre_query(null, new WP_Query(false)) === null, 'Secondary queries run as usual');
$_SERVER['REQUEST_URI'] = '/expansions?utm_source=vk';
$_SERVER['QUERY_STRING'] = 'utm_source=vk';
try { HS_Expansions_Page::prepare(); check(false, 'Redirect expected'); } catch (Redirected $redirect) { check($redirect->getMessage() === '301 /expansions/?utm_source=vk', 'Missing slash redirects permanently, campaign tags kept'); }
$_SERVER['REQUEST_URI'] = '/expansions/';
$_SERVER['QUERY_STRING'] = '';
HS_Expansions_Page::prepare();
check($GLOBALS['status'] === 200 && substr_count(HS_Expansions_Page::body(), '<li class="hs-exp-card">') === 39, 'The page is built with status 200');
check(HS_Expansions_Page::template('/theme/index.php') === $base . 'template.php', 'Own template');
check(HS_Expansions_Page::body_class(['home', 'blog', 'x']) === ['x', 'hs-expansions-page'], 'Body class of the page');
check(HS_Expansions_Page::native_lazyload(false) === true && HS_Expansions_Page::above_the_fold(true) === false, "Native lazy loading, no WP Rocket image pass");
$rocketHead = '<link rel="preload" data-rocket-preload as="image" href="/x.webp" fetchpriority="high"><link rel="preload" as="font" href="/f.woff2" data-rocket-preload>';
check(HS_Expansions_Page::drop_rocket_preloads($rocketHead) === '<link rel="preload" as="font" href="/f.woff2" data-rocket-preload>', "Only WP Rocket's image preloads are dropped");
ob_start();
HS_Expansions_Page::head();
check(trim((string) ob_get_clean()) === '<link rel="preload" as="image" href="https://hs-manacost.ru/wp-content/mu-plugins/hs-expansions/art/reign-of-the-black-empire.webp" fetchpriority="high">', 'The newest art is preloaded');
check(in_array('/wp-content/mu-plugins/hs-expansions/expansions.css', HS_Expansions_Page::exclude_style([]), true), 'Styles stay whole under used-CSS optimizers');

// ---------- Cache purge ----------
$GLOBALS['purged'] = [];
HS_Expansions_Page::tag_changed(2409);
check($GLOBALS['purged'] === [['https://hs-manacost.ru/expansions/', 'https://hs-manacost.com/expansions/']], 'Editing a set tag purges the page on both hosts');
$GLOBALS['tags']['kolody-ungoro'] = [1966, 36];
$GLOBALS['purged'] = [];
HS_Expansions_Page::tag_changed(1966);
HS_Expansions_Page::tag_editing(2409, 'category');
check($GLOBALS['purged'] === [], 'Other tags and other taxonomies leave the page cached');
HS_Expansions_Page::tag_editing(2409, 'post_tag');
check(count($GLOBALS['purged']) === 1, 'Renaming a set tag away from its slug purges before the edit');
$GLOBALS['purged'] = [];
HS_Expansions_Page::tag_deleted(2042, 1, new WP_Term(2042, 'vedmin-les'));
HS_Expansions_Page::tag_deleted(1966, 1, new WP_Term(1966, 'kolody-ungoro'));
HS_Expansions_Page::tag_deleted(1, 1, null);
check(count($GLOBALS['purged']) === 1, 'Deleting a set tag purges, other deletions do not');

// ---------- SEO ----------
check(HS_Expansions_Seo::title('x') === 'Все дополнения Hearthstone по годам — даты выхода | Манакост', 'Title');
check(HS_Expansions_Seo::document_title('x') === 'Все дополнения Hearthstone по годам — даты выхода | Манакост', 'Core title');
$description = HS_Expansions_Seo::description('x');
check(mb_strlen($description) <= 156 && str_contains($description, 'Hearthstone'), 'Description fits search results: ' . mb_strlen($description));
check(HS_Expansions_Seo::indexpilot_description('x', null) === $description, 'IndexPilot description');
check(HS_Expansions_Seo::canonical('https://hs-manacost.ru/') === 'https://hs-manacost.ru/expansions/' && HS_Expansions_Seo::indexpilot_canonical('https://hs-manacost.ru/', null) === 'https://hs-manacost.ru/expansions/', 'Self canonical');
$social = HS_Expansions_Seo::social(['og:title' => 'Манакост']);
check($social['og:image'] === 'https://hs-manacost.ru/wp-content/mu-plugins/hs-expansions/share.jpg' && $social['og:image:width'] === '1200' && $social['twitter:card'] === 'summary_large_image', 'Own social picture');
$share = getimagesize($base . 'share.jpg');
check($share[0] === 1200 && $share[1] === 630 && $share['mime'] === 'image/jpeg', 'The social picture is a 1200×630 JPEG');
$head = '<meta property="og:title" content="Манакост"><meta property="og:image" content="https://hs-manacost.ru/logo.png"><meta name="twitter:title" content="Манакост">';
$printed = HS_Expansions_Seo::social_head($head);
check(str_contains($printed, 'property="og:title" content="Все дополнения Hearthstone по годам — даты выхода | Манакост"') && str_contains($printed, 'content="https://hs-manacost.ru/wp-content/mu-plugins/hs-expansions/share.jpg">' . "\n" . '<meta property="og:image:alt" content="Дополнения Hearthstone">'), 'Social tags of the printed head point at this page');
final class Fixture_Graph {
    public array $added = [];
    public function __construct(public array $list) {}
    public function nodes() { return $this->list; }
    public function add($node) { $this->added[] = $node; }
}
$graph = new Fixture_Graph([['@type' => 'WebPage', '@id' => 'https://hs-manacost.ru/#webpage', 'url' => 'https://hs-manacost.ru/']]);
HS_Expansions_Seo::schema_graph($graph);
$types = array_column($graph->added, '@type');
check($types === ['BreadcrumbList', 'ItemList', 'ImageObject', 'CollectionPage'], 'Crumbs, the list, the picture and the page node: ' . json_encode($types));
$list = $graph->added[1];
check($list['numberOfItems'] === 39 && $list['itemListElement'][0]['name'] === 'Власть Темной Империи' && $list['itemListElement'][38]['position'] === 39, 'The list matches the page');
$node = $graph->added[3];
check($node['url'] === 'https://hs-manacost.ru/expansions/' && $node['mainEntity'] === ['@id' => 'https://hs-manacost.ru/expansions/#sets'] && $node['primaryImageOfPage'] === ['@id' => 'https://hs-manacost.ru/expansions/#primaryimage'], 'The page node describes this page');

// ---------- Switch ----------
$GLOBALS['options'][HS_Expansions_Page::DISABLE_OPTION] = 1;
check(!HS_Expansions_Page::current() && HS_Expansions_Seo::title('Как было') === 'Как было' && HS_Expansions_Seo::canonical('c') === 'c', 'Disabled page leaves other pages alone');
check(HS_Expansions_Page::drop_rocket_preloads($rocketHead) === $rocketHead, "Other pages keep WP Rocket's image preloads");
check(HS_Expansions_Page::native_lazyload(false) === false && HS_Expansions_Page::above_the_fold(true) === true, 'Site-wide WP Rocket choices elsewhere');
$_SERVER['REQUEST_URI'] = '/expansions/';
check(HS_Expansions_Page::request(['name' => 'expansions']) === ['name' => 'expansions'], 'Disabled page is not routed');
$graph = new Fixture_Graph([['@type' => 'WebPage', '@id' => 'https://hs-manacost.ru/#webpage', 'url' => 'https://hs-manacost.ru/']]);
HS_Expansions_Seo::schema_graph($graph);
check($graph->added === [], 'No schema changes elsewhere');

echo "PASS\n";
