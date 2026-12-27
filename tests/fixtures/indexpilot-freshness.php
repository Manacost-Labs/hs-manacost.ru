<?php
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
$root = dirname(__DIR__, 2) . '/wordpress/mu-plugins/';
$options = [];
$allowed = true;
$queries = 0;
function check($ok, $why) { if (!$ok) throw new RuntimeException($why); }
$editor = false;
function current_user_can($cap, $id = 0) {
    return $GLOBALS['allowed'] && ($GLOBALS['editor'] ? $cap === 'edit_others_posts' || ($cap === 'edit_post' && $id === 1) : true);
}
function wp_unslash($s) { return $s; }
function sanitize_text_field($s) { return trim(strip_tags($s)); }
function sanitize_textarea_field($s) { return trim(strip_tags($s)); }
function wp_verify_nonce($nonce, $action) { return $nonce === 'good' && $action === 'hs_ip_freshness'; }
function wp_create_nonce($action) { return $action === 'hs_ip_freshness' ? 'good' : 'bad'; }
function esc_html($s) { return htmlspecialchars($s); }
function esc_attr($s) { return htmlspecialchars($s); }
function esc_textarea($s) { return htmlspecialchars($s); }
function esc_url($s) { return htmlspecialchars($s); }
function absint($value) { return abs((int)$value); }
function wp_prime_option_caches($keys) {}
function get_current_user_id() { return 12; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $GLOBALS['catalogue'][$key] ?? $default; }
function update_option($key, $value, $autoload) {
    check($autoload === false, 'no autoload');
    if (get_option($key) === $value) return false;
    $GLOBALS['options'][$key] = $value;
    return true;
}
function add_option($key, $value, $deprecated, $autoload) {
    return get_option($key) === false && update_option($key, $value, $autoload);
}
function get_edit_post_link($id) { return "/edit/$id"; }
function get_post_meta($id, $key, $single) {
    check($key === 'post_views_count' && $single, 'traffic source');
    return [1 => '918', 2 => '0'][$id] ?? '';
}
function get_posts($args) {
    ++$GLOBALS['queries'];
    check($args['post_type'] === 'post' && $args['post_status'] === 'publish' &&
        $args['has_password'] === false && $args['posts_per_page'] > 0 &&
        $args['posts_per_page'] <= 100, 'bounded public articles');
    return $GLOBALS['posts'];
}
function article($id, $title, $body) {
    return (object)['ID' => $id, 'post_title' => $title, 'post_content' => $body];
}
$posts = [
    article(1, 'Гайд <X>', '[hs_card_change card="BE_036"] Контроль Жрец'),
    article(2, 'Матриарх', ''),
    article(3, 'Ссылка', '<a href="/archetypes/wild/control-priest/">Гайд</a>'),
    article(4, 'Лишнее', 'BE_0360 матриархат'),
];
foreach (['values', 'parse', 'data'] as $file) require_once $root . "hs-archetypes/$file.php";
$catalogue = [
    HS_Archetypes_Data::CARDS_OPTION => [101 => ['BE_036', 'МАТРИАРХ', 10, ''], 102 => ['BE_037', 'МАТРИАРХ', 10, '']],
    HS_Archetypes_Data::OPTION => ['formats' => [
        'wild' => ['items' => ['control-priest' => ['name'=>'Контроль Жрец','en'=>'Control Priest']]],
        'standard' => ['items' => ['cannon-warrior' => ['name'=>'Cannon Воин','en'=>'Cannon Warrior']]],
    ]],
];
function page($data = [], $get = []) {
    $_POST = $data;
    $_GET = $get;
    $_SERVER['REQUEST_METHOD'] = $data ? 'POST' : 'GET';
    ob_start();
    HS_IndexPilot_Freshness::render();
    return ob_get_clean();
}
$file = $root . 'hs-indexpilot-editorial/freshness.php';
check(is_file($file), 'missing patch queue');
require $file;
$scan = ['hs_fresh_action'=>'scan','hs_fresh_nonce'=>'good','patch'=>'37.0.2',
    'cards'=>"BE_036\nBE_036", 'archetypes'=>'Контроль Жрец'];
$posts[] = article(6, 'Тест', 'BE_037');
$matches = HS_IndexPilot_Freshness_Scan::run(['Матриарх'], []);
check(isset($matches[1], $matches[6]), 'all localized card IDs');
array_pop($posts);
$posts[] = article(7, 'Архив', 'Cannon Воин');
$posts[] = article(8, 'Новый гайд', 'Воин с Главным канониром');
foreach (['cannon-warrior', 'Cannon Warrior', 'Cannon Воин', 'Воин с Главным канониром'] as $alias) {
    $matched = HS_IndexPilot_Freshness_Scan::run([], [$alias]);
    check(array_keys($matched) === [7, 8], 'Find both old and current names from ' . $alias);
}
array_pop($posts);
array_pop($posts);
$queries = 0;
$allowed = false;
check(!str_contains(page($scan), 'BE_036'), 'denied');
$allowed = true;
page();
page(['hs_fresh_nonce'=>'bad'] + $scan);
page(['patch'=>'../bad'] + $scan);
page(['cards'=>'','archetypes'=>''] + $scan);
check(!$queries && !$options, 'invalid requests are read only');
$html = page($scan);
check(substr_count($html, '/edit/') === 3 && !str_contains($html, '/edit/4'), 'card, alias, slug, word boundaries');
check(str_contains($html, 'Карта') && str_contains($html, 'Архетип') && !str_contains($html, '<X>'), 'reasons and escaping');
check(str_contains($html, '918') && str_contains($html, 'нет данных'), 'traffic and unknown');
$before = $options;
page($scan);
check($before === $options, 'repeat unchanged');
$close = ['hs_fresh_action'=>'close','hs_fresh_nonce'=>'good','patch'=>'37.0.2','article'=>'1','comment'=>'Проверено'];
page(['comment'=>'  '] + $close);
page(['article'=>'4'] + $close);
page(['hs_fresh_nonce'=>'bad'] + $close);
check($before === $options, 'close requires comment, existing task and nonce');
$editor = true;
page(['patch'=>'39.1'] + $scan);
page(['article'=>'2'] + $close);
check($before === $options && !str_contains(page(), 'hs-cards'), 'editor cannot scan or close inaccessible task');
page($close);
check($before !== $options, 'editor can close editable task');
$editor = false;
$closed = $options;
page(['comment'=>'Повтор'] + $close);
page($scan);
check($closed === $options, 'preserve closed task');
$posts[] = article(5, 'Новая статья', 'BE_285');
$html = page(['cards'=>'BE_285'] + $scan);
check(str_contains($html, '/edit/5') && str_contains($html, 'Проверено'), 'patch amended, archive kept');
$html = page(['patch'=>'37.1'] + $scan);
check(!str_contains($html, 'Проверено') && str_contains($html, '/edit/1'), 'new independent patch');
check(str_contains(page([], ['patch'=>'37.0.2']), 'Проверено'), 'old patch accessible');
for ($i = 10; $i < 25; $i++) $posts[] = article($i, 'Матриарх', '');
$html = page($scan);
check(substr_count($html, '/edit/') === 10, 'first page bounded');
$html = page([], ['patch'=>'37.0.2','batch'=>'2']);
check(substr_count($html, '/edit/') === 9 && str_contains($html, '/edit/24'), 'second page');
echo "PASS\n";
