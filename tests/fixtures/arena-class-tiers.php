<?php
// Arena class tier list: reading, the hourly job with its daily history, markup, charts, routing and SEO behind a fake Data API client.
declare(strict_types=1);

define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);

$options = [];
$transients = [];
$purged = [];
$actions = [];
$calls = [];
$scheduled = [];

class WP_Error {
    public function __construct(public $code, public $message = '', public $data = []) {}
    public function get_error_code() { return $this->code; }
}
class WP_Post { public function __construct(public int $ID, public string $post_title, public string $post_date_gmt) {} }
/** Main query double; an array of query args answers with the site posts in $GLOBALS['site_posts'] (newest first). */
class WP_Query {
    public array $vars = [];
    public array $posts = [];
    public bool $main = true;
    public bool $is_home = true;
    public bool $is_archive = false;
    public bool $is_404 = false;
    public bool $is_singular = false;
    public bool $is_page = false;
    public function __construct($main = true) {
        if (is_array($main)) {
            $GLOBALS['queries'][] = $main;
            $this->posts = $GLOBALS['site_posts'] ?? [];
            $this->main = false;
            return;
        }
        $this->main = (bool) $main;
    }
    public function is_main_query() { return $this->main; }
    public function get($key) { return $this->vars[$key] ?? ''; }
    public function is_404() { return $this->is_404; }
}
/** Data API client double: answers by path from $GLOBALS['api'] and records each call. */
final class Manacost_Koloda_API {
    public static function get(string $path, array $query = [], int $keep = 86400) {
        $GLOBALS['calls'][] = [$path, $query, $keep];
        $answer = $GLOBALS['api'][$path] ?? new WP_Error('koloda_http_404');
        return is_callable($answer) ? $answer() : $answer;
    }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_option($key, $default = false) { $GLOBALS['reads'][] = $key; return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; $GLOBALS['autoload'][$key] = $autoload; return true; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function wp_using_ext_object_cache() { return false; }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_event($time, $recurrence, $hook) { $GLOBALS['scheduled'][$hook] = $time; $GLOBALS['recurrence'][$hook] = $recurrence; return true; }
function wp_clear_scheduled_hook($hook) { unset($GLOBALS['scheduled'][$hook]); return 1; }
function add_filter($hook, $callback, $priority = 10, ...$rest) { $GLOBALS['priorities'][$hook][] = $priority; return true; }
function add_action($hook, $callback, ...$rest) { $GLOBALS['hooks'][$hook][] = $callback; return true; }
function do_action($hook, ...$args) { $GLOBALS['actions'][] = [$hook, $args]; }
// Like core: existing entities are not encoded twice.
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8', false); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8', false); }
function esc_url($url) { return preg_match('#^(https://|/)#', (string) $url) ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8', false) : ''; }
// The site runs on Moscow time: a reading at 21:30 UTC belongs to the next Moscow day.
function wp_timezone() { return new DateTimeZone('Europe/Moscow'); }
function wp_date($format, $timestamp) { return (new DateTimeImmutable('@' . $timestamp))->setTimezone(wp_timezone())->format($format); }
function home_url($path = '') { return 'https://' . ($GLOBALS['home_host'] ?? 'hs-manacost.ru') . $path; }
function plugin_dir_url($file) { return str_replace(dirname(__DIR__, 2) . '/wordpress/mu-plugins', 'https://fixture.invalid/wp-content/mu-plugins', dirname($file)) . '/'; }
function wp_style_is($handle, $status = 'enqueued') {
    if ($status === 'registered') return $handle === 'hs-card-tile';
    return $status === 'enqueued' && isset($GLOBALS['styles'][$handle]);
}
function wp_enqueue_style($handle, $url = '', $deps = []) { $GLOBALS['styles'][$handle] = [$url, $deps]; }
function wp_enqueue_script($handle, ...$args) { $GLOBALS['scripts'][] = $handle; }
class WP_Term { public function __construct(public string $name, public string $slug) {} }
function get_category_by_slug($slug) { return $GLOBALS['categories'][$slug] ?? false; }
function get_category_link($term) { return 'https://hs-manacost.ru/category/gajdy-hearthstone/' . $term->slug . '/'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_unslash($value) { return $value; }
function wp_json_file_decode($path, $args = []) { return json_decode(file_get_contents($path), $args['associative'] ?? false); }
function wp_json_encode($data, $flags = 0) { return json_encode($data, $flags); }
function rocket_clean_files($urls) { $GLOBALS['purged'][] = $urls; }
/** Link-only posts double: ids in $GLOBALS['link_only'] are hidden from listings. */
final class HS_Link_Only_Posts { public static function is_link_only(int $id): bool { return in_array($id, $GLOBALS['link_only'] ?? [], true); } }
function get_permalink($post) { return 'https://hs-manacost.ru/post-' . $post->ID . '/'; }
final class Redirected extends RuntimeException {}
function wp_safe_redirect($location, $status = 302) { throw new Redirected($status . ' ' . $location); }
function status_header($code) { $GLOBALS['status'] = $code; }
function check($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }

$base = dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-arena-class-tiers/';
require_once $base . '../hs-archetypes/render-parts.php';
require_once $base . '../hs-manacost-category-archive/archive.php';
foreach (['data', 'format', 'sync', 'charts', 'sections', 'render', 'page', 'seo'] as $part) {
    require $base . $part . '.php';
}

$classes_body = json_decode((string) file_get_contents(__DIR__ . '/arena-class-tiers/classes.json'), true);
// The site's «Обновление …» articles, newest first, as WP_Query returns them.
$patch_articles = [
    new WP_Post(11, 'Обновление 37.2 уже в игре: 15-й сезон Полей сражений и 5 новых карт Стандарта', '2026-12-01 18:00:02'),
    new WP_Post(10, 'Обновление 37.2: список изменений', '2026-11-28 10:00:00'),
    new WP_Post(9, 'Обновление 37.0.3: 3 нерфа Полей сражений и исправление ошибок', '2026-11-17 19:30:27'),
    new WP_Post(8, 'Обновлениям Арены посвящается', '2026-11-10 10:00:00'),
    new WP_Post(7, 'Обновление 37.0.2: баланс Стандарта, Полей сражений, Вольного и Арены', '2026-11-03 18:30:16'),
    new WP_Post(6, 'Обновление 37.0.1: исправление ошибок игры', '2026-10-19 12:00:04'),
    new WP_Post(5, 'Обновление 37.0: «Власть Темной Империи»', '2026-10-13 15:38:20'),
    new WP_Post(4, 'Обновление 36.6.3: балансные изменения', '2026-10-01 20:29:00'),
];
$earlier = json_decode((string) file_get_contents(__DIR__ . '/arena-class-tiers/earlier.json'), true);
$ok = static fn(array $data): array => ['data' => $data, 'fetched_at' => time(), 'stale' => false, 'error' => null];
function reset_state(): void {
    $GLOBALS['options'] = [];
    $GLOBALS['transients'] = [];
    $GLOBALS['purged'] = [];
    $GLOBALS['calls'] = [];
    $GLOBALS['actions'] = [];
}
$answers = static fn(array $classes): array => [
    HS_Arena_Class_Tiers_Data::PATH => $ok($classes),
];
$GLOBALS['site_posts'] = $patch_articles;

// ---------- Reading ----------
$read = HS_Arena_Class_Tiers_Data::normalize($classes_body);
check(is_array($read) && $read['fetched_at'] === strtotime('2026-12-05T17:00:05+00:00'), 'Collection time of the reading');
$keys = array_keys($read['classes']);
check(count($keys) === 11 && $keys[0] === 'deathknight' && end($keys) === 'demonhunter', 'Eleven classes, best win rate first: ' . implode(',', $keys));
check($read['classes']['deathknight'] === [52.32, 83.29, 10.19, 1541.0], 'Win rate, pick rate, 7+ share and runs of a class');
check($read['classes']['demonhunter'][3] === 46.0, 'Demon Hunter is matched by its deck_class id 14');
$odd = $classes_body;
$odd['data'][] = ['class' => 'Pirate', 'deck_class' => 99, 'win_rate' => 70.0, 'pick_rate' => 1.0, 'pct_7_plus' => 1.0, 'num_drafts' => 10];
$odd['data'][] = ['class' => 'Deathknight', 'deck_class' => 1, 'win_rate' => 10.0, 'pick_rate' => 1.0, 'pct_7_plus' => 1.0, 'num_drafts' => 10];
$odd['data'][0]['win_rate'] = '52.32%';
$odd['data'][1]['pct_7_plus'] = 160;
$odd['data'][2]['num_drafts'] = 0;
$odd['data'][3] = 'junk';
$odd['data'][] = ['class' => 'Deathknight', 'deck_class' => 1, 'win_rate' => 50.0, 'pick_rate' => 1.0, 'pct_7_plus' => 1.0, 'num_drafts' => 10];
$odd_read = HS_Arena_Class_Tiers_Data::normalize($odd);
check(!isset($odd_read['classes']['hunter'], $odd_read['classes']['shaman'], $odd_read['classes']['paladin']), 'A row with an out-of-range figure, no runs or no row at all is dropped');
check(count($odd_read['classes']) === 8 && $odd_read['classes']['deathknight'][0] === 10.0, 'Unknown class dropped; a string percent is refused; the first valid row of a class wins');
$by_name = HS_Arena_Class_Tiers_Data::normalize(['data' => [['class' => 'Death Knight', 'win_rate' => 50.0, 'pick_rate' => 1.0, 'pct_7_plus' => 1.0, 'num_drafts' => 10]], 'meta' => ['source_id' => 'hsreplay_arena', 'fetched_at' => '2026-12-05T17:00:00Z']]);
check(array_keys($by_name['classes']) === ['deathknight'], 'A row without deck_class is matched by its class name');
check(HS_Arena_Class_Tiers_Data::normalize(['data' => [], 'meta' => ['source_id' => 'hsreplay_arena_class_pages_firecrawl', 'fetched_at' => '2026-12-05T17:00:00Z']]) === null, 'Another source is refused');
check(HS_Arena_Class_Tiers_Data::normalize(['data' => [], 'meta' => ['source_id' => 'hsreplay_arena']]) === null, 'A reading without a collection time is refused');
check(HS_Arena_Class_Tiers_Data::normalize('nope') === null && HS_Arena_Class_Tiers_Data::normalize(null) === null && HS_Arena_Class_Tiers_Data::normalize(['data' => 'x', 'meta' => []]) === null, 'Junk is refused');
check(HS_Arena_Class_Tiers_Data::stored_row([1, 2, 3, 4]) === [1.0, 2.0, 3.0, 4.0] && HS_Arena_Class_Tiers_Data::stored_row([1, 2, 3]) === null && HS_Arena_Class_Tiers_Data::stored_row(['1', 2, 3, 4]) === null && HS_Arena_Class_Tiers_Data::stored_row([101, 2, 3, 4]) === null && HS_Arena_Class_Tiers_Data::stored_row(['a' => 1, 2, 3, 4]) === null, 'Stored rows are checked again');
foreach ([
    'Обновление 37.2 уже в игре: 15-й сезон' => '37.2',
    'Обновление 37.0.2: баланс' => '37.0.2',
    'Обновление 37.0: «Власть Темной Империи»' => '37.0',
    'Обновление 37.0.0 вышло' => '37.0',
    'Обновление 36.6.3' => '36.6.3',
    'Обновлениям Арены посвящается' => null,
    'Обновление клиента 37.2' => null,
    'Гайд: Обновление 37.2' => null,
    'Обновление 37.2.12.5' => null,
    'Обновление 25.12: подарки к Новому году' => null,
    'Обновление 37.2— что нового' => '37.2',
    'Обновление 37.2? Да!' => '37.2',
    'Обновление 37.2…' => '37.2',
    'Обновление 37.2; баланс' => '37.2',
    '«Обновление 37.2»' => null,
] as $title => $version) {
    check(HS_Arena_Class_Tiers_Data::patch_version($title) === $version, 'Patch version of «' . $title . '»');
}
foreach ([[52.0, 'S'], [51.99, 'A'], [50.0, 'A'], [49.9, 'B'], [48.0, 'B'], [47.9, 'C'], [45.0, 'C'], [44.99, 'D'], [0.0, 'D']] as [$winrate, $tier]) {
    check(HS_Arena_Class_Tiers_Data::tier($winrate) === $tier, 'Tier of ' . $winrate);
}

// ---------- History ----------
$history = [];
foreach ($earlier as $body) {
    $day = HS_Arena_Class_Tiers_Data::normalize($body);
    $history = HS_Arena_Class_Tiers_Sync::record($history, $day['classes'], $day['fetched_at']);
}
check(array_keys($history) === ['2026-12-03', '2026-12-04', '2026-12-05'], 'One point per day: ' . implode(',', array_keys($history)));
check($history['2026-12-04']['deathknight'][0] === HS_Arena_Class_Tiers_Data::normalize($earlier[3])['classes']['deathknight'][0], 'The latest reading of a day wins');
$late = HS_Arena_Class_Tiers_Sync::record([], ['mage' => [50.0, 1.0, 1.0, 10.0]], strtotime('2026-12-05T21:30:00Z'));
check(array_keys($late) === ['2026-12-06'], 'Days follow the site time zone');
$long = [];
for ($i = 0; $i < 130; $i++) {
    $long = HS_Arena_Class_Tiers_Sync::record($long, ['mage' => [50.0, 1.0, 1.0, 10.0]], strtotime('2026-01-01T12:00:00Z') + $i * 86400);
}
check(count($long) === 120 && array_key_first($long) === '2026-01-11', 'Only the last 120 days are kept');
$unordered = HS_Arena_Class_Tiers_Sync::record(['2026-12-05' => ['mage' => [50.0, 1.0, 1.0, 10.0]]], ['mage' => [51.0, 1.0, 1.0, 10.0]], strtotime('2026-12-03T12:00:00Z'));
check(array_keys($unordered) === ['2026-12-03', '2026-12-05'], 'An earlier day put in later (seeding) keeps the days in order');
check(HS_Arena_Class_Tiers_Data::stored_row([NAN, 2, 3, 4]) === null && HS_Arena_Class_Tiers_Data::stored_row([1, 2, 3, INF]) === null, 'NaN and infinity are refused in stored rows');
$epoch = $classes_body;
$epoch['meta']['fetched_at'] = 1733418005;
check(HS_Arena_Class_Tiers_Data::normalize($epoch) === null, 'An epoch number is not read as a date (it would be the year 8005)');
foreach (['1733418005', 'now', '+1 week', '2026-12-05', '2026-12-05 17:00:05', '2026-12-05T17:00:05'] as $loose) {
    $epoch['meta']['fetched_at'] = $loose;
    check(HS_Arena_Class_Tiers_Data::normalize($epoch) === null, 'Only an ISO 8601 time with a zone is read: ' . $loose);
}
$arrays = $classes_body;
$arrays['data'][] = ['class' => ['Mage'], 'win_rate' => 50.0, 'pick_rate' => 1.0, 'pct_7_plus' => 1.0, 'num_drafts' => 10];
set_error_handler(static function (int $level, string $message): bool { throw new RuntimeException('PHP notice: ' . $message); });
check(count(HS_Arena_Class_Tiers_Data::normalize($arrays)['classes']) === 11, 'A non-string class name is skipped without a notice');
restore_error_handler();

// ---------- Hourly job ----------
reset_state();
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION] = ['history' => $history];
$GLOBALS['api'] = $answers($classes_body);
$stats = HS_Arena_Class_Tiers_Sync::run();
check($stats === ['classes' => 11, 'days' => 3, 'changed' => true, 'error' => '', 'skipped' => ''], 'A new reading is stored: ' . json_encode($stats));
check($GLOBALS['calls'] === [['/v1/arena/classes', ['source_id' => 'hsreplay_arena', 'limit' => 20], 300]], 'One class read, kept briefly: ' . json_encode($GLOBALS['calls']));
$patch_query = end($GLOBALS['queries']);
check($patch_query['s'] === 'Обновление' && $patch_query['search_columns'] === ['post_title'] && $patch_query['post_status'] === 'publish' && $patch_query['post_type'] === 'post' && $patch_query['no_found_rows'] === true, 'Patches come from the site articles titled «Обновление …»');
check($patch_query['suppress_filters'] === true && $patch_query['orderby'] === 'date' && $patch_query['order'] === 'DESC' && $patch_query['posts_per_page'] === 30, 'Newest 30 articles, other plugins\' query filters off');
check($GLOBALS['autoload'][HS_Arena_Class_Tiers_Sync::OPTION] === false, 'Stored outside autoload');
check(count($GLOBALS['purged']) === 1 && in_array('https://hs-manacost.ru/arena/class-tier-list/', $GLOBALS['purged'][0], true) && in_array('https://hs-manacost.com/arena/class-tier-list/', $GLOBALS['purged'][0], true), 'Cached page dropped on both hosts');
$stored = HS_Arena_Class_Tiers_Sync::stored();
check($stored['classes'] === $read['classes'] && $stored['fetched_at'] === $read['fetched_at'] && $stored['history']['2026-12-05'] === $read['classes'], 'Reading and its day stored');
check(array_column($stored['patches'], 'version') === ['37.2', '37.0.3', '37.0.2', '37.0.1', '37.0'], 'Five newest patches, one per version: ' . implode(',', array_column($stored['patches'], 'version')));
check($stored['patches'][0] === ['version' => '37.2', 'at' => strtotime('2026-11-28 10:00:00 UTC'), 'url' => 'https://hs-manacost.ru/post-10/'], 'A version keeps its first article (the release)');
check(end($GLOBALS['actions'])[0] === 'hs_arena_class_tiers_sync_result', 'Result reported for monitoring');

$GLOBALS['purged'] = [];
$GLOBALS['calls'] = [];
$stats = HS_Arena_Class_Tiers_Sync::run();
check($stats['changed'] === false && $GLOBALS['purged'] === [] && count($GLOBALS['calls']) === 1, 'Same reading: no purge and no patch request');

foreach ([
    'future' => gmdate('c', time() + 2 * HOUR_IN_SECONDS),
    'older' => '2026-12-05T06:00:00+00:00',
] as $code => $time) {
    $odd_time = $classes_body;
    $odd_time['meta']['fetched_at'] = $time;
    $odd_time['data'][0]['win_rate'] = 12.0;
    $GLOBALS['api'] = $answers($odd_time);
    $GLOBALS['purged'] = [];
    $stats = HS_Arena_Class_Tiers_Sync::run();
    $kept = HS_Arena_Class_Tiers_Sync::stored();
    check($stats['error'] === $code && $stats['changed'] === false && $kept['classes']['deathknight'][0] === 52.32 && array_keys($kept['history']) === ['2026-12-03', '2026-12-04', '2026-12-05'] && $kept['history']['2026-12-05']['deathknight'][0] === 52.32 && $GLOBALS['purged'] === [], 'A reading from the ' . $code . ' changes nothing');
}

// A stored time from the future (restored option) heals: it counts as unknown and future days are dropped.
$saved = $GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION];
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION]['fetched_at'] = time() + 365 * DAY_IN_SECONDS;
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION]['history'][gmdate('Y-m-d', time() + 365 * DAY_IN_SECONDS)] = $read['classes'];
$bogus = HS_Arena_Class_Tiers_Sync::stored();
check($bogus['fetched_at'] === 0 && array_keys($bogus['history']) === ['2026-12-03', '2026-12-04', '2026-12-05'], 'A future stored time and future days are not trusted');
$GLOBALS['api'] = $answers($classes_body);
$stats = HS_Arena_Class_Tiers_Sync::run();
check($stats['error'] === '' && $stats['changed'] === true && HS_Arena_Class_Tiers_Sync::stored()['fetched_at'] === $read['fetched_at'], 'The next reading is accepted again');
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION] = $saved;

