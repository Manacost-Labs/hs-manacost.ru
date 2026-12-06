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
class WP_Post { public function __construct(public int $ID, public string $post_name, public string $post_type = 'post', public string $post_status = 'publish') {} }
/** Posts of the site double: slug => status. get_posts answers like core with post_name__in and post_status. */
function get_posts($args) {
    $GLOBALS['post_queries'][] = $args;
    $posts = [];
    foreach ($GLOBALS['posts'] as $slug => $status) {
        if (in_array($slug, (array) $args['post_name__in'], true) && $status === $args['post_status'] && $args['post_type'] === 'post') {
            $posts[] = new WP_Post(count($posts) + 1, $slug, 'post', $status);
        }
    }
    return $posts;
}
function get_permalink($post) { return 'https://hs-manacost.ru/' . $post->post_name . '/'; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
/** Hook doubles record the callback, priority and accepted arguments, as core would use them. */
function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][$hook][] = [$callback, $priority, $args]; return true; }
function add_action($hook, $callback, $priority = 10, $args = 1) { return add_filter($hook, $callback, $priority, $args); }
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
function get_term_by($field, $value, $taxonomy) {
    check($field === 'term_taxonomy_id' && $taxonomy === 'post_tag', 'Tags are looked up by term taxonomy id');
    return get_term($value - 100000, $taxonomy);
}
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
// ---------- Hooks ----------
$GLOBALS['hooks'] = [];
HS_Expansions_Page::register();
$hook = static function (string $name, string $method): array {
    foreach ($GLOBALS['hooks'][$name] ?? [] as [$callback, $priority, $args]) {
        if (is_array($callback) && $callback[1] === $method) {
            return [$priority, $args];
        }
    }
    return [];
};
// Newspaper's tagdiv_pre_handle_404 runs at 10 and answers false for URLs url_to_postid() resolves.
check($hook('pre_handle_404', 'pre_handle_404') === [20, 2], 'The 404 answer runs after tagDiv');
check($hook('template_redirect', 'prepare') === [1, 1] && $hook('template_include', 'template') === [100, 1], 'Built before SEO plugins, template after tdc_template_include');
check($hook('created_post_tag', 'tag_changed') === [10, 1] && $hook('edit_terms', 'tag_editing') === [10, 2] && $hook('edited_post_tag', 'tag_edited') === [10, 1], 'Tag creation and edits are watched');
check($hook('delete_post_tag', 'tag_deleted') === [10, 3] && $hook('edited_term_taxonomy', 'tag_counted') === [10, 2], 'Tag deletion (with the deleted copy) and post counts are watched');
check($hook('wp_after_insert_post', 'post_saved') === [10, 4] && $hook('deleted_post', 'post_deleted') === [10, 2], '«All cards» posts are watched, including scheduled publishing and deletion after the write');
foreach (['add_option_', 'update_option_', 'delete_option_'] as $prefix) {
    check($hook($prefix . 'hs_expansions_disabled', 'purge') === [10, 1], 'The switch purges: ' . $prefix);
}
check($hook('rocket_buffer', 'drop_rocket_preloads') === [18, 1] && $hook('wp_head', 'head') === [2, 1], "WP Rocket's preloads go after it adds them (17)");
check($hook('wp_head', 'head_start') === [PHP_INT_MIN + 1, 1] && $hook('indexpilot_schema_graph', 'schema_graph') === [20, 2], 'SEO hooks registered with the page');

