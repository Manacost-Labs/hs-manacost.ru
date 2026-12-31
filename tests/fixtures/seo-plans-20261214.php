<?php
/**
 * Unit tests for Manacost-SEO-Fixes.md and Manacost-SEO-Top1.md contracts.
 */
declare(strict_types=1);

define('ABSPATH', '/');
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);

function check(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$GLOBALS['site_url'] = 'https://hs-manacost.ru';
$GLOBALS['options']  = ['blog_public' => '1', 'home' => 'https://hs-manacost.ru', 'siteurl' => 'https://hs-manacost.ru'];
$GLOBALS['post_meta'] = [];
$GLOBALS['term_meta'] = [];
$GLOBALS['posts']    = [];
$GLOBALS['terms']    = [];
$GLOBALS['terms_by_id'] = [];
$GLOBALS['queried_term'] = null;
$GLOBALS['is_tax_arch'] = false;
$GLOBALS['is_singular_deck'] = false;

class WP_Post {
    public function __construct(
        public int $ID = 1,
        public string $post_type = 'hs_deck',
        public string $post_status = 'publish',
        public string $post_content = '',
        public string $post_title = 'Test Deck',
        public string $post_password = '',
        public string $post_name = ''
    ) {}
}

class WP_Term {
    public function __construct(
        public int $term_id = 1,
        public string $slug = '',
        public string $name = '',
        public string $taxonomy = ''
    ) {}
}

function home_url($path = '') { return rtrim((string) $GLOBALS['site_url'], '/') . $path; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; $GLOBALS['autoload'][$key] = $autoload; return true; }
function wp_parse_url($url, $part = -1) { return parse_url((string) $url, $part); }
function wp_unslash($v) { return $v; }
function sanitize_key($v) { return strtolower(preg_replace('/[^a-z0-9_-]/i', '', (string) $v)); }
function sanitize_title($v) { return sanitize_key($v); }
function sanitize_text_field($v) { return trim((string) $v); }
function wp_strip_all_tags($s) { return trim(strip_tags((string) $s)); }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_url($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_xml($s) { return htmlspecialchars((string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }
function wp_get_environment_type() { return 'production'; }
function wp_date($format, $time) { return gmdate($format, $time); }
function add_filter(...$args) { return true; }
function add_action(...$args) { $GLOBALS['actions'][$args[0]][] = $args; return true; }
function add_shortcode(...$args) { return true; }
function shortcode_exists($tag) { return false; }
function do_shortcode($content) { return $content; }
function add_query_arg($args, $url) {
    if (!is_array($args)) {
        return $url;
    }
    $sep = str_contains($url, '?') ? '&' : '?';
    return $url . $sep . http_build_query($args, '', '&', PHP_QUERY_RFC3986);
}
function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
function get_post_meta($id, $key, $single = false) { return $GLOBALS['post_meta'][(int) $id][$key] ?? ''; }
function get_term_meta($id, $key, $single = false) { return $GLOBALS['term_meta'][(int) $id][$key] ?? ''; }
function get_term($id, $tax = '') { return $GLOBALS['terms_by_id'][(int) $id] ?? null; }
function get_queried_object() { return $GLOBALS['queried_term']; }
function get_queried_object_id() { return $GLOBALS['deck_id'] ?? 0; }
function absint($v) { return abs((int) $v); }
function number_format_i18n($v) { return (string) $v; }
function is_tax($tax = '') { return $tax === 'deck_archetype' && !empty($GLOBALS['is_tax_arch']); }
function is_singular($type = '') { return $type === 'hs_deck' && !empty($GLOBALS['is_singular_deck']); }
function get_the_terms($id, $tax) { return $GLOBALS['terms'][(int) $id][$tax] ?? false; }
function get_term_link($term, $tax = '') {
    $slug = is_object($term) ? $term->slug : (string) $term;
    return 'https://hs-manacost.ru/deck-archetype/' . $slug . '/';
}
function is_wp_error($v) { return false; }
function apply_filters($tag, $val) { return $val; }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }

$root = dirname(__DIR__, 2);
require $root . '/wordpress/plugins/indexpilot/src/IndexNow/Notifier.php';
require $root . '/wordpress/mu-plugins/hs-manacost-seo-audit.php';
require $root . '/wordpress/mu-plugins/manacost-domain-mirror.php';
require $root . '/ops/seo/seo-plans-20261214.php';

// 1. Exact redirects & feed title & Rocket query strings.
check(HS_Manacost_SEO_Decks_Routes::feed_title(1) === 'Топ колоды ХС сегодня — Стандарт и Вольный | Манакост', 'Feed title updated');
check(str_contains(HS_Manacost_SEO_Decks_Routes::feed_title(2), 'страница 2'), 'Paged feed title includes page number');
$qs = HS_Manacost_SEO_Decks_Routes::filter_rocket_query_strings(['utm_test']);
check(in_array('hs_page', $qs, true) && in_array('hs_mode', $qs, true) && in_array('arena_page', $qs, true), 'Rocket query strings include hs_page, hs_mode, arena_page');

// The sitemap and IndexNow must not expose modules with an empty catalogue or a disabled route.
foreach (['hs-arena-class-tiers/data', 'hs-arena-class-tiers/sync', 'hs-arena-class-tiers/page',
          'hs-assemble/sync', 'hs-assemble/render', 'hs-assemble/page', 'hs-assets'] as $module) {
    require $root . '/wordpress/mu-plugins/' . $module . '.php';
}
$modules = [home_url('/arena/'), home_url('/arena/class-tier-list/'), home_url('/standard/assemble/')];
$GLOBALS['options']['hs_assemble_index'] = ['standard' => [['count' => 0]]];
$GLOBALS['options']['hs_arena_class_tiers'] = ['classes' => ['mage' => ['broken']]];
check(!array_intersect($modules, HS_Manacost_SEO_Sections_Sitemap::section_urls()), 'No empty Arena or Assemble pages in XML');
$GLOBALS['options']['hs_assemble_index']['standard'][0]['count'] = 1;
$GLOBALS['options']['hs_arena_class_tiers']['classes']['mage'] = [51.0, 10.1, 21.3, 7800];
$GLOBALS['options']['hs_arena_class_tiers_disabled'] = $GLOBALS['options']['hs_assemble_disabled'] = 1;
check(!array_intersect($modules, HS_Manacost_SEO_Sections_Sitemap::section_urls()), 'Disabled sections are omitted even with stored data');
unset($GLOBALS['options']['hs_arena_class_tiers_disabled'], $GLOBALS['options']['hs_assemble_disabled']);
$_GET['card'] = 'test';
$section_urls = HS_Manacost_SEO_Sections_Sitemap::section_urls();
unset($_GET['card']);
foreach (array_merge($modules, [home_url('/assets/')]) as $url) {
    check(1 === (array_count_values($section_urls)[$url] ?? 0), 'Missing or duplicate section ' . $url);
}
foreach ([
    'https://hs-manacost.ru/arena/class-tier-list/',
    'https://hs-manacost.ru/arena/legendary-groups/',
    'https://hs-manacost.ru/battleground/seasons/',
    'https://hs-manacost.ru/patches/',
    'https://hs-manacost.ru/battleground/video/',
] as $url) {
    check(in_array($url, $section_urls, true), 'Sections sitemap contains ' . $url);
}
$sec_robots = HS_Manacost_SEO_Sections_Sitemap::robots("User-agent: *\n", true);
check(str_contains($sec_robots, 'Sitemap: https://hs-manacost.ru/sitemap-sections.xml') && str_contains($sec_robots, 'Sitemap: https://hs-manacost.ru/sitemap-deck-archetypes.xml'), 'robots.txt advertises both sitemaps');

// IndexNow hears about a section page once, when it first appears: Yandex opens the sitemap only once in a few days.
final class Fixture_IndexPilot {
    public array $urls = [];
    public bool $on = false;
    public static function instance(): self { static $plugin; return $plugin ??= new self(); }
    public function indexnow(): self { return $this; }
    public function enabled(): bool { return $this->on; }
    public function queue(): self { return $this; }
    public function add(string $url): void { $this->urls[] = $url; }
}
[, $send, $priority, $accepted] = $GLOBALS['actions'][IndexPilot\IndexNow\Notifier::HOOK][0];
check($priority < 10 && $accepted === 0, 'Pages join the queue before IndexPilot takes it at priority 10');
$send();
check(!isset($GLOBALS['options']['hs_sections_indexnow']), 'Without IndexPilot nothing is remembered');
class_alias(Fixture_IndexPilot::class, 'IndexPilot\Plugin');
$offered = Fixture_IndexPilot::instance();
$offer = static function () use ($offered, $send): array {
    $offered->urls = [];
    $send();
    return $offered->urls;
};
check($offer() === [] && !isset($GLOBALS['options']['hs_sections_indexnow']), 'Nothing is offered or remembered while IndexNow is off');
$offered->on = true;
$_SERVER['HTTP_HOST'] = 'hs-manacost.com';
check($offer() === [] && !isset($GLOBALS['options']['hs_sections_indexnow']), 'The mirror offers and remembers nothing');
unset($_SERVER['HTTP_HOST']);
check($offer() === $section_urls, 'The first run offers every section page');
check($GLOBALS['autoload']['hs_sections_indexnow'] === false, 'The list of offered pages is not loaded on every request');
check($offer() === [], 'Pages already offered are not sent again');
$GLOBALS['options']['hs_sections_indexnow'] = array_values(array_diff($section_urls, ['https://hs-manacost.ru/patches/']));
check($offer() === ['https://hs-manacost.ru/patches/'], 'A page that has just appeared is offered alone');
$GLOBALS['options']['hs_sections_indexnow'] = 'broken';
check($offer() === $section_urls, 'A damaged list starts over');

// 3. Legacy shortcodes fallback strips raw tags while keeping inner text AND strips paid [panelVIP] body.
$cleaned = HS_Manacost_SEO_Legacy_Shortcodes::clean_description('[vc_row][vc_column]Турнир MHL [vc_button title="Регистрация" href="https://hs-manacost.ru/mhl/"] [quick-chat] [panelVIP id="стата"]СЕКРЕТНЫЙ VIP ТЕКСТ[/panelVIP][/vc_column][/vc_row]');
check(str_contains($cleaned, 'Турнир MHL') && !str_contains($cleaned, '[vc_') && !str_contains($cleaned, '[quick-chat') && !str_contains($cleaned, 'СЕКРЕТНЫЙ VIP'), 'Legacy shortcodes & panelVIP body stripped cleanly: ' . $cleaned);
$unclosed_vip = HS_Manacost_SEO_Legacy_Shortcodes::clean_description('Открытый тизер. [panelVIP id="x"]Платный хвост без закрытия');
check(str_contains($unclosed_vip, 'Открытый тизер.') && !str_contains($unclosed_vip, 'Платный хвост'), 'Unclosed panelVIP tail stripped: ' . $unclosed_vip);
$btn = HS_Manacost_SEO_Legacy_Shortcodes::button(['title' => 'Регистрация', 'href' => 'https://hs-manacost.ru/mhl/']);
check(str_contains($btn, 'href="https://hs-manacost.ru/mhl/"') && str_contains($btn, 'Регистрация'), 'Legacy vc_button renders safe link');

// 4. direct.hs-manacost.ru noindex, nofollow + canonical to hs-manacost.ru + crawlable robots.txt without Sitemap.
$_SERVER['HTTP_HOST'] = 'direct.hs-manacost.ru';
check(Manacost_Domain_Mirror::is_direct_host() && !Manacost_Domain_Mirror::is_mirror(), 'Direct host detected separately from mirror');
$robots = Manacost_Domain_Mirror::filter_robots(['index' => true, 'follow' => true, 'max-image-preview' => 'large']);
check(!empty($robots['noindex']) && !empty($robots['nofollow']) && !isset($robots['index']), 'Direct host wp_robots is noindex, nofollow');
$ip_robots = Manacost_Domain_Mirror::filter_indexpilot_robots(['index', 'follow', 'max-snippet:-1']);
check($ip_robots === ['noindex', 'nofollow'], 'Direct host indexpilot_robots is noindex, nofollow');
check(Manacost_Domain_Mirror::primary_url('https://direct.hs-manacost.ru/hearthstone-top-decks/') === 'https://hs-manacost.ru/hearthstone-top-decks/', 'Direct host canonical points to hs-manacost.ru');
$robots_txt = Manacost_Domain_Mirror::filter_robots_txt("User-agent: *\nDisallow: /wp-admin/\nSitemap: https://hs-manacost.ru/sitemap.xml\n", true);
check(!str_contains($robots_txt, 'Sitemap:') && !str_contains($robots_txt, "Disallow: /\n"), 'Direct host robots.txt strips Sitemap but remains crawlable');
unset($_SERVER['HTTP_HOST']);

// 5. Migration script link insertion idempotency and safe rollback.
$specs = HS_Seo_Plans_20261214::link_specs();
$samples = [
    326739 => "Текст [hs_bg_game id=\"803b15a8\"]\nКонец",
    324927 => "Вступление\n<h4><img src=\"sep.png\"></h4>\nДальше",
    326755 => "Колода [hs_deck id=\"327320\"]\nРазбор",
    327150 => "[su_note]Итоги патча.[/su_note]",
];
foreach ($samples as $pid => $orig) {
    $once  = HS_Seo_Plans_20261214::insert_link($orig, $specs[$pid]);
    $twice = HS_Seo_Plans_20261214::insert_link($once, $specs[$pid]);
    check($once !== $orig, "Link inserted for post $pid");
    check($once === $twice, "Link insertion is idempotent for post $pid");
    check(str_contains($once, $specs[$pid]['needle']), "Target URL present in post $pid");
}
$rollback = HS_Seo_Plans_20261214::rollback_target(
    [
        'statuses' => ['295388' => 'draft', '112600' => 'private'],
        'noindex' => ['294750' => '1'],
        'redirect_1067' => ['enabled' => 0],
        'bg_meta_title' => HS_Seo_Plans_20261214::BG_META_TITLE,
        'contents' => ['326739' => $once_326739 = HS_Seo_Plans_20261214::insert_link($samples[326739], $specs[326739])],
    ],
    [
        'before' => [
            'statuses' => ['295388' => 'publish', '112600' => 'publish'],
            'noindex' => ['294750' => ''],
            'redirect_1067' => ['enabled' => 1],
            'bg_meta_title' => '',
            'contents' => ['326739' => $samples[326739]],
        ],
        'applied' => [
            'statuses' => ['295388' => 'draft', '112600' => 'draft'],
            'noindex' => ['294750' => '1'],
            'redirect_1067' => ['enabled' => 0],
            'bg_meta_title' => HS_Seo_Plans_20261214::BG_META_TITLE,
            'contents' => ['326739' => $once_326739],
        ],
    ]
);
check($rollback['target']['statuses']['295388'] === 'publish' && $rollback['target']['statuses']['112600'] === 'private', 'Rollback restores untouched drafts and skips manually edited posts');
check($rollback['skipped'] === ['statuses:112600'], 'Skipped field recorded');
check($rollback['target']['redirect_1067']['enabled'] === 1 && $rollback['target']['bg_meta_title'] === '' && $rollback['target']['contents']['326739'] === $samples[326739], 'Rollback restores redirect, title and content');

// 6. Executable HS_Decks_Manager archetype/deck robots contract (real, placeholder, noindex, blog_public=0, nofollow preservation).
require $root . '/wordpress/plugins/wp-manacost-decks_old/hs-deck-manager/hs-decks-manager.php';
$mgr = (new ReflectionClass(HS_Decks_Manager::class))->newInstanceWithoutConstructor();
foreach ([701, 702] as $id) {
    $GLOBALS['posts'][$id] = new WP_Post($id);
    $GLOBALS['post_meta'][$id]['_deck_code'] = 'fixture';
}
$GLOBALS['post_meta'][702]['_hs_deck_indexable'] = '1';
if (PHP_SAPI === 'cgi-fcgi' && getenv('DECK_HEADER_FIXTURE')) {
    $GLOBALS['is_singular_deck'] = true;
    $GLOBALS['deck_id'] = (int) getenv('DECK_HEADER_FIXTURE');
    $mgr->send_deck_robots_header();
    echo 'PASS';
    return;
}
foreach ([701 => 'noindex', 702 => 'index'] as $id => $directive) {
    $ctx = (object) ['type' => 'post', 'subtype' => 'hs_deck', 'object_id' => $id];
    check($mgr->filter_indexpilot_robots(['follow'], $ctx) === [$directive, 'follow'], 'Incorrect deck indexing policy');
}
foreach (['tavern', 'arena'] as $i => $slug) {
    $GLOBALS['terms'][701 + $i]['deck_mode'] = [new WP_Term(201 + $i, $slug, $slug, 'deck_mode')];
    check($mgr->get_deck_display_mode(701 + $i)['slug'] === $slug, 'The editorial deck mode must win');
}
$pagination = new ReflectionMethod($mgr, 'render_decks_feed_pagination');
$html = $pagination->invoke($mgr, 1, 3, 40, 16, ['mode' => 'volnyj']);
check((bool) preg_match('#<a [^>]*href="/hearthstone-top-decks/\?hs_mode=volnyj&amp;hs_page=2"#', $html), 'Feed pages need crawlable filter links');

$real_term = new WP_Term(101, 'aura-paladin', 'Аура Паладин', 'deck_archetype');
$placeholder_term = new WP_Term(102, 'chernovik', 'Черновик', 'deck_archetype');
$closed_term = new WP_Term(103, 'closed-arch', 'Закрытый', 'deck_archetype');
$GLOBALS['terms_by_id'] = [101 => $real_term, 102 => $placeholder_term, 103 => $closed_term];
$GLOBALS['term_meta'][103]['_indexpilot_noindex'] = '1';
$GLOBALS['is_tax_arch'] = true;

$GLOBALS['queried_term'] = $real_term;
$ip_real = $mgr->filter_indexpilot_robots(['noindex', 'follow'], (object) ['type' => 'term', 'subtype' => 'deck_archetype', 'object_id' => 101]);
check(in_array('index', $ip_real, true) && in_array('follow', $ip_real, true) && !in_array('noindex', $ip_real, true), 'Active archetype term is index, follow');
$wp_real = $mgr->filter_wp_robots(['noindex' => true, 'follow' => true]);
check(!empty($wp_real['index']) && empty($wp_real['noindex']), 'Active archetype wp_robots is index');
$aio_real = $mgr->filter_aioseo_robots_meta(['noindex' => 'noindex']);
check(($aio_real['index'] ?? '') === 'index' && empty($aio_real['noindex']), 'Active archetype AIOSEO is index');

$GLOBALS['queried_term'] = $placeholder_term;
$ip_ph = $mgr->filter_indexpilot_robots(['index', 'follow'], (object) ['type' => 'term', 'subtype' => 'deck_archetype', 'object_id' => 102]);
check($ip_ph === ['noindex', 'follow'], 'Placeholder archetype chernovik stays noindex, follow');
$wp_ph = $mgr->filter_wp_robots(['index' => true, 'nofollow' => true]);
check(!empty($wp_ph['noindex']) && !empty($wp_ph['nofollow']) && empty($wp_ph['index']), 'Placeholder archetype preserves nofollow');

$GLOBALS['queried_term'] = $closed_term;
$ip_closed = $mgr->filter_indexpilot_robots(['index', 'follow'], (object) ['type' => 'term', 'subtype' => 'deck_archetype', 'object_id' => 103]);
check($ip_closed === ['noindex', 'follow'], 'Term with _indexpilot_noindex stays noindex');

$GLOBALS['options']['blog_public'] = '0';
$GLOBALS['queried_term'] = $real_term;
check($mgr->filter_wp_robots(['noindex' => true, 'nofollow' => true]) === ['noindex' => true, 'nofollow' => true], 'Staging blog_public=0 is untouched by filter_wp_robots');
check($mgr->filter_aioseo_robots_meta(['noindex' => 'noindex', 'nofollow' => 'nofollow']) === ['noindex' => 'noindex', 'nofollow' => 'nofollow'], 'Staging blog_public=0 is untouched by filter_aioseo_robots_meta');

// 7. SEO hole hardening: /deck/, /deck_mode/*, paginated /deck_class/*, ?attachment_id, static /page/N/, migration rollback.
check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/deck/') === '/hearthstone-top-decks/', '/deck/ redirects to /hearthstone-top-decks/');
check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/deck/page/3/') === '/hearthstone-top-decks/', '/deck/page/3/ redirects to /hearthstone-top-decks/');
check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/deck/aura-paladin-5/') === '', 'Individual /deck/{slug}/ is NOT redirected');
check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/deck_mode/standart/') === '/hearthstone-top-decks/', '/deck_mode/standart/ redirects to /hearthstone-top-decks/');
check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/deck_mode/standart/page/292/') === '/hearthstone-top-decks/', '/deck_mode/standart/page/292/ redirects to /hearthstone-top-decks/');
check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/deck_mode/volnyj/') === '/hearthstone-top-decks/?hs_mode=volnyj', '/deck_mode/volnyj/ redirects to ?hs_mode=volnyj');
check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/deck_mode/tavern/page/2/') === '/hearthstone-top-decks/?hs_mode=tavern', '/deck_mode/tavern/page/2/ redirects to ?hs_mode=tavern');
check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/deck_class/voin/page/4/') === '/hearthstone-top-decks/voin/', '/deck_class/voin/page/4/ redirects to /hearthstone-top-decks/voin/');

check(HS_Manacost_SEO_Attachments::query_attachment_target('https://hs-manacost.ru/wp-content/uploads/a.jpg', 'https://hs-manacost.ru/post/') === 'https://hs-manacost.ru/wp-content/uploads/a.jpg', 'Attachment prefers direct file URL');
check(HS_Manacost_SEO_Attachments::query_attachment_target('https://hs-manacost.ru/?attachment_id=147744', 'https://hs-manacost.ru/post/') === 'https://hs-manacost.ru/post/', 'Attachment rejects self-loop attachment_id= file URL and falls back to parent');
check(HS_Manacost_SEO_Attachments::query_attachment_target('', 'https://hs-manacost.ru/post/') === 'https://hs-manacost.ru/post/', 'Attachment falls back to parent permalink');
check(HS_Manacost_SEO_Attachments::query_attachment_target('', '') === '', 'Orphan attachment with no file returns empty target for 404');

check(HS_Manacost_SEO_Pagination::should_redirect_static_paged('<p>О проекте Манакост</p>') === true, 'Plain static page redirects /page/N/');
check(HS_Manacost_SEO_Pagination::should_redirect_static_paged('<p>Part 1</p><!--nextpage--><p>Part 2</p>') === false, 'Nextpage page keeps pagination');
check(HS_Manacost_SEO_Pagination::should_redirect_static_paged('[hs_decks]') === false, 'Deck feed shortcode keeps pagination');
check(HS_Manacost_SEO_Pagination::should_redirect_static_paged('[manacost_arena_decks]') === false, 'Arena feed shortcode keeps pagination');
check(HS_Manacost_SEO_Pagination::should_redirect_static_paged('[hs_arena_decks]') === false, 'Legacy arena feed shortcode keeps pagination');
check(HS_Manacost_SEO_Pagination::should_redirect_static_paged('[td_block_11 limit="10"]') === false, 'tagDiv block page keeps pagination');
check(HS_Manacost_SEO_Pagination::should_redirect_static_paged('[td_flex_block_1 limit="10"]') === false, 'tagDiv flex block page keeps pagination');
check(HS_Manacost_SEO_Pagination::should_redirect_static_paged('[tdb_loop limit="10"]') === false, 'tagDiv cloud loop page keeps pagination');

// Feed robots header isolation across primary, mirror, direct and staging.
$GLOBALS['options']['blog_public'] = '1';
$_SERVER['HTTP_HOST'] = 'hs-manacost.ru';
check(HS_Manacost_SEO_Content::should_send_feed_robots_header() === true, 'Primary feed emits X-Robots-Tag noindex, follow');
$_SERVER['HTTP_HOST'] = 'hs-manacost.com';
check(HS_Manacost_SEO_Content::should_send_feed_robots_header() === false, 'Mirror feed defers to mirror robots header');
$_SERVER['HTTP_HOST'] = 'direct.hs-manacost.ru';
check(HS_Manacost_SEO_Content::should_send_feed_robots_header() === false, 'Direct feed defers to direct nofollow header');
$_SERVER['HTTP_HOST'] = 'hs-manacost.ru';
$GLOBALS['options']['blog_public'] = '0';
check(HS_Manacost_SEO_Content::should_send_feed_robots_header() === false, 'Staging blog_public=0 feed defers to staging header');
$GLOBALS['options']['blog_public'] = '1';

require $root . '/ops/seo/seo-holes-hardening-20261214.php';
$hard_before = [
    'front_page' => 168224,
    'statuses'   => ['109275' => 'publish', '295452' => 'publish'],
    'noindex'    => ['316963' => '', '316688' => ''],
    'settings'   => [
        'deck_mode'        => ['title' => '%term% %sep% %sitename%'],
        'home_description' => 'Гайды и колоды Hearthstone(Хартстоун) и Legends of Runeterra.',
    ],
];
$hard_target = HS_Seo_Holes_Hardening_20261214::target($hard_before);
check($hard_target['statuses']['109275'] === 'draft' && $hard_target['noindex']['316963'] === '1', 'Hardening drafts test pages and noindexes /account/');
check($hard_target['settings']['deck_mode']['noindex'] === true && $hard_target['settings']['deck_mode']['sitemap'] === false, 'Hardening excludes deck_mode from sitemap & indexing');
check($hard_target['settings']['home_description'] === HS_Seo_Holes_Hardening_20261214::HOME_DESCRIPTION, 'Hardening updates home description');
$hard_rb = HS_Seo_Holes_Hardening_20261214::rollback_target($hard_target, ['before' => $hard_before, 'applied' => $hard_target]);
check($hard_rb['target'] === $hard_before && $hard_rb['skipped'] === [], 'Hardening rollback cleanly restores all fields');

// 8. Deep SEO cleanup: /expansions/ in sections sitemap, historical 2015 subpages preserved, term_link canonicalization.
check(in_array('https://hs-manacost.ru/expansions/', HS_Manacost_SEO_Sections_Sitemap::section_urls(), true), 'Sections sitemap includes /expansions/');
check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/top-kolody/top-kolody-maga/22-sezon/') === '', 'Historical 2015 subpage remains HTTP 200 (excluded via noindex, not redirected)');
check(HS_Manacost_SEO_Decks_Routes::filter_term_link('https://hs-manacost.ru/deck_class/voin/', new WP_Term(1, 'voin', 'Воин', 'deck_class'), 'deck_class') === 'https://hs-manacost.ru/hearthstone-top-decks/voin/', 'deck_class term_link resolves to /hearthstone-top-decks/voin/');
check(HS_Manacost_SEO_Decks_Routes::filter_term_link('https://hs-manacost.ru/deck_mode/standart/', new WP_Term(2, 'standart', 'Стандарт', 'deck_mode'), 'deck_mode') === 'https://hs-manacost.ru/hearthstone-top-decks/', 'deck_mode standart term_link resolves to /hearthstone-top-decks/');
check(HS_Manacost_SEO_Decks_Routes::filter_term_link('https://hs-manacost.ru/deck_mode/volnyj/', new WP_Term(3, 'volnyj', 'Вольный', 'deck_mode'), 'deck_mode') === 'https://hs-manacost.ru/hearthstone-top-decks/?hs_mode=volnyj', 'deck_mode volnyj term_link resolves to ?hs_mode=volnyj');

require $root . '/ops/seo/seo-deep-cleanup-20261214.php';
check(HS_Seo_Deep_Cleanup_20261214::is_legacy_redirected_page_path('/top-kolody/top-kolody-maga/22-sezon/') === true, 'Detects legacy /top-kolody/* page');
check(HS_Seo_Deep_Cleanup_20261214::is_legacy_redirected_page_path('/hearthstone-top-decks/') === false, 'Ignores canonical /hearthstone-top-decks/');
$deep_before = [
    'front_page'   => 168224,
    'noindex'      => ['28514' => ''],
    'menu_urls'    => ['511' => 'http://hs-manacost.ru/top-kolody-hearthstone', '294766' => HS_Seo_Deep_Cleanup_20261214::BROKEN_ROZYGRYSH_URL],
    'nav_294872'   => '{"url":"' . HS_Seo_Deep_Cleanup_20261214::BROKEN_ROZYGRYSH_URL . '"}',
    'redirect_127' => ['id' => 127, 'source' => '/23447-2/', 'target' => 'https://hs-manacost.ru/blu-post/', 'code' => 301, 'enabled' => 1],
];
$deep_target = HS_Seo_Deep_Cleanup_20261214::target($deep_before);
check($deep_target['noindex']['28514'] === '1' && $deep_target['menu_urls']['511'] === HS_Seo_Deep_Cleanup_20261214::CANONICAL_DECKS_URL && $deep_target['menu_urls']['294766'] === HS_Seo_Deep_Cleanup_20261214::FIXED_ROZYGRYSH_URL && $deep_target['redirect_127']['code'] === 410 && $deep_target['redirect_127']['target'] === '', 'Deep cleanup target sets noindex, fixes menu URLs, collapses chain #127 to 410');
$deep_rb = HS_Seo_Deep_Cleanup_20261214::rollback_target($deep_target, ['before' => $deep_before, 'applied' => $deep_target]);
check($deep_rb['target'] === $deep_before && $deep_rb['skipped'] === [], 'Deep cleanup rollback restores all fields cleanly');

// 9. Yandex Webmaster fixes: English class slug aliases, fallback meta descriptions, Clean-param in robots.txt.
foreach ( array(
    'mage'         => 'mag',
    'warrior'      => 'voin',
    'hunter'       => 'oxotnik',
    'priest'       => 'zhrec',
    'rogue'        => 'razbojnik',
    'warlock'      => 'chernoknizhnik',
    'demon-hunter' => 'oxotnik-na-demonov',
) as $en => $ru ) {
    check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target("/hearthstone-top-decks/{$en}/") === "/hearthstone-top-decks/{$ru}/", "English alias /hearthstone-top-decks/{$en}/ redirects to /{$ru}/");
    check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target("/hearthstone-top-decks/{$en}/page/2/") === "/hearthstone-top-decks/{$ru}/", "Paginated English alias /hearthstone-top-decks/{$en}/page/2/ redirects to /{$ru}/");
    check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target("/deck_class/{$en}/") === "/hearthstone-top-decks/{$ru}/", "English /deck_class/{$en}/ redirects to /{$ru}/");
    check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/hearthstone-top-decks/', array('hs_class' => $en)) === "/hearthstone-top-decks/{$ru}/", "Bare ?hs_class={$en} redirects to /{$ru}/");
    check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target("/hearthstone-top-decks/{$ru}/") === '', "Canonical /hearthstone-top-decks/{$ru}/ does not redirect");
}
check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/hearthstone-top-decks/', array('hs_class' => 'mage', 'hs_mode' => 'volnyj')) === '', 'Compound ?hs_class=mage&hs_mode=volnyj is not redirected');
check(HS_Manacost_SEO_Decks_Routes::legacy_redirect_target('/hearthstone-top-decks/unknown/') === '', 'Unknown class slug is not redirected');

