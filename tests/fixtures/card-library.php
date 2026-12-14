<?php
// Card library: provider validation, chunked import, routing, redirects, markup and SEO behind a fake provider.
declare(strict_types=1);

define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('WPMU_PLUGIN_DIR', __DIR__ . '/../../wordpress/mu-plugins');

$options = [];
$autoload = [];
$transients = [];
$purged = [];
$scheduled = [];
$single = [];
$requests = [];
$fail = [];
$hooks = [];
$priorities = [];

class WP_Error {
    public function __construct(public $code = '', public $message = '', public $data = []) {}
    public function get_error_code() { return $this->code; }
}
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
class WP_Term {}
// The real client's request rules under another name: the fake provider refuses what the client would refuse.
eval('?>' . str_replace('final class Manacost_Koloda_API {', 'final class Manacost_Koloda_API_Rules {', (string) file_get_contents(__DIR__ . '/../../wordpress/mu-plugins/manacost-koloda-api.php')));
require __DIR__ . '/../card-library/sample.php';
final class Manacost_Koloda_API {
    public static function get(string $path, array $query = [], int $keep = 86400) {
        $GLOBALS['requests'][] = [$path, $query];
        $rules = static fn(string $name, ...$args): bool => (new ReflectionMethod('Manacost_Koloda_API_Rules', $name))->invoke(null, ...$args);
        if (!$rules('valid_path', $path) || !$rules('valid_query', $query, $path)) {
            return new WP_Error('koloda_invalid_request');
        }
        $key = $path . '?' . http_build_query($query);
        foreach ($GLOBALS['fail'] as $pattern) {
            if (str_contains($key, $pattern)) {
                return new WP_Error('koloda_unavailable');
            }
        }
        $data = card_library_sample($path, $query);
        return null === $data ? new WP_Error('koloda_http_404') : ['data' => $data, 'fetched_at' => time(), 'stale' => false, 'error' => null];
    }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_option($key, $default = false) { $GLOBALS['reads'][] = $key; return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; $GLOBALS['autoload'][$key] = $autoload; return true; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function add_filter($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook][] = $callback; $GLOBALS['priorities'][$hook][] = $args[0] ?? 10; return true; }
function add_action($hook, $callback, ...$args) { return add_filter($hook, $callback, ...$args); }
function do_action($hook, ...$args) { $GLOBALS['actions'][$hook][] = $args; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($url) { return preg_match('#^(https?:)?//|^/#', (string) $url) ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8') : ''; }
function wp_kses($text, $allowed) { return strip_tags((string) $text, '<' . implode('><', array_keys($allowed)) . '>'); }
function wp_date($format, $timestamp) { return gmdate('j.m.Y H:i', $timestamp); }
function home_url($path = '') { return 'https://hs-manacost.ru' . $path; }
function content_url($path = '') { return 'https://hs-manacost.ru/wp-content/' . $path; }
function plugin_dir_url($file) { return 'https://hs-manacost.ru/wp-content/mu-plugins/hs-card-library/'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_strip_all_tags($text, $breaks = false) { return trim(strip_tags((string) $text)); }
function wp_unslash($value) { return $value; }
function status_header($code) { $GLOBALS['status'] = $code; }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_event($time, $recurrence, $hook) { $GLOBALS['scheduled'][$hook] = $time; $GLOBALS['recurrence'][$hook] = $recurrence; return true; }
function wp_schedule_single_event($time, $hook) { $GLOBALS['scheduled'][$hook] = $time; $GLOBALS['single'][] = $hook; return true; }
function wp_clear_scheduled_hook($hook) { unset($GLOBALS['scheduled'][$hook]); return 1; }
function rocket_clean_files($urls) { $GLOBALS['purged'][] = $urls; }
final class Redirected extends RuntimeException {}
final class Manacost_Domain_Mirror {
    public static function is_mirror(): bool { return (bool) ($GLOBALS['mirror'] ?? false); }
}
function wp_safe_redirect($location, $status = 302) { throw new Redirected($status . ' ' . $location); }
function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-category-archive/view.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/data.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/parse.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/parse-bg.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/filters.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/sync.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/render.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/render-list.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/render-card.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/render-bg.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/page.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/seo-meta.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/seo.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/sitemap.php';

HS_Card_Library_Page::register();
HS_Card_Library_Sync::register();

/**
 * Route a request like WordPress would and build the page.
 *
 * @return string|null Body, or null when the path is not claimed.
 */
function request(string $uri): ?string {
    global $wp_query;
    HS_Card_Library_Page::forget();
    HS_Card_Library_Data::forget();
    $_SERVER['REQUEST_URI'] = $uri;
    $query = parse_url($uri, PHP_URL_QUERY);
    $_SERVER['QUERY_STRING'] = is_string($query) ? $query : '';
    parse_str($_SERVER['QUERY_STRING'], $_GET);
    $wp_query = new WP_Query();
    $wp_query->vars = (array) HS_Card_Library_Page::request(['attachment' => 'standard']);
    HS_Card_Library_Page::parse_query($wp_query);
    if (!$wp_query->get('hs_card_library')) {
        return null;
    }
    check(true === HS_Card_Library_Page::pre_handle_404(false, $wp_query), 'Claimed pages are never a 404');
    HS_Card_Library_Page::prepare();
    return HS_Card_Library_Page::body();
}
function redirect(string $uri): string {
    try {
        request($uri);
    } catch (Redirected $redirect) {
        return $redirect->getMessage();
    }
    return '';
}
function robots(): array { return HS_Card_Library_Seo::robots(['index' => true, 'follow' => true, 'max-image-preview' => 'large']); }

// ---------- Hooks ----------
$index = array_search([HS_Card_Library_Page::class, 'pre_handle_404'], $hooks['pre_handle_404'], true);
check(false !== $index && 20 === $priorities['pre_handle_404'][$index], 'pre_handle_404 runs at 20, after Newspaper (10)');
check(isset($hooks['rocket_use_native_lazyload_images']), 'Native lazy loading on library pages');

// ---------- Provider rows ----------
$rows = card_library_fixture('constructed.json');
$ebyssian = null;
foreach ($rows as $row) {
    if (122871 === $row['dbf']) {
        $ebyssian = HS_Card_Library_Parse::constructed($row);
    }
}
check(null !== $ebyssian && 'ebyssian-122871' === $ebyssian['card']['slug'], 'Slug: English name, then dbf');
check($ebyssian['card']['std'] && 'HUNTER' === $ebyssian['card']['class'] && 7 === $ebyssian['card']['cost'], 'Card fields');
check(str_contains($ebyssian['texts']['text'], '<b>Боевой клич:</b>') && !str_contains($ebyssian['texts']['text'], '<i>(Если') === false, 'Bold and italic survive');
$evil = $rows[0];
$evil['text']['ru'] = '<b onclick="x()">Hi</b><script>alert(1)</script><a href="https://x">link</a>';
check('<b>Hi</b>alert(1)link' === HS_Card_Library_Parse::constructed($evil)['texts']['text'], 'Only bare b/i tags survive');
check(null === HS_Card_Library_Parse::constructed(['collectible' => false] + $rows[0]), 'Non-collectible cards are dropped');
check(null === HS_Card_Library_Parse::constructed(['card_id' => '../x'] + $rows[0]), 'Bad ids are dropped');
check(null === HS_Card_Library_Parse::constructed(['formats' => []] + $rows[0]), 'Cards without a format are dropped');
$hostile = $rows[0];
$hostile['images']['card'] = 'https://evil.example/x.png';
check(str_starts_with(HS_Card_Library_Parse::constructed($hostile)['card']['img'], 'https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/'), 'Unknown image hosts fall back to the art host');
check('Магнетизм. В конце хода.' === HS_Card_Library_Parse_Bg::bg_text("Магнетизм. В конце хода.\nМеханики: MAGNETIC\nEN: Magnetic"), 'Battlegrounds text loses appended mechanics and English');
check(null === HS_Card_Library_Parse::deck_stats(card_library_fixture('stats-standard-legend.json'), 'standard', 'legend'), 'A cut statistics list is rejected');
check(null !== HS_Card_Library_Parse::deck_stats(card_library_dataset('hsreplay_cards_legend_7d'), 'standard', 'legend'), 'A full statistics list is accepted');
check(null === HS_Card_Library_Parse::deck_stats(card_library_dataset('hsreplay_cards_legend_7d'), 'wild', 'legend'), 'Statistics of another format are rejected');
$extreme = card_library_dataset('hsreplay_cards_legend_7d');
foreach (array_slice(array_keys($extreme['data']['structured']['cards']), 0, 12) as $i) {
    $extreme['data']['structured']['cards'][$i]['deck_popularity'] = '97.00%';
}
check(null === HS_Card_Library_Parse::deck_stats($extreme, 'standard', 'legend'), 'Implausible popularity cascades are rejected');

// ---------- Import ----------
HS_Card_Library_Sync::schedule();
check('hourly' === ($recurrence[HS_Card_Library_Sync::HOOK] ?? ''), 'Hourly import is booked');
$fail = ['constructed-cards?format=wild&collectible=1&per_page=100&page=4'];
$first = HS_Card_Library_Sync::run();
check(6 === $first['stats'], 'Four rank datasets and two Battlegrounds statistics are imported: ' . json_encode($first));
check(3 === $first['pages'] && 1 === $first['failed'] && !$first['completed'], 'A failed page stops the rebuild: ' . json_encode($first));
check(isset($scheduled[HS_Card_Library_Sync::CONTINUE_HOOK]), 'An unfinished rebuild continues soon');
check([] === HS_Card_Library_Data::cards(), 'Nothing is published before the rebuild is complete');
check(false === $autoload[HS_Card_Library_Sync::BUILD_OPTION], 'Import state is not autoloaded');
$fail = [];
unset($scheduled[HS_Card_Library_Sync::CONTINUE_HOOK]);
$second = HS_Card_Library_Sync::run();
check($second['completed'] && 0 === $second['stats'], 'The rebuild resumes and completes; statistics are not refetched: ' . json_encode($second));
$cards = HS_Card_Library_Data::cards();
check(count($cards) === count(card_library_constructed()), 'Every constructed card is stored: ' . count($cards));
foreach ([HS_Card_Library_Data::CARDS_OPTION, HS_Card_Library_Data::STATS_OPTION, HS_Card_Library_Data::BG_OPTION, HS_Card_Library_Data::SEARCH_OPTION, HS_Card_Library_Data::TEXT_OPTION . '0'] as $option) {
    check(false === $autoload[$option], $option . ' is not autoloaded');
}
check(!isset($scheduled[HS_Card_Library_Sync::CONTINUE_HOOK]), 'A finished rebuild books no continuation');
check(str_contains(HS_Card_Library_Data::texts(122871)['text'], 'драконы'), 'Texts are stored in chunks');
check(count(HS_Card_Library_Data::bg_cards('minion')) > 20 && count(HS_Card_Library_Data::bg_cards('trinket')) > 5, 'Battlegrounds kinds are stored');
check(null !== HS_Card_Library_Data::bg_stats('minion') && null !== HS_Card_Library_Data::bg_stats('trinket'), 'Battlegrounds statistics are stored');
check([] !== $purged && ['https://hs-manacost.ru/library/', 'https://hs-manacost.com/library/'] === end($purged), 'The library folder is purged on both hosts');
check(isset($actions['hs_card_library_sync_result']), 'Import result is observable');
$third = HS_Card_Library_Sync::run();
check(0 === $third['pages'] && 0 === $third['stats'], 'Nothing is fetched again within the refresh windows');
// A shrunken catalog or Battlegrounds kind does not replace a complete one.
$before = [count(HS_Card_Library_Data::cards()), count(HS_Card_Library_Data::bg_cards('minion'))];
$commit = new ReflectionMethod(HS_Card_Library_Sync::class, 'commit');
$cut = array_slice(HS_Card_Library_Data::cards(), 0, 900, true);
check(false === $commit->invoke(null, ['cards' => $cut, 'texts' => [], 'bg' => ['minion' => array_slice(HS_Card_Library_Data::bg_cards('minion'), 0, 3, true)]]), 'A partial rebuild changes nothing');
HS_Card_Library_Data::forget();
check($before === [count(HS_Card_Library_Data::cards()), count(HS_Card_Library_Data::bg_cards('minion'))], 'A partial catalog never replaces the stored one');
// Statistics older than the stored ones are ignored.
$stats = HS_Card_Library_Data::all_stats();
$options[HS_Card_Library_Sync::BUILD_OPTION]['stats_checked'] = 0;
$fail = ['hsreplay_cards', '/v1/bg/minions', '/api/bg/trinkets'];
$failed = HS_Card_Library_Sync::run();
$fail = [];
HS_Card_Library_Data::forget();
check(6 === $failed['failed'] && $stats === HS_Card_Library_Data::all_stats(), 'Provider errors keep the stored statistics');

// ---------- Routing ----------
$std = HS_Card_Library_Data::card(122871);
check('/library/ebyssian-122871/' === HS_Card_Library_Page::card_path($std), 'Card path');
check('301 /library/' === redirect('/library/standard/'), '/library/standard/ redirects to /library/');
check('301 /library/' === redirect('/library'), 'Trailing slash');
check('301 /library/?class=mage' === redirect('/library/standard/?class=mage'), 'Query survives redirects');
check('301 /library/ebyssian-122871/' === redirect('/library/CATA_553/'), 'Game id redirects to the card');
check('301 /library/ebyssian-122871/' === redirect('/library/wild/ebyssian-122871/'), 'Wild alias redirects to the single card page');
check('301 /library/ebyssian-122871/' === redirect('/library/standard/122871/'), 'Bare dbf redirects');
check('301 /library/ebyssian-122871/' === redirect('/library/old-name-122871/'), 'Renamed slug redirects');
check(null === request('/library/nothing-1/'), 'Unknown card is not claimed (404)');
check(null === request('/library/battlegrounds/heroes/'), 'Unknown kind is not claimed');
check(null === request('/library/a/b/c/d/'), 'Deep paths are not claimed');
check(null === request('/libraryx/'), 'Other paths are untouched');
$minion = array_values(array_filter(HS_Card_Library_Data::bg_cards('minion'), static fn($c) => $c['pool']))[0];
$bgpath = HS_Card_Library_Page::bg_card_path($minion);
check(1 === preg_match('#^/library/battlegrounds/minions/[a-z0-9-]+-\d+/$#', $bgpath), 'Battlegrounds card path');
check('301 ' . $bgpath === redirect('/library/battlegrounds/minions/x-' . $minion['dbf'] . '/'), 'Battlegrounds card slug redirects');
check(null === request('/library/battlegrounds/spells/x-' . $minion['dbf'] . '/'), 'A minion is not a spell');

// ---------- Pages ----------
$forbidden = '/hearth\s*pulse|hsreplay|kolodahearthstone\.ru|источник|по данным|подписк|войти|firestone|hsguru/iu';
$pages = [
    '/library/' => 'Все карты Hearthstone Стандарта со статистикой | Манакост',
    '/library/wild/' => 'Карты Вольного формата Hearthstone со статистикой | Манакост',
    '/library/battlegrounds/' => 'Библиотека карт Полей сражений Hearthstone | Манакост',
    '/library/battlegrounds/minions/' => null,
    '/library/battlegrounds/trinkets/' => null,
    '/library/battlegrounds/darkmoon-prizes/' => null,
    '/library/ebyssian-122871/' => null,
    $bgpath => null,
];
foreach ($pages as $path => $title) {
    $html = (string) request($path);
    check(200 === $status, $path . ' answers 200');
    check(1 === substr_count($html, '<h1'), $path . ' has one h1');
    check(0 === preg_match($forbidden, strip_tags($html)), $path . ' mentions no source: ' . (preg_match($forbidden, strip_tags($html), $m) ? $m[0] : ''));
    check(str_contains($html, 'id="hs-card-library"') && str_contains($html, 'hscl-modes'), $path . ' has the library frame and mode switch');
    check(!str_contains($html, '<script'), $path . ' has no inline script');
    // Owner rule: no explanatory or SEO prose in the body, no repeated counts on an unfiltered page.
    check(!str_contains($html, 'hscl-intro') && !str_contains($html, 'hscl-note') && !str_contains($html, 'Найдено'), $path . ' carries no intro, hints or repeated counts');
    $meta = HS_Card_Library_Meta::meta(HS_Card_Library_Page::route());
    $length = mb_strlen($meta['title']);
    check($length >= 30 && $length <= 65, $path . ' title length ' . $length . ': ' . $meta['title']);
    $length = mb_strlen($meta['description']);
    check($length >= 70 && $length <= 170, $path . ' description length ' . $length . ': ' . $meta['description']);
    check(null === $title || $title === $meta['title'], $path . ' title: ' . $meta['title']);
    check('https://hs-manacost.ru' . $path === HS_Card_Library_Seo::canonical(''), $path . ' canonical');
    check(HS_Card_Library_Meta::indexable() && !isset(robots()['noindex']), $path . ' is indexable');
    preg_match_all('/<img [^>]+>/', $html, $images);
    foreach ($images[0] as $image) {
        check(str_contains($image, 'width="') && str_contains($image, 'height="') && str_contains($image, 'alt="'), $path . ' image has size and alt: ' . $image);
    }
}
$html = (string) request('/library/');
check(str_contains($html, 'aria-current="page">Стандарт<'), 'Standard mode is current');
check(48 === substr_count($html, 'class="hscl-card"'), 'One page holds 48 cards');
check(str_contains($html, 'rel="next"'), 'Pages link onwards');
check(1 === preg_match('/<li class="hscl-card"><a class="hscl-card__link" href="([^"]+)"/', $html, $first) && str_contains($html, 'В колодах <b>'), 'Grid shows deck share');
$popular = HS_Card_Library_Filters::constructed(HS_Card_Library_Data::cards(), 'standard', HS_Card_Library_Filters::selection(['view' => 'list'], []), HS_Card_Library_Data::stats('standard')['rows'])[0];
check(home_url(HS_Card_Library_Page::card_path($popular)) === $first[1], 'Most popular card comes first');
$html = (string) request('/library/wild/');
check(str_contains($html, 'aria-current="page">Вольный<') && str_contains($html, 'Карты Вольного формата'), 'Wild mode');
$filtered = (string) request('/library/?class=mage&cost=7&sort=name');
check(!HS_Card_Library_Meta::indexable() && isset(robots()['noindex']) && robots()['follow'], 'Filtered lists are noindex, follow');
check('https://hs-manacost.ru/library/' === HS_Card_Library_Seo::canonical(''), 'Filtered lists point to the clean list');
check(str_contains($filtered, 'сбросить фильтры') && !str_contains($filtered, 'hscl-intro'), 'Filtered list offers a reset and no intro');
check(str_contains($filtered, '<option value="mage" selected>'), 'Selected class stays selected');
$nothing = (string) request('/library/?q=zzzzzzzzz');
check(str_contains($nothing, 'Таких карт нет') && !str_contains($nothing, 'class="hscl-grid"'), 'Empty results show a reset, not an empty grid');
$table = (string) request('/library/?view=table');
check(str_contains($table, '<table class="hscl-table">') && str_contains($table, '<th scope="col">Винрейт колод</th>') && str_contains($table, '<caption>'), 'Table view');
$search = (string) request('/library/?q=' . rawurlencode('абисс'));
check(1 === substr_count($search, 'class="hscl-card"') && str_contains($search, 'Абиссиан'), 'Search by Russian name, case-insensitive');
check(str_contains((string) request('/library/?q=Ebyssian'), 'Абиссиан'), 'Search by English name');
check(str_contains((string) request('/library/?q=' . rawurlencode('ДРАКОНЫ ПОЛУЧАЮТ')), 'Абиссиан'), 'Search in card text');
$reads = [];
request('/library/?class=mage');
check(!in_array(HS_Card_Library_Data::SEARCH_OPTION, $reads, true) && !in_array(HS_Card_Library_Data::TEXT_OPTION . '0', $reads, true), 'Lists read neither texts nor the search index');
$card = (string) request('/library/ebyssian-122871/');
check(str_contains($card, '<b>Боевой клич:</b>') && str_contains($card, 'Статистика в колодах') && str_contains($card, '<th scope="col">Стандарт</th>'), 'Card page text and statistics');
check(str_contains($card, 'Похожие карты Охотника') && str_contains($card, '/hearthstone-top-decks/oxotnik/'), 'Card page links to similar cards and class decks');
check(str_contains($card, 'fetchpriority="high"'), 'Card art is the LCP image');
request('/library/ebyssian-122871/?rank=diamond');
check(!HS_Card_Library_Meta::indexable(), 'Other rank groups are noindex');
// A vanilla card without statistics: a real page, kept out of the index and the sitemap.
$vanilla = null;
foreach (HS_Card_Library_Data::cards() as $candidate) {
    if (empty($candidate['txt']) && !isset(HS_Card_Library_Data::stats('wild')['rows'][$candidate['dbf']]) && !isset(HS_Card_Library_Data::stats('standard')['rows'][$candidate['dbf']])) {
        $vanilla = $candidate;
        break;
    }
}
check(null !== $vanilla, 'Fixture has a vanilla card without statistics');
$html = (string) request(HS_Card_Library_Page::card_path($vanilla));
check(!str_contains($html, 'Статистика в колодах') && !HS_Card_Library_Meta::indexable(), 'No empty statistics section; thin page is noindex');
$bg = (string) request('/library/battlegrounds/');
check(str_contains($bg, 'Существа, которые сильнее всего улучшают место') || str_contains($bg, 'hscl-overview'), 'Battlegrounds overview');
$minions = (string) request('/library/battlegrounds/minions/');
check(str_contains($minions, 'Таверна 1') && str_contains($minions, 'Уровень таверны'), 'Minions grouped by tavern tier');
$archive = (string) request('/library/battlegrounds/minions/?pool=archive');
check(str_contains($archive, 'aria-current="true">Архив<') && !HS_Card_Library_Meta::indexable(), 'Archive is a noindex filter');
$impact = (string) request('/library/battlegrounds/minions/?sort=impact');
check(str_contains($impact, 'Влияние <b>'), 'Impact order shows impact');
$trinkets = (string) request('/library/battlegrounds/trinkets/');
check(str_contains($trinkets, 'Выбирают <b>') && str_contains($trinkets, 'name="group"'), 'Trinkets show pick rate and the group filter');
check(!str_contains($trinkets, '<option value="place"'), 'A statistic empty for every card is not offered as an order');
$trinket = array_values(array_filter(HS_Card_Library_Data::bg_cards('trinket'), static fn($c) => isset(HS_Card_Library_Data::bg_stats('trinket')['rows'][$c['dbf']])))[0];
$html = (string) request(HS_Card_Library_Page::bg_card_path($trinket));
check(str_contains($html, 'Частота выбора') && !str_contains($html, '<td>—</td>'), 'Trinket page shows only the statistics that exist');
$bgcard = (string) request($bgpath);
check(str_contains($bgcard, 'Среднее место, когда существо взяли') && str_contains($bgcard, 'Уровень таверны'), 'Minion page statistics and facts');
// Disabled switch.
$options[HS_Card_Library_Page::DISABLE_OPTION] = 1;
check(null === request('/library/'), 'Disabled library is not claimed');
check('disabled' === HS_Card_Library_Sync::run()['skipped'] && !isset($scheduled[HS_Card_Library_Sync::HOOK]), 'Disabled import unschedules itself');
unset($options[HS_Card_Library_Page::DISABLE_OPTION]);
$tree = require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-site-header/tree.php';
check(2 === substr_count(json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '"label":"Библиотека карт"'), 'Menu links under decks and Battlegrounds');

// ---------- Empty snapshot ----------
$saved = $options;
foreach (array_keys($options) as $key) {
    if (str_starts_with($key, 'hs_card_library_')) {
        unset($options[$key]);
    }
}
$empty = (string) request('/library/');
check(str_contains($empty, 'обновляется') && !HS_Card_Library_Meta::indexable(), 'Before the first import the page is a short note and noindex');
check(!str_contains($empty, 'hscl-filters') && !str_contains($empty, 'hscl-grid'), 'No empty filters or grid');
check('' === HS_Card_Library_Sitemap::robots_txt('', true), 'No sitemap without cards');
$options = $saved;
HS_Card_Library_Data::forget();

// ---------- Sitemap ----------
$_SERVER['REQUEST_URI'] = '/';
$xml = HS_Card_Library_Sitemap::sitemap_xml();
check(str_contains($xml, '<loc>https://hs-manacost.ru/library/ebyssian-122871/</loc>') && str_contains($xml, '<loc>https://hs-manacost.ru/library/battlegrounds/minions/</loc>'), 'Sitemap lists landings and cards');
check(!str_contains($xml, HS_Card_Library_Page::card_path($vanilla) . '<'), 'Sitemap leaves out thin pages');
check(0 === preg_match('#<loc>[^<]*\?#', $xml), 'Sitemap has no filter addresses');
check(substr_count($xml, '<loc>') === count(HS_Card_Library_Sitemap::sitemap_urls()) && substr_count($xml, '<loc>') > 1000, 'Sitemap lists every indexable page');
check(str_contains(HS_Card_Library_Sitemap::robots_txt("User-agent: *\n", true), 'Sitemap: https://hs-manacost.ru/sitemap-library.xml'), 'robots.txt advertises the sitemap');
$mirror = true;
check(!str_contains(HS_Card_Library_Sitemap::robots_txt('', true), 'sitemap-library'), 'The mirror advertises no sitemap');
$mirror = false;

echo "PASS\n";