// Link-only and undated articles never become the band's patch.
$saved = $GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION];
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION]['patches'] = [];
$GLOBALS['site_posts'] = [new WP_Post(21, 'Обновление 37.4: ссылка на чужой сайт', '2026-12-05 10:00:00'), new WP_Post(22, 'Обновление 37.2: дата потеряна', '0000-00-00 00:00:00'), ...$patch_articles];
$GLOBALS['link_only'] = [21];
HS_Arena_Class_Tiers_Sync::run();
$guarded = array_column(HS_Arena_Class_Tiers_Sync::stored()['patches'], 'version');
check($guarded[0] === '37.2' && !in_array('37.4', $guarded, true) && HS_Arena_Class_Tiers_Sync::stored()['patches'][0]['url'] === 'https://hs-manacost.ru/post-10/', 'Link-only and undated articles are skipped: ' . implode(',', $guarded) . ' ' . HS_Arena_Class_Tiers_Sync::stored()['patches'][0]['url']);
$GLOBALS['link_only'] = [];
$GLOBALS['site_posts'] = $patch_articles;
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION] = $saved;

// Patches are read again until the first one is found, even without a new reading.
$saved = $GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION];
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION]['patches'] = [];
$GLOBALS['site_posts'] = [];
$GLOBALS['api'] = $answers($classes_body);
$stats = HS_Arena_Class_Tiers_Sync::run();
check($stats['changed'] === false && HS_Arena_Class_Tiers_Sync::stored()['patches'] === [], 'No patch article leaves no patches');
$GLOBALS['site_posts'] = $patch_articles;
$GLOBALS['queries'] = [];
$stats = HS_Arena_Class_Tiers_Sync::run();
check($stats['changed'] === true && count(HS_Arena_Class_Tiers_Sync::stored()['patches']) === 5 && count($GLOBALS['queries']) === 1, 'The next run reads the articles again and stores the patches: ' . json_encode([$stats, count(HS_Arena_Class_Tiers_Sync::stored()['patches']), count($GLOBALS['queries'])]));
$GLOBALS['queries'] = [];
HS_Arena_Class_Tiers_Sync::run();
check($GLOBALS['queries'] === [], 'Stored patches and the same reading: no article query');
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION] = $saved;