$GLOBALS['tags'] = ['kataklizm' => [2409, 112], 'temnaya-imperiya' => [4111, 0], 'vedmin-les' => [2042, 86]];
$GLOBALS['posts'] = ['vse-karty-mini-nabora-otgoloski-beskonechnosti' => 'publish', 'vse-karty-tron-prilivov' => 'draft', 'kakaya-to-statya' => 'publish'];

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
check(count(glob($base . 'art/*.webp')) === 39 && count(glob($base . 'logos/*.webp')) === 39 && count(glob($base . 'mini/*.webp')) === 18 && count(glob($base . 'mini-logos/*.webp')) === 18, 'No orphaned image files');
check(count(glob($base . '*/*')) === 39 + 39 + 18 + 18, 'Nothing else in the image folders');
check(array_count_values(array_column($sets, 'kind')) === ['expansion' => 34, 'adventure' => 5], 'Thirty-four expansions and five adventures');
check(HS_Expansions_Data::day('2026-03-17') === '17 марта 2026' && HS_Expansions_Data::day('2014-07-02') === '2 июля 2014', 'Russian release day');
check(HS_Expansions_Data::day('2026-13-01') === '' && HS_Expansions_Data::day('март') === '' && HS_Expansions_Data::day("2026-03-17\n") === '', 'Bad days print nothing');
$groups = HS_Expansions_Data::by_year();
check(array_keys($groups) === $years, 'Every year has sets, newest first');
check(array_column($groups[2019], 'slug') === ['galakronds-awakening', 'descent-of-dragons', 'saviors-of-uldum', 'rise-of-shadows'], "Galakrond's Awakening closes the Year of the Dragon");
check(count($groups[2015]) === 5, 'The first two years together');
// Mini-sets and class sets: each belongs to an existing expansion and came out between it and the next set.
$extras = array_values(array_filter($sets, static fn($set) => null !== $set['extra']));
check(count($extras) === 18, 'Eighteen expansions have an extra set: ' . count($extras));
check(array_count_values(array_map(static fn($set) => $set['extra']['kind'], $extras)) === ['class' => 2, 'mini' => 16], 'Sixteen mini-sets and two class sets');
check($extras[0]['slug'] === 'escape-from-violet-hold' && end($extras)['slug'] === 'madness-at-the-darkmoon-faire', 'From Wanted back to Darkmoon Races');
foreach ($sets as $index => $set) {
    if (null === $set['extra']) {
        continue;
    }
    $extra = $set['extra'];
    check(isset(HS_Expansions_Data::EXTRA_KINDS[$extra['kind']]) && '' !== HS_Expansions_Data::day($extra['date']), 'Known kind and a real day: ' . $set['slug']);
    check($extra['date'] > $set['date'], 'An extra set comes after its expansion: ' . $set['slug']);
    check(0 === $index || $extra['date'] < $sets[$index - 1]['date'], 'An extra set comes before the next expansion: ' . $set['slug']);
    check(1 === preg_match('/^[a-z0-9-]+$/D', $extra['post']), 'Plain post slug: ' . $set['slug']);
    check('mini' === $extra['kind'] ? $extra['date'] < '2026-04-01' : $extra['date'] > '2026-04-01', 'Mini-sets until 2026, class sets after: ' . $set['slug']);
}
check(null === $sets[0]['extra'], 'Reign of the Black Empire has no extra set yet');
foreach ($extras as $set) {
    $file = $base . 'mini/' . $set['slug'] . '.webp';
    $size = is_file($file) ? getimagesize($file) : false;
    check(is_array($size) && $size['mime'] === 'image/webp' && [$size[0], $size[1]] === HS_Expansions_Data::MINI_ART, 'Mini-set art of ' . $set['slug']);
    check(filesize($file) <= 80 * 1024, 'Mini-set art of ' . $set['slug'] . ' stays light: ' . filesize($file));
    $logo = $base . 'mini-logos/' . $set['slug'] . '.webp';
    $size = is_file($logo) ? getimagesize($logo) : false;
    check(is_array($size) && $size['mime'] === 'image/webp' && [$size[0], $size[1]] === $set['extra']['logo'], 'Mini-set logo of ' . $set['slug'] . ' with its recorded size');
    check(filesize($logo) <= 80 * 1024, 'Mini-set logo of ' . $set['slug'] . ' stays light: ' . filesize($logo));
}
check(count(array_unique(array_map(static fn($set) => $set['extra']['post'], $extras))) === 18, 'One post per extra set');

