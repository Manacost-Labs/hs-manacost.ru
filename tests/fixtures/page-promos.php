<?php
// Page promos: section list, art files, block markup, asset scoping and the editor entry point, without WordPress.
declare(strict_types=1);

define('ABSPATH', '/');

$root = dirname(__DIR__, 2);
$plugin = $root . '/wordpress/mu-plugins/hs-page-promos';
$enqueued = [];
$hooks = [];
$screen = null;
$queried = null;
$singular = true;
$can_edit = true;
$block_editor = false;

class WP_Post {
    public int $ID = 7;
    public string $post_content = '';
    public string $post_type = 'post';
}
class WP_Screen {
    public function __construct(public string $base, public string $post_type) {}
}
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($url) { return preg_match('#^https?://#', (string) $url) ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8') : ''; }
function esc_html__($text, $domain = '') { return esc_html($text); }
function esc_html_e($text, $domain = '') { echo esc_html($text); }
function esc_attr_e($text, $domain = '') { echo esc_attr($text); }
function __($text, $domain = '') { return $text; }
function checked($a, $b) { echo (string) $a === (string) $b ? " checked='checked'" : ''; } // Same quoting as WordPress.
function home_url($path = '') { return 'https://hs-manacost.ru' . $path; }
function plugins_url($path, $file) { return 'https://fixture.invalid/wp-content/mu-plugins/' . basename(dirname($file)) . '/' . $path; }
function add_query_arg($key, $value, $url) { return $url . '?' . $key . '=' . $value; }
function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][$hook][] = [$callback, $priority]; return true; }
function add_filter($hook, $callback, $priority = 10, $args = 1) { return add_action($hook, $callback, $priority, $args); }
function add_meta_box(...$args) { $GLOBALS['metaboxes'][] = $args; }
function get_queried_object() { return $GLOBALS['queried']; }
function is_singular() { return $GLOBALS['singular']; }
function is_admin() { return true; }
function get_current_screen() { return $GLOBALS['screen']; }
function current_user_can($cap, $id = 0) { return $GLOBALS['can_edit'] && 'edit_post' === $cap; }
function use_block_editor_for_post($post) { return $GLOBALS['block_editor']; }
function wp_enqueue_style($handle, $src = '', $deps = [], $ver = false) { $GLOBALS['enqueued'][] = ['style', $handle, $src]; }
function wp_enqueue_script($handle, $src = '', $deps = [], $ver = false, $footer = false) { $GLOBALS['enqueued'][] = ['script', $handle, $src, $deps]; }
function wp_localize_script($handle, $name, $data) { $GLOBALS['localized'][$name] = $data; }

require $root . '/wordpress/mu-plugins/hs-page-promos.php';

$failures = [];
function check(bool $condition, string $message): void {
    if (!$condition) { $GLOBALS['failures'][] = $message; }
}

// The requested sections (later additions: timewarp, heroes and Arena class tier lists, Arena legendary groups) and the Battlegrounds videos page the design started from.
$expected = [
    '/hearthstone-top-decks/', '/viprazdel/', '/battleground/games/',
    '/category/polya-srazhenij/gajdy-geroi-polej-srazhenij/',
    '/category/polya-srazhenij/gajdy-po-strategijam-polej-srazhenij/',
    '/volnyj/', '/arena-decks/', '/vs-radar/', '/category/top-decks-article/', '/category/novosti/',
    '/battleground/video/', '/battleground/timewarp/', '/arena/legendary-groups/',
    '/battleground/heroes/', '/arena/class-tier-list/',
];
$paths = array_column(HS_Page_Promos_Pages::PAGES, 'path');
sort($paths);
$sorted = $expected;
sort($sorted);
check($paths === $sorted, 'Every requested section is listed exactly once');