$incomplete = $classes_body;
$incomplete['data'] = array_slice($incomplete['data'], 0, 8);
$incomplete['meta']['fetched_at'] = '2026-12-05T21:30:00+00:00';
foreach ([
    'koloda_http_503' => new WP_Error('koloda_http_503'),
    'malformed' => $ok(['data' => [], 'meta' => ['source_id' => 'other']]),
    'incomplete' => $ok($incomplete),
] as $code => $answer) {
    $GLOBALS['api'] = [HS_Arena_Class_Tiers_Data::PATH => $answer];
    $GLOBALS['purged'] = [];
    $stats = HS_Arena_Class_Tiers_Sync::run();
    $kept = HS_Arena_Class_Tiers_Sync::stored();
    check($stats['error'] === $code && $kept['error'] === $code && count($kept['classes']) === 11 && count($kept['history']) === 3 && $GLOBALS['purged'] === [], 'Failed reading keeps the data: ' . $code);
}
// 21:30 UTC is 00:30 in Moscow: the next site day.
$next = $classes_body;
$next['meta']['fetched_at'] = '2026-12-05T21:30:00+00:00';
$next['data'][0]['win_rate'] = 53.1;
$GLOBALS['api'] = $answers($next);
$stats = HS_Arena_Class_Tiers_Sync::run();
$kept = HS_Arena_Class_Tiers_Sync::stored();
check($stats['changed'] === true && $kept['error'] === '' && array_keys($kept['history'])[3] === '2026-12-06' && $kept['classes']['deathknight'][0] === 53.1, 'Next day: recovery, a fourth point');
$GLOBALS['site_posts'] = [];
$GLOBALS['api'] = $answers($classes_body);
check(array_column(HS_Arena_Class_Tiers_Sync::stored()['patches'], 'version')[0] === '37.2', 'Patches stay when no article is found');
$GLOBALS['site_posts'] = $patch_articles;