// ---------- Tag links ----------
$GLOBALS['term_queries'] = [];
$links = HS_Expansions_Page::tag_links();
check(count($GLOBALS['term_queries']) === 1 && $GLOBALS['term_queries'][0]['taxonomy'] === 'post_tag' && $GLOBALS['term_queries'][0]['hide_empty'] === true, 'One tag query for the whole page');
check(count($GLOBALS['term_queries'][0]['slug']) === 38, 'Every named tag is asked for once (Rise of Shadows has none)');
check($links === ['kataklizm' => 'https://hs-manacost.ru/tag/kataklizm/', 'vedmin-les' => 'https://hs-manacost.ru/tag/vedmin-les/'], 'Links only to tags that exist and have posts: ' . json_encode($links));

// ---------- Markup ----------
$GLOBALS['post_queries'] = [];
$postLinks = HS_Expansions_Page::post_links();
check(count($GLOBALS['post_queries']) === 1 && $GLOBALS['post_queries'][0]['post_status'] === 'publish' && count($GLOBALS['post_queries'][0]['post_name__in']) === 18 && $GLOBALS['post_queries'][0]['numberposts'] === 18, 'One post query for every mini-card');
check($postLinks === ['vse-karty-mini-nabora-otgoloski-beskonechnosti' => 'https://hs-manacost.ru/vse-karty-mini-nabora-otgoloski-beskonechnosti/'], 'Links only to published «all cards» posts: ' . json_encode($postLinks));
$html = HS_Expansions_Render::page($links, $postLinks);
check(substr_count($html, '<li class="hs-exp-card') === 39 && substr_count($html, 'class="hs-exp-card__in"') === 39, 'One card per set');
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
check(str_contains($html, '<span class="hs-exp-card__kind">Приключение</span> <time class="hs-exp-card__date" datetime="2020-01-21">'), 'Adventure kind');
check(str_contains($html, '<b>34</b> дополнения') && str_contains($html, '<b>5</b> приключений') && str_contains($html, '<b>16</b> мини-наборов') && str_contains($html, 'с <b>2014</b> года'), 'Counts in the band');
check(substr_count($html, 'class="hs-exp-mini"') === 18 && substr_count($html, '<li class="hs-exp-card has-extra">') === 18, 'A mini-card under each card with an extra set');
check(substr_count($html, '<a class="hs-exp-mini" href="https://hs-manacost.ru/vse-karty-mini-nabora-otgoloski-beskonechnosti/">') === 1 && substr_count($html, '<div class="hs-exp-mini">') === 17, 'Only mini-cards with a published post are links');
check(str_contains($html, '<img class="hs-exp-mini__art" src="https://hs-manacost.ru/wp-content/mu-plugins/hs-expansions/mini/across-the-timeways.webp" alt="" width="800" height="308" decoding="async" loading="lazy">'), 'Mini-set art from the plugin folder, decorative');
check(1 === preg_match('#<span class="hs-exp-mini__badge"><img class="hs-exp-mini__logo" src="https://hs-manacost\.ru/wp-content/mu-plugins/hs-expansions/mini-logos/across-the-timeways\.webp" alt="Мини-набор" width="414" height="301" decoding="async" loading="lazy"></span>#u', $html), "The mini-set's own logo; its ribbon names the kind, so the kind is its text alternative");
check(str_contains($html, "<span class=\"hs-exp-mini__text\"><span class=\"hs-exp-mini__name\">«\u{2060}Эхо Бесконечности\u{2060}»</span>" . ' <time class="hs-exp-mini__date" datetime="2026-01-13">13 января 2026</time></span>'), 'Mini-set name and day as text');
check(str_contains($html, 'alt="Классовые наборы" width="480" height="345"') && str_contains($html, "<span class=\"hs-exp-mini__name\">«\u{2060}В розыске\u{2060}»</span>" . ' <time class="hs-exp-mini__date" datetime="2026-08-25">25 августа 2026</time>'), 'Class sets logo, name and day');
check(substr_count($html, '</span> <time class="hs-exp-card__date"') === 39 && substr_count($html, '</span> <time class="hs-exp-mini__date"') === 18, 'A space keeps the kind or name apart from the day in every link name');
check(!str_contains($html, 'hs-exp-mini__kind') && !str_contains($html, '/logos/across-the-timeways.webp" alt=""'), 'No text label and no expansion logo on the mini-card');
check(1 === preg_match('#<li class="hs-exp-card has-extra"><a class="hs-exp-card__in" href="https://hs-manacost.ru/tag/kataklizm/">(?:(?!</li>).)*?</a><div class="hs-exp-mini">(?:(?!</li>).)*?Исцеление Азерота(?:(?!</li>).)*?</div></li>#u', $html), 'The mini-card follows its card inside the same item');
$eagerMini = preg_match_all('#<img class="hs-exp-mini__(?:art|logo)"[^>]*loading="eager"#', $html);
check($eagerMini === 4, 'Mini-cards of the first row load with it: ' . $eagerMini);
check(1 === preg_match('#<li class="hs-exp-card"><div class="hs-exp-card__in">(?:(?!</li>).)*?alt="Власть Темной Империи"(?:(?!</li>).)*?</div></li>#u', $html), 'A card without an extra set has no strip');
check(str_contains($html, 'src="https://hs-manacost.ru/wp-content/mu-plugins/hs-expansions/art/cataclysm.webp" alt="" width="520" height="320"'), 'Art from the plugin folder, decorative, with its size');
preg_match_all('/<img [^>]*>/', $html, $images);
check(count($images[0]) === 78 + 36, 'Art and logo for every set and every mini-card');
$eager = array_filter($images[0], static fn($img) => str_contains($img, 'loading="eager" data-no-lazy="1"'));
$lazy = array_filter($images[0], static fn($img) => str_contains($img, 'loading="lazy"') && !str_contains($img, 'data-no-lazy'));
check(count($eager) === 10 && count($lazy) === 104, 'The first row and its mini-cards load at once, the rest lazily: ' . count($eager));
check(array_keys($eager) === range(0, 9), 'The eager images are the first three cards and their two mini-cards');
check(!preg_match('/<img(?![^>]*\bwidth="\d+")/', $html) && !preg_match('/<img(?![^>]*\bheight="\d+")/', $html), 'Every image has its width and its height');
check(!str_contains($html, 'http://') && !preg_match('#https://(?!hs-manacost\.ru/)#', $html), 'Nothing from another host');
check(str_starts_with($html, '<main id="hs-expansions" class="hs-exp">') && str_ends_with($html, '</main>'), 'One scoped page block');
check(HS_Expansions_Render::lead_art() === ['url' => 'https://hs-manacost.ru/wp-content/mu-plugins/hs-expansions/art/reign-of-the-black-empire.webp', 'width' => 520, 'height' => 320], 'The newest art is the preloaded image');
$plain = HS_Expansions_Render::card(['slug' => 'cataclysm', 'name' => '<b>Катаклизм</b>', 'kind' => 'unknown', 'date' => 'x', 'art' => [1, 1], 'logo' => [1, 1]], 'javascript:alert(1)', false);
$risky = HS_Expansions_Render::card(['slug' => 'cataclysm', 'name' => 'x', 'kind' => 'expansion', 'date' => '2026-03-17', 'art' => [1, 1], 'logo' => [1, 1], 'extra' => ['name' => '<script>x</script>', 'kind' => 'mini', 'date' => '2026-05-05" onclick="x', 'post' => 'p', 'logo' => [1, 1]]], '', false, 'javascript:alert(1)');
check(str_contains($risky, '&lt;script&gt;x&lt;/script&gt;') && str_contains($risky, 'datetime="2026-05-05&quot; onclick=&quot;x"') && str_contains($risky, '<a class="hs-exp-mini" href="">') && !str_contains($risky, '<script>'), 'Mini-card name, day and link are escaped');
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
check($GLOBALS['status'] === 200 && substr_count(HS_Expansions_Page::body(), '<li class="hs-exp-card') === 39 && substr_count(HS_Expansions_Page::body(), '<a class="hs-exp-mini"') === 1, 'The page is built with status 200, with tag and post links');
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
check($GLOBALS['purged'] === [], 'Nothing is purged before the edit is written');
// The set tag is renamed away from its slug: the purge after the edit still knows it was a set tag.
$GLOBALS['tags']['kataklizm-old'] = $GLOBALS['tags']['kataklizm'];
unset($GLOBALS['tags']['kataklizm']);
HS_Expansions_Page::tag_edited(2409);
check(count($GLOBALS['purged']) === 1, 'Renaming a set tag away from its slug purges after the edit');
HS_Expansions_Page::tag_edited(2409);
check(count($GLOBALS['purged']) === 1, 'The note of the old slug is used once');
$GLOBALS['tags']['kataklizm'] = $GLOBALS['tags']['kataklizm-old'];
unset($GLOBALS['tags']['kataklizm-old']);
HS_Expansions_Page::tag_editing(1966, 'post_tag');
HS_Expansions_Page::tag_edited(1966);
check(count($GLOBALS['purged']) === 1, 'Editing another tag leaves the page cached');
HS_Expansions_Page::tag_edited(2409);
check(count($GLOBALS['purged']) === 2, 'Renaming a tag to a set slug purges');
// Post counts: _update_post_term_count fires edited_term_taxonomy with the term taxonomy id.
$GLOBALS['purged'] = [];
HS_Expansions_Page::tag_counted(100000 + 4111, 'post_tag');
check(count($GLOBALS['purged']) === 1, 'A set tag gaining or losing posts purges (its card gains or loses the link)');
HS_Expansions_Page::tag_counted(100000 + 1966, 'post_tag');
HS_Expansions_Page::tag_counted(100000 + 4111, 'category');
HS_Expansions_Page::tag_counted(5, 'post_tag');
check(count($GLOBALS['purged']) === 1, 'Counts of other tags and taxonomies leave the page cached');
$GLOBALS['purged'] = [];
HS_Expansions_Page::tag_deleted(2042, 1, new WP_Term(2042, 'vedmin-les'));
HS_Expansions_Page::tag_deleted(1966, 1, new WP_Term(1966, 'kolody-ungoro'));
HS_Expansions_Page::tag_deleted(1, 1, null);
check(count($GLOBALS['purged']) === 1, 'Deleting a set tag purges, other deletions do not');
$GLOBALS['purged'] = [];
$allCards = new WP_Post(7, 'vse-karty-tron-prilivov');
$renamed = new WP_Post(7, 'tron-prilivov-karty');
HS_Expansions_Page::post_saved(7, $allCards, true, $allCards);
check(count($GLOBALS['purged']) === 1, 'Saving an «all cards» post purges the page');
HS_Expansions_Page::post_saved(7, $renamed, true, $allCards);
HS_Expansions_Page::post_saved(7, $allCards, true, $renamed);
check(count($GLOBALS['purged']) === 3, 'Renaming it away or back purges too');
HS_Expansions_Page::post_saved(7, $allCards, false, null);
check(count($GLOBALS['purged']) === 4, 'Creating it already published (REST, WP-CLI, import) purges');
HS_Expansions_Page::post_saved(8, new WP_Post(8, 'kakaya-to-statya'), true, new WP_Post(8, 'kakaya-to-statya'));
HS_Expansions_Page::post_saved(9, new WP_Post(9, 'vse-karty-tron-prilivov', 'page'), false, null);
HS_Expansions_Page::post_deleted(8, new WP_Post(8, 'kakaya-to-statya'));
check(count($GLOBALS['purged']) === 4, 'Other posts and pages leave the page cached');
HS_Expansions_Page::post_deleted(7, $allCards);
check(count($GLOBALS['purged']) === 5, 'Deleting an «all cards» post purges');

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
check(($list['itemListElement'][2]['url'] ?? '') === 'https://hs-manacost.ru/tag/kataklizm/' && !isset($list['itemListElement'][0]['url']), 'A set links to its tag in the list exactly when its card does');
check($graph->added[3]['name'] === 'Все дополнения Hearthstone по годам', 'The page node is named without the site suffix');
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
