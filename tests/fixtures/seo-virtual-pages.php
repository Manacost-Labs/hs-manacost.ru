<?php
/** Each virtual route must tell IndexPilot its own page URL before the graph is built. */
declare(strict_types=1);

define('ABSPATH', '/');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('MINUTE_IN_SECONDS', 60);
function add_action(...$args) {}
function add_filter($hook, $callback, $priority = 10, ...$args) { $GLOBALS['filters'][$hook][$priority][] = $callback; }
function apply_filters($hook, $value, ...$args) {
    $groups = $GLOBALS['filters'][$hook] ?? [];
    ksort($groups);
    foreach ($groups as $callbacks) {
        foreach ($callbacks as $callback) $value = $callback($value, ...$args);
    }
    return $value;
}
function home_url($path = '') { return 'https://' . $_SERVER['HTTP_HOST'] . $path; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_load_alloptions() { return []; }
function get_option($key, $default = false) { return $default; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return trim($value); }
function get_query_var($key) { return $GLOBALS['wp_query']->get($key); }
function status_header($status) { if (200 !== $status) throw new RuntimeException('Unexpected status'); }
class WP_Query {
    public array $vars = [];
    public function is_main_query(): bool { return true; }
    public function is_404(): bool { return false; }
    public function get($key, $default = '') { return $this->vars[$key] ?? $default; }
}
$wp_query = new WP_Query();
$root = dirname(__DIR__, 2) . '/wordpress/mu-plugins/';
foreach (['hs-bg-timewarp', 'hs-bg-games', 'hs-bg-video', 'hs-matchups', 'hs-arena-card-tiers',
          'hs-arena-class-tiers', 'hs-arena-legendaries', 'hs-expansions', 'hs-assemble'] as $module) {
    foreach (['page', 'seo'] as $file) require $root . $module . '/' . $file . '.php';
}
require $root . 'hs-arena-card-tiers/sitemap.php';
foreach (['sync', 'filters', 'summary', 'render'] as $module) require $root . 'hs-bg-games/' . $module . '.php';
require $root . 'hs-bg-games/meta.php';
require $root . 'hs-bg-timewarp/data.php';
require $root . 'hs-assets.php';
require $root . 'manacost-domain-mirror.php';
foreach ([HS_BG_Timewarp_Seo::class, HS_BG_Games_Seo::class, HS_BG_Video_Seo::class, HS_Matchups_Seo::class,
          HS_Arena_Card_Tiers_Seo::class, HS_Arena_Class_Tiers_Seo::class, HS_Arena_Legendaries_Seo::class,
          HS_Expansions_Seo::class, HS_Assemble_Seo::class] as $class) {
    $class::register();
}
$routes = [
    '/arena/' => ['hs_arena_class_tiers' => 2],
    '/arena/class-tier-list/' => ['hs_arena_class_tiers' => 1],
    '/arena/card-tier-list/' => ['hs_arena_card_tiers' => 'all'],
    '/arena/legendary-groups/' => ['hs_arena_legendaries' => 1],
    '/battleground/games/' => ['hs_bg_games' => 1],
    '/battleground/timewarp/' => ['hs_bg_timewarp' => 1],
    '/battleground/video/' => ['hs_bg_video' => 1],
    '/expansions/' => ['hs_expansions' => 'sets'],
    '/matchups/' => ['hs_matchups' => 'standard'],
    '/matchups/wild/' => ['hs_matchups' => 'wild'],
    '/standard/assemble/' => ['hs_assemble' => 1],
    '/assets/' => ['hs_assets' => 1],
];
$base = $filters;
$failed = [];
foreach (['hs-manacost.ru', 'hs-manacost.com'] as $host) {
    $_SERVER['HTTP_HOST'] = $host;
    foreach ($routes as $path => $vars) {
        $_SERVER['REQUEST_URI'] = $path;
        $wp_query->vars = $vars;
        $filters = $base;
        HS_Assets::prepare();
        $url = 'https://hs-manacost.ru' . $path;
        $own = apply_filters('indexpilot_own_url', home_url('/'), null);
        $canonical = apply_filters('indexpilot_canonical', home_url('/'), null);
        if ($url !== $canonical || !in_array($own, [$url, home_url($path)], true)) $failed[] = $host . $path . ' ' . $own . ' ' . $canonical;
    }
    $filters = $base;
    $wp_query->vars = [];
    if ('https://original/' !== apply_filters('indexpilot_own_url', 'https://original/', null)) $failed[] = 'off route';
}
if ($failed) throw new RuntimeException(implode("\n", $failed));
echo "PASS\n";