// Fallback meta descriptions for shortcode/video-only pages and posts without overriding explicit ones or leaking private posts.
check(str_contains(HS_Manacost_SEO_Content::build_fallback_description('Вольный', 'page', 'volnyj'), 'Вольного режима Hearthstone'), 'Curated fallback description for /volnyj/');
check(str_contains(HS_Manacost_SEO_Content::build_fallback_description('VIP раздел', 'page', 'viprazdel'), 'VIP-раздел Манакост'), 'Curated fallback description for /viprazdel/');
check(str_contains(HS_Manacost_SEO_Content::build_fallback_description('Анимационный трейлер', 'post', 'trailer'), 'Hearthstone (Хартстоун) на сайте Манакост'), 'Generic fallback description for video-only post');
check(str_contains(HS_Manacost_SEO_Content::build_fallback_description('Funny Moments Hearthstone', 'post', 'funny'), 'портале Манакост'), 'Fallback description avoids duplicating Hearthstone');
$long_desc = HS_Manacost_SEO_Content::build_fallback_description('Очень длинный заголовок видеообзора колоды с огромным количеством подробностей о мете патча 37.2.2 и разбором всех матч-апов легенды', 'post', 'long-post');
check(mb_strlen($long_desc, 'UTF-8') <= 160 && str_contains($long_desc, '…'), 'Long fallback description stays within 160 UTF-8 chars');
$cyrillic_r_desc = HS_Manacost_SEO_Content::build_fallback_description('Очень подробный видеообзор новой колоды для восхождения в легенду на турнир и разбор всех матч-апов', 'post', 'cyrillic-r');
check(mb_check_encoding($cyrillic_r_desc, 'UTF-8') && htmlspecialchars($cyrillic_r_desc, ENT_QUOTES, 'UTF-8') !== '' && str_contains($cyrillic_r_desc, 'турнир…'), 'UTF-8 truncation preserves Cyrillic р/Г/Д without byte corruption');
check(!str_contains(HS_Manacost_SEO_Content::build_fallback_description('Обзор &lt;b&gt;колоды&lt;/b&gt;', 'post', 'ent'), '<b>'), 'Entity-encoded HTML tags are stripped from fallback description');

