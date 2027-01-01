<?php
// Hearthstone expansions page: data and files, markup, routing, tag links, cache purge and SEO, with WordPress doubles.
declare(strict_types=1);

define('ABSPATH', '/');
function content_url($path) { return 'https://fixture.invalid/wp-content/' . $path; }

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
class WP_Term { public function __construct(public int $term_id, public string $slug, public string $taxonomy = 'post_tag', public int $count = 1, public string $name = '') {} }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
/** Hook doubles record the callback, priority and accepted arguments, as core would use them. */
function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][$hook][] = [$callback, $priority, $args]; return true; }
function current_user_can($permission) { return $permission === 'manage_options' && !empty($GLOBALS['patch_admin']); }
function add_shortcode($tag, $callback) { $GLOBALS['shortcodes'][$tag] = $callback; }
function wp_json_encode($data) { return json_encode($data); }
function add_action($hook, $callback, $priority = 10, $args = 1) { return add_filter($hook, $callback, $priority, $args); }
// Like core: existing entities are not encoded twice.
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8', false); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8', false); }
function esc_url($url) { return preg_match('~^(https://|/|#)~', (string) $url) ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8', false) : ''; }
function home_url($path = '') { return 'https://' . ($GLOBALS['home_host'] ?? 'hs-manacost.ru') . $path; }
function plugin_dir_url($file) { return str_replace(dirname(__DIR__, 2) . '/wordpress/mu-plugins', 'https://fixture.invalid/wp-content/mu-plugins', dirname($file)) . '/'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_json_file_decode($path, $options) { return json_decode(file_get_contents($path), $options["associative"]); }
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
/** Main query double for tag pages: $GLOBALS['queried'] is the current tag, or null. */
function is_tag() { return ($GLOBALS['queried'] ?? null) instanceof WP_Term && 'post_tag' === $GLOBALS['queried']->taxonomy; }
function get_queried_object() { return $GLOBALS['queried'] ?? null; }
function get_category_by_slug($slug) { return 'polya-srazhenij' === $slug ? new WP_Term(4, 'polya-srazhenij', 'category', 300, 'Поля сражений') : false; }
function get_category_link($term) { return 'https://hs-manacost.ru/category/' . $term->slug . '/'; }
foreach (['data', 'seasons', 'band', 'render', 'page', 'seo'] as $part) {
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
check(!isset($GLOBALS['hooks']['wp_after_insert_post']) && !isset($GLOBALS['hooks']['post_updated']), 'No post hooks: every card links to a tag');
foreach (['add_option_', 'update_option_', 'delete_option_'] as $prefix) {
    check($hook($prefix . 'hs_expansions_disabled', 'purge') === [10, 1], 'The switch purges: ' . $prefix);
}
check($hook('rocket_buffer', 'drop_rocket_preloads') === [18, 1] && $hook('wp_head', 'head') === [2, 1], "WP Rocket's preloads go after it adds them (17)");
HS_Expansions_Band::register();
check($hook('hs_category_archive_term_art', 'term_art') === [10, 2], 'Tag pages ask the gallery for their header art');
$bandPreloads = array_values(array_filter($GLOBALS['hooks']['rocket_buffer'] ?? [], static fn($h) => is_array($h[0]) && $h[0][0] === 'HS_Expansions_Band'));
check(count($bandPreloads) === 1 && $bandPreloads[0][1] === 18, "Tag pages drop WP Rocket's stored image preloads after it adds them (17)");
check($hook('wp_head', 'head_start') === [PHP_INT_MIN + 1, 1] && $hook('indexpilot_schema_graph', 'schema_graph') === [20, 2], 'SEO hooks registered with the page');

// A set tag with posts, a set tag without posts, another set tag with posts, a mini-set tag with posts
// and a mini-set tag without posts.
$GLOBALS['tags'] = ['kataklizm' => [2409, 112], 'temnaya-imperiya' => [4111, 0], 'vedmin-les' => [2042, 86], 'exo-beskonechnosti' => [4528, 11], 'tron-prilivov' => [4518, 0]];

// ---------- Data and files ----------
$sets = HS_Expansions_Data::sets();
check(count($sets) === 40, 'Forty sets: ' . count($sets));
check(count(array_unique(array_column($sets, 'slug'))) === 40 && count(array_unique(array_column($sets, 'name'))) === 40, 'Slugs and names are unique');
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
    if (null === $set['logo']) {
        // No official wordmark: the official set icon and the name as text.
        $icon = $base . 'icons/' . $set['slug'] . '.svg';
        check(is_file($icon) && str_starts_with((string) file_get_contents($icon), '<svg') && !str_contains((string) file_get_contents($icon), '<script'), 'Set icon of ' . $set['slug']);
    }
    foreach (['art' => 'art', 'logo' => 'logos'] as $key => $dir) {
        if (null === $set[$key]) {
            continue;
        }
        $file = $base . $dir . '/' . $set['slug'] . '.webp';
        $size = is_file($file) ? getimagesize($file) : false;
        check(is_array($size) && $size['mime'] === 'image/webp', "WebP $key of " . $set['slug']);
        check([$size[0], $size[1]] === $set[$key], "Recorded $key size matches the file: " . $set['slug']);
        check(filesize($file) <= 80 * 1024, "$key of " . $set['slug'] . ' stays light: ' . filesize($file));
    }
}
check(count(glob($base . 'art/*.webp')) === 40 + 16 && count(glob($base . 'logos/*.webp')) === 39 && count(glob($base . 'icons/*')) === 2 && count(glob($base . 'mini/*.webp')) === 18 && count(glob($base . 'mini-logos/*.webp')) === 18, 'No orphaned image files');
check(count(glob($base . '*/*')) === count(glob($base . 'patches/*.json')) + (int) is_dir($base . 'patches/cards') + (int) is_dir($base . 'patches/tiles') + 56 + 39 + 2 + 18 + 18 + count(glob($base . 'band/*.webp')), 'Nothing else in the image folders');
// Header art: every band key has its files at the recorded sizes, 3:1; every set, mini-set and season tag has a band.
$bandFiles = 0;
foreach (HS_Expansions_Band::BANDS as $key => [$sw, $sh, $lw, $lh]) {
    foreach ($lw > 0 ? [[700, $sw, $sh], [1400, $lw, $lh]] : [[700, $sw, $sh]] as [$name, $w, $h]) {
        $file = $base . 'band/' . $key . '-' . $name . '.webp';
        $size = is_file($file) ? getimagesize($file) : false;
        check(is_array($size) && $size['mime'] === 'image/webp' && [$size[0], $size[1]] === [$w, $h], "Band $key-$name at its recorded size");
        check(abs($w / $h - 3) < 0.05, "Band $key-$name is 3:1");
        check(filesize($file) <= 160 * 1024, "Band $key-$name stays light: " . filesize($file));
        ++$bandFiles;
    }
}
check($bandFiles === count(glob($base . 'band/*.webp')), 'No orphaned band files');
$tagKeys = HS_Expansions_Band::tag_keys();
check(count($tagKeys) === 40 + 18 + 16, 'Every set, mini-set and season tag has a band key: ' . count($tagKeys));
foreach ($tagKeys as $tag => $key) {
    check(isset(HS_Expansions_Band::BANDS[$key]), 'Band of tag ' . $tag);
}
check($tagKeys['kataklizm'] === 'cataclysm' && $tagKeys['isczelenie-azerota'] === 'mini-cataclysm' && $tagKeys['15-sezon-polej-srazhenij'] === 'season-15' && $tagKeys['polya-srazhenij-do-sezonov'] === 'season-0', 'A set, its extra set and a season each show their own art');
check(count(array_filter(HS_Expansions_Band::BANDS, static fn($b) => $b[2] > 0)) >= 50, 'Most bands have a large file');
check(array_count_values(array_column($sets, 'kind')) === ['expansion' => 34, 'wild' => 1, 'adventure' => 5], 'Thirty-four expansions, one Wild set and five adventures');
check(array_column(array_filter($sets, static fn($set) => null === $set['logo']), 'slug') === ['caverns-of-time'], 'Only Caverns of Time has no wordmark');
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
    // The next expansion (a Wild set or an adventure in between does not count).
    $next = null;
    for ($i = $index - 1; $i >= 0 && null === $next; $i--) {
        $next = 'expansion' === $sets[$i]['kind'] ? $sets[$i] : null;
    }
    check(null === $next || $extra['date'] < $next['date'], 'An extra set comes before the next expansion: ' . $set['slug']);
    check(1 === preg_match('/^[a-z0-9-]+$/D', $extra['tag']) && $extra['tag'] !== $set['tag'], 'Own plain tag slug: ' . $set['slug']);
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
check(count(array_unique(array_map(static fn($set) => $set['extra']['tag'], $extras))) === 18, 'One tag per extra set');
check(!in_array('', array_column($sets, 'tag'), true), 'Every set names its tag');

// ---------- Tag links ----------
$GLOBALS['term_queries'] = [];
$links = HS_Expansions_Page::tag_links();
check(count($GLOBALS['term_queries']) === 1 && $GLOBALS['term_queries'][0]['taxonomy'] === 'post_tag' && $GLOBALS['term_queries'][0]['hide_empty'] === true, 'One tag query for the whole page');
check(count($GLOBALS['term_queries'][0]['slug']) === 40 + 18 + 16 && in_array('exo-beskonechnosti', $GLOBALS['term_queries'][0]['slug'], true) && in_array('15-sezon-polej-srazhenij', $GLOBALS['term_queries'][0]['slug'], true), 'Every set, mini-set and season tag is asked for in that one query');
check($links === ['kataklizm' => 'https://hs-manacost.ru/tag/kataklizm/', 'vedmin-les' => 'https://hs-manacost.ru/tag/vedmin-les/', 'exo-beskonechnosti' => 'https://hs-manacost.ru/tag/exo-beskonechnosti/'], 'Links only to tags that exist and have posts: ' . json_encode($links));

// ---------- Markup ----------
$html = HS_Expansions_Render::page($links);
check(substr_count($html, '<li class="hs-exp-card') === 40 && substr_count($html, 'class="hs-exp-card__in"') === 40, 'One card per set');
check(substr_count($html, '<a class="hs-exp-card__in"') === 2 && substr_count($html, '<div class="hs-exp-card__in">') === 38, 'Only sets with a live tag are links');
check(str_contains($html, '<a class="hs-exp-card__in" href="https://hs-manacost.ru/tag/kataklizm/">'), 'Cataclysm links to its tag');
check(!str_contains($html, 'temnaya-imperiya'), 'A tag without posts is not linked');
check(substr_count($html, '<h1') === 1 && str_contains($html, '<h1 class="hs-exp-band__title">Дополнения Hearthstone</h1>'), 'One page heading');
check(substr_count($html, '<section class="hs-exp-year"') === 12 && substr_count($html, '<h2 class="hs-exp-year__title"') === 12, 'Twelve year sections');
check(substr_count($html, '<h3 class="hs-exp-card__name">') === 40, 'Every set is a heading');
check(str_contains($html, '<h3 class="hs-exp-card__name"><span class="hs-exp-card__logo hs-exp-card__wordmark"><img class="hs-exp-card__icon" src="https://fixture.invalid/wp-content/mu-plugins/hs-expansions/icons/caverns-of-time.svg" alt="" width="64" height="64" decoding="async" loading="lazy"><span class="hs-exp-card__title">Пещеры Времени</span></span></h3>'), 'Caverns of Time: the set icon and its name as the heading');
check(str_contains($html, '<span class="hs-exp-card__kind">Вольный набор</span> <time class="hs-exp-card__date" datetime="2023-08-31">31 августа 2023</time>'), 'Wild set kind and day');
check(str_contains($html, 'id="god-2026"') && str_contains($html, '<a href="#god-2026">2026</a>') && str_contains($html, '<a href="#god-2015">2014–2015</a>'), 'Year links lead to the sections');
check(str_contains($html, 'Год Скарабея <span class="hs-exp-year__span">2026</span>'), 'Year title');
check(str_contains($html, 'alt="Затерянный город Ун&#039;Горо"'), 'Logo alt is the escaped set name');
check(str_contains($html, '<time class="hs-exp-card__date" datetime="2026-03-17">17 марта 2026</time>'), 'Machine-readable release day');
check(str_contains($html, '<span class="hs-exp-card__kind">Приключение</span> <time class="hs-exp-card__date" datetime="2020-01-21">'), 'Adventure kind');
check(str_contains($html, '<b>34</b> дополнения') && str_contains($html, '<b>5</b> приключений') && str_contains($html, '<b>16</b> мини-наборов') && str_contains($html, 'с <b>2014</b> года'), 'Counts in the band');
check(substr_count($html, 'class="hs-exp-mini"') === 18 && substr_count($html, '<li class="hs-exp-card has-extra">') === 18, 'A mini-card under each card with an extra set');
check(substr_count($html, '<a class="hs-exp-mini" href="https://hs-manacost.ru/tag/exo-beskonechnosti/">') === 1 && substr_count($html, '<div class="hs-exp-mini">') === 17, 'A mini-card links to its own tag when that tag has posts');
check(!str_contains($html, 'tron-prilivov'), 'A mini-set tag without posts is not linked');
check(str_contains($html, '<img class="hs-exp-mini__art" src="https://fixture.invalid/wp-content/mu-plugins/hs-expansions/mini/across-the-timeways.webp" alt="" width="800" height="308" decoding="async" loading="lazy">'), 'Mini-set art from the plugin folder, decorative');
check(1 === preg_match('#<span class="hs-exp-mini__badge"><img class="hs-exp-mini__logo" src="https://fixture\.invalid/wp-content/mu-plugins/hs-expansions/mini-logos/across-the-timeways\.webp" alt="Мини-набор" width="414" height="301" decoding="async" loading="lazy"></span> #u', $html), "The mini-set's own logo; its ribbon names the kind, so the kind is its text alternative");
check(str_contains($html, " <span class=\"hs-exp-mini__text\"><span class=\"hs-exp-mini__name\">«\u{2060}Эхо Бесконечности\u{2060}»</span>" . ' <time class="hs-exp-mini__date" datetime="2026-01-13">13 января 2026</time></span>'), 'Mini-set name and day as text');
$setsBySlug = array_column($sets, null, 'slug');
foreach (['escape-from-violet-hold' => 'В розыске', 'cataclysm' => 'Исцеление Азерота'] as $slug => $name) {
    $item = HS_Expansions_Render::card($setsBySlug[$slug], '', true);
    [, $mini] = explode('<div class="hs-exp-mini">', $item, 2);
    [$width, $height] = $setsBySlug[$slug]['logo'];
    check(str_contains($mini, "/logos/$slug.webp\" alt=\"\" width=\"$width\" height=\"$height\""), 'Use the Russian expansion logo and its size for ' . $name);
    check(str_contains(strip_tags($mini), 'Классовые наборы') && str_contains($mini, $name), 'Class set kind and name are visible in Russian: ' . $name);
}
check(str_contains($html, "<span class=\"hs-exp-mini__name\">«\u{2060}В розыске\u{2060}»</span>" . ' <time class="hs-exp-mini__date" datetime="2026-08-25">25 августа 2026</time>'), 'Class set name and day');
check(substr_count($html, '</span> <time class="hs-exp-card__date"') === 40 && substr_count($html, '</span> <time class="hs-exp-mini__date"') === 18, 'A space keeps the kind or name apart from the day in every link name');
check(substr_count($html, '></span> <span class="hs-exp-mini__text">') === 18, 'A space keeps the logo alt apart from the name in every mini-card link name');
check(1 === preg_match('#<li class="hs-exp-card has-extra"><a class="hs-exp-card__in" href="https://hs-manacost.ru/tag/kataklizm/">(?:(?!</li>).)*?</a><div class="hs-exp-mini">(?:(?!</li>).)*?Исцеление Азерота(?:(?!</li>).)*?</div></li>#u', $html), 'The mini-card follows its card inside the same item');
$eagerMini = preg_match_all('#<img class="hs-exp-mini__(?:art|logo)"[^>]*loading="eager"#', $html);
check($eagerMini === 4, 'Mini-cards of the first row load with it: ' . $eagerMini);
check(1 === preg_match('#<li class="hs-exp-card"><div class="hs-exp-card__in">(?:(?!</li>).)*?alt="Власть Темной Империи"(?:(?!</li>).)*?</div></li>#u', $html), 'A card without an extra set has no strip');
check(str_contains($html, 'src="https://fixture.invalid/wp-content/mu-plugins/hs-expansions/art/cataclysm.webp" alt="" width="520" height="320"'), 'Art from the plugin folder, decorative, with its size');
preg_match_all('/<img [^>]*>/', $html, $images);
check(count($images[0]) === 1 + 80 + 36, 'The header art, then art and logo (or set icon) for every set and every mini-card');
$eager = array_filter($images[0], static fn($img) => str_contains($img, 'loading="eager" data-no-lazy="1"'));
$lazy = array_filter($images[0], static fn($img) => str_contains($img, 'loading="lazy"') && !str_contains($img, 'data-no-lazy'));
check(count($eager) === 11 && count($lazy) === 106, 'The first row and its mini-cards load at once, the rest lazily: ' . count($eager));
check(array_keys($eager) === range(0, 10), 'The eager images are the header art, the first three cards and their two mini-cards');
check(!preg_match('/<img(?![^>]*\bwidth="\d+")/', $html) && !preg_match('/<img(?![^>]*\bheight="\d+")/', $html), 'Every image has its width and its height');
check(!str_contains($html, 'http://') && !preg_match('#https://(?!hs-manacost\.ru/(?!wp-content/)|fixture\.invalid/wp-content/mu-plugins/)#', $html), 'Only site links and offline plugin assets');
check(str_starts_with($html, '<main id="hs-expansions" class="hs-exp">') && str_ends_with($html, '</main>'), 'One scoped page block');
check(HS_Expansions_Render::band_art('sets') === ['src' => 'https://fixture.invalid/wp-content/mu-plugins/hs-expansions/band/reign-of-the-black-empire-700.webp', 'srcset' => 'https://fixture.invalid/wp-content/mu-plugins/hs-expansions/band/reign-of-the-black-empire-700.webp 700w, https://fixture.invalid/wp-content/mu-plugins/hs-expansions/band/reign-of-the-black-empire-1400.webp 1400w', 'sizes' => '(max-width: 640px) 100vw, 820px', 'width' => 1400, 'height' => 467, 'focus' => 50], 'The newest set\'s band is the header art of the expansions page');
check(str_contains($html, '<header class="hs-exp-band"><img class="hs-exp-band__art" src="https://fixture.invalid/wp-content/mu-plugins/hs-expansions/band/reign-of-the-black-empire-700.webp" srcset="') && str_contains($html, 'fetchpriority="high" decoding="async" loading="eager" data-no-lazy="1">'), 'The header shows its art at once');
$plain = HS_Expansions_Render::card(['slug' => 'cataclysm', 'name' => '<b>Катаклизм</b>', 'kind' => 'unknown', 'date' => 'x', 'art' => [1, 1], 'logo' => [1, 1]], 'javascript:alert(1)', false);
$risky = HS_Expansions_Render::card(['slug' => 'cataclysm', 'name' => 'x', 'kind' => 'expansion', 'date' => '2026-03-17', 'art' => [1, 1], 'logo' => [1, 1], 'extra' => ['name' => '<script>x</script>', 'kind' => 'mini', 'date' => '2026-05-05" onclick="x', 'tag' => 'p', 'logo' => [1, 1]]], '', false, 'javascript:alert(1)');
check(str_contains($risky, '&lt;script&gt;x&lt;/script&gt;') && str_contains($risky, 'datetime="2026-05-05&quot; onclick=&quot;x"') && str_contains($risky, '<a class="hs-exp-mini" href="">') && !str_contains($risky, '<script>'), 'Mini-card name, day and link are escaped');
check(str_contains($plain, 'alt="&lt;b&gt;Катаклизм&lt;/b&gt;"') && str_contains($plain, '<a class="hs-exp-card__in" href="">') && !str_contains($plain, 'javascript'), 'Names are escaped and an unsafe link is emptied');

// ---------- Routing ----------
global $wp_query;
$wp_query = new WP_Query();
check(HS_Expansions_Page::matches('/expansions/') && HS_Expansions_Page::matches('/expansions') && !HS_Expansions_Page::matches('/expansions/x/') && !HS_Expansions_Page::matches('/expansions//'), 'Route pattern');
$_SERVER['REQUEST_URI'] = '/expansions/?utm_source=vk';
check(HS_Expansions_Page::request(['name' => 'expansions']) === ['hs_expansions' => 'sets'], 'The path becomes the page');
$_SERVER['REQUEST_URI'] = '/battleground/seasons';
check(HS_Expansions_Page::request(['pagename' => 'battleground/seasons']) === ['hs_expansions' => 'seasons'], 'The seasons path becomes the seasons page, with or without the slash');
check(HS_Expansions_Page::page_for('/battleground/seasons/x/') === '' && HS_Expansions_Page::page_for('/battleground/') === '' && HS_Expansions_Page::page_for('/expansions//') === '', 'Seasons route pattern');
$_SERVER['REQUEST_URI'] = '/tag/kataklizm/';
check(HS_Expansions_Page::request(['tag' => 'kataklizm', 'hs_expansions' => 1]) === ['tag' => 'kataklizm'], 'Other paths are left alone, the private var is dropped');
check(!HS_Expansions_Page::current(), 'Not current on other pages');
$wp_query->vars['hs_expansions'] = 'sets';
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
check($GLOBALS['status'] === 200 && substr_count(HS_Expansions_Page::body(), '<li class="hs-exp-card') === 40 && substr_count(HS_Expansions_Page::body(), '<a class="hs-exp-mini"') === 1, 'The page is built with status 200, with the tag links of cards and mini-cards');
check(HS_Expansions_Page::template('/theme/index.php') === $base . 'template.php', 'Own template');
check(HS_Expansions_Page::body_class(['home', 'blog', 'x']) === ['x', 'hs-expansions-page', 'hs-expansions-page--sets'], 'Body class of the page');
check(HS_Expansions_Page::native_lazyload(false) === true && HS_Expansions_Page::above_the_fold(true) === false, "Native lazy loading, no WP Rocket image pass");
$rocketHead = '<link rel="preload" data-rocket-preload as="image" href="/x.webp" fetchpriority="high"><link rel="preload" as="font" href="/f.woff2" data-rocket-preload>';
check(HS_Expansions_Page::drop_rocket_preloads($rocketHead) === '<link rel="preload" as="font" href="/f.woff2" data-rocket-preload>', "Only WP Rocket's image preloads are dropped");
ob_start();
HS_Expansions_Page::head();
check(trim((string) ob_get_clean()) === '<link rel="preload" as="image" href="https://fixture.invalid/wp-content/mu-plugins/hs-expansions/band/reign-of-the-black-empire-700.webp" imagesrcset="https://fixture.invalid/wp-content/mu-plugins/hs-expansions/band/reign-of-the-black-empire-700.webp 700w, https://fixture.invalid/wp-content/mu-plugins/hs-expansions/band/reign-of-the-black-empire-1400.webp 1400w" imagesizes="(max-width: 640px) 100vw, 820px" fetchpriority="high">', 'The header art is preloaded');
check(in_array('/wp-content/mu-plugins/hs-expansions/expansions.css', HS_Expansions_Page::exclude_style([]), true), 'Styles stay whole under used-CSS optimizers');

check(HS_Expansions_Page::page_for('/patches/') === 'patches', 'Patch archive route');
$_SERVER['REQUEST_URI'] = '/patches/';
$wp_query->vars['hs_expansions'] = 'patches';
HS_Expansions_Page::forget();
HS_Expansions_Page::prepare();
$archive = HS_Expansions_Page::body();
require_once dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-manacost-seo-audit/class-sections-sitemap.php';
$sections = HS_Manacost_SEO_Sections_Sitemap::section_urls();
check(in_array(home_url('/patches/37.2.2/'), $sections, true) && !in_array(home_url('/patches/37.2.1/'), $sections, true), 'Sitemap includes only real patch detail pages');
$covers = array_column(HS_Patch_Archive::catalog(), 'cover');
check(count(array_unique(array_column($covers, 0))) === 43, 'Distinct covers for all tiles');
foreach (HS_Patch_Archive::catalog() as $version => $patch) {
    [$file, $width, $height] = $patch['cover'];
    $size = getimagesize($base . $file);
    check(is_array($size) && [$size[0], $size[1]] === [$width, $height], 'Original patch illustration: ' . $file);
    if (preg_match('~^patches/tiles/[0-9]~', $file)) {
        check(pathinfo($file, PATHINFO_FILENAME) === $version, 'Blizzard banner belongs to this release');
    }
}
check(HS_Patch_Archive::catalog()['37.2']['cover'][0] === 'patches/tiles/BG37_HERO_300.jpg', 'Season 15 launches with Vanessa');
$list = HS_Patch_Archive::schema('archive');
foreach (array_values(HS_Patch_Archive::catalog()) as $index => $patch) {
    if (str_contains($patch['url'], 'forums.blizzard.com')) {
        $article = home_url('/' . $patch['article']);
        check(str_contains($archive, 'href="' . $article . '"') && $list['itemListElement'][$index]['url'] === $article, 'Server hotfix links directly to the Manacost article');
    }
}
check(!str_contains($archive, '#patch-37.2.1'), 'No empty hotfix detail panel');
check(!str_contains($archive, 'data-copy'), 'Guest has no copy UI');
$GLOBALS['patch_admin'] = true;
check(str_contains(HS_Patch_Archive::render(), 'data-copy'), 'Administrator can copy the shortcode');
$GLOBALS['patch_admin'] = false;
$shortcode = $GLOBALS['shortcodes']['hs_patch'];
check(str_contains($shortcode(['version'=>'37.2','card'=>'SW_113']), 'data-change='), 'Keep translation-only article embeds');
check(str_contains($shortcode(['version'=>'37.2.2','card'=>'BG32_235']), 'data-change='), 'Snapshot embed');
check($shortcode(['version'=>'../page','card'=>'BG32_235']) === '' && $shortcode(['version'=>'37.2.2','card'=>'missing']) === '', 'Reject unknown versions and cards');
check(substr_count($archive, '<h1') === 1 && str_contains($archive, 'Патчи Hearthstone'), 'Single archive heading');
check(substr_count($archive, '<li class="hs-exp-card') === 326 && substr_count($archive, 'class="hs-exp-card__shade"') === 326, 'Native season tiles with hover shade');
check(str_contains($archive, 'href="https://hs-manacost.ru/patches/37.2.2/"') && str_contains($archive, 'patches/tiles/37.2.2.webp'), 'Actual release artwork');
foreach (glob($base . 'patches/tiles/*.webp') as $light) {
    $original = current(glob(substr($light, 0, -4) . '{jpg,png}', GLOB_BRACE));
    check($original && array_slice(getimagesize($light), 0, 2) === array_slice(getimagesize($original), 0, 2) && filesize($light) * 1.5 < filesize($original), 'The light banner is the same picture: ' . basename($light));
}
check(str_contains($shortcode(['version'=>'1.2.0.6485','card'=>'CS2_237']), 'data-change='), 'Historic article embeds');
check(substr_count($archive, 'href="https://hs-manacost.ru/patches/') === 190, 'All releases with source links');
check(HS_Expansions_Seo::canonical('') === 'https://hs-manacost.ru/patches/', 'Archive canonical');
$social = HS_Expansions_Seo::social([]);
check($social['og:url'] === 'https://hs-manacost.ru/patches/' && $social['twitter:card'] === 'summary_large_image' && str_contains($social['og:description'], 'Поля'), 'Patch social cards');
check(HS_Expansions_Seo::item_list('archive', 'patches')['numberOfItems'] === 326, 'Only actual patches in schema');
check(HS_Expansions_Page::matches('/patches/37.2.2/') && !HS_Expansions_Page::matches('/patches/37.2.1/') && !HS_Expansions_Page::matches('/patches/0000/'), 'Only shipped patch pages');
$_SERVER['REQUEST_URI'] = '/patches/37.2.2/';
HS_Expansions_Page::forget();
HS_Expansions_Page::prepare();
$detail = HS_Expansions_Page::body();
check(str_contains($detail, 'data-field="classes" value="mage" aria-label="Маг"')
    && str_contains($detail, 'data-field="tribes" value="beast" aria-label="Звери"')
    && str_contains($detail, 'data-field="tribes" value="totem" aria-label="Тотемы"'), 'Patch filters include shared and patch-specific labels without the library page');
ob_start();
HS_Expansions_Page::head();
$detailHead = ob_get_clean();
check(substr_count($detailHead, 'rel="preload"') === 1 && str_contains($detailHead, 'patches/tiles/37.2.2.webp'), 'Only the actual patch header gets image priority');
[$file, $width, $height] = HS_Patch_Archive::catalog()['37.2.2']['cover'];
check(str_contains($detail, HS_Patch_Archive::picture($file) . '" alt="" width="' . $width . '" height="' . $height . '"'), 'The header art tells its real size');
check(str_contains($detail, 'Сильвар-серфер') && str_contains($detail, '24323167') && !str_contains($detail, 'hp-gallery'), 'Server renders selected cards only');
check(1 === preg_match('~<div data-hs-modes role="group"[^>]*>(.*?)</div>~s', $detail, $row) && substr_count($row[1], 'data-hs-mode=') > 1 && str_contains($detail, 'class="hp-find" aria-expanded'), 'The controls stand in their place before the script');
check(HS_Expansions_Seo::canonical('') === 'https://hs-manacost.ru/patches/37.2.2/' && str_contains(HS_Expansions_Seo::title(''), '37.2.2'), 'Patch canonical and title');
check(HS_Expansions_Seo::item_list('patch', 'patches')['numberOfItems'] === HS_Patch_Archive::catalog()['37.2.2']['count'], 'Card schema');
$_SERVER['REQUEST_URI'] = '/expansions/';
$wp_query->vars['hs_expansions'] = 'sets';
HS_Expansions_Page::forget();
// ---------- Cache purge ----------
$GLOBALS['purged'] = [];
HS_Expansions_Page::tag_changed(2409);
check($GLOBALS['purged'] === [['https://hs-manacost.ru/expansions/', 'https://hs-manacost.com/expansions/', 'https://hs-manacost.ru/battleground/seasons/', 'https://hs-manacost.com/battleground/seasons/', 'https://hs-manacost.ru/patches/', 'https://hs-manacost.com/patches/']], 'Editing a set tag purges the archive pages on both hosts');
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
HS_Expansions_Page::tag_counted(100000 + 4528, 'post_tag');
check(count($GLOBALS['purged']) === 1, 'A mini-set tag gaining or losing posts purges too');
HS_Expansions_Page::tag_deleted(4518, 1, new WP_Term(4518, 'tron-prilivov'));
check(count($GLOBALS['purged']) === 2, 'Deleting a mini-set tag purges');

// ---------- SEO ----------
check(HS_Expansions_Seo::title('x') === 'Все дополнения Hearthstone по годам — даты выхода | Манакост', 'Title');
check(HS_Expansions_Seo::document_title('x') === 'Все дополнения Hearthstone по годам — даты выхода | Манакост', 'Core title');
$description = HS_Expansions_Seo::description('x');
check(mb_strlen($description) <= 156 && str_contains($description, 'Hearthstone'), 'Description fits search results: ' . mb_strlen($description));
check(HS_Expansions_Seo::indexpilot_description('x', null) === $description, 'IndexPilot description');
check(HS_Expansions_Seo::canonical('https://hs-manacost.ru/') === 'https://hs-manacost.ru/expansions/' && HS_Expansions_Seo::indexpilot_canonical('https://hs-manacost.ru/', null) === 'https://hs-manacost.ru/expansions/', 'Self canonical');
$social = HS_Expansions_Seo::social(['og:title' => 'Манакост']);
check($social['og:image'] === 'https://fixture.invalid/wp-content/mu-plugins/hs-expansions/share.jpg' && $social['og:image:width'] === '1200' && $social['twitter:card'] === 'summary_large_image', 'Own social picture');
$share = getimagesize($base . 'share.jpg');
check($share[0] === 1200 && $share[1] === 630 && $share['mime'] === 'image/jpeg', 'The social picture is a 1200×630 JPEG');
$head = '<meta property="og:title" content="Манакост"><meta property="og:image" content="https://hs-manacost.ru/logo.png"><meta name="twitter:title" content="Манакост">';
$printed = HS_Expansions_Seo::social_head($head);
check(str_contains($printed, 'property="og:title" content="Все дополнения Hearthstone по годам — даты выхода | Манакост"') && str_contains($printed, 'content="https://fixture.invalid/wp-content/mu-plugins/hs-expansions/share.jpg">' . "\n" . '<meta property="og:image:alt" content="Дополнения Hearthstone">'), 'Social tags of the printed head point at this page');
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
check($list['numberOfItems'] === 40 && $list['itemListElement'][0]['name'] === 'Власть Темной Империи' && $list['itemListElement'][39]['position'] === 40, 'The list matches the page');
check(($list['itemListElement'][2]['url'] ?? '') === 'https://hs-manacost.ru/tag/kataklizm/' && !isset($list['itemListElement'][0]['url']), 'A set links to its tag in the list exactly when its card does');
check($graph->added[3]['name'] === 'Все дополнения Hearthstone по годам', 'The page node is named without the site suffix');
$node = $graph->added[3];
check($node['url'] === 'https://hs-manacost.ru/expansions/' && $node['mainEntity'] === ['@id' => 'https://hs-manacost.ru/expansions/#sets'] && $node['primaryImageOfPage'] === ['@id' => 'https://hs-manacost.ru/expansions/#primaryimage'], 'The page node describes this page');

// ---------- Battlegrounds seasons ----------
$seasons = HS_Expansions_Seasons::sets();
check(count($seasons) === 16 && array_column($seasons, 'slug')[0] === 'season-15' && end($seasons)['slug'] === 'season-0', 'Fifteen seasons and the time before them, newest first');
$days = array_column($seasons, 'date');
$sortedDays = $days;
rsort($sortedDays);
check($days === $sortedDays && end($seasons)['date'] === '2019-11-05' && $seasons[0]['date'] === '2026-12-01', 'Newest first, from the Early Access launch on 5 November 2019');
foreach ($seasons as $season) {
    $n = (int) substr($season['slug'], 7);
    check($season['tag'] === (0 === $n ? 'polya-srazhenij-do-sezonov' : $n . '-sezon-polej-srazhenij') && $season['name'] === (0 === $n ? 'До сезонов' : $n . '-й сезон'), 'Tag and name of season ' . $n);
    check(HS_Expansions_Data::day($season['date']) !== '' && $season['year'] === (int) substr($season['date'], 0, 4), 'Real day and year of season ' . $n);
    $file = $base . 'art/' . $season['slug'] . '.webp';
    $size = is_file($file) ? getimagesize($file) : false;
    check(is_array($size) && [$size[0], $size[1]] === $season['art'] && filesize($file) <= 80 * 1024, 'Art of season ' . $n);
    check($season['icon'] === HS_Expansions_Seasons::MARK && null === $season['logo'] && null === $season['extra'], 'The Battlegrounds mark on season ' . $n);
}
$mark = getimagesize($base . HS_Expansions_Seasons::MARK[0]);
check([$mark[0], $mark[1]] === [HS_Expansions_Seasons::MARK[1], HS_Expansions_Seasons::MARK[2]], 'The Battlegrounds mark at its recorded size');
check(array_keys(HS_Expansions_Seasons::by_year()) === [2026, 2025, 2024, 2023, 2022, 2019], 'Seasons by calendar year');
$seasonsHtml = HS_Expansions_Render::seasons_page(['15-sezon-polej-srazhenij' => 'https://hs-manacost.ru/tag/15-sezon-polej-srazhenij/']);
check(substr_count($seasonsHtml, '<li class="hs-exp-card') === 16 && substr_count($seasonsHtml, '<section class="hs-exp-year"') === 6, 'Sixteen cards in six years');
check(str_contains($seasonsHtml, '<h1 class="hs-exp-band__title">Сезоны Полей сражений</h1>') && str_contains($seasonsHtml, '<a href="https://hs-manacost.ru/category/polya-srazhenij/">Поля сражений</a><span class="hs-exp-band__sep" aria-hidden="true">›</span><span aria-current="page">Сезоны</span>'), 'Heading and crumbs through the Battlegrounds rubric');
check(str_contains($seasonsHtml, '<b>15</b> сезонов') && str_contains($seasonsHtml, 'band/season-15-700.webp'), 'Season count and the newest season as the header art');
check(str_contains($seasonsHtml, '<a class="hs-exp-card__in" href="https://hs-manacost.ru/tag/15-sezon-polej-srazhenij/">') && substr_count($seasonsHtml, '<a class="hs-exp-card__in"') === 1, 'A season links to its tag');
check(str_contains($seasonsHtml, '<span class="hs-exp-card__logo hs-exp-card__wordmark"><img class="hs-exp-card__icon" src="https://fixture.invalid/wp-content/mu-plugins/hs-expansions/icons/battlegrounds.webp" alt="" width="480" height="248" decoding="async" loading="eager" data-no-lazy="1"><span class="hs-exp-card__title">15-й сезон</span></span>'), 'Battlegrounds logo and the season as the heading');
check(str_contains($seasonsHtml, '<span class="hs-exp-card__kind">Начало сезона</span> <time class="hs-exp-card__date" datetime="2026-12-01">1 декабря 2026</time>'), 'First day of a season');
check(str_contains($seasonsHtml, '<span class="hs-exp-card__title">До сезонов</span>') && str_contains($seasonsHtml, '<span class="hs-exp-card__kind">Запуск режима</span> <time class="hs-exp-card__date" datetime="2019-11-05">5 ноября 2019</time>'), 'The time before seasons starts at the mode launch');
check(str_contains($seasonsHtml, '<a href="#god-2019">2019</a>') && str_contains($seasonsHtml, '<h2 class="hs-exp-year__title" id="god-2026-title">2026</h2>'), 'Plain calendar years');
check(!str_contains($seasonsHtml, 'hs-exp-mini') && !str_contains($seasonsHtml, 'Дополнение'), 'No mini-cards and no expansion wording on the seasons page');

// Routing and SEO of the seasons page.
$_SERVER['REQUEST_URI'] = '/battleground/seasons/';
$wp_query->vars['hs_expansions'] = 'seasons';
HS_Expansions_Page::forget();
HS_Expansions_Page::prepare();
check(HS_Expansions_Page::current_page() === 'seasons' && substr_count(HS_Expansions_Page::body(), '<li class="hs-exp-card') === 16, 'The seasons path builds the seasons page');
check(HS_Expansions_Page::body_class([]) === ['hs-expansions-page', 'hs-expansions-page--seasons'], 'Body class of the seasons page');
check(HS_Expansions_Seo::title('x') === 'Все сезоны Полей сражений Hearthstone — даты начала | Манакост' && mb_strlen(HS_Expansions_Seo::description('x')) <= 156, 'Seasons title and description');
check(HS_Expansions_Seo::canonical('c') === 'https://hs-manacost.ru/battleground/seasons/', 'Seasons canonical');
check(HS_Expansions_Seo::social([])['og:image'] === 'https://fixture.invalid/wp-content/mu-plugins/hs-expansions/share-seasons.jpg', 'Seasons social picture');
$shareSeasons = getimagesize($base . 'share-seasons.jpg');
check([$shareSeasons[0], $shareSeasons[1], $shareSeasons['mime']] === [1200, 630, 'image/jpeg'], 'Seasons picture is a 1200×630 JPEG');
$crumbsSeasons = HS_Expansions_Seo::breadcrumbs('#b', 'seasons');
check(array_column($crumbsSeasons['itemListElement'], 'name') === ['Главная', 'Поля сражений', 'Сезоны'] && end($crumbsSeasons['itemListElement'])['item'] === 'https://hs-manacost.ru/battleground/seasons/', 'Seasons crumbs in the schema');
$listSeasons = HS_Expansions_Seo::item_list('#s', 'seasons');
check($listSeasons['numberOfItems'] === 16 && $listSeasons['itemListElement'][0]['name'] === '15-й сезон' && $listSeasons['name'] === 'Сезоны Полей сражений Hearthstone', 'Seasons list in the schema');
ob_start();
HS_Expansions_Page::head();
check(str_contains((string) ob_get_clean(), 'band/season-15-700.webp'), 'The seasons header art is preloaded');
check(HS_Expansions_Seo::social([])['og:url'] === 'https://hs-manacost.ru/battleground/seasons/', 'Seasons og:url');
$graphSeasons = new Fixture_Graph([['@type' => 'WebPage', '@id' => 'https://hs-manacost.ru/battleground/seasons/#webpage', 'url' => 'https://hs-manacost.ru/battleground/seasons/']]);
HS_Expansions_Seo::schema_graph($graphSeasons);
[$seasonCrumbs, $seasonList, $seasonImage, $seasonNode] = $graphSeasons->added;
check($seasonCrumbs['@id'] === 'https://hs-manacost.ru/battleground/seasons/#breadcrumb' && count($seasonCrumbs['itemListElement']) === 3, 'Seasons crumbs node');
check($seasonList['@id'] === 'https://hs-manacost.ru/battleground/seasons/#seasons' && $seasonList['numberOfItems'] === 16, 'Seasons list node');
check($seasonImage['url'] === 'https://fixture.invalid/wp-content/mu-plugins/hs-expansions/share-seasons.jpg', 'Seasons picture node');
check($seasonNode['url'] === 'https://hs-manacost.ru/battleground/seasons/' && $seasonNode['name'] === 'Все сезоны Полей сражений Hearthstone' && $seasonNode['mainEntity'] === ['@id' => $seasonList['@id']], 'The page node describes the seasons page');
$wp_query->vars['hs_expansions'] = 'sets';
HS_Expansions_Page::forget();

// ---------- Tag header art ----------
$kataklizm = new WP_Term(2409, 'kataklizm');
$tagArt = HS_Expansions_Band::term_art(null, $kataklizm);
check(is_array($tagArt) && str_ends_with($tagArt['src'], '/band/cataclysm-700.webp') && str_contains($tagArt['srcset'], '/band/cataclysm-1400.webp 1400w') && $tagArt['width'] === 1400, 'A set tag gets the set\'s band');
check(str_ends_with(HS_Expansions_Band::term_art(null, new WP_Term(4526, 'audiopokalipsis'))['src'], '/band/mini-festival-of-legends-700.webp'), 'A mini-set tag gets the mini-set\'s band');
check(str_ends_with(HS_Expansions_Band::term_art(null, new WP_Term(4007, '14-sezon-polej-srazhenij'))['src'], '/band/season-14-700.webp'), 'A season tag gets the season\'s band');
$old = HS_Expansions_Band::term_art(null, new WP_Term(93, 'gobliny-i-gnomy'));
check($old['width'] === HS_Expansions_Band::BANDS['goblins-vs-gnomes'][0] && !str_contains($old['srcset'], '1400'), 'An older set without a large band gets its smaller one only');
check(HS_Expansions_Band::term_art('kept', new WP_Term(702, 'intervyu')) === 'kept' && HS_Expansions_Band::term_art(null, new WP_Term(2409, 'kataklizm', 'category')) === null && HS_Expansions_Band::term_art(null, 'x') === null, 'Other tags, rubrics and junk are left alone');
check(HS_Expansions_Band::image('nope') === null, 'Unknown band key');
$rocketTag = '<link rel="preload" data-rocket-preload as="image" href="/old-rubric.webp" fetchpriority="high"><link rel="preload" as="font" href="/f.woff2" data-rocket-preload>';
$GLOBALS['queried'] = new WP_Term(2409, 'kataklizm');
check(HS_Expansions_Band::drop_rocket_preloads($rocketTag) === '<link rel="preload" as="font" href="/f.woff2" data-rocket-preload>', "A set tag page loses WP Rocket's stored image preloads only");
$GLOBALS['queried'] = new WP_Term(702, 'intervyu');
check(HS_Expansions_Band::drop_rocket_preloads($rocketTag) === $rocketTag, 'Other tag pages keep them');
$GLOBALS['queried'] = new WP_Term(2409, 'kataklizm', 'category');
check(HS_Expansions_Band::drop_rocket_preloads($rocketTag) === $rocketTag && HS_Expansions_Band::drop_rocket_preloads(null) === null, 'Rubric pages and junk are left alone');
unset($GLOBALS['queried']);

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
