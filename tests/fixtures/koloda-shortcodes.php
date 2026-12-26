<?php
/** Load the real shortcode registrations against a disposable, read-only request. */
define('ABSPATH', '/fixture/');
define('DAY_IN_SECONDS', 86400);
function add_action($name, $handler) { $GLOBALS['hooks'][$name][] = $handler; }
function add_filter($name, $handler) { add_action($name, $handler); }
function add_shortcode($tag, $handler) { $GLOBALS['shortcodes'][$tag] = $handler; }
function register_activation_hook(...$args) {}
function register_rest_route($namespace, $path, $spec) { $GLOBALS['routes'][$namespace . $path] = $spec['methods']; }
function is_admin() { return false; }
function is_singular() { return false; }
function get_the_ID() { return 73; }
function get_option($name, $default = false) { return $default; }
function shortcode_atts($defaults, $args) { return array_merge($defaults, $args); }
function do_shortcode($content) { ob_start(); echo 'nested-output'; return $content; }
function wp_enqueue_script(...$args) {}
function wp_enqueue_style(...$args) {}
function plugin_dir_url($file) { return '/fixture/'; }
function plugin_dir_path($file) { return dirname($file) . '/'; }
function plugins_url(...$args) { return '/fixture'; }
function wp_create_nonce($action) { return 'obsolete-value'; }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES); }
function esc_html($value) { return esc_attr($value); }
function esc_url($value) { return esc_attr($value); }
function esc_url_raw($value) { return $value; }
function admin_url($path) { return '/wp-admin/' . $path; }
function rest_url($path) { return '/wp-json/' . $path; }

$plugins = dirname(__DIR__, 2) . '/wordpress/plugins/';
require $plugins . 'koloda-vip-locker/simple-vip-locker.php';
require $plugins . 'koloda-content-shortcodes/koloda-content-shortcodes.php';

foreach ($hooks['rest_api_init'] as $callback) {
    if ($callback === 'svl_unlock_register_route') {
        $callback();
    }
}
$level = ob_get_level();
$locks = [];
foreach (['vip_locker', 'panelVIP'] as $tag) {
    $locks[] = $shortcodes[$tag](['code' => 'hidden-fixture-code'], 'hidden-fixture-body');
}
foreach ($hooks['the_content'] as $callback) {
    if ($callback === 'svl_reset_locker_counter') {
        $callback('fixture');
    }
}
$rerender = $shortcodes['vip_locker'](['code' => 'hidden-fixture-code'], 'hidden-fixture-body');
if ($level !== ob_get_level()) {
    throw new RuntimeException('Unexpected buffer left open');
}
ob_start();
svl_footer_scripts();
$script = ob_get_clean();
$table = $shortcodes['table'](['color' => 'red'], 'Класс|Маг[row]Режим|A & B');
$legacy = $shortcodes['table']([], "Класс|Маг\nРежим|A & B");
echo json_encode([
    'actions' => array_keys($hooks), 'routes' => $routes,
    'rerender' => $rerender, 'locks' => $locks, 'script' => $script, 'tables' => [$table, $legacy],
], JSON_THROW_ON_ERROR);
