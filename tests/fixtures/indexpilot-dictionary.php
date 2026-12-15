<?php
define('ABSPATH', __DIR__);
require dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-indexpilot-editorial/dictionary.php';

function expect($condition, $why) {
    if (!$condition) {
        throw new RuntimeException($why);
    }
}
function current_user_can($cap) { return $cap !== $GLOBALS['denied']; }
function get_taxonomy($name) { return (object) ['cap' => (object) ['manage_terms' => "manage_$name"]]; }
function get_term($id, $taxonomy) {
    if ($taxonomy === 'post_tag' && $id === 22) {
        $service = new WP_Term();
        $service->slug = 'home';
        return $service;
    }
    if ($taxonomy === 'category' && $id >= 100 && $id <= 355) return new WP_Term();
    return in_array($id, $taxonomy === 'category' ? [11, 12] : [21], true) ? new WP_Term() : null;
}
class WP_Term { public $slug = 'test'; }
function get_current_user_id() { return 73; }
function current_time($format) { return '2026-12-15 12:00:00'; }
function get_option($name, $default) { return $GLOBALS['options'][$name] ?? $default; }
function update_option($name, $data, $autoload) {
    expect(false === $autoload, 'autoload');
    if ($GLOBALS['fail']) {
        return false;
    }
    ++$GLOBALS['writes'];
    $GLOBALS['options'][$name] = $data;
    return true;
}
function wp_create_nonce($action) { return hash('sha256', $action); }
function wp_verify_nonce($value, $action) { return $value === hash('sha256', $action); }
function wp_unslash($s) { return stripslashes($s); }
function sanitize_text_field($s) { return trim(strip_tags($s)); }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
function esc_attr($s) { return htmlspecialchars($s); }
function esc_html($s) { return htmlspecialchars($s); }
function esc_textarea($s) { return htmlspecialchars($s); }
function page($action = '', $json = '', $nonce = '') {
    $_SERVER['REQUEST_METHOD'] = $action ? 'POST' : 'GET';
    $_POST = ['hs_dict_action' => $action, 'hs_dict_json' => addslashes($json), 'hs_dict_nonce' => $nonce];
    ob_start();
    HS_IndexPilot_Dictionary::render();
    return ob_get_clean();
}
function nonce($html, $action) {
    preg_match_all('~<form\b.*?</form>~s', $html, $forms);
    foreach ($forms[0] as $form) {
        if (str_contains($form, 'value="' . $action . '"') && preg_match('/name="hs_dict_nonce" value="(\w+)"/', $form, $m)) {
            return $m[1];
        }
    }
    throw new RuntimeException("No $action form: $html");
}
$writes = 0;
$denied = '';
$fail = false;
$rule = ['categories' => [11], 'tags' => [21], 'topic' => 'Жрец', 'hub' => '/decks/priest/',
         'queries' => ['колоды жреца'], 'questions' => ['Как выбрать?'], 'intent' => 'Выбор',
         'synonyms' => ['Прист']];