$GLOBALS['transients']['hs_arena_class_tiers_sync_lock'] = 1;
check(HS_Arena_Class_Tiers_Sync::run()['skipped'] === 'locked', 'Concurrent run waits for the lock');
unset($GLOBALS['transients']['hs_arena_class_tiers_sync_lock']);

HS_Arena_Class_Tiers_Sync::schedule();
check(isset($GLOBALS['scheduled'][HS_Arena_Class_Tiers_Sync::HOOK]) && $GLOBALS['recurrence'][HS_Arena_Class_Tiers_Sync::HOOK] === 'hourly', 'Hourly job booked');
// Every request, wp-admin included: a booked job and another path cost no read of the switch option.
$GLOBALS['reads'] = [];
HS_Arena_Class_Tiers_Sync::schedule();
$_SERVER['REQUEST_URI'] = '/wp-admin/upload.php';
HS_Arena_Class_Tiers_Page::request(['post_type' => 'attachment']);
check(!in_array(HS_Arena_Class_Tiers_Page::DISABLE_OPTION, $GLOBALS['reads'], true), 'Other requests never read the switch option (wp-admin SQL budget)');

// Damaged stored data never breaks the page.
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION]['classes']['pirate'] = [1, 2, 3, 4];
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION]['classes']['mage'] = ['x', 2, 3, 4];
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION]['history']['"><script>'] = ['mage' => [1, 2, 3, 4]];
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION]['history']['2026-12-07'] = 'junk';
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION]['patches'][] = ['version' => 1, 'at' => 'x', 'url' => []];
$damaged = HS_Arena_Class_Tiers_Sync::stored();
check(!isset($damaged['classes']['pirate'], $damaged['classes']['mage']) && count($damaged['history']) === 4 && count($damaged['patches']) === 5, 'Damaged stored parts are skipped');
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION] = $kept;

