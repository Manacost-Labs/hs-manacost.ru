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
function wp_strip_all_tags($value) { return strip_tags($value); }
function absint($value) { return abs((int) $value); }
function number_format_i18n($value) { return (string) $value; }
function __($value) { return $value; }
function is_wp_error($value) { return false; }
function get_bloginfo($key) { return 'Манакост'; }
function get_queried_object() { return $GLOBALS['term'] ?? null; }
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
    $names = ['standart' => 'Стандарт', 'volnyj' => 'Вольный'];
    return isset($names[$slug]) ? new WP_Term(12, $slug, $names[$slug]) : false;
}
function get_transient($key) {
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
$term = new WP_Term(7, 'mag', 'Маг', $manual);
$archive = new IndexPilot\Resolver\Context('term', 7, 'deck_archetype');
do_action('template_redirect');
$meta = $resolver->resolve($archive);
$title = apply_filters('aioseo_title', '');
$description = apply_filters('aioseo_description', '');
$canonical = home_url($_SERVER['REQUEST_URI']);
check(str_contains($title, $mode === 'volnyj' ? 'Вольный' : 'Стандарт'), 'Missing deck format');
check(str_contains($title, '(Mage)') && !str_contains($title, 'jtu') && !str_contains($title, 'STD'), 'Only the public English alias belongs in the title');
check(mb_strlen($description) <= 160 && str_ends_with($description, '…') && str_starts_with($manual, mb_substr($description, 0, -1) . ' '), 'Archive description must end at a word boundary');
check($meta->title === $title . ($scenario === 'editor' ? ' | Гайд' : ''), 'Duplicate title override');
check($meta->description === ($scenario === 'editor' ? 'Гайд. ' : '') . $description, 'Duplicate description override');
check($meta->og_title === $meta->title && $meta->og_description === $meta->description, 'Archive social metadata mismatch');
check(apply_filters('aioseo_facebook_tags', [])['og:description'] === $description, 'Missing AIOSEO social description');
check($meta->canonical === $canonical && apply_filters('aioseo_canonical_url', '') === $canonical, 'Canonical must keep the format on .ru');
$expected = $_SERVER['HTTP_HOST'] === 'hs-manacost.com' ? 'noindex' : 'index';
check($meta->robots === [$expected, 'follow'], 'Incorrect robots on ' . $_SERVER['HTTP_HOST']);
