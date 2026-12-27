<?php
/** Exercise real plugin registration and the frontend resolver, with a warm WordPress cache. */
declare(strict_types=1);

define('ABSPATH', '/');
define('WEEK_IN_SECONDS', 604800);
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);

class WP_Hook { public array $callbacks = []; }
function add_filter($name, $function, $priority = 10, $args = 1) {
    $hook = $GLOBALS['wp_filter'][$name] ??= new WP_Hook();
    $hook->callbacks[$priority][] = compact('function', 'args');
    ksort($hook->callbacks);
}
function add_action(...$args) { add_filter(...$args); }
function apply_filters($name, $value, ...$args) {
    foreach ($GLOBALS['wp_filter'][$name]->callbacks ?? [] as $group) {
        foreach ($group as $entry) {
            $value = $entry['function'](...array_slice([$value, ...$args], 0, $entry['args']));
        }
    }
    return $value;
}
function do_action($name, ...$args) {
    foreach ($GLOBALS['wp_filter'][$name]->callbacks ?? [] as $group) {
        foreach ($group as $entry) {
            $entry['function'](...array_slice($args, 0, $entry['args']));
        }
    }
}
function add_shortcode(...$args) {}
function remove_action(...$args) {}
function is_admin() { return false; }
function is_404() { return false; }
function is_author() { return false; }
function is_category() { return false; }
function is_tag() { return false; }
function is_singular($type = '') { return !is_tax() && in_array($type, ['', 'post'], true); }
function is_tax($type = '') { return isset($GLOBALS['term']) && in_array($type, ['', 'deck_archetype'], true); }
function get_option($key, $default = false) {
    return ['indexpilot_settings' => [], 'blog_public' => '1', 'hs_decks_cache_version' => 3][$key] ?? $default;
}
function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
function home_url($path = '') { return 'https://hs-manacost.ru' . $path; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return trim($value); }
function sanitize_title($value) { return $value; }
function sanitize_title_for_query($value) { return sanitize_title($value); }
function wp_strip_all_tags($value) { return strip_tags($value); }
function absint($value) { return abs((int) $value); }
function number_format_i18n($value) { return (string) $value; }
function __($value) { return $value; }
function is_wp_error($value) { return false; }
function get_bloginfo($key) { return 'Манакост'; }
function get_queried_object() { return $GLOBALS['term'] ?? null; }
function get_queried_object_id() { return get_queried_object()->term_id ?? 0; }
function wp_json_encode($value) { return json_encode($value, JSON_THROW_ON_ERROR); }
function sanitize_key($value) { return strtolower($value); }
function get_the_title($id) { return 'Mage ' . $id; }
function update_meta_cache(...$args) {}
function update_post_caches(...$args) {}
function wp_list_pluck($rows, $key) { return array_column($rows, $key); }
class WP_Query {
    public static int $queries = 0;
    public array $posts;
    public int $found_posts;
    public function __construct($args) {
        ++self::$queries;
        check($args['post_status'] === 'publish' && $args['has_password'] === false, 'Only public decks can appear in the graph');
        check($args['post__in'] === [42, 43], 'Use the current archive format');
        $this->posts = $GLOBALS['scenario'] === 'empty' ? [] : array_map(static fn($id) => (object) [
            'ID' => $id, 'post_type' => 'hs_deck', 'post_status' => 'publish', 'post_password' => '',
        ], [42, 43]);
        $this->found_posts = count($this->posts);
    }
}
function get_post($id) { return null; }
function get_post_meta($id, $key) { return $GLOBALS['post_meta'][$key] ?? ''; }
function get_post_thumbnail_id($id) { return 0; }
function get_permalink($id) { return home_url('/article/'); }