// ---------- Markup ----------
$GLOBALS['categories'] = ['arena-hearthstone' => new WP_Term('Арена', 'arena-hearthstone')];
$sample = ['mage'=>[55.0,12,11,312], 'priest'=>[50.0,14,18,291], 'druid'=>[70,25,22,149]];
$choice = HS_Arena_Class_Tiers_Render::page(['classes'=>$sample, 'fetched_at'=>time(), 'history'=>[], 'patches'=>[]]);
check(str_contains($choice, '<h2 class="screen-reader-text" id="hs-act-tiers-title">Тир-лист классов</h2><ol class="hs-act-tiers">'), 'The tier list follows its heading without an intro');
check(!str_contains($choice, 'лидирует') && !str_contains($choice, 'Тир — по проценту побед') && !str_contains($choice, 'Сравниваем классы'), 'No tier explanation or leaders paragraph');
$html = HS_Arena_Class_Tiers_Render::page($kept);
check(substr_count($html, '<h1') === 1 && str_contains($html, '<h1 class="hs-cat-head__title">Тир-лист классов Арены</h1>'), 'One page heading, in the band');
check(str_contains($html, '<main id="hs-arena-class-tiers" class="hs-act">') && strpos($html, 'hs-tool-head') < strpos($html, 'td-main-content-wrap'), 'Heading band above the content frame');
check(str_contains($html, '<nav class="hs-cat-head__crumbs" aria-label="Вы здесь"><a href="https://hs-manacost.ru/">Главная</a><span class="hs-cat-head__sep" aria-hidden="true">›</span><a href="https://hs-manacost.ru/arena/">Арена</a><span class="hs-cat-head__sep" aria-hidden="true">›</span><span aria-current="page">Тир-лист классов</span></nav>'), 'Crumbs through the Arena overview');
check(str_contains($html, 'обновлено <time datetime="2026-12-05T21:30:00+00:00">6 December, 00:30</time>'), 'Collection time in Moscow time with a genitive month');
check(str_contains($html, '<li>6' . "\u{00A0}" . '614 забегов за сутки</li>'), 'Runs of the day with a no-break thousands space');
check(str_contains($html, '<a href="https://hs-manacost.ru/post-10/">патч 37.2 от 28 ноября</a>'), 'Latest patch links to our article');
check(substr_count($html, '<li class="hs-act-tier hs-act-tier--') === 5, 'Five tiers with classes');
check(str_contains($html, 'src="https://fixture.invalid/wp-content/mu-plugins/hs-arena-class-tiers/tiers/tier-s.webp"'), 'Tier emblems of the Battlegrounds tier lists');
check(substr_count($html, '<li class="hs-act-class"') === 11, 'Eleven class cards');
check(preg_match_all('~<img class="hs-act-crest" src="https://fixture\.invalid/wp-content/mu-plugins/hs-arena-class-tiers/classes/[a-z]+\.webp\?ver=[0-9a-f]{8}"~', $html) >= 11 && !preg_match('~/hs-arena-class-tiers/classes/[a-z]+\.webp"~', $html), 'Class crests carry the version of their file');
$tier_s = substr($html, strpos($html, 'hs-act-tier--s'), strpos($html, 'hs-act-tier--a') - strpos($html, 'hs-act-tier--s'));
check(str_contains($tier_s, 'data-class="deathknight"') && str_contains($tier_s, 'data-class="hunter"') && !str_contains($tier_s, 'data-class="shaman"'), 'S tier: Death Knight and Hunter');
check(str_contains($html, '<b>53,1%</b> побед <span class="hs-act-delta is-up"') && str_contains($html, '+0,8<span class="screen-reader-text"> п.п. за сутки</span>'), 'Win rate with its change since the day before');
check(str_contains($html, '<span class="hs-act-few"') && substr_count($html, '<span class="hs-act-few"') === 2, 'Druid and Demon Hunter are marked as few runs');
check(preg_match('~<dt>Забегов</dt><dd>[0-9]+ <span class="hs-act-few" title="Меньше 150 забегов за сутки[^"]*">мало<span class="screen-reader-text"> забегов</span></span></dd>~', $html) === 1, 'The mark stands after the number of runs, not on a line of its own');
$cards = array_slice(explode('<li class="hs-act-class"', $html), 1);
check(implode('', array_map(static fn(string $card): string => str_contains($card, 'loading="lazy"') ? 'L' : 'E', $cards)) === 'EEELLLLLLLL', 'The first three cards load their art at once, the rest lazily');
check(!preg_match('/loading="lazy"[^>]*data-no-lazy|data-no-lazy[^>]*loading="lazy"/', $html), 'Native lazy images never carry data-no-lazy (WP Rocket would drop loading=lazy)');
check(str_contains($html, 'src="https://fixture.invalid/wp-content/mu-plugins/hs-manacost-category-archive/art/card-deathknight.webp" alt="" width="480" height="240"'), 'Class art of the category pages');
check(substr_count($html, '<span class="hs-act-spark"') === 11, 'A win rate line on every card');
check(str_contains($html, 'id="hs-act-bars-winrate"') && str_contains($html, 'id="hs-act-bars-seven"') && str_contains($html, 'id="hs-act-bars-pick"') && str_contains($html, 'id="hs-act-scatter-title"'), 'Three bar charts and the strength/popularity plot');
check(preg_match('/<li class="hs-act-bar is-up" data-class="deathknight">.*?left:50%;width:([0-9.]+)%/', $html, $bar) === 1 && abs((float) $bar[1] - 11.07) < 0.01, 'Win rate bar grows right of 50% (53.1 on a ±14 scale): ' . ($bar[1] ?? ''));
check(preg_match('/<li class="hs-act-bar is-down" data-class="demonhunter">.*?left:([0-9.]+)%;width:([0-9.]+)%/', $html, $bar) === 1 && abs((float) $bar[1] + (float) $bar[2] - 50) < 0.01, 'A weak class grows left up to 50%');
check(str_contains($html, 'aria-label="Охотник: 52,1% побед, выбор 46,0%"'), 'Plot points are named for screen readers');
check(substr_count($html, 'class="hs-act-plot hs-act-plot--trend"') === 3 && substr_count($html, 'class="hs-act-plot hs-act-plot--trend" data-metric') === 3 && substr_count($html, '" hidden>') >= 2, 'Trend of three metrics, win rate first');
check(str_contains($html, '<polyline class="hs-act-line is-active" data-class="deathknight"'), 'Best class drawn in colour first');
$panel = substr($html, strpos($html, 'data-metric="winrate" data-min'));
$panel = substr($panel, 0, strpos($panel, '</svg>'));
check(substr_count($panel, '<polyline') === 11 && strrpos($panel, '<polyline') === strpos($panel, '<polyline class="hs-act-line is-active"'), 'The coloured line is drawn last, above the grey ones');
$gap = $kept;
unset($gap['history']['2026-12-05']);
$gap_html = HS_Arena_Class_Tiers_Render::page($gap);
check(!str_contains($gap_html, 'hs-act-delta') && str_contains($gap_html, 'data-delta="">—</td>'), 'After a missed day there is no change «за сутки»');
check(HS_Arena_Class_Tiers_Render::delta($kept['history'], 'deathknight', 0) === 0.78, 'Neighbour days give the change');
check(preg_match('/data-history="([^"]+)"/', $html, $match) === 1 && ($data = json_decode(html_entity_decode($match[1]), true)) && $data['days'] === ['3 декабря', '4 декабря', '5 декабря', '6 декабря'] && $data['x'] === [0, 33.33, 66.67, 100] && $data['metrics']['winrate']['deathknight'][3] === 53.1 && count($data['names']) === 11, 'Day readout data for the script');
check(!str_contains($html, 'class="hs-act-patch"'), 'A patch before the shown days gets no mark');
check(str_contains($html, '<details class="hs-act-days">') && substr_count(substr($html, strpos($html, 'hs-act-table--days')), '<tr><th scope="row">') === 4, 'Trend as a table too');
check(str_contains($html, '<table class="hs-act-table" data-sortable>') && substr_count($html, '<th scope="col" data-sort=') === 5 && str_contains($html, 'data-winrate="53.1">53,10%</td>'), 'Sortable table of every figure');
check(str_contains($html, '<div class="hs-sec"><h2 id="hs-act-trend-title">Кто растёт, а кто падает</h2><p>с 3 декабря по 6 декабря</p></div>'), 'Rise and fall over the stored days');
check(strpos($html, 'id="hs-act-table"') < strpos($html, 'id="hs-act-trend"') && strpos($html, 'id="hs-act-trend"') < strpos($html, 'class="hs-links"'), 'Rise and fall at the bottom, after the table');
check(str_contains($html, '<li><a href="#hs-act-trend">Кто растёт</a></li>'), 'Contents link to the rise and fall');
check(preg_match('/id="hs-act-bars-change-winrate".*?<ol class="hs-act-bars hs-act-bars--change-winrate hs-act-bars--diverging">(.*?)<\/ol>/s', $html, $moves) === 1, 'Win rate change chart');
preg_match_all('/data-class="([a-z]+)".*?class="hs-act-bar__value">([^<]+)</s', $moves[1], $rows);
$first_day = reset($kept['history']);
$last_day = end($kept['history']);
$expected = [];
foreach ($last_day as $key => $row) {
    $expected[$key] = round($row[0] - $first_day[$key][0], 2);
}
arsort($expected);
check($rows[1] === array_keys($expected), 'Classes ordered from the biggest win rate rise to the biggest fall: ' . implode(',', $rows[1]));
check($rows[2][0] === HS_Arena_Class_Tiers_Format::signed(reset($expected)) . ' п.п.' && str_starts_with(end($rows[2]), "\u{2212}"), 'Signed changes in percentage points, falls with a minus');
check(str_contains($moves[1], 'class="hs-act-bar is-up" data-class="' . array_key_first($expected) . '"') && str_contains($moves[1], 'class="hs-act-bar is-down" data-class="' . array_key_last($expected) . '"'), 'Rises right, falls left');
check(str_contains($html, 'id="hs-act-bars-change-pick"') && str_contains($html, '>Популярность</h3>'), 'Popularity change chart');
// Change bars on a crafted history: a class missing on the first day, no change, a fall and a rise.
$crafted = [
    '2026-12-01' => ['mage' => [50.0, 30.0, 5.0, 100.0], 'rogue' => [45.0, 20.0, 3.0, 100.0], 'druid' => [40.0, 10.0, 2.0, 100.0]],
    '2026-12-02' => ['mage' => [52.3, 30.0, 5.0, 100.0], 'rogue' => [45.04, 20.0, 3.0, 100.0], 'druid' => [38.0, 10.0, 2.0, 100.0], 'hunter' => [51.0, 40.0, 9.0, 100.0]],
    '2026-12-03' => ['mage' => [52.3, 30.0, 5.0, 100.0], 'rogue' => [45.04, 20.0, 3.0, 100.0], 'druid' => [38.0, 10.0, 2.0, 100.0], 'hunter' => [52.0, 40.0, 9.0, 100.0], 'paladin' => [60.0, 50.0, 9.0, 100.0]],
];
// Warrior went 48 → 40 and is missing on the newest day; paladin has only the newest day.
$crafted['2026-12-01']['warrior'] = [48.0, 30.0, 5.0, 100.0];
$crafted['2026-12-02']['warrior'] = [40.0, 30.0, 5.0, 100.0];
$change = HS_Arena_Class_Tiers_Charts::change_bars($crafted, 'winrate');
preg_match_all('/<li class="hs-act-bar ([a-z-]+)" data-class="([a-z]+)">.*?left:([0-9.]+)%;width:([0-9.]+)%.*?class="hs-act-bar__value">([^<]+)</s', $change, $bars, PREG_SET_ORDER);
$by_class = [];
foreach ($bars as $bar) {
    $by_class[$bar[2]] = ['state' => $bar[1], 'left' => (float) $bar[3], 'width' => (float) $bar[4], 'value' => $bar[5]];
}
check(array_column($bars, 2) === ['mage', 'hunter', 'rogue', 'druid'], 'Rises first, then no change, then falls; a class missing on the first day is compared from its own first day: ' . implode(',', array_column($bars, 2)));
check($by_class['hunter']['value'] === '+1,0 п.п.', 'A late class changes from its own first day');
check($by_class['mage']['state'] === 'is-up' && $by_class['mage']['left'] === 50.0 && abs($by_class['mage']['width'] - 2.3 / 3 * 50) < 0.01, 'A rise grows right from the middle on a whole-point scale (2.3 → ±3)');
check($by_class['druid']['state'] === 'is-down' && abs($by_class['druid']['left'] + $by_class['druid']['width'] - 50) < 0.01 && $by_class['druid']['left'] < 50 && $by_class['druid']['value'] === "\u{2212}2,0 п.п.", 'A fall grows left up to the middle');
check($by_class['rogue']['state'] === 'is-flat' && $by_class['rogue']['width'] === 0.0 && $by_class['rogue']['value'] === '0,0 п.п.', 'A change that rounds to 0,0 has no bar and no colour');
check(str_contains($change, '<span style="left:0">' . "\u{2212}" . '3</span>') && str_contains($change, '<span style="left:100%">+3</span>'), 'Axis ends at whole points; a class missing on the newest day does not widen it');
check(!isset($by_class['warrior']) && !isset($by_class['paladin']), 'Only classes of the newest day with an earlier day are charted');
check(!str_contains($html, 'HSReplay показывает только последние 24 часа'), 'No source note in the section');
check(!str_contains($html, 'Как считаем') && !str_contains($html, 'hs-act-terms'), 'No method section (owner decision, 2026-12-06)');
check(str_contains($html, '<a href="https://hs-manacost.ru/arena/">Обзор Арены</a>'), 'Hub discoverable from the tier list');
check(str_contains($html, '<a href="https://hs-manacost.ru/arena/legendary-groups/">Легендарные группы на Арене</a>') && str_contains($html, '>Гайды по Арене</a>'), 'Links to the other Arena pages');