foreach (HS_Page_Promos_Pages::PAGES as $key => $page) {
    check(1 === preg_match('/^[a-z][a-z0-9-]{1,30}$/D', $key), "$key: key format");
    check(isset(HS_Page_Promos_Pages::GROUPS[$page['group']]), "$key: known dialog group");
    check(isset(HS_Page_Promos_Pages::ARTS[$page['art']]), "$key: known art");
    check($page['focus'] >= 0 && $page['focus'] <= 100, "$key: art focus is a percentage");
    foreach (['label', 'kicker', 'title', 'text', 'cta'] as $field) {
        check('' !== trim($page[$field]), "$key: $field is filled");
    }
    check(mb_strlen($page['title']) <= 50, "$key: title fits two banner lines");
    check(mb_strlen($page['text']) <= 120, "$key: text stays a short pitch");
    check(mb_strlen($page['cta']) <= 28, "$key: button label fits one line");
    check(mb_strlen($page['note']) <= 28, "$key: note fits beside the button");
    check(!str_contains($page['cta'] . $page['note'], '→'), "$key: no arrow glyphs in button copy");
}

foreach (HS_Page_Promos_Pages::ARTS as $name => [$small, $small_w, $small_h, $large, $large_w, $large_h]) {
    foreach ([[$small, $small_w, $small_h], [$large, $large_w, $large_h]] as [$file, $width, $height]) {
        $size = @getimagesize($plugin . '/art/' . $file);
        check(is_array($size) && $size[0] === $width && $size[1] === $height && 'image/webp' === $size['mime'], "{$name}: {$file} is a {$width}x{$height} WebP");
    }
    check($large_w > $small_w, "$name: the banner file is the larger one");
}
check(count(glob($plugin . '/art/*.webp')) === 2 * count(HS_Page_Promos_Pages::ARTS), 'No unused art is shipped');

foreach (array_keys(HS_Page_Promos_Pages::PAGES) as $key) {
    $page = HS_Page_Promos_Pages::get($key);
    foreach (array_keys(HS_Page_Promos_Render::LAYOUTS) as $layout) {
        $html = HS_Page_Promos_Render::html($key, $layout);
        $art = HS_Page_Promos_Pages::art($key, 'banner' === $layout);
        check(str_starts_with($html, '<div class="hs-page-promo hs-page-promo--' . $layout . '" data-hs-page="' . $key . '"><a class="hs-page-promo__link" href="https://hs-manacost.ru' . $page['path'] . '" target="_blank" rel="noopener">'), "$key/$layout: block opens with the section link");
        check(str_ends_with($html, '</span></a></div>'), "$key/$layout: block closes cleanly");
        // TinyMCE and wpautop keep a single div with one link of inline spans untouched.
        check(1 === substr_count($html, '<div') && 1 === substr_count($html, '</div>') && 1 === substr_count($html, '<a '), "$key/$layout: one div, one link");
        check(!preg_match('/<(p|ul|li|h[1-6]|section|aside|figure|svg|button|script)\b/', $html), "$key/$layout: only inline content inside the link");
        check(!str_contains($html, "\n"), "$key/$layout: one line, so wpautop adds no breaks");
        check(substr_count($html, '<span') === substr_count($html, '</span>'), "$key/$layout: balanced spans");
        check(str_contains($html, '<img class="hs-page-promo__art" src="' . $art['url'] . '" alt="" aria-hidden="true" width="' . $art['width'] . '" height="' . $art['height'] . '" style="object-position: ' . $page['focus'] . '% 50%" />'), "$key/$layout: sized art with its focus and no trailing semicolon (stable under KSES)");
        check(!str_contains($html, 'loading='), "$key/$layout: no loading attribute, which TinyMCE would drop on save");
        check(str_contains($html, '>' . esc_html($page['title']) . '<') && str_contains($html, '>' . esc_html($page['cta']) . '<'), "$key/$layout: title and button");
        check(str_contains($html, '<span class="hs-page-promo__sr"> (откроется в новой вкладке)</span>'), "$key/$layout: new-tab hint for screen readers");
        $has_note = str_contains($html, 'hs-page-promo__note');
        check('banner' === $layout ? $has_note === ('' !== $page['note']) : !$has_note, "$key/$layout: the note belongs to the banner only");
    }
}
check('' === HS_Page_Promos_Render::html('missing', 'banner'), 'Unknown page renders nothing');
check('' === HS_Page_Promos_Render::html('top-decks', 'grid'), 'Unknown layout renders nothing');
check(str_ends_with(HS_Page_Promos_Pages::art('top-decks', true)['url'], '/hs-page-promos/art/ragnaros-1400.webp'), 'Banner uses the large art');
check(str_ends_with(HS_Page_Promos_Pages::art('top-decks', false)['url'], '/hs-page-promos/art/ragnaros-700.webp'), 'Plaque uses the small art');
check(null === HS_Page_Promos_Pages::art('missing', true) && '' === HS_Page_Promos_Pages::url('missing'), 'Unknown page has no art or link');