// Full filter_fallback_description() coverage: publish, curated, draft/private/password, subtype mismatch, term, malformed context.
$GLOBALS['posts'][501] = new WP_Post(501, 'page', 'publish', '', 'Вольный', '', 'volnyj');
$GLOBALS['posts'][502] = new WP_Post(502, 'post', 'publish', '', 'Трейлер патча', '', 'trailer');
$GLOBALS['posts'][503] = new WP_Post(503, 'post', 'draft', '', 'Секретный черновик', '', 'secret-draft');
$GLOBALS['posts'][504] = new WP_Post(504, 'post', 'private', '', 'Приватный пост', '', 'private-post');
$GLOBALS['posts'][505] = new WP_Post(505, 'post', 'publish', '', 'Запароленный пост', 'pass123', 'locked-post');
$GLOBALS['posts'][506] = new WP_Post(506, 'hs_deck', 'publish', '', 'Internal Deck', '', 'volnyj');
$GLOBALS['terms_by_id'][601] = new WP_Term(601, 'novosti', 'Новости', 'category');

check(HS_Manacost_SEO_Content::filter_fallback_description('Explicit custom description', (object) array('type' => 'post', 'subtype' => 'page', 'object_id' => 501)) === 'Explicit custom description', 'Existing non-empty description is never overridden');
check(str_contains((string) HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => 'post', 'subtype' => 'page', 'object_id' => 501)), 'Вольного режима Hearthstone'), 'Curated page fallback resolves via filter_fallback_description');
check(str_contains((string) HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => 'post', 'subtype' => 'post', 'object_id' => 502)), 'Трейлер патча'), 'Published post fallback resolves via filter_fallback_description');
check(HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => 'post', 'subtype' => 'post', 'object_id' => 503)) === '', 'Draft post does not leak title');
check(HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => 'post', 'subtype' => 'post', 'object_id' => 504)) === '', 'Private post does not leak title');
check(HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => 'post', 'subtype' => 'post', 'object_id' => 505)) === '', 'Password-protected post does not leak title');
check(HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => 'post', 'subtype' => 'page', 'object_id' => 506)) === '', 'Mismatched post_type vs subtype returns empty');
check(str_contains((string) HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => 'term', 'subtype' => 'category', 'object_id' => 601)), 'Новости — материалы'), 'Category term fallback resolves');
check(HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => 'term', 'subtype' => 'post_tag', 'object_id' => 601)) === '', 'Mismatched term taxonomy vs subtype returns empty');
check(HS_Manacost_SEO_Content::filter_fallback_description('', null) === '', 'Non-object context returns empty safely');
check(HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => array('bad'), 'object_id' => 502)) === '', 'Array context type returns empty without warning');
check(HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => new stdClass(), 'subtype' => new stdClass(), 'object_id' => 502)) === '', 'Object context type/subtype returns empty without fatal');
check(HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => 'post', 'subtype' => new stdClass(), 'object_id' => 502)) === '', 'Valid type with object subtype returns empty without fatal');
check(HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => 'post', 'subtype' => 'post', 'object_id' => 'abc')) === '', 'Non-numeric object_id returns empty safely');
check(HS_Manacost_SEO_Content::filter_fallback_description('', (object) array('type' => 'post', 'subtype' => 'post', 'object_id' => array(502))) === '', 'Array object_id returns empty safely');