// Patch inside the shown days.
$with_patch = $kept;
$with_patch['patches'][] = ['version' => '37.2', 'at' => strtotime('2026-12-04T15:00:00Z'), 'url' => ''];
check(str_contains(HS_Arena_Class_Tiers_Render::page($with_patch), '<span class="hs-act-patch" style="left:33.33%">Патч 37.2</span>'), 'Patch released inside the shown days is marked');
$one_day = $kept;
$one_day['history'] = array_slice($kept['history'], -1, null, true);
$single = HS_Arena_Class_Tiers_Render::page($one_day);
check(!str_contains($single, 'id="hs-act-trend"') && !str_contains($single, 'График появится') && !str_contains($single, '#hs-act-trend') && !str_contains($single, 'hs-act-spark') && !str_contains($single, 'hs-act-delta'), 'One day: no rise and fall section, lines or changes, and no placeholder');
$empty = HS_Arena_Class_Tiers_Render::page(['classes' => [], 'fetched_at' => 0, 'history' => [], 'patches' => []]);
check(str_contains($empty, 'Статистика классов загружается') && !str_contains($empty, 'hs-cat-head__stats') && !str_contains($empty, 'hs-act-tiers'), 'Empty state: band without counters, a way to the Arena decks');
$GLOBALS['categories'] = [];
$bare = HS_Arena_Class_Tiers_Render::page($kept);
check(str_contains($bare, '<a href="https://hs-manacost.ru/arena/">Арена</a>') && !str_contains($bare, 'Гайды по Арене'), 'Without the rubric: the same crumbs and no link to its guides');

// A late article keeps its link. Both dates on the page come from the patch archive.
require_once $base . '../hs-expansions/patches.php';
$late = $kept;
$late['history'] = array_combine(['2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12'], array_values($kept['history']));
$late['patches'] = [['version' => '37.2.2', 'at' => strtotime('2026-12-10T22:03:35Z'), 'url' => 'https://hs-manacost.ru/report/']];
$report = HS_Arena_Class_Tiers_Render::page($late);
check(str_contains($report, '<a href="https://hs-manacost.ru/report/">патч 37.2.2 от 10 декабря</a>'), 'Use the release date even when the report came out after midnight');
check(str_contains($report, 'style="left:33.33%">Патч 37.2.2</span>'), 'Chart and heading use the same release day');
check($late['patches'][0]['at'] === strtotime('2026-12-10T22:03:35Z'), 'The original publication timestamp is unchanged');
check(HS_Arena_Class_Tiers_Render::released($late['patches'])[0]['at'] === strtotime('2026-12-10 00:00:00 Europe/Moscow') && HS_Arena_Class_Tiers_Render::released([]) === [], 'The overview and the tier list share one release day');
$late['patches'][0]['version'] = '99.9.9';
check(str_contains(HS_Arena_Class_Tiers_Render::page($late), 'патч 99.9.9 от 11 декабря'), 'A new patch without a catalog entry uses the local article date');