class WP_Term {
    public function __construct(public int $term_id, public string $slug, public string $name, public string $description = '', public int $count = 2) {}
}
function taxonomy_exists($type) { return $type === 'deck_archetype'; }
function get_taxonomy($type) { return (object) ['rewrite' => ['slug' => 'deck-archetype']]; }
function get_term($id) { return $GLOBALS['term']; }
function get_term_link($term) { return apply_filters('term_link', home_url('/deck-archetype/mag/')); }
function get_term_meta($id, $key) { return ''; }
function get_term_by($field, $slug, $type) {
    if ($type === 'deck_archetype' && $slug === 'mag') return get_queried_object();
    $names = ['standart' => 'Стандарт', 'volnyj' => 'Вольный'];
    return isset($names[$slug]) ? new WP_Term(12, $slug, $names[$slug]) : false;
}
function get_transient($key) {
    if (str_starts_with($GLOBALS['scenario'], 'sitemap-')) return $GLOBALS['snapshots'][$key] ?? false;
    if (str_starts_with($key, 'hs_arch_decoded_mode_ids_')) return [42, 43];
    return str_starts_with($key, 'hs_arch_en_aliases_') ? ['jtu quest mage', 'STD Mage', 'Mage'] : [];
}
function add_query_arg($key, $value, $url) { return $url . '?' . urlencode($key) . '=' . urlencode($value); }

class wpdb { public string $prefix = 'wp_'; }
$wpdb = new wpdb();

function check(bool $valid, string $message) {
    if (!$valid) {
        throw new RuntimeException($message);
    }
}

$scenario = $argv[1];
$_SERVER['HTTP_HOST'] = $argv[2] ?? 'hs-manacost.ru';
$_SERVER['REQUEST_URI'] = '/article/';
$root = dirname(__DIR__, 2);
require $root . '/wordpress/mu-plugins/manacost-domain-mirror.php';
require $root . '/wordpress/plugins/indexpilot/indexpilot.php';
do_action('plugins_loaded');
if ($scenario !== 'without-decks') {
    require $root . '/wordpress/plugins/wp-manacost-decks_old/hs-deck-manager/hs-decks-manager.php';
    new HS_Decks_Manager();
}

if (str_starts_with($scenario, 'sitemap-')) {
    define('ARRAY_A', 'ARRAY_A');
    require $root . '/wordpress/mu-plugins/hs-manacost-seo-audit/class-sections-sitemap.php';
    $snapshots = [];
    function set_transient($key, $value, $ttl) { $GLOBALS['snapshots'][$key] = $value; }
    $wpdb = new class extends wpdb {
        public $posts = 'posts', $term_relationships = 'tr', $term_taxonomy = 'tt', $postmeta = 'pm';
        public string $last_error = '';
        public int $reads = 0;
        public function get_results($sql, $output) {
            ++$this->reads;
            $this->last_error = $GLOBALS['scenario'] === 'sitemap-error' ? 'interrupted' : '';
            return [];
        }
    };
    check(HS_Manacost_SEO_Sections_Sitemap::archetype_urls() === [], 'No public formats to list');
    if ($scenario === 'sitemap-error') {
        check(!$snapshots, 'A failed mode query must not persist to either the archive cache or the XML cache');
    } else {
        check(!empty($snapshots) && HS_Manacost_SEO_Sections_Sitemap::archetype_urls() === []
            && $wpdb->reads === 1, 'A successful empty selection can be reused');
    }
    return;
}

function get_terms($args) {
    if (str_starts_with($GLOBALS['scenario'], 'sitemap-')) return [new WP_Term(7, 'mag', 'Маг')];
    check($args['taxonomy'] === 'deck_archetype' && $args['fields'] === 'slugs', 'Only compare archive URLs');
    return $GLOBALS['scenario'] === 'namesake' ? ['mag', 'mag-2'] : ['mag'];
}
function get_post_time($format, $gmt, $id) {
    check($id === 42 && $format === 'U' && $gmt, 'The newest visible build supplies the date');
    return gmmktime(12, 0, 0, 11, 10, 2025);
}
function wp_date($format, $stamp) { return gmdate($format, $stamp); }

