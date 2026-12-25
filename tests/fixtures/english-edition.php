<?php
// English edition links: list validation, cron reading, page copies, hreflang and the article link behind a fake manacost.net.
declare(strict_types=1);

define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);

const PAIR_ID = 327522;
const PAIR_EN = 'https://manacost.net/articles/blood-dk-ghuun/';
const PAIR_RU = 'https://hs-manacost.ru/dk-krovi-s-guunom-gajd/';

final class WP_Error {}
final class WP_Post {
    public function __construct(
        public int $ID,
        public string $post_status = 'publish',
        public string $post_password = '',
        public string $post_content = '<p>Гайд</p>',
    ) {}
}
/** The real class keeps the ids in an option; here the page decides. */
final class HS_Link_Only_Posts {
    public static function is_link_only(int $id): bool { return $GLOBALS['page']['link_only'] ?? false; }
}
/** Host double: the real class decides the same two questions from the request. */
final class Manacost_Domain_Mirror {
    public static function is_mirror(): bool { return $GLOBALS['host'] === 'hs-manacost.com'; }
    public static function is_direct_host(): bool { return $GLOBALS['host'] === 'direct.hs-manacost.ru'; }
}

$hooks = [];
$options = [];
$autoload = [];
$requests = [];
$response = null;
$purged = [];
$events = [];
$scheduled = [];

