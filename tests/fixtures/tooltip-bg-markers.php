<?php
/**
 * Markers before Battlegrounds names in [hs_bg]: hero frame, crown (trinkets, anomalies), bloodstone
 * (dark gifts), hourglass (companions) and, through the hs_smart_tooltip_bg_marker filter, the chronum
 * price of timewarp cards (hs-bg-timewarp). Prints «ok» or fails with the first broken expectation.
 */
define('ABSPATH', __DIR__ . '/');
$GLOBALS['filters'] = [];
function __($text, $domain = '') { return $text; }
function add_action(...$args) {}
function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['filters'][$hook][] = $callback; }
function apply_filters($hook, $value, ...$args) {
    foreach ($GLOBALS['filters'][$hook] ?? [] as $callback) { $value = $callback($value, ...$args); }
    return $value;
}
function add_shortcode(...$args) {}
function register_deactivation_hook(...$args) {}
function do_action(...$args) {}
function get_transient($key) { return false; }
function set_transient(...$args) { return true; }
function delete_transient(...$args) { return true; }
function wp_cache_get($key, $group, $force, &$found) { $found = false; return false; }
function wp_cache_set(...$args) { return true; }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
function wp_parse_url($url) { return parse_url($url); }
function plugin_dir_path($file) { return dirname($file) . '/'; }
function plugin_dir_url($file) { return 'https://test.hs-manacost.ru/plugins/' . basename(dirname($file)) . '/'; }
function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function home_url($path = '') { return 'https://test.hs-manacost.ru' . $path; }
function wp_kses($v, $tags) { return strip_tags($v, '<b><strong><em>'); }
function shortcode_atts($defaults, $atts, $shortcode) { return array_merge($defaults, array_intersect_key((array) $atts, $defaults)); }
function wp_get_upload_dir() { return ['baseurl' => 'https://test.hs-manacost.ru/wp-content/uploads']; }
function check($ok, $message) { if (!$ok) { fwrite(STDERR, $message . "\n"); exit(1); } }

$root = dirname(__DIR__, 2);
require $root . '/wordpress/mu-plugins/manacost-koloda-api.php';
require $root . '/wordpress/plugins/hs-tooltip/hs-smart-tooltip.php';
// hs-bg-timewarp's filter with a known price, without its snapshot.
add_filter('hs_smart_tooltip_bg_marker', function ($marker, $id, $entry, $kind) {
    if (($kind !== '' && $kind !== 'timewarp') || $id !== 'BG37_Giant_524') { return $marker; }
    return ['src' => 'https://test.hs-manacost.ru/wp-content/mu-plugins/hs-bg-timewarp/assets/chronum-2.webp', 'alt' => "2\u{00A0}хронума", 'kind' => 'chronum'];
}, 10, 4);

$render = function (string $id, string $label, array $extra = []) {
    return hs_smart_tooltip_bgs_shortcode(array_merge(['id' => $id], $extra), $label);
};
$bg = 'https://test.hs-manacost.ru/plugins/hs-tooltip/bg_icon/';
$minion = $render('BG19_010', 'Сточной крысой');
check(str_contains($minion, 'class="hs-bg-tier"') && !str_contains($minion, 'hs-bg-mark'), "A minion keeps its tavern tier: $minion");
$hero = hs_smart_tooltip_get_bgs_dictionary()['by_id'];
$hero_id = null;
$trinket_id = null;
$anomaly_id = null;
foreach ($hero as $id => $entry) {
    $type = $entry['type'] ?? '';
    if ($type === 'HERO' && $hero_id === null) { $hero_id = (string) $id; }
    if ($type === 'BATTLEGROUND_TRINKET' && $trinket_id === null) { $trinket_id = (string) $id; }
    if ($type === 'BATTLEGROUND_ANOMALY' && $anomaly_id === null) { $anomaly_id = (string) $id; }
}
check($hero_id && $trinket_id && $anomaly_id, 'The shipped dictionary has heroes, trinkets and anomalies');
$out = $render($hero_id, 'Герой');
check(str_contains($out, '<img class="hs-bg-mark hs-bg-mark--hero" src="' . $bg . 'mark-hero.webp" alt="Герой" title="Герой"'), "Hero frame before a hero: $out");
check(!str_contains($out, 'hs-bg-tier'), "No tavern tier next to a marker: $out");
$out = $render($trinket_id, 'Аксессуар');
check(str_contains($out, 'hs-bg-mark--trinket" src="' . $bg . 'mark-bg.webp"'), "Crown before a trinket: $out");
$out = $render($anomaly_id, 'Аномалия');
check(str_contains($out, 'hs-bg-mark--anomaly" src="' . $bg . 'mark-bg.webp"'), "Crown before an anomaly: $out");
$out = $render('BG19_010', 'Дар', ['kind' => 'dark_gift']);
check(str_contains($out, 'hs-bg-mark--dark-gift" src="' . $bg . 'mark-dark-gift.webp" alt="Тёмный дар"'), "Bloodstone for kind=dark_gift: $out");
$out = $render('BG19_010', 'Компаньон', ['kind' => 'companion']);
check(str_contains($out, 'hs-bg-mark--companion" src="' . $bg . 'mark-companion.webp"'), "Hourglass for kind=companion: $out");
$out = $render('BG37_Giant_524', 'Хрономальная гниль');
check(str_contains($out, '<img class="hs-bg-mark hs-bg-mark--chronum" src="https://test.hs-manacost.ru/wp-content/mu-plugins/hs-bg-timewarp/assets/chronum-2.webp" alt="2' . "\u{00A0}" . 'хронума"'), "Chronum price before a timewarp card: $out");
$out = $render($hero_id, 'Без значка', ['kind' => 'none']);
check(!str_contains($out, 'hs-bg-mark'), "kind=none drops the marker: $out");
$out = $render('BG19_010', 'Крыса', ['kind' => '"><script>']);
check($out === $minion || (str_contains($out, 'hs-bg-tier') && !str_contains($out, '<script')), "Unknown kinds are ignored: $out");
$out = $render('BG19_010', 'Крыса', ['kind' => 'bogus']);
check(!str_contains($out, 'hs-bg-mark--bogus') && str_contains($out, 'hs-bg-tier'), "An unknown kind adds no marker: $out");
check(hs_smart_tooltip_bg_kind('Dark_Gift ') === 'dark_gift' && hs_smart_tooltip_bg_kind(['x']) === '' && hs_smart_tooltip_bg_kind('bogus') === '', 'Kinds come from the allow-list only');
check(array_keys(hs_smart_tooltip_bg_kind_icons()) === ['hero', 'trinket', 'anomaly', 'dark_gift', 'companion'], 'Editor gets every marker');
foreach (hs_smart_tooltip_bg_kind_icons() as $kind => $icon) {
    check(is_file($root . '/wordpress/plugins/hs-tooltip/bg_icon/' . basename($icon['src'])), "Marker file for $kind ships with the plugin");
}
echo "ok\n";