// Yandex Clean-param for Cloudflare challenge, leaked junk params, and /hearthstone-top-decks/ filters (idempotent, CRLF-safe, <= 500 chars, primary-only).
$sample_robots = "User-agent: *\nDisallow: /wp-admin/\nClean-param: utm_source&yclid\n\nSitemap: https://hs-manacost.ru/sitemap.xml\n";
$GLOBALS['options']['blog_public'] = '1';
$_SERVER['HTTP_HOST'] = 'hs-manacost.ru';
$with_clean = HS_Manacost_SEO_Content::filter_robots_txt_clean_param($sample_robots, true);
check(str_contains($with_clean, 'Clean-param: __cf_chl_captcha_tk__&__cf_chl_tk&') && str_contains($with_clean, '&v&pagination&incident_browser_check&mbstx&w3tc_note&preview'), 'Primary robots.txt includes global Cloudflare + leaked Yandex junk Clean-param');
check(str_contains($with_clean, 'Clean-param: hs_sort&hs_tags_mode&hs_period&hs_dust_max&hs_search&hs_games_min&hs_winrate_min&hs_rank&hs_streamer&hs_source&hs_tags&hs_archetype&tag_top_deck_legend /hearthstone-top-decks/'), 'Primary robots.txt includes path-scoped Clean-param for /hearthstone-top-decks/');
foreach ( explode("\n", $with_clean) as $rline ) {
    if ( str_starts_with($rline, 'Clean-param:') ) {
        check(strlen($rline) <= 500, 'Clean-param line stays within Yandex 500-char limit');
        foreach ( array('hs_page', 'hs_mode', 'hs_class', 'hero') as $protected ) {
            check(1 !== preg_match('/(?:^|[:& \t])' . preg_quote($protected, '/') . '(?:&|[ \t]|$)/', $rline), "Canonical param {$protected} must never appear in Clean-param");
        }
    }
}
check($with_clean === HS_Manacost_SEO_Content::filter_robots_txt_clean_param($with_clean, true), 'Clean-param robots_txt filter is idempotent');
$crlf_robots = "User-agent: *\r\nClean-param: utm_source\r\n\r\nSitemap: https://hs-manacost.ru/sitemap.xml\r\n";
$crlf_out = HS_Manacost_SEO_Content::append_yandex_clean_param($crlf_robots);
check(str_contains($crlf_out, "Clean-param: utm_source\r\nClean-param: __cf_chl_captcha_tk__") && str_contains($crlf_out, "/hearthstone-top-decks/\r\n\r\nSitemap:") && $crlf_out === HS_Manacost_SEO_Content::append_yandex_clean_param($crlf_out), 'Clean-param preserves CRLF and is idempotent');
check(str_starts_with(HS_Manacost_SEO_Content::append_yandex_clean_param(''), 'Clean-param: '), 'Empty robots.txt produces no leading newline');
$scoped_other = HS_Manacost_SEO_Content::append_yandex_clean_param("User-agent: *\nClean-param: v&foo /other-path/\n");
check(1 === preg_match('/^Clean-param:[^\r\n]*&v&/m', $scoped_other), 'Path-scoped v on /other-path/ does not suppress global v');
$scoped_tags = HS_Manacost_SEO_Content::append_yandex_clean_param("User-agent: *\nClean-param: hs_tags_mode /hearthstone-top-decks/\n");
check(1 === preg_match('/^Clean-param:[^\r\n]*&hs_tags&[^\r\n]* \/hearthstone-top-decks\/$/m', $scoped_tags), 'hs_tags_mode does not suppress substring param hs_tags');
$scoped_sort_other = HS_Manacost_SEO_Content::append_yandex_clean_param("User-agent: *\nClean-param: hs_sort /other-path/\n");
check(1 === preg_match('/^Clean-param: hs_sort&[^\r\n]* \/hearthstone-top-decks\/$/m', $scoped_sort_other), 'hs_sort on /other-path/ does not suppress hs_sort on /hearthstone-top-decks/');
$_SERVER['HTTP_HOST'] = 'hs-manacost.com';
check(HS_Manacost_SEO_Content::filter_robots_txt_clean_param($sample_robots, true) === $sample_robots, 'Mirror robots.txt is untouched by Clean-param filter');
$_SERVER['HTTP_HOST'] = 'direct.hs-manacost.ru';
check(HS_Manacost_SEO_Content::filter_robots_txt_clean_param($sample_robots, true) === $sample_robots, 'Direct host robots.txt is untouched by Clean-param filter');
$_SERVER['HTTP_HOST'] = 'hs-manacost.ru';
check(HS_Manacost_SEO_Content::filter_robots_txt_clean_param($sample_robots, false) === $sample_robots, 'Non-public robots.txt is untouched by Clean-param filter');

echo "PASS\n";