$row = $rule + ['format' => 'Стандарт'];
$json = json_encode([$row], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
expect(is_callable([HS_IndexPilot_Dictionary::class, 'validated_json']), 'import validator unavailable');
expect(HS_IndexPilot_Dictionary::validated_json($json) === $json && !$writes, 'validation without writes');
try {
    HS_IndexPilot_Dictionary::validated_json(json_encode([array_replace($row, ['tags' => [11]])]));
    throw new RuntimeException('import accepted wrong taxonomy');
} catch (InvalidArgumentException $expected) {
    expect(!$writes, 'invalid import made no writes');
}
$preview = nonce(page(), 'preview');
foreach (['https://example.org/', '//evil/', '/\\evil/', '/%2fhost', '/../x/', '/a?x=1'] as $path) {
    $bad = json_encode([array_replace($row, ['hub' => $path])]);
    expect(!str_contains(page('preview', $bad, $preview), 'value="apply"'), $path);
}
foreach ([[$row + ['extra' => 1]], [$rule + ['priority' => 10]], [array_replace($row, ['tags' => [22]])],
          [$row, $row], [$row, ['bad']], [array_replace($row, ['tags' => [11]])],
          [array_replace($row, ['categories' => ['11']])], [array_replace($row, ['questions' => [false]])]] as $bad) {
    expect(!str_contains(page('preview', json_encode($bad), $preview), 'value="apply"'), 'invalid batch');
}
$html = page('preview', $json, $preview);
expect(str_contains($html, 'Добавлено') && !$writes, 'preview only');
$confirm = nonce($html, 'apply');
expect(preg_match('~<textarea hidden name="hs_dict_json">(.*?)</textarea>~s', $html, $match), 'confirmation payload');
$json = html_entity_decode($match[1]);
expect(json_decode($json, true) === [$row], 'round trip');
page('apply', $json, $preview);
page('apply', '[]', $confirm);
foreach (['manage_options', 'manage_category', 'manage_post_tag'] as $denied) {
    expect(!str_contains(page('apply', $json, $confirm), 'hs_dict_json'), 'permissions');
}
$denied = '';
expect(!$writes, 'no unauthorized changes');
$html = page('apply', $json, $confirm);
expect($writes === 1 && HS_IndexPilot_Dictionary::rules() === [$rule], 'rule contract');
expect(str_contains($html, '73') && str_contains($html, '2026-12-15'), 'reviewer and date');
page('apply', $json, $confirm);
expect(!str_contains(page('preview', $json, $preview), 'value="apply"') && $writes === 1, 'idempotence');
$same = array_replace($row, ['categories' => [11, 11], 'queries' => ['колоды жреца', 'колоды жреца']]);
expect(!str_contains(page('preview', json_encode([$same]), $preview), 'value="apply"'), 'normalized repeat');
expect(str_contains(page('preview', '[]', $preview), 'Удалено'), 'explicit deletion');
$second = str_replace('Жрец', 'Новая тема', $json);
$change = page('preview', $second, $preview);
expect(str_contains($change, 'Жрец') && str_contains($change, 'Новая тема') &&
       str_contains($change, 'Тема') && !str_contains($change, 'ID меток'), 'only changed fields');
$stale = nonce(page('preview', '[]', $preview), 'apply');
$fail = true;
expect(str_contains(page('apply', $second, nonce($change, 'apply')), 'role="alert"'), 'write failure');
$fail = false;
$html = page('apply', $second, nonce($change, 'apply'));
page('apply', '[]', $stale);
expect($writes === 2 && HS_IndexPilot_Dictionary::rules()[0]['topic'] === 'Новая тема', 'stale preview');
$undo = page('undo', '', nonce($html, 'undo'));
expect($writes === 2 && str_contains($undo, 'Жрец'), 'preview undo');
page('apply', $json, nonce($undo, 'apply'));
expect($writes === 3 && HS_IndexPilot_Dictionary::rules() === [$rule], 'restore');

foreach ([-1, 10001, '3', 1.5, true, null, []] as $bad) {
    expect(!str_contains(page('preview', json_encode([$row + ['priority' => $bad]]), $preview), 'value="apply"'), 'invalid priority');
}
expect(str_contains(page('preview', json_encode([$row + ['priority' => 0]]), $preview), 'Изменений нет'), 'implicit zero');
$priority = json_encode([$row + ['priority' => 10000]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$change = page('preview', $priority, $preview);
expect(str_contains($change, 'Приоритет') && str_contains($change, '<ins>10000</ins>'), 'priority diff');
$html = page('apply', $priority, nonce($change, 'apply'));
expect(HS_IndexPilot_Dictionary::rules()[0]['priority'] === 10000, 'priority saved');
$undo = page('undo', '', nonce($html, 'undo'));
expect(str_contains($undo, '<del>10000</del>'), 'priority undo preview');
page('apply', $json, nonce($undo, 'apply'));
expect(HS_IndexPilot_Dictionary::rules() === [$rule], 'legacy rule restored');

$many = [];
foreach (range(100, 355) as $id) {
    $many[] = ['categories' => [$id], 'queries' => [str_repeat('я', 220)]] + $row;
}
$batch = json_encode($many, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
expect(strlen($batch) > 131072, 'large fixture');
$limit = str_pad($batch, 524288);
expect(!str_contains(page('preview', $limit . ' ', $preview), 'value="apply"'), 'byte overflow');
$overflow = json_encode([...$many, $row], JSON_UNESCAPED_UNICODE);
expect(!str_contains(page('preview', $overflow, $preview), 'value="apply"'), 'rule overflow');
$change = page('preview', $limit, $preview);
expect(str_contains($change, 'value="apply"'), '256 rules and 512 KiB');
expect(preg_match('~<textarea hidden name="hs_dict_json">(.*?)</textarea>~s', $change, $match), 'large confirmation');
page('apply', html_entity_decode($match[1]), nonce($change, 'apply'));
expect(count(HS_IndexPilot_Dictionary::rules()) === 256, 'large round trip');
echo "PASS\n";