// ---------- Formatting ----------
check(HS_Arena_Class_Tiers_Format::percent(52.349) === '52,3%' && HS_Arena_Class_Tiers_Format::percent(52.35, 2) === '52,35%', 'Percent with a decimal comma');
check(HS_Arena_Class_Tiers_Format::signed(0.84) === '+0,8' && HS_Arena_Class_Tiers_Format::signed(-1.04) === "\u{2212}1,0" && HS_Arena_Class_Tiers_Format::signed(0.04) === '0,0' && HS_Arena_Class_Tiers_Format::signed(-0.04) === '0,0', 'Signed change; no sign on zero');
check(HS_Arena_Class_Tiers_Format::short_day('2026-12-05') === "5\u{00A0}дек" && HS_Arena_Class_Tiers_Format::long_day('2026-11-03') === '3 ноября', 'Day names');
foreach ([[1, 'забег'], [3, 'забега'], [5, 'забегов'], [11, 'забегов'], [21, 'забег'], [6614, 'забегов'], [1541, 'забег']] as [$number, $word]) {
    check(HS_Arena_Class_Tiers_Format::plural($number, 'забег', 'забега', 'забегов') === $word, 'Plural for ' . $number);
}

// ---------- Routing ----------
HS_Arena_Class_Tiers_Page::register();
// Newspaper's tagdiv_pre_handle_404 (10) answers false for any URL that url_to_postid() resolves: ours must have the last word.
check(min($GLOBALS['priorities']['pre_handle_404'] ?? array(0)) > 10, 'The page answers pre_handle_404 after the theme');
check(HS_Arena_Class_Tiers_Page::matches('/arena/class-tier-list/') && HS_Arena_Class_Tiers_Page::matches('/arena/class-tier-list'), 'Page path');
check(!HS_Arena_Class_Tiers_Page::matches('/arena/') && !HS_Arena_Class_Tiers_Page::matches('/arena/class-tier-list/page/2/') && !HS_Arena_Class_Tiers_Page::matches('/class-tier-list/'), 'Other paths are not the page');
$_SERVER['REQUEST_URI'] = '/arena/class-tier-list/?utm_source=tg';
check(HS_Arena_Class_Tiers_Page::request(['name' => 'class-tier-list', 'category_name' => 'arena']) === ['hs_arena_class_tiers' => 1], 'Request mapped to the page');
$_SERVER['REQUEST_URI'] = '/?hs_arena_class_tiers=1';
check(HS_Arena_Class_Tiers_Page::request(['hs_arena_class_tiers' => 1]) === [], 'A query parameter cannot open the page');
$GLOBALS['wp_query'] = new WP_Query();
$GLOBALS['wp_query']->vars = ['hs_arena_class_tiers' => 1];
HS_Arena_Class_Tiers_Page::parse_query($GLOBALS['wp_query']);
check(!$GLOBALS['wp_query']->is_home && !$GLOBALS['wp_query']->is_404, 'Neither home nor 404');
check(HS_Arena_Class_Tiers_Page::posts_pre_query(null, $GLOBALS['wp_query']) === [] && HS_Arena_Class_Tiers_Page::pre_handle_404(false, $GLOBALS['wp_query']) === true, 'No posts query and no 404');
check(HS_Arena_Class_Tiers_Page::native_lazyload(false) === true, 'Native lazy loading on the page');
$_SERVER['REQUEST_URI'] = '/arena/class-tier-list?utm_source=tg';
$_SERVER['QUERY_STRING'] = 'utm_source=tg';
try { HS_Arena_Class_Tiers_Page::prepare(); check(false, 'Redirect expected'); } catch (Redirected $redirect) { check($redirect->getMessage() === '301 /arena/class-tier-list/?utm_source=tg', 'Slashless path redirects with campaign tags'); }
$_SERVER['REQUEST_URI'] = '/arena/class-tier-list/';
$_SERVER['QUERY_STRING'] = '';
$GLOBALS['calls'] = [];
HS_Arena_Class_Tiers_Page::prepare();
check($GLOBALS['status'] === 200 && str_contains(HS_Arena_Class_Tiers_Page::body(), 'hs-act-tiers'), 'Page built');
check($GLOBALS['calls'] === [], 'A page view never calls the Data API');
check(HS_Arena_Class_Tiers_Page::template('/theme/index.php') === $base . 'template.php', 'Own template');
check(HS_Arena_Class_Tiers_Page::body_class(['home', 'blog']) === ['hs-arena-class-tiers-page'], 'Body class');
check(in_array('/wp-content/mu-plugins/hs-arena-class-tiers/tiers.js', HS_Arena_Class_Tiers_Page::exclude_script([]), true) && in_array('/wp-content/mu-plugins/hs-arena-class-tiers/tiers.css', HS_Arena_Class_Tiers_Page::exclude_style([]), true), 'Assets kept whole and not delayed');

// ---------- SEO ----------
$title = (string) HS_Arena_Class_Tiers_Seo::title('x');
$description = (string) HS_Arena_Class_Tiers_Seo::description('x');
check($title === 'Тир-лист классов Арены Hearthstone: процент побед и 7+ побед | Манакост', 'Title');
check(mb_strlen($description) <= 152 && str_contains($description, '7+ побед') && str_contains($description, 'HSReplay'), 'Description fits the snippet: ' . mb_strlen($description));
check(HS_Arena_Class_Tiers_Seo::canonical('https://hs-manacost.ru/') === 'https://hs-manacost.ru/arena/class-tier-list/', 'Self canonical');
check(HS_Arena_Class_Tiers_Seo::robots(['index' => true, 'follow' => true]) === ['index' => true, 'follow' => true], 'Page with classes is indexable');
$head = '<meta property="og:title" content="Hearthstone">' . "\n" . '<meta property="og:description" content="Главная">';
check(substr_count(HS_Arena_Class_Tiers_Seo::social_head($head), 'Тир-лист классов Арены') === 1 && !str_contains(HS_Arena_Class_Tiers_Seo::social_head($head), 'Главная'), 'Social title and description replace the home page ones');
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION]['classes'] = [];
check(HS_Arena_Class_Tiers_Seo::robots(['index' => true]) === ['noindex' => true, 'follow' => true], 'Empty page is not indexed');
check(HS_Arena_Class_Tiers_Seo::aioseo_robots(['noindex' => '']) === ['noindex' => 'noindex', 'nofollow' => ''], 'Same for AIOSEO');