// Frontend stylesheet only where an article contains a block.
$queried = new WP_Post();
$queried->post_content = '<p>Без блока.</p>';
HS_Page_Promos_Render::enqueue();
check([] === $enqueued, 'No stylesheet on articles without a block');
$queried->post_content = HS_Page_Promos_Render::html('vip', 'plaque');
HS_Page_Promos_Render::enqueue();
check([['style', 'hs-page-promos', 'https://fixture.invalid/wp-content/mu-plugins/hs-page-promos/promo.css']] === $enqueued, 'Stylesheet on an article with a block');
$enqueued = [];
$singular = false;
HS_Page_Promos_Render::enqueue();
check([] === $enqueued, 'No stylesheet on archives');
$singular = true;

// Classic Editor canvas and optimizer exclusions.
$screen = new WP_Screen('post', 'post');
$version = HS_Page_Promos_Render::VERSION . '.' . filemtime($plugin . '/promo.css');
check($version === HS_Page_Promos_Render::asset_version('promo.css'), 'Asset version follows the file');
check(HS_Page_Promos_Render::VERSION === HS_Page_Promos_Render::asset_version('missing.css'), 'Missing file falls back to the plugin version');
check('a.css,https://fixture.invalid/wp-content/mu-plugins/hs-page-promos/promo.css?ver=' . $version === HS_Page_Promos_Render::editor_css('a.css'), 'Editor canvas loads the block styles');
$screen = new WP_Screen('edit', 'post');
check('a.css' === HS_Page_Promos_Render::editor_css('a.css'), 'Other screens keep their editor styles');
check(['x', '/wp-content/mu-plugins/hs-page-promos/promo.css'] === HS_Page_Promos_Render::exclude_style(['x']), 'Stylesheet is excluded from unused-CSS removal');
check('kept' === HS_Page_Promos_Render::exclude_style('kept'), 'Unexpected optimizer values pass through');

// Hooks: the button sits in the «Вставить» menu range of hs-editor-toolbar (11–23).
$buttons = array_filter($hooks['media_buttons'] ?? [], static fn($hook) => [HS_Page_Promos_Admin::class, 'button'] === $hook[0]);
check(1 === count($buttons) && 15 === array_values($buttons)[0][1], 'Button registered at priority 15');
$toolbar = (string) file_get_contents($root . '/wordpress/mu-plugins/hs-editor-toolbar.php');
check(1 === preg_match('/INSERT_MENU = 11;/', $toolbar) && 1 === preg_match('/AI_MENU = 24;/', $toolbar), 'Toolbar menu range is still 11–23');
check(!isset($hooks['wp_ajax_hs_page_promos']) && !isset($hooks['save_post']), 'No AJAX endpoint or save hook');

// Editor entry point.
$GLOBALS['post'] = new WP_Post();
$screen = new WP_Screen('post', 'post');
ob_start();
HS_Page_Promos_Admin::button('content');
$button = (string) ob_get_clean();
check(str_contains($button, 'class="button hs-page-promos-open"') && str_contains($button, 'Баннер раздела'), 'Classic Editor button');
ob_start();
HS_Page_Promos_Admin::button('excerpt');
check('' === ob_get_clean(), 'Only the article body editor gets the button');
$can_edit = false;
ob_start();
HS_Page_Promos_Admin::button('content');
HS_Page_Promos_Admin::dialog();
HS_Page_Promos_Admin::enqueue();
check('' === ob_get_clean() && [] === $enqueued, 'Nothing for users who cannot edit the document');
$can_edit = true;
$screen = new WP_Screen('post', 'product');
ob_start();
HS_Page_Promos_Admin::button('content');
check('' === ob_get_clean(), 'Only posts and pages');
$screen = new WP_Screen('post', 'page');