// A later editor filter at the same priority must survive template_redirect.
if ($scenario === 'editor') {
    add_filter('indexpilot_title', static fn($title) => "$title | Гайд", 20);
    add_filter('indexpilot_description', static fn($text) => "Гайд. $text", 20);
}
$manual = str_repeat('Новые колоды мага. ', 9) . 'Обзор игр';
check(mb_strlen($manual) === 180, 'Fixture must cover a 180-character manual description');
$resolver = IndexPilot\Plugin::instance()->resolver();
if (in_array($scenario, ['without-decks', 'article'], true)) {
    $post_meta = ['_indexpilot_title' => 'Статья', '_indexpilot_description' => $manual];
    $article = new IndexPilot\Resolver\Context('post', 11, 'post');
    do_action('template_redirect');
    $meta = $resolver->resolve($article);
    check($meta->title === 'Статья' && $meta->description === $manual, 'Article description changed to ' . mb_strlen($meta->description) . ' characters');
    check($meta->og_description === $manual, 'OG must inherit the complete manual description');
    $post_meta['_indexpilot_og_description'] = 'Своя подпись';
    check($resolver->resolve($article)->og_description === 'Своя подпись', 'Explicit OG override lost');
    check(apply_filters('aioseo_description', $manual) === $manual, 'Article description changed in AIOSEO');
    return;
}

$mode = $scenario === 'volnyj' ? 'volnyj' : 'standart';
$_GET['hs_mode'] = $mode;
$_SERVER['REQUEST_URI'] = '/deck-archetype/mag/?hs_mode=' . $mode;
$term = $scenario === 'namesake' ? new WP_Term(7, 'mag', 'Маг', '', 19) : new WP_Term(7, 'mag', 'Маг', $manual);
add_filter('hs_decks_disable_filtering', static fn() => true);
$archive = new IndexPilot\Resolver\Context('term', 7, 'deck_archetype');
do_action('template_redirect');
$meta = $resolver->resolve($archive);
$title = apply_filters('aioseo_title', '');
$description = apply_filters('aioseo_description', '');
$canonical = home_url($_SERVER['REQUEST_URI']);
$items = apply_filters('hs_decks_archetype_schema_items', [], 7);
check(WP_Query::$queries === 1, 'Robots, the description and schema must share the same selection');
if ($scenario === 'empty') {
    check(!$items && $meta->robots === ['noindex', 'follow'], 'An empty format has no indexable collection');
    check(str_contains($description, 'нет доступных колод'), 'Do not advertise unavailable decks');
    return;
}
check(array_column($items, 'id') === [42, 43] && $items[0]['name'] === 'Mage 42'
    && $items[0]['url'] === get_permalink(42), 'Schema must match the first archive page');
check(str_contains($title, $mode === 'volnyj' ? 'Вольный' : 'Стандарт'), 'Missing deck format');
if ($scenario === 'namesake') {
    check(str_contains($title, '2 колоды на 10.11.2025'), 'The name alone cannot identify two archives');
    check(str_contains($description, '2 колоды') && str_contains($description, '10.11.2025'), 'Describe the public format, not the term count');
} else {
    check(str_contains($title, '(Mage)') && !str_contains($title, 'jtu') && !str_contains($title, 'STD'), 'Only the public English alias belongs in the title');
    check(mb_strlen($description) <= 160 && str_ends_with($description, '…') && str_starts_with($manual, mb_substr($description, 0, -1) . ' '), 'Archive description must end at a word boundary');
}
check($meta->title === $title . ($scenario === 'editor' ? ' | Гайд' : ''), 'Duplicate title override');
check($meta->description === ($scenario === 'editor' ? 'Гайд. ' : '') . $description, 'Duplicate description override');
check($meta->og_title === $meta->title && $meta->og_description === $meta->description, 'Archive social metadata mismatch');
check(apply_filters('aioseo_facebook_tags', [])['og:description'] === $description, 'Missing AIOSEO social description');
check($meta->canonical === $canonical && apply_filters('aioseo_canonical_url', '') === $canonical, 'Canonical must keep the format on .ru');
$expected = ['index', 'follow'];
if ($_SERVER['HTTP_HOST'] === 'hs-manacost.com') {
    $expected = ['noindex', 'follow'];
} elseif ($scenario === 'namesake') {
    // The full term is above the thin archive threshold, even with just two decks in this format.
    $expected = ['index', 'max-image-preview:large', 'max-snippet:-1', 'max-video-preview:-1', 'follow'];
}
check($meta->robots === $expected, 'Incorrect robots on ' . $_SERVER['HTTP_HOST']);