// The Arena hub shares routing and the local snapshot, never the tier list's canonical.
$_SERVER['REQUEST_URI'] = '/arena/?utm_source=test';
$wp_query->vars = HS_Arena_Class_Tiers_Page::request(['attachment' => 'arena']);
check($wp_query->vars === ['hs_arena_class_tiers' => 2], 'Hub replaces the guessed attachment');
check(HS_Arena_Class_Tiers_Seo::robots(['index' => true]) === ['noindex' => true, 'follow' => true], 'Empty hub is not indexed');
HS_Arena_Class_Tiers_Page::prepare();
check(str_contains(HS_Arena_Class_Tiers_Page::body(), '/arena-decks/'), 'Decks remain accessible without stats');
check(str_contains(HS_Arena_Class_Tiers_Page::body(), 'aria-current="page">Арена</span>') && str_contains(HS_Arena_Class_Tiers_Page::body(), '/art/gurubashi-'), 'Arena masthead with breadcrumbs and local art even before stats arrive');
$GLOBALS['options'][HS_Arena_Class_Tiers_Sync::OPTION] = $kept;
HS_Arena_Class_Tiers_Page::prepare();
$hub = HS_Arena_Class_Tiers_Page::body();
check(substr_count($hub, '<h1') === 1 && str_contains($hub, '<h1 class="hs-cat-head__title">Арена Hearthstone</h1>') && str_contains($hub, 'обновлено <time '), 'One hub title in the shared masthead');
check(substr_count($hub, 'data-rank=') === 11 && str_contains($hub, '53,1%'), 'All ranks from the stored reading');
check(str_contains($hub, 'arena_class=deathknight') && $GLOBALS['calls'] === [], 'Filtered decks and no calls on render');
check(substr_count($hub, 'class="ah-advice"') === 11 && !str_contains($hub, 'Как читать статистику Арены') && !str_contains($hub, '#arena-help'), 'Every class has its own advice, without a separate reading guide');
check(substr_count($hub, 'data-pick=') === 11 && substr_count($hub, 'hs-manacost-category-archive/art/card-deathknight.webp') >= 3, 'Class portraits reuse the local class art');
check(str_contains($hub, 'data-library') && str_contains($hub, 'c65e5be83d4e969125debc7834582a5a'), 'Local annotated decks available without a feed request');
check(substr_count($hub, 'data-stat=') === 11 && str_contains($hub, 'За сутки'), 'Daily table covers every class');
check(str_contains($hub, 'Сравнить классы') && !str_contains($hub, 'data-deck='), 'Compare available without the optional deck feed');
check(HS_Arena_Class_Tiers_Seo::canonical('x') === home_url('/arena/') && str_starts_with(HS_Arena_Class_Tiers_Seo::title('x'), 'Арена Hearthstone'), 'Independent hub SEO');
check(HS_Arena_Class_Tiers_Page::url() === home_url('/arena/class-tier-list/'), 'Tier permalink stays stable');
HS_Arena_Class_Tiers_Page::purge();
check(in_array(home_url('/arena/'), $GLOBALS['purged'][0], true) && in_array('https://hs-manacost.com/arena/', $GLOBALS['purged'][0], true), 'Tier refresh purges both hub hosts');
HS_Arena_Class_Tiers_Page::enqueue();
check(array_keys($styles) === ['hs-category-archive', 'hs-arena-hub']
    && str_ends_with($styles['hs-category-archive'][0], '/hs-manacost-category-archive/category-archive.css')
    && HS_Arena_Class_Tiers_Page::lightbox(false), 'The hub has its masthead and lightbox without the groups module');
require $base . '../hs-card-tile/tile.php';
require $base . '../hs-arena-legendaries/page.php';
$styles = ['hs-arena-hub' => ['hub.css', []]];
HS_Arena_Legendaries_Page::enqueue();
check(array_keys($styles) === ['hs-arena-hub', 'hs-card-tile', 'hs-arena-tiles'], 'A cached overview only enqueues its own handle');
$styles = [];
HS_Arena_Class_Tiers_Page::enqueue();
HS_Arena_Legendaries_Page::enqueue();
check(array_keys($styles) === ['hs-category-archive', 'hs-arena-hub', 'hs-card-tile', 'hs-arena-tiles']
    && str_ends_with($styles['hs-arena-tiles'][0], '/hs-arena-legendaries/tiles.css')
    && $styles['hs-arena-tiles'][1] === ['hs-card-tile'], 'The hub loads the shared tiles in order');
check(!in_array('hs-arena-legendaries', $scripts, true), 'The hub does not load the standalone groups controls');
$styles = [];
$options[HS_Arena_Legendaries_Page::DISABLE_OPTION] = 1;
HS_Arena_Class_Tiers_Page::enqueue();
HS_Arena_Legendaries_Page::enqueue();
check(array_keys($styles) === ['hs-category-archive', 'hs-arena-hub'] && HS_Arena_Class_Tiers_Page::lightbox(false), 'Disabled groups leave the deck lightbox working');
unset($options[HS_Arena_Legendaries_Page::DISABLE_OPTION]);
$styles = [];
HS_Arena_Legendaries_Page::enqueue();
check(!$styles, 'The groups page cannot enqueue assets on the hub');
$_SERVER['REQUEST_URI'] = '/arena/page/2/';
check(HS_Arena_Class_Tiers_Page::request(['paged' => 2]) === ['paged' => 2], 'Nested paths untouched');
$_SERVER['REQUEST_URI'] = '/arena/class-tier-list/';
$wp_query->vars = ['hs_arena_class_tiers' => 1];
HS_Arena_Class_Tiers_Page::enqueue();
HS_Arena_Legendaries_Page::enqueue();
check(array_keys($styles) === ['hs-category-archive', 'hs-arena-class-tiers'] && !HS_Arena_Class_Tiers_Page::lightbox(false), 'No groups or hub assets on the class ranking');
$wp_query->vars = ['hs_arena_legendaries' => 1];
$styles = [];
HS_Arena_Legendaries_Page::enqueue();
check(array_keys($styles) === ['hs-card-tile', 'hs-arena-tiles', 'hs-category-archive', 'hs-arena-legendaries'] && HS_Arena_Legendaries_Page::lightbox(false), 'The standalone groups page keeps its tiles and lightbox');
$wp_query->vars = ['hs_arena_class_tiers' => 1];

// ---------- Switch ----------
$GLOBALS['options'][HS_Arena_Class_Tiers_Page::DISABLE_OPTION] = 1;
check(!HS_Arena_Class_Tiers_Page::current() && HS_Arena_Class_Tiers_Seo::title('Как было') === 'Как было', 'Disabled page leaves other pages alone');
check(HS_Arena_Class_Tiers_Page::request(['name' => 'class-tier-list']) === ['name' => 'class-tier-list'], 'Disabled page is not routed');
$GLOBALS['scheduled'][HS_Arena_Class_Tiers_Sync::HOOK] = time();
check(HS_Arena_Class_Tiers_Sync::run()['skipped'] === 'disabled', 'Disabled job does nothing');
check(!isset($GLOBALS['scheduled'][HS_Arena_Class_Tiers_Sync::HOOK]), 'A switched-off job removes itself on its next run');
HS_Arena_Class_Tiers_Sync::schedule();
check(!isset($GLOBALS['scheduled'][HS_Arena_Class_Tiers_Sync::HOOK]), 'A switched-off job is not booked again');

echo "PASS\n";