HS_Page_Promos_Admin::enqueue();
$handles = array_column($enqueued, 1);
check(['hs-page-promos', 'hs-page-promos-editor', 'hs-page-promos-editor'] === $handles, 'Editor assets: block styles, dialog styles, script');
check(false === $localized['hsPagePromos']['blockEditor'], 'Classic Editor mode passed to the script');

ob_start();
HS_Page_Promos_Admin::dialog();
$dialog = (string) ob_get_clean();
check(str_starts_with(trim($dialog), '<dialog id="hs-page-promos-dialog"'), 'Dialog printed');
// The Arena class tier list plugin is not loaded yet: its section stays out of the dialog.
$offered = array_diff(array_keys(HS_Page_Promos_Pages::PAGES), array_keys(HS_Page_Promos_Pages::REQUIRES));
check(array_keys(HS_Page_Promos_Pages::available()) === array_values($offered), 'Sections of plugins that are not running are held back');
check(count($offered) === substr_count($dialog, 'name="hs-pp-page"') && !str_contains($dialog, 'value="arena-classes"') && !str_contains($dialog, '/arena/class-tier-list/'), 'One radio per offered section, none for a missing page');
foreach (HS_Page_Promos_Pages::REQUIRES as $key => $class) {
    check(isset(HS_Page_Promos_Pages::PAGES[$key]) && 1 === preg_match('/^HS_[A-Za-z_]+$/D', $class), "$key: requirement names a page and a plugin class");
}
foreach (HS_Page_Promos_Pages::GROUPS as $group => $label) {
    check(str_contains($dialog, '<p class="hs-pp-group">' . $label . '</p>'), "Group $group is shown");
}
eval('final class HS_Arena_Class_Tiers_Page {}');
ob_start();
HS_Page_Promos_Admin::dialog();
$dialog = (string) ob_get_clean();
check(count(HS_Page_Promos_Pages::available()) === count(HS_Page_Promos_Pages::PAGES), 'Every section is offered once its plugin runs');
check(count(HS_Page_Promos_Pages::PAGES) === substr_count($dialog, 'name="hs-pp-page"'), 'One radio per section');
check(1 === substr_count($dialog, "checked='checked'") && str_contains($dialog, 'value="' . array_key_first(HS_Page_Promos_Pages::PAGES) . '"  checked=\'checked\'') && str_contains($dialog, 'value="banner" checked'), 'First section and the banner are preselected');
check(2 * count(HS_Page_Promos_Pages::PAGES) === substr_count($dialog, '<template '), 'A template per section and layout');
foreach (array_keys(HS_Page_Promos_Pages::PAGES) as $key) {
    foreach (array_keys(HS_Page_Promos_Render::LAYOUTS) as $layout) {
        check(str_contains($dialog, '<template data-page="' . $key . '" data-layout="' . $layout . '">' . HS_Page_Promos_Render::html($key, $layout) . '</template>'), "$key/$layout: template holds the exact block");
    }
}
check(str_contains($dialog, 'id="hs-pp-preview" class="hs-pp-preview" role="region" aria-labelledby="hs-pp-preview-title" inert'), 'Preview is inert');
foreach (['id="hs-pp-close"', 'id="hs-pp-insert"', 'role="status"', 'aria-labelledby="hs-pp-title"'] as $needle) {
    check(str_contains($dialog, $needle), "Dialog has $needle");
}

$block_editor = true;
$metaboxes = [];
HS_Page_Promos_Admin::block_metabox();
check(1 === count($metaboxes) && 'hs-page-promos' === $metaboxes[0][0], 'Block editor meta box');

if ($failures) {
    echo "FAIL\n" . implode("\n", $failures) . "\n";
    exit(1);
}
echo "PASS\n";