function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][$hook] = [$callback, $priority, $args]; }
function add_filter($hook, $callback, $priority = 10, $args = 1) { add_action($hook, $callback, $priority, $args); }
function do_action($hook, ...$args) { $GLOBALS['events'][] = [$hook, $args]; }
function apply_filters($hook, $value) {
    check($hook === 'wp_robots' && $value === [], 'The robots value is built the way WordPress prints it');
    return $GLOBALS['page']['robots'] ?? ['index' => true, 'follow' => true, 'max-image-preview' => 'large'];
}
function doing_filter($hook) { return in_array($hook, $GLOBALS['filters'], true); }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook][0] ?? false; }
function wp_schedule_event($time, $schedule, $hook) { $GLOBALS['scheduled'][$hook] = [$time, $schedule]; return true; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; $GLOBALS['autoload'][$key] = $autoload; return true; }
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_safe_remote_get($url, $args = []) { $GLOBALS['requests'][] = [$url, $args]; return $GLOBALS['response']; }
function wp_remote_retrieve_response_code($response) { return $response['response']['code'] ?? ''; }
function wp_remote_retrieve_body($response) { return $response['body'] ?? ''; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function esc_url($url) { return htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function wp_json_encode($data) { return json_encode($data); }
function get_post_status($id) { return $GLOBALS['statuses'][$id] ?? 'publish'; }
function get_permalink($post) {
    $id = $post instanceof WP_Post ? $post->ID : $post;
    return $id === PAIR_ID ? PAIR_RU : 'https://' . $GLOBALS['link_host'] . "/post-$id/";
}
function wp_get_canonical_url($post) { return $GLOBALS['core_canonical'] ?? get_permalink($post); }
function get_queried_object() { return $GLOBALS['page']['post']; }
function get_queried_object_id() { return $GLOBALS['page']['post']->ID ?? 0; }
function get_the_ID() { return $GLOBALS['page']['loop_id'] ?? get_queried_object_id(); }
function get_query_var($name) { return $GLOBALS['page'][$name] ?? ''; }
function has_term($term, $taxonomy, $post) { return in_array("$taxonomy:$term", $GLOBALS['page']['terms'] ?? [], true); }
function is_singular($type) { return ($GLOBALS['page']['type'] ?? 'post') === $type; }
function is_admin() { return $GLOBALS['page']['admin'] ?? false; }
function is_feed() { return $GLOBALS['page']['feed'] ?? false; }
function is_embed() { return $GLOBALS['page']['embed'] ?? false; }
function is_preview() { return $GLOBALS['page']['preview'] ?? false; }
function wp_doing_ajax() { return $GLOBALS['page']['ajax'] ?? false; }
/** As in WordPress: true for a plain page view too when the visitor's program accepts JSON. */
function wp_is_json_request() { return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json'); }
function in_the_loop() { return $GLOBALS['page']['loop'] ?? true; }
function is_main_query() { return $GLOBALS['page']['main'] ?? true; }
if (($argv[1] ?? '') !== 'without-rocket') {
    function rocket_clean_files($urls) { $GLOBALS['purged'][] = $urls; }
}

function check($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }
function same($actual, $expected, $message) {
    if ($actual !== $expected) { throw new RuntimeException($message . "\nexpected " . var_export($expected, true) . "\ngot " . var_export($actual, true)); }
}
/** Opens a page: the queried post plus the request flags that differ from a plain article view. */
function open_page(array $flags = [], ?WP_Post $post = null): void {
    $GLOBALS['page'] = $flags + ['post' => $post ?? new WP_Post(PAIR_ID)];
    $GLOBALS['filters'] = [];
    $GLOBALS['host'] = 'hs-manacost.ru';
    $GLOBALS['core_canonical'] = null;
}
/** Prints the head the way production does: IndexPilot resolves its canonical first, then ours runs. */
function head(?string $canonical = PAIR_RU, string $type = 'post', int $id = PAIR_ID): string {
    if ($canonical !== null) {
        $context = new \IndexPilot\Resolver\Context($type, $id, 'post');
        same(HS_English_Edition_Links::remember_canonical($canonical, $context), $canonical, 'The canonical filter must return its value unchanged');
    }
    ob_start();
    HS_English_Edition_Links::head();
    return (string) ob_get_clean();
}
function answer(string $body, int $code = 200): array { return ['response' => ['code' => $code], 'body' => $body]; }
/** @param array<int, string> $articles Slug by post id. */
function listing(array $articles, array $extra = []): string {
    $entries = [];
    foreach ($articles as $id => $slug) { $entries[$id] = ['url' => "https://manacost.net/articles/$slug/", 'title' => 'Blood DK & Ghuun: guide']; }
    return (string) json_encode($extra + ['version' => 1, 'articles' => (object) $entries]);
}
function numbered(int $from, int $to): array {
    $articles = [];
    for ($id = $from; $id <= $to; ++$id) { $articles[$id] = "article-$id"; }
    return $articles;
}
/** One cron run against the given answer. */
function run($response): array {
    $GLOBALS['response'] = $response;
    $GLOBALS['purged'] = [];
    $GLOBALS['requests'] = [];
    $GLOBALS['events'] = [];
    $stats = HS_English_Edition_Sync::run();
    same(count($GLOBALS['requests']), 1, 'One request per run');
    same($GLOBALS['events'], [['hs_english_edition_sync_result', [$stats]]], 'The result is announced once');
    return $stats;
}
function reset_state(): void {
    $GLOBALS['options'] = [];
    $GLOBALS['statuses'] = [];
    $GLOBALS['link_host'] = 'hs-manacost.ru';
}
function stored(): array { return $GLOBALS['options']['hs_english_edition']; }

reset_state();
open_page();
require dirname(__DIR__, 2) . '/wordpress/plugins/indexpilot/src/Resolver/Context.php';
require dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-english-edition.php';

if (($argv[1] ?? '') === 'without-rocket') {
    $stats = run(answer(listing([PAIR_ID => 'blood-dk-ghuun'])));
    same([$stats['error'], $stats['purged'], $stats['queued'], $purged], ['', 1, 0, []], 'Without WP Rocket there are no copies to drop');
    exit("PASS\n");
}
if (isset($argv[1])) {
    // A constant cannot be unset, so every such request gets its own process.
    $options['hs_english_edition'] = ['articles' => [PAIR_ID => PAIR_EN]];
    check(head() !== '' && HS_English_Edition_Links::append('x') !== 'x', 'A plain page view has the pair');
    define($argv[1], true);
    same([head(), HS_English_Edition_Links::append('x')], ['', 'x'], "$argv[1] stays clean");
    exit("PASS\n");
}

// ---------- The published list ----------
$good = listing([PAIR_ID => 'blood-dk-ghuun', 9 => 'old-post']);
same(HS_English_Edition_Map::parse($good), ['articles' => [9 => 'https://manacost.net/articles/old-post/', PAIR_ID => PAIR_EN], 'skipped' => 0], 'Valid list, ordered by post id');
same(HS_English_Edition_Map::parse('{"version":1,"articles":{}}'), ['articles' => [], 'skipped' => 0], 'An empty list is valid');
same(HS_English_Edition_Map::parse(listing([5 => 'a_b-2'], ['generated' => 'x'])), ['articles' => [5 => 'https://manacost.net/articles/a_b-2/'], 'skipped' => 0], 'Slugs may hold an underscore; unknown fields do not matter');

$envelopes = [
    'empty body' => '',
    'HTML page' => '<!doctype html><html></html>',
    'cut answer' => substr($good, 0, -4),
    'scalar' => '1',
    'list' => '[1]',
    'no version' => '{"articles":{}}',
    'other version' => '{"version":2,"articles":{}}',
    'version as text' => '{"version":"1","articles":{}}',
    'no articles' => '{"version":1}',
    'articles as text' => '{"version":1,"articles":"x"}',
    'articles as an empty list' => '{"version":1,"articles":[]}',
    'articles as a list' => '{"version":1,"articles":[{"url":"https://manacost.net/articles/a/"},{"url":"https://manacost.net/articles/b/"}]}',
];
foreach ($envelopes as $case => $body) { same(HS_English_Edition_Map::parse($body), null, "Broken file: $case"); }

$address = 'https://manacost.net/articles/a/';
$entries = [
    'text id' => ['abc', ['url' => $address]],
    'zero id' => ['0', ['url' => $address]],
    'negative id' => ['-5', ['url' => $address]],
    'padded id' => ['007', ['url' => $address]],
    'fractional id' => ['5.5', ['url' => $address]],
    'endless id' => ['99999999999999999999', ['url' => $address]],
    'address instead of an entry' => ['5', $address],
    'list instead of an entry' => ['5', [$address]],
    'no address' => ['5', ['title' => 'A']],
    'address is not text' => ['5', ['url' => [$address]]],
];
foreach ([
    'http' => 'http://manacost.net/articles/a/',
    'script before the address' => 'javascript:alert(1)//https://manacost.net/articles/a/',
    'other host' => 'https://evil.example/articles/a/',
    'look-alike host' => 'https://manacost.net.evil.example/articles/a/',
    'dot is literal' => 'https://manacostxnet/articles/a/',
    'user info' => 'https://manacost.net@evil.example/articles/a/',
    'other section' => 'https://manacost.net/about/',
    'nested path' => 'https://manacost.net/articles/a/b/',
    'no slug' => 'https://manacost.net/articles//',
    'no closing slash' => 'https://manacost.net/articles/a',
    'query' => 'https://manacost.net/articles/a/?x=1',
    'percent-encoded slug' => 'https://manacost.net/articles/%d0%b3/',
    'upper case' => 'https://manacost.net/articles/A/',
    'markup' => 'https://manacost.net/articles/a"><script>/',
    'line break at the end' => "https://manacost.net/articles/a/\n",
] as $case => $url) { $entries["address: $case"] = ['5', ['url' => $url]]; }
foreach ($entries as $case => [$id, $entry]) {
    $file = static fn (array $articles): string => (string) json_encode(['version' => 1, 'articles' => (object) $articles]);
    same(HS_English_Edition_Map::parse($file([$id => $entry, '6' => ['url' => $address]])), ['articles' => [6 => $address], 'skipped' => 1], "One bad entry is skipped and counted: $case");
    same(HS_English_Edition_Map::parse($file([$id => $entry])), null, "No good entry at all is a broken file: $case");
}
foreach (['no title' => [], 'markup in the title' => ['title' => '<b>A</b>'], 'title is not text' => ['title' => 5]] as $case => $title) {
    same(HS_English_Edition_Map::parse((string) json_encode(['version' => 1, 'articles' => ['5' => ['url' => $address] + $title]]))['skipped'] ?? null, 0, "The title is never printed, so it cannot spoil an entry: $case");
}

// ---------- Cron ----------
$schedules = HS_English_Edition_Sync::schedules(['hourly' => ['interval' => 3600, 'display' => '']]);
same($schedules['hs_english_edition_quarter']['interval'], 900, 'Every 15 minutes');
check(isset($schedules['hourly']), 'Other schedules stay');
same($hooks['init'][0], ['HS_English_Edition_Sync', 'schedule'], 'Booked on init');
same($hooks['hs_english_edition_sync'][0], ['HS_English_Edition_Sync', 'cron'], 'Only the cron hook reads the list');
HS_English_Edition_Sync::schedule();
$first = $scheduled;
same($first['hs_english_edition_sync'][1], 'hs_english_edition_quarter', 'Recurring event');
HS_English_Edition_Sync::schedule();
same($scheduled, $first, 'Booked once');

// ---------- Reading ----------
$stats = run(answer($good));
same($stats, ['articles' => 2, 'skipped' => 0, 'changed' => 2, 'purged' => 2, 'queued' => 0, 'error' => ''], 'First reading');
check(stored()['updated'] > 0 && stored()['updated'] === stored()['checked'], 'The time of the change is stored');
[$url, $args] = $requests[0];
same($url, 'https://manacost.net/originals.json', 'Address of the list');
check($args['timeout'] <= 5 && $args['redirection'] === 0 && $args['limit_response_size'] === 524288, 'Short, bounded, no redirects');
check(!str_contains($args['user-agent'], 'http'), 'The site address is not sent');
same($autoload['hs_english_edition'], false, 'The option is not autoloaded');
same($purged, [['https://hs-manacost.ru/post-9/', 'https://hs-manacost.com/post-9/', PAIR_RU, 'https://hs-manacost.com/dk-krovi-s-guunom-gajd/']], 'Copies of changed articles on both hosts');
same(HS_English_Edition_Sync::url(PAIR_ID), PAIR_EN, 'Address by post id');
same(HS_English_Edition_Sync::url(1), '', 'No translation');

$options['hs_english_edition']['updated'] = 5;
$stats = run(answer($good));
same([$stats['changed'], $stats['purged'], $purged], [0, 0, []], 'The same list purges nothing');
same(stored()['updated'], 5, 'The same list is not an update');
$before = stored();

$failures = [
    'http_error' => new WP_Error(),
    'http_301' => answer('', 301),
    'http_404' => answer('<html>', 404),
    'http_503' => answer($good, 503),
    'malformed' => answer('<html></html>'),
    'too_large' => answer($good . str_repeat(' ', 524288 - strlen($good))),
];
foreach ($failures as $code => $failure) {
    $stats = run($failure);
    same([$stats['error'], $stats['changed'], $purged], [$code, 0, []], "Failure $code");
    same([stored()['error'], stored()['articles']], [$code, $before['articles']], "The last good list stays after $code");
}
same(run(answer($good . str_repeat(' ', 524287 - strlen($good))))['error'], '', 'One byte below the limit is still a whole file');
$stats = run(answer(listing([PAIR_ID => 'blood-dk-new', 9 => 'old-post'])));
same([$stats['error'], $stats['changed'], $purged], ['', 1, [[PAIR_RU, 'https://hs-manacost.com/dk-krovi-s-guunom-gajd/']]], 'A new address purges only its article');
$stats = run(answer(listing([9 => 'old-post'])));
same([$stats['changed'], HS_English_Edition_Sync::url(PAIR_ID)], [1, ''], 'A withdrawn translation disappears');
same($purged, [[PAIR_RU, 'https://hs-manacost.com/dk-krovi-s-guunom-gajd/']], 'and its article is purged');
same(run(answer('{"version":1,"articles":{}}'))['articles'], 0, 'A short list may become empty at once');

// ---------- A bad entry beside good ones ----------
reset_state();
run(answer(listing(numbered(1, 6))));
$mixed = json_decode(listing(numbered(1, 7)), true);
$mixed['articles'][3]['url'] = 'https://evil.example/';
$stats = run(answer((string) json_encode($mixed)));
same($stats, ['articles' => 6, 'skipped' => 1, 'changed' => 2, 'purged' => 2, 'queued' => 0, 'error' => ''], 'The new article arrives, the bad one leaves, the rest stay');
same([stored()['skipped'], HS_English_Edition_Sync::url(3), HS_English_Edition_Sync::url(7)], [1, '', 'https://manacost.net/articles/article-7/'], 'The count is stored');
foreach ([1, 2, 4, 5] as $id) { $mixed['articles'][$id]['url'] = 'https://evil.example/'; }
$stats = run(answer((string) json_encode($mixed)));
same([$stats['error'], $stats['articles'], $stats['skipped']], ['shrunk', 6, 5], 'Many bad entries at once are a doubtful list');
run(answer(listing(numbered(1, 7))));
same([stored()['skipped'], stored()['error']], [0, ''], 'A good list clears the count');

// ---------- A list that suddenly shrinks ----------
reset_state();
run(answer(listing(numbered(1, 5))));
same(run(answer(listing(numbered(1, 3))))['error'], '', 'Losing less than half is normal');
reset_state();
run(answer(listing(numbered(1, 4))));
same(run(answer(listing(numbered(1, 1))))['error'], '', 'Four articles are too few to judge');
reset_state();
run(answer(listing(numbered(1, 5))));
same(run(answer(listing(numbered(1, 2))))['error'], 'shrunk', 'Five are enough');
reset_state();
run(answer(listing(numbered(1, 6))));
same(run(answer(listing(numbered(4, 6))))['error'], '', 'Exactly half is still normal');
reset_state();
run(answer(listing(numbered(1, 6))));
$full = stored()['articles'];
$short = answer(listing(numbered(5, 6)));
foreach ([1, 2, 3] as $time) {
    $stats = run($short);
    same([$stats['error'], $stats['articles'], $purged], ['shrunk', 6, []], "Doubtful answer $time is not trusted");
    same(stored()['articles'], $full, 'The full list stays');
}
run(new WP_Error());
$stats = run($short);
same([$stats['error'], $stats['articles'], $stats['changed']], ['', 2, 4], 'The fourth identical answer is trusted, a failed request between them does not matter');
reset_state();
run(answer(listing(numbered(1, 6))));
foreach ([1, 2, 3] as $time) { run($short); }
run(answer(listing(numbered(1, 7))));
same(run($short)['error'], 'shrunk', 'A normal answer starts the count again');
foreach ([1, 2] as $time) { run($short); }
same(run(answer(listing(numbered(8, 14))))['error'], 'shrunk', 'The same number of other articles is a loss too');
same(run(answer(listing([6 => 'article-6'])))['error'], 'shrunk', 'A different short answer starts the count again');
same(run(answer('{"version":1,"articles":{}}'))['error'], 'shrunk', 'An empty answer is doubtful too');
same(count(stored()['articles']), 7, 'The full list is still there');

// ---------- Purge in portions ----------
reset_state();
$statuses = [3 => 'draft', 4 => false];
$stats = run(answer(listing(numbered(1, 45))));
same([$stats['changed'], $stats['purged'], $stats['queued'], count($purged[0])], [45, 18, 25, 36], 'Twenty articles per run, drafts and missing posts have no copies');
check(!in_array('https://hs-manacost.ru/post-3/', $purged[0], true), 'A draft address is not touched');
$stats = run(new WP_Error());
same([$stats['purged'], $stats['queued']], [20, 5], 'The rest goes on even when the list is unreachable');
$stats = run(answer(listing(numbered(1, 45))));
same([$stats['purged'], $stats['queued']], [5, 0], 'and is finished on the next run');
reset_state();
run(answer(listing(numbered(1, 45))));
same(stored()['purge'], range(21, 45), 'The queue keeps the order');
$stats = run(answer(listing(numbered(1, 46))));
same([$stats['changed'], $stats['purged'], $stats['queued'], stored()['purge']], [1, 20, 6, range(41, 46)], 'New changes join the queue, the old ones stay in it');
same($purged[0][0], 'https://hs-manacost.ru/post-21/', 'and go first');
$stats = run(answer(listing([41 => 'moved'] + numbered(1, 46))));
same([$stats['purged'], $stats['queued']], [6, 0], 'An article waits in the queue once');
$link_host = '127.0.0.1:8888';
reset_state();
$link_host = '127.0.0.1:8888';
run(answer(listing([5 => 'a'])));
same($purged, [['https://127.0.0.1:8888/post-5/']], 'Another installation cleans only its own address');

// ---------- Damaged option ----------
foreach (['text', ['articles' => 'x'], ['articles' => [PAIR_ID => 'https://evil.example/']], ['articles' => [PAIR_ID => ['x']]]] as $damaged) {
    $options['hs_english_edition'] = $damaged;
    same(HS_English_Edition_Sync::url(PAIR_ID), '', 'A damaged option prints nothing');
}
reset_state();
$options['hs_english_edition'] = ['articles' => [PAIR_ID => PAIR_EN, 'x' => 5], 'purge' => 'x', 'doubt' => 1];
same(run(answer($good))['error'], '', 'A damaged option heals on the next reading');

// ---------- A lasting problem reaches the PHP log ----------
$log = tempnam(sys_get_temp_dir(), 'english-edition-');
ini_set('error_log', $log);
register_shutdown_function(static fn () => @unlink($log));
$lines = static fn (): array => array_map(static fn (string $line): string => (string) preg_replace('/^\[[^]]*\] /', '', $line), file($log, FILE_IGNORE_NEW_LINES) ?: []);
$age = static function (int $seconds): void {
    foreach (['failing', 'reported'] as $key) { if ($GLOBALS['options']['hs_english_edition'][$key] > 0) { $GLOBALS['options']['hs_english_edition'][$key] -= $seconds; } }
};
reset_state();
run(answer($good));
same([stored()['failing'], stored()['reported']], [0, 0], 'A healthy list reports nothing');
run(answer('', 503));
$since = stored()['failing'];
check($since > 0, 'The start of the trouble is stored');
$age(3500);
run(answer('', 503));
same([stored()['failing'], $lines()], [$since - 3500, []], 'A short failure stays quiet');
$age(200);
run(answer('', 503));
same($lines(), ['hs-english-edition: error=http_503 skipped=0 kept=2 since ' . gmdate('Y-m-d H:i', $since - 3700) . ' UTC'], 'An hour of failures is one line');
$age(6 * 3600 - 100);
run(answer('', 503));
same(count($lines()), 1, 'No second line within six hours');
$age(200);
run(answer('', 503));
same(count($lines()), 2, 'then it is repeated');
run(answer($good));
same(stored()['failing'], 0, 'A good answer ends the trouble');
$bad = json_decode($good, true);
$bad['articles'][9]['url'] = 'https://evil.example/';
run(answer((string) json_encode($bad)));
$age(7 * 3600);
run(answer((string) json_encode($bad)));
same([count($lines()), str_starts_with($lines()[2] ?? '', 'hs-english-edition: error=none skipped=1 kept=1 since ')], [3, true], 'A skipped entry is reported as well');
ini_restore('error_log');

// ---------- hreflang ----------
reset_state();
run(answer($good));
$requests = [];
same($hooks['wp_head'][1], 2, 'After the canonical of IndexPilot (1)');
same(\IndexPilot\Resolver\Context::POST, 'post', 'The kind of page the canonical filter looks for');
same([$hooks['indexpilot_canonical'][1], $hooks['indexpilot_canonical'][2]], [PHP_INT_MAX, 2], 'Reads the final canonical');
$tags = '<link rel="alternate" hreflang="ru" href="' . PAIR_RU . '">' . "\n"
    . '<link rel="alternate" hreflang="en" href="' . PAIR_EN . '">' . "\n"
    . '<link rel="alternate" hreflang="x-default" href="' . PAIR_EN . '">' . "\n";
open_page();
same(head(null), $tags, 'Without an SEO plugin the core canonical is used');
same(head(), $tags, 'Three tags on the article');
same(head('https://hs-manacost.ru/other/'), '', 'An article with another canonical has no pair');
same(head(''), '', 'No canonical, no pair');
same(head('https://hs-manacost.com/dk-krovi-s-guunom-gajd/'), '', 'Only the .ru address');
same(head(), $tags, 'The article again');
head('https://hs-manacost.ru/tag/x/', 'term', PAIR_ID);
same(head(null), $tags, 'The canonical of a term with the same id is ignored');
head('https://hs-manacost.ru/other/', 'post', 5);
same(head(null), $tags, 'The canonical of another post is ignored');
$options['hs_english_edition']['articles'][5] = PAIR_EN;
open_page([], new WP_Post(5));
$link_host = 'staging.example';
same(head('https://staging.example/post-5/', 'post', 5), '', 'Another installation prints no pair');
$link_host = 'hs-manacost.ru';

$silent = [
    'admin' => ['admin' => true],
    'feed' => ['feed' => true],
    'embed' => ['embed' => true],
    'preview' => ['preview' => true],
    'AJAX' => ['ajax' => true],
    'article by link only' => ['link_only' => true],
    'page' => ['type' => 'page'],
    'list' => ['type' => ''],
    'second part' => ['page' => 2],
    'comment page' => ['cpage' => 2],
    'VIP category' => ['terms' => ['category:vip']],
];
$posts = [
    'draft' => new WP_Post(PAIR_ID, 'draft'),
    'private' => new WP_Post(PAIR_ID, 'private'),
    'password' => new WP_Post(PAIR_ID, 'publish', 'secret'),
    'VIP fragment' => new WP_Post(PAIR_ID, 'publish', '', 'x [vip_locker]y[/vip_locker]'),
    'VIP panel' => new WP_Post(PAIR_ID, 'publish', '', '[panelVIP]y[/panelVIP]'),
    'locker' => new WP_Post(PAIR_ID, 'publish', '', '[svl id=1]y[/svl]'),
    'locker block' => new WP_Post(PAIR_ID, 'publish', '', '<!-- wp:svl/locker -->'),
    'not translated' => new WP_Post(77),
];
foreach ($silent + $posts as $case => $what) {
    $what instanceof WP_Post ? open_page([], $what) : open_page($what);
    same(head(get_permalink(get_queried_object()), 'post', get_queried_object_id()), '', "No hreflang: $case");
    same(HS_English_Edition_Links::append('<p>Text</p>'), '<p>Text</p>', "No link: $case");
}
open_page(['post' => null]);
same(head(null), '', 'No queried object');
foreach (['hs-manacost.com', 'direct.hs-manacost.ru'] as $name) {
    open_page();
    $host = $name;
    same(head(), '', "No hreflang on $name");
    check(HS_English_Edition_Links::append('<p>Text</p>') !== '<p>Text</p>', "Readers of $name still get the link");
}

foreach (['noindex' => ['noindex' => true, 'follow' => true], 'none' => ['none' => true]] as $case => $robots) {
    open_page(['robots' => $robots]);
    same(head(), '', "No hreflang on a page closed from search: $case");
    check(HS_English_Edition_Links::append('x') !== 'x', 'Its readers still get the link');
}
open_page(['robots' => ['noindex' => false, 'index' => true]]);
same(head(), $tags, 'A directive that is switched off closes nothing');
open_page();
$_SERVER['HTTP_ACCEPT'] = 'application/json, text/plain, */*';
check(wp_is_json_request(), 'WordPress takes this visitor for a JSON client');
same([head(), str_contains(HS_English_Edition_Links::append('x'), 'Read in English')], [$tags, true], 'The Accept header does not change the page: the first visitor fills the cache for everybody');
unset($_SERVER['HTTP_ACCEPT']);

// ---------- The visible link ----------
$link = '<p class="hs-english-edition"><a href="' . PAIR_EN . '" hreflang="en" lang="en">Read in English</a></p>';
check($hooks['the_content'][1] > 40, 'After the end banner (30) and the Google block (40)');
open_page();
same(HS_English_Edition_Links::append('<p>Text</p>'), '<p>Text</p>' . $link, 'One plain link after the article');
same(HS_English_Edition_Links::append('<p>Text</p>' . $link), '<p>Text</p>' . $link, 'Never twice');
same(HS_English_Edition_Links::append(null), null, 'Foreign values pass through');
foreach (['outside the loop' => ['loop' => false], 'secondary query' => ['main' => false], 'related article' => ['loop_id' => 5]] as $case => $flags) {
    open_page($flags);
    same(HS_English_Edition_Links::append('x'), 'x', "No link: $case");
}
open_page();
$filters = ['the_content', 'get_the_excerpt'];
same(HS_English_Edition_Links::append('x'), 'x', 'Excerpts stay clean');
same($requests, [], 'A page view never calls manacost.net');

echo "PASS\n";
