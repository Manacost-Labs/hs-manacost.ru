<?php
// Battlegrounds videos: feed parsing, merge rules, import job, covers, markup, routing and SEO behind a fake YouTube.
declare(strict_types=1);

define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

$tmp = sys_get_temp_dir() . '/bg-video-test-' . getmypid();
@mkdir($tmp);
register_shutdown_function(static function () use ($tmp) {
    foreach (array_merge(glob($tmp . '/*/*') ?: [], glob($tmp . '/*') ?: []) as $file) { is_dir($file) ? @rmdir($file) : @unlink($file); }
    @rmdir($tmp);
});

$options = [];
$transients = [];
$purged = [];
$actions = [];
$requests = [];
$responses = [];
$saved = [];

class WP_Error {
    public function __construct(public $code, public $message = '', public $data = []) {}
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
    public function set_404() { $this->is_404 = true; }
    public function is_404() { return $this->is_404; }
}
/** Image editor double: records the operations and writes a marker file on save. */
final class Fake_Editor {
    public array $ops = [];
    public function __construct(public int $w, public int $h) {}
    public function supports_mime_type($mime) { return $GLOBALS['webp'] ?? true; }
    public function crop($x, $y, $w, $h) { $this->ops[] = ['crop', $x, $y, $w, $h]; $this->w = $w; $this->h = $h; return true; }
    public function set_quality($q) { $this->ops[] = ['quality', $q]; return true; }
    public function resize($w, $h, $crop = false) { $this->ops[] = ['resize', $w, $h]; $this->w = $w; $this->h = $h; return true; }
    public function save($file, $mime) {
        if (($GLOBALS['fail_save'] ?? false)) { return new WP_Error('save'); }
        file_put_contents($file, $mime . ' ' . $this->w . 'x' . $this->h);
        $GLOBALS['saved'][] = basename($file);
        return ['path' => $file];
    }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; $GLOBALS['autoload'][$key] = $autoload; return true; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function wp_using_ext_object_cache() { return false; }
function add_filter(...$args) { return true; }
function add_action($hook, $callback, ...$rest) { $GLOBALS['hooks'][$hook][] = $callback; return true; }
function do_action($hook, ...$args) { $GLOBALS['actions'][] = [$hook, $args]; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($url) { return preg_match('#^(https://|/)#', (string) $url) ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8') : ''; }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function home_url($path = '') { return 'https://' . ($GLOBALS['home_host'] ?? 'hs-manacost.ru') . $path; }
function plugin_dir_url($file) { return 'https://fixture.invalid/wp-content/mu-plugins/' . basename(dirname($file)) . '/'; }
function wp_enqueue_style($handle, $src) { $GLOBALS['styles'][$handle] = $src; }
function get_header() { $GLOBALS['header_styles'] = $GLOBALS['styles'] ?? []; }
function get_footer() {}
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_unslash($value) { return $value; }
function wp_json_encode($data, $flags = 0) { return json_encode($data, $flags); }
function wp_delete_file($file) { @unlink($file); }
function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
function get_temp_dir() { return $GLOBALS['tmp'] . '/'; }
function wp_upload_dir($time = null, $create = true) { return ['basedir' => $GLOBALS['tmp'] . '/uploads', 'baseurl' => 'https://hs-manacost.ru/wp-content/uploads', 'error' => false]; }
function wp_get_image_editor($path, $args = []) {
    $size = getimagesize($path);
    $GLOBALS['editor'] = new Fake_Editor($size[0], $size[1]);
    return $GLOBALS['editor'];
}
function wp_safe_remote_get($url, $args = []) {
    $GLOBALS['requests'][] = [$url, $args];
    foreach ($GLOBALS['responses'] as $pattern => $response) {
        if (str_contains($url, $pattern)) { return is_callable($response) ? $response($url) : $response; }
    }
    return ['response' => ['code' => 404], 'body' => ''];
}
function wp_remote_retrieve_response_code($response) { return $response['response']['code'] ?? ''; }
function wp_remote_retrieve_body($response) { return $response['body'] ?? ''; }
function rocket_clean_files($urls) { $GLOBALS['purged'][] = $urls; }
final class Redirected extends RuntimeException {}
function wp_safe_redirect($location, $status = 302) { throw new Redirected($status . ' ' . $location); }
function status_header($code) { $GLOBALS['status'] = $code; }
function check($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }

$base = dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-bg-video/';
require $base . '../hs-archetypes/render-parts.php';
require $base . '../hs-manacost-category-archive/archive.php';
foreach (['feed', 'thumbs', 'sync', 'render', 'page', 'seo'] as $part) {
    require $base . $part . '.php';
}

function jpeg(int $w, int $h): string {
    $image = imagecreatetruecolor($w, $h);
    imagefilledrectangle($image, 0, 0, $w, $h, imagecolorallocate($image, 30, 90, 120));
    ob_start();
    imagejpeg($image, null, 70);
    return (string) ob_get_clean();
}
function ok(string $body): array { return ['response' => ['code' => 200], 'body' => $body]; }
function reset_state(): void {
    $GLOBALS['options'] = [];
    $GLOBALS['transients'] = [];
    $GLOBALS['purged'] = [];
    $GLOBALS['requests'] = [];
    $GLOBALS['saved'] = [];
    $GLOBALS['responses'] = [];
    array_map('unlink', glob($GLOBALS['tmp'] . '/uploads/hs-bg-video/*') ?: []);
}

$xml = (string) file_get_contents(__DIR__ . '/bg-video/feed.xml');

// ---------- Feed parsing ----------
$parsed = HS_BG_Video_Feed::parse($xml);
check(is_array($parsed) && count($parsed) === 15, 'Fifteen long videos in the feed');
check($parsed[0]['id'] === 'YnfRZP5tvXY' && $parsed[1]['id'] === 'IGqx_TR5cjM', 'Newest first');
check($parsed[0]['published'] === strtotime('2026-12-05T16:38:56+00:00'), 'Publication time');
check($parsed[1]['views'] === 1359, 'Views from media:statistics');
check(str_contains($parsed[0]['description'], 'Таймкоды:'), 'Full description');
$bg = array_values(array_filter($parsed, [HS_BG_Video_Feed::class, 'is_battlegrounds']));
check(array_column($bg, 'id') === ['YnfRZP5tvXY', 'IGqx_TR5cjM'], 'Only the two Battlegrounds videos qualify');
check(HS_BG_Video_Feed::is_battlegrounds(['title' => 'Лучшие расы на полях сражений', 'description' => '']), 'Lower-case mode name');
check(HS_BG_Video_Feed::is_battlegrounds(['title' => 'Top comps', 'description' => '#HearthstoneBattlegrounds']), 'English hashtag');
check(!HS_BG_Video_Feed::is_battlegrounds(['title' => 'Жрец на подготовке', 'description' => 'Арена и стандарт']), 'Constructed guide does not qualify');
check(HS_BG_Video_Feed::parse('') === null, 'Empty body is not a feed');
check(HS_BG_Video_Feed::parse('<html><body>consent</body></html>') === null, 'HTML page is not a feed');
check(HS_BG_Video_Feed::parse('<?xml version="1.0"?><!DOCTYPE feed [<!ENTITY x SYSTEM "file:///etc/passwd">]><feed xmlns="http://www.w3.org/2005/Atom"><title>&x;</title></feed>') === null, 'Documents with a DTD are refused');
check(HS_BG_Video_Feed::parse('<feed xmlns="http://www.w3.org/2005/Atom"></feed>') === [], 'Feed without entries');
check(HS_BG_Video_Feed::parse(str_replace('<yt:videoId>YnfRZP5tvXY', '<yt:videoId>bad id &lt;b&gt;', $xml))[0]['id'] === 'IGqx_TR5cjM', 'Entries with an invalid id are skipped');

// ---------- Records ----------
$matsuri = HS_BG_Video_Feed::record($parsed[0]);
check($matsuri['title'] === 'Новый зверинец на +1700/+1700 за ход! Партия Matsuri', 'Title without the redundant mode suffix');
foreach (['Лучшие расы — Поля сражений' => 'Лучшие расы', 'Гайд | Hearthstone поля сражений' => 'Гайд', 'Поля сражений: лучшие расы' => 'Поля сражений: лучшие расы', 'JeefHS на русском | Поля сражений Hearthstone' => 'JeefHS на русском | Поля сражений Hearthstone', 'Анти-поля сражений' => 'Анти-поля сражений', 'Гайд - Поля сражений' => 'Гайд', '— Поля сражений' => 'Поля сражений', '| Поля сражений' => 'Поля сражений'] as $raw => $clean) {
    check(HS_BG_Video_Feed::clean_title($raw) === $clean, 'Mode suffix only at the end: ' . $raw);
}
check(HS_BG_Video_Feed::clean_title('Самое мерзкое комбо 15 сезона Полей сражений #hearthstone  #hearthstonebattlegrounds #полясражений') === 'Самое мерзкое комбо 15 сезона Полей сражений', 'Hashtags removed from titles');
foreach (['Это лучший тир' => 'Это лучший тир', 'Гайд от Мастер' => 'Гайд от Мастер', 'ГАЙД #полясражений' => 'ГАЙД', ' — Рейтинг | ' => 'Рейтинг', 'Колода Д' => 'Колода Д', 'Тир — ' => 'Тир'] as $raw => $clean) {
    $got = HS_BG_Video_Feed::clean_title($raw);
    check($got === $clean && mb_check_encoding($got, 'UTF-8'), 'Cyrillic title ends intact: ' . $raw . ' → ' . bin2hex($got));
}
check(str_starts_with($matsuri['summary'], 'Русский дубляж и локализация карт разбора от Shadybunny') && !str_contains($matsuri['summary'], 'http'), 'Summary is the first paragraph');
check(count($matsuri['chapters']) === 15 && $matsuri['chapters'][0] === ['at' => 0, 'label' => 'Взрыв стола на +1.7K/+1.7K за один ход'], 'Chapters from timecodes');
check($matsuri['chapters'][14]['at'] === 17 * 60 + 52, 'Last chapter time');
check($matsuri['original'] === ['author' => 'Shadybunny', 'url' => 'https://www.youtube.com/watch?v=6z_nQvFPYHI'], 'Original author and video of the dub');
$jeef = HS_BG_Video_Feed::record($parsed[1]);
check($jeef['original']['author'] === 'JeefHS' && count($jeef['chapters']) === 8, 'Second video credits and chapters');
check(HS_BG_Video_Feed::chapters("01:00 — Не с нуля\n02:00 — Дальше") === [], 'Chapters must start at zero');
check(HS_BG_Video_Feed::chapters("0:00 — Один") === [], 'One timecode is not a chapter list');
check(count(HS_BG_Video_Feed::chapters("0:00 - Старт\n1:02:03 – Час")) === 2 && HS_BG_Video_Feed::chapters("0:00 - Старт\n1:02:03 – Час")[1]['at'] === 3723, 'Hour timecodes and dash variants');
check(HS_BG_Video_Feed::summary("Ссылка https://t.me/x\n\nВторой") === '', 'A link paragraph is no summary');
check(mb_strlen(HS_BG_Video_Feed::summary(str_repeat('слово ', 400))) <= 1201, 'Long summary is cut');
$cut = HS_BG_Video_Feed::summary(str_repeat('Мастер ', 300));
check(mb_check_encoding($cut, 'UTF-8') && str_ends_with($cut, 'Мастер…'), 'Cut summary ends on a whole Cyrillic word');
$cut = HS_BG_Video_Feed::summary(str_repeat('Тир — ', 400));
check(mb_check_encoding($cut, 'UTF-8') && str_ends_with($cut, 'Тир…'), 'Cut summary drops a trailing dash');
check(HS_BG_Video_Feed::original("Оригинал видео — https://evil.example/watch?v=6z_nQvFPYHI")['url'] === '', 'Original link only to YouTube');

// ---------- Merge ----------
$first = HS_BG_Video_Feed::merge([], $parsed);
check($first['added'] === 2 && $first['changed'] && array_column($first['videos'], 'id') === ['YnfRZP5tvXY', 'IGqx_TR5cjM'], 'First reading adds both');
check($first['videos'][0]['thumb'] === [] && $first['videos'][0]['missing'] === 0, 'New records start without a cover');
$again = HS_BG_Video_Feed::merge($first['videos'], $parsed);
check($again['added'] === 0 && !$again['changed'] && $again['videos'] === $first['videos'], 'Same reading changes nothing');
$viewed = $parsed;
$viewed[1]['views'] = 5000;
$views = HS_BG_Video_Feed::merge($first['videos'], $viewed);
check(!$views['changed'] && $views['videos'][1]['views'] === 5000, 'Views refresh without a cache purge');
$retitled = $parsed;
$retitled[0]['title'] = 'Новый зверинец Matsuri | Поля сражений';
check(HS_BG_Video_Feed::merge($first['videos'], $retitled)['changed'], 'A new title is a change');
$moved = $parsed;
$moved[1]['title'] = 'Арена';
$moved[1]['description'] = 'Арена';
$away = HS_BG_Video_Feed::merge($first['videos'], $moved);
check($away['removed'] === 1 && array_column($away['videos'], 'id') === ['YnfRZP5tvXY'], 'Video retitled away from Battlegrounds leaves');
$old = ['id' => 'OLDOLDOLD01', 'title' => 'Старое', 'published' => strtotime('2015-01-01'), 'views' => 1, 'summary' => '', 'chapters' => [], 'original' => ['author' => '', 'url' => ''], 'thumb' => [], 'missing' => 0];
$kept = HS_BG_Video_Feed::merge(array_merge($first['videos'], [$old]), $parsed);
check(in_array('OLDOLDOLD01', array_column($kept['videos'], 'id'), true) && $kept['videos'][2]['missing'] === 0, 'Videos older than the feed window stay');
$gone = $first['videos'];
$deleted = array_slice($parsed, 1);
$deleted[] = $parsed[14];
$state = $gone;
for ($reading = 1; $reading <= 3; $reading++) {
    $result = HS_BG_Video_Feed::merge($state, $deleted);
    $state = $result['videos'];
    if ($reading < 3) {
        check(in_array('YnfRZP5tvXY', array_column($state, 'id'), true) && !$result['changed'], 'A missing video survives a stale reading ' . $reading);
    }
}
check(!in_array('YnfRZP5tvXY', array_column($state, 'id'), true) && $result['removed'] === 1 && $result['changed'], 'Video gone from YouTube for three readings is dropped');
$short = HS_BG_Video_Feed::merge($first['videos'], [$parsed[1]]);
check($short['videos'][0]['id'] === 'YnfRZP5tvXY' && $short['videos'][0]['missing'] === 1, 'A video newer than a short reading is missing from it');
$archive = [];
for ($i = 0; $i < 20; $i++) {
    $archive[] = ['id' => sprintf('ARCH%07d', $i), 'title' => 'Архив ' . $i, 'published' => strtotime('2026-01-01') - $i * DAY_IN_SECONDS, 'views' => 1, 'summary' => '', 'chapters' => [], 'original' => ['author' => '', 'url' => ''], 'thumb' => [], 'missing' => 2];
}
$state = array_merge($first['videos'], $archive);
for ($reading = 1; $reading <= 3; $reading++) {
    $result = HS_BG_Video_Feed::merge($state, [$parsed[0], $parsed[1]]);
    $state = $result['videos'];
}
check(count($state) === 22 && $result['removed'] === 0, 'Short provider readings never delete the archive');
check(array_sum(array_column($state, 'missing')) === 0, 'Videos older than the reading forget stale misses');

// ---------- Import job ----------
reset_state();
$maxres = jpeg(1280, 720);
$hq = jpeg(480, 360);
$GLOBALS['responses'] = [
    'feeds/videos.xml' => ok($xml),
    '/maxresdefault.jpg' => ok($maxres),
];
$stats = HS_BG_Video_Sync::run();
check($stats === ['added' => 2, 'removed' => 0, 'thumbs' => 2, 'error' => '', 'skipped' => ''], 'Import adds two videos and covers: ' . json_encode($stats));
check($GLOBALS['requests'][0][0] === HS_BG_Video_Feed::FEED_URL && $GLOBALS['requests'][0][1]['timeout'] === 8 && $GLOBALS['requests'][0][1]['limit_response_size'] === 1048576, 'Bounded feed request');
check(str_contains(HS_BG_Video_Feed::FEED_URL, 'playlist_id=UULF'), 'Feed of long videos only, no Shorts');
check($GLOBALS['autoload'][HS_BG_Video_Sync::OPTION] === false, 'Feed option is not autoloaded');
$feed = HS_BG_Video_Sync::feed();
check(count($feed['videos']) === 2 && $feed['updated'] > 0 && $feed['error'] === '', 'Feed stored');
$cover = $feed['videos'][0]['thumb'];
check($cover['widths'] === [1280, 640, 320] && $cover['ext'] === 'webp' && $cover['source'] === 'maxresdefault' && preg_match('/^YnfRZP5tvXY-[0-9a-f]{10}$/', $cover['name']), 'Cover copied in three widths');
check(in_array(['crop', 0, 0, 1280, 720], $GLOBALS['editor']->ops, true), 'A 16:9 cover is not cropped');
check(is_file($GLOBALS['tmp'] . '/uploads/hs-bg-video/' . $cover['name'] . '-640.webp'), 'Cover file written to uploads');
check($GLOBALS['purged'] === [['https://hs-manacost.ru/battleground/video/', 'https://hs-manacost.com/battleground/video/']], 'Page purged on both hosts');
$GLOBALS['purged'] = [];
$GLOBALS['home_host'] = 'hs-manacost.com';
HS_BG_Video_Page::purge();
check($GLOBALS['purged'] === [['https://hs-manacost.com/battleground/video/', 'https://hs-manacost.ru/battleground/video/']], 'Cron started from the mirror purges the primary host too');
$GLOBALS['home_host'] = 'test.hs-manacost.ru';
$GLOBALS['purged'] = [];
HS_BG_Video_Page::purge();
check($GLOBALS['purged'] === [['https://test.hs-manacost.ru/battleground/video/']], 'Staging purges only itself');
unset($GLOBALS['home_host']);
$GLOBALS['hooks'] = [];
HS_BG_Video_Page::register();
foreach (['add_option_', 'update_option_', 'delete_option_'] as $prefix) {
    $hook = $prefix . HS_BG_Video_Page::DISABLE_OPTION;
    check(isset($GLOBALS['hooks'][$hook]), 'Kill switch change is hooked: ' . $prefix);
    $GLOBALS['purged'] = [];
    ($GLOBALS['hooks'][$hook][0])('x', 'y', 'z');
    check(count($GLOBALS['purged']) === 1, 'Kill switch change purges the cached page: ' . $prefix);
}
$GLOBALS['purged'] = [];
check(end($GLOBALS['actions'])[0] === 'hs_bg_video_sync_result', 'Outcome is reported');
check(!isset($GLOBALS['transients']['hs_bg_video_sync_lock']), 'Lock released');
check(str_starts_with(HS_BG_Video_Thumbs::url($feed['videos'][0], 320), 'https://hs-manacost.ru/wp-content/uploads/hs-bg-video/YnfRZP5tvXY-') && str_ends_with(HS_BG_Video_Thumbs::url($feed['videos'][0], 320), '-320.webp'), 'Smallest fitting width');
check(str_ends_with(HS_BG_Video_Thumbs::url($feed['videos'][0], 900), '-1280.webp'), 'Larger width when needed');
check(substr_count(HS_BG_Video_Thumbs::srcset($feed['videos'][0]), 'w,') === 2, 'srcset lists every width');

$GLOBALS['purged'] = [];
$GLOBALS['requests'] = [];
$stats = HS_BG_Video_Sync::run();
check($stats['added'] === 0 && $stats['thumbs'] === 0 && $GLOBALS['purged'] === [] && count($GLOBALS['requests']) === 1, 'Unchanged feed: one request, no purge');

foreach ([['code' => 429], ['code' => 500], ['code' => 200, 'body' => '<html>Before you continue to YouTube</html>'], ['code' => 200, 'body' => '<feed xmlns="http://www.w3.org/2005/Atom"></feed>']] as $case) {
    $GLOBALS['responses'] = ['feeds/videos.xml' => ['response' => ['code' => $case['code']], 'body' => $case['body'] ?? '']];
    $GLOBALS['purged'] = [];
    $stats = HS_BG_Video_Sync::run();
    check(count(HS_BG_Video_Sync::feed()['videos']) === 2 && $GLOBALS['purged'] === [] && $stats['error'] !== '', 'Failed reading keeps the list: ' . json_encode($case['code']));
}
check(HS_BG_Video_Sync::feed()['error'] === 'empty', 'Error code stored for monitoring');
$GLOBALS['responses'] = ['feeds/videos.xml' => new WP_Error('http_request_failed', 'timeout')];
check(HS_BG_Video_Sync::run()['error'] === 'http_error', 'Timeout keeps the list');

$GLOBALS['transients']['hs_bg_video_sync_lock'] = 1;
check(HS_BG_Video_Sync::run()['skipped'] === 'locked', 'Concurrent run skipped');
unset($GLOBALS['transients']['hs_bg_video_sync_lock']);
$GLOBALS['options'][HS_BG_Video_Page::DISABLE_OPTION] = 1;
$GLOBALS['requests'] = [];
check(HS_BG_Video_Sync::run()['skipped'] === 'disabled' && $GLOBALS['requests'] === [], 'Disabled page makes no request');
unset($GLOBALS['options'][HS_BG_Video_Page::DISABLE_OPTION]);

// Letterboxed fallback cover, failures and the second look a day after publication.
reset_state();
$GLOBALS['responses'] = ['feeds/videos.xml' => ok($xml), '/hqdefault.jpg' => ok($hq)];
HS_BG_Video_Sync::run();
$feed = HS_BG_Video_Sync::feed();
check($feed['videos'][0]['thumb']['source'] === 'hqdefault' && $feed['videos'][0]['thumb']['widths'] === [320], 'Fallback cover keeps only widths it can fill');
check(in_array(['crop', 0, 45, 480, 270], $GLOBALS['editor']->ops, true), 'Letterbox bars cropped away');
$GLOBALS['webp'] = false;
reset_state();
$GLOBALS['responses'] = ['feeds/videos.xml' => ok($xml), '/maxresdefault.jpg' => ok($maxres)];
HS_BG_Video_Sync::run();
check(HS_BG_Video_Sync::feed()['videos'][0]['thumb']['ext'] === 'jpg' && str_ends_with(HS_BG_Video_Thumbs::url(HS_BG_Video_Sync::feed()['videos'][0], 640), '-640.jpg'), 'JPEG covers without WebP support');
unset($GLOBALS['webp']);

reset_state();
$GLOBALS['responses'] = ['feeds/videos.xml' => ok($xml), '.jpg' => ok('not an image')];
HS_BG_Video_Sync::run();
$GLOBALS['requests'] = [];
HS_BG_Video_Sync::run();
$feed = HS_BG_Video_Sync::feed();
check($feed['videos'][0]['thumb'] === [] && $feed['videos'][0]['thumb_attempts'] === 1 && $feed['videos'][0]['thumb_retry'] > time() + 25 * MINUTE_IN_SECONDS && count($GLOBALS['requests']) === 1, 'A failed cover waits before the next try');
for ($attempt = 2; $attempt <= 9; $attempt++) {
    foreach ($GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'] as $index => $video) {
        $GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][$index]['thumb_retry'] = 0;
    }
    HS_BG_Video_Sync::run();
}
$feed = HS_BG_Video_Sync::feed();
check($feed['videos'][0]['thumb_attempts'] === 9 && $feed['videos'][0]['thumb_retry'] <= time() + DAY_IN_SECONDS && $feed['videos'][0]['thumb_retry'] > time() + 20 * 3600, 'Covers are retried for good, at most a day apart');
check(HS_BG_Video_Thumbs::url($feed['videos'][0], 1280) === '' && HS_BG_Video_Thumbs::srcset($feed['videos'][0]) === '', 'No cover URL without a local copy');
$bare = HS_BG_Video_Render::page($feed['videos']);
check(!str_contains($bare, 'ytimg') && substr_count($bare, 'hs-bgv-cover--empty') === 4, 'Placeholder covers instead of YouTube images');
check(str_contains(HS_BG_Video_Seo::graph($feed['videos'])['itemListElement'][0]['item']['thumbnailUrl'][0], 'https://i.ytimg.com/vi/YnfRZP5tvXY/'), 'Structured data still names a cover for crawlers');
$GLOBALS['fail_save'] = true;
$GLOBALS['responses'] = ['feeds/videos.xml' => ok($xml), '/maxresdefault.jpg' => ok($maxres)];
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][0]['thumb_retry'] = 0;
HS_BG_Video_Sync::run();
check(HS_BG_Video_Sync::feed()['videos'][0]['thumb'] === [] && glob($GLOBALS['tmp'] . '/uploads/hs-bg-video/YnfRZP5tvXY-*') === [], 'Failed save leaves no partial files');
unset($GLOBALS['fail_save']);

$published_at = static fn (int $time): string => str_replace('2026-12-05T16:38:56+00:00', gmdate('c', $time), $xml);
reset_state();
$fresh_at = time() - 3600;
$GLOBALS['responses'] = ['feeds/videos.xml' => ok($published_at($fresh_at)), '/maxresdefault.jpg' => ok($maxres)];
HS_BG_Video_Sync::run();
$old_name = HS_BG_Video_Sync::feed()['videos'][0]['thumb']['name'];
$GLOBALS['responses']['/maxresdefault.jpg'] = ok(jpeg(1280, 720) . ' ');
$GLOBALS['purged'] = [];
$stats = HS_BG_Video_Sync::run();
check($stats['thumbs'] === 0 && HS_BG_Video_Sync::feed()['videos'][0]['thumb']['name'] === $old_name, 'No second look during the first day');
$aged_at = time() - 2 * DAY_IN_SECONDS;
// Videos are kept newest first, so the aged video moves; address it by id.
$matsuri_at = static fn (): int => array_search('YnfRZP5tvXY', array_column(HS_BG_Video_Sync::feed()['videos'], 'id'), true);
$GLOBALS['responses']['feeds/videos.xml'] = ok($published_at($aged_at));
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][$matsuri_at()]['thumb']['at'] = $aged_at + 60;
$stats = HS_BG_Video_Sync::run();
$now = HS_BG_Video_Sync::feed()['videos'][$matsuri_at()]['thumb'];
check($stats['thumbs'] === 1 && $now['name'] !== $old_name && $GLOBALS['purged'] !== [], 'Cover taken again a day after publication');
check(!is_file($GLOBALS['tmp'] . '/uploads/hs-bg-video/' . $old_name . '-640.webp') && is_file($GLOBALS['tmp'] . '/uploads/hs-bg-video/' . $now['name'] . '-640.webp'), 'Replaced cover files removed');
$GLOBALS['purged'] = [];
$stats = HS_BG_Video_Sync::run();
check($stats['thumbs'] === 0 && $GLOBALS['purged'] === [], 'The second look happens once');
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][$matsuri_at()]['thumb']['at'] = $aged_at + 60;
$GLOBALS['purged'] = [];
$stats = HS_BG_Video_Sync::run();
check($stats['thumbs'] === 0 && $GLOBALS['purged'] === [] && HS_BG_Video_Sync::feed()['videos'][$matsuri_at()]['thumb']['at'] >= time() - 5, 'Unchanged cover on the second look: no purge');
$GLOBALS['responses']['feeds/videos.xml'] = ok($xml);
HS_BG_Video_Sync::run();

// Covers of videos that leave the list are deleted.
$GLOBALS['responses']['feeds/videos.xml'] = ok(str_replace('Самая лёгкая', 'x', str_replace(['Полях сражений', 'ПоляСражений', 'HearthstoneBattlegrounds'], ['Арене', 'Арена', 'Arena'], str_replace('САМАЯ ЛЁГКАЯ СТРАТА В МЕТЕ! x4 к статам за ход | JeefHS на русском', 'Арена: x4 к статам', $xml))));
$jeef_cover = HS_BG_Video_Sync::feed()['videos'][1]['thumb']['name'];
check(is_file($GLOBALS['tmp'] . '/uploads/hs-bg-video/' . $jeef_cover . '-640.webp'), 'Cover exists before the video leaves');
$stats = HS_BG_Video_Sync::run();
check($stats['removed'] === 1 && glob($GLOBALS['tmp'] . '/uploads/hs-bg-video/IGqx_TR5cjM-*') === [], 'Cover files of a video that left are deleted');
$GLOBALS['responses']['feeds/videos.xml'] = ok($xml);
HS_BG_Video_Sync::run();

// The «Новое» mark is cached: the page is purged when a video outgrows it.
$GLOBALS['responses']['feeds/videos.xml'] = ok($published_at(time() - HS_BG_Video_Render::FRESH - 3600));
HS_BG_Video_Sync::run();
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['checked'] = time() - 1800;
$GLOBALS['purged'] = [];
HS_BG_Video_Sync::run();
check($GLOBALS['purged'] === [], 'No purge while the mark state is unchanged');
$GLOBALS['responses']['feeds/videos.xml'] = ok($published_at(time() - HS_BG_Video_Render::FRESH - 600));
HS_BG_Video_Sync::run();
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['checked'] = time() - 1800;
$GLOBALS['purged'] = [];
$stats = HS_BG_Video_Sync::run();
check(count($GLOBALS['purged']) === 1 && $stats['added'] === 0 && $stats['thumbs'] === 0, 'Page purged when a video loses the «Новое» mark');
$GLOBALS['purged'] = [];
HS_BG_Video_Sync::run();
check($GLOBALS['purged'] === [], 'Only once');
$GLOBALS['responses']['feeds/videos.xml'] = ok($published_at(time() - HS_BG_Video_Render::FRESH + 600));
HS_BG_Video_Sync::run();
$GLOBALS['responses']['feeds/videos.xml'] = ['response' => ['code' => 503], 'body' => ''];
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['checked'] = time() - 1800;
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][array_search('YnfRZP5tvXY', array_column($GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'], 'id'), true)]['published'] = time() - HS_BG_Video_Render::FRESH - 600;
$GLOBALS['purged'] = [];
$stats = HS_BG_Video_Sync::run();
check($stats['error'] === 'http_503' && count($GLOBALS['purged']) === 1, 'The mark expires on time even when the reading fails');
$GLOBALS['responses']['feeds/videos.xml'] = ok($xml);
HS_BG_Video_Sync::run();

// Damaged stored data never breaks the page.
$saved_feed = $GLOBALS['options'][HS_BG_Video_Sync::OPTION];
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][] = ['id' => '../../etc/x', 'title' => 'bad'];
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][] = 'not a video';
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][1]['chapters'] = 'oops';
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][1]['original'] = 'oops';
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][1]['thumb'] = ['name' => '../../x', 'widths' => [640]];
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][1]['title'] = ['array'];
$damaged = HS_BG_Video_Sync::feed()['videos'];
check(array_column($damaged, 'id') === ['YnfRZP5tvXY', 'IGqx_TR5cjM'] && $damaged[1]['chapters'] === [] && $damaged[1]['original'] === ['author' => '', 'url' => ''] && $damaged[1]['thumb'] === [] && $damaged[1]['title'] === '', 'Stored records are normalised');
check(str_contains(HS_BG_Video_Render::page($damaged), 'id="video-IGqx_TR5cjM"'), 'Damaged record still renders');
check(HS_BG_Video_Thumbs::store('../../etc/passwd') === null, 'Cover store refuses an invalid id');
$GLOBALS['options'][HS_BG_Video_Sync::OPTION] = $saved_feed;

// ---------- Markup ----------
$videos = HS_BG_Video_Sync::feed()['videos'];
$videos[1]['title'] = 'Партия <script>alert(1)</script> & "кавычки"';
$html = HS_BG_Video_Render::page($videos);
check(str_contains($html, 'hs-cat-head__art') && str_contains($html, '/heads/bg-video-960.webp') && str_contains($html, 'aria-current="page"'), 'Videos have the Battlegrounds banner and breadcrumb');
check(substr_count($html, '<h1') === 1 && str_contains($html, 'Видео по Полям сражений</h1>'), 'One page heading');
check(substr_count($html, '<article class="hs-bgv-video"') === 2 && substr_count($html, ' hidden>') === 1, 'Two videos, the second waits hidden');
check(str_contains($html, 'id="video-YnfRZP5tvXY"') && str_contains($html, 'fetchpriority="high"'), 'Newest video first with a priority cover');
check(!str_contains($html, '<script>alert') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;кавычки&quot;'), 'Titles escaped');
check(substr_count($html, 'aria-current="true"') === 1, 'Playlist marks the shown video');
check(str_contains($html, 'href="https://www.youtube.com/watch?v=YnfRZP5tvXY&amp;t=107s" data-at="107"'), 'Chapters link to their moment');
check(str_contains($html, '>01:47</span>'), 'Chapter clock');
check(str_contains($html, 'Оригинал: <a href="https://www.youtube.com/watch?v=6z_nQvFPYHI" target="_blank" rel="nofollow noopener">Shadybunny'), 'Credits for the original video');
check(str_contains($html, 'href="https://www.youtube.com/@ManacostRu?sub_confirmation=1"'), 'Subscribe button');
check(str_contains($html, '<span class="hs-bgv-playlist__count">2</span>'), 'Video count');
check(!str_contains($html, '·') && !str_contains($html, '→') && !str_contains($html, 'Оригинал —'), 'No middle dots, arrows or dash labels in the chrome');
check(substr_count($html, 'Вы смотрите') === 2 && substr_count($html, 'hs-bgv-new') <= 2, 'Playlist names the shown video in words');
check(!str_contains($html, 'youtube-nocookie') && !str_contains($html, '<iframe'), 'No YouTube request before a click');
check(str_contains($html, '1&nbsp;359&nbsp;просмотров') || str_contains($html, "1\u{00A0}359\u{00A0}просмотров"), 'Views with Russian plural');
$empty = HS_BG_Video_Render::page([], 0);
check(str_contains($empty, 'Первые ролики появятся здесь в течение получаса') && str_contains($empty, 'https://www.youtube.com/@ManacostRu/videos') && !str_contains($empty, 'hs-bgv-theater'), 'Empty state points to the channel');
foreach ([[1, 'ролик'], [2, 'ролика'], [5, 'роликов'], [11, 'роликов'], [21, 'ролик'], [104, 'ролика'], [112, 'роликов']] as [$count, $word]) {
    check(HS_BG_Video_Render::plural($count, 'ролик', 'ролика', 'роликов') === $word, 'Plural for ' . $count);
}
check(HS_BG_Video_Render::clock(75) === '01:15' && HS_BG_Video_Render::clock(3725) === '1:02:05', 'Clock format');

// ---------- Routing ----------
check(HS_BG_Video_Page::matches('/battleground/video/') && HS_BG_Video_Page::matches('/battleground/video'), 'Page path');
check(!HS_BG_Video_Page::matches('/battleground/videos/') && !HS_BG_Video_Page::matches('/battleground/video/page/2/') && !HS_BG_Video_Page::matches('/video/'), 'Other paths are not the page');
$_SERVER['REQUEST_URI'] = '/battleground/video/?utm_source=tg';
check(HS_BG_Video_Page::request(['name' => 'video', 'category_name' => 'battleground']) === ['hs_bg_video' => 1], 'Request mapped to the page');
$_SERVER['REQUEST_URI'] = '/video/';
check(HS_BG_Video_Page::request(['pagename' => 'video']) === ['pagename' => 'video'], 'The old /video/ post is untouched');
$GLOBALS['wp_query'] = new WP_Query();
$GLOBALS['wp_query']->vars = ['hs_bg_video' => 1];
HS_BG_Video_Page::parse_query($GLOBALS['wp_query']);
check(!$GLOBALS['wp_query']->is_home && !$GLOBALS['wp_query']->is_404, 'Neither home nor 404');
check(HS_BG_Video_Page::posts_pre_query(null, $GLOBALS['wp_query']) === [] && HS_BG_Video_Page::pre_handle_404(false, $GLOBALS['wp_query']) === true, 'No posts query and no 404');
check(HS_BG_Video_Page::current(), 'Current page');
$_SERVER['REQUEST_URI'] = '/battleground/video?utm_source=tg';
$_SERVER['QUERY_STRING'] = 'utm_source=tg';
try { HS_BG_Video_Page::prepare(); check(false, 'Redirect expected'); } catch (Redirected $redirect) { check($redirect->getMessage() === '301 /battleground/video/?utm_source=tg', 'Slashless path redirects with campaign tags'); }
$_SERVER['REQUEST_URI'] = '/battleground/video/';
$_SERVER['QUERY_STRING'] = '';
HS_BG_Video_Page::prepare();
check($GLOBALS['status'] === 200 && str_contains(HS_BG_Video_Page::body(), 'hs-bgv-theater'), 'Page built');
check(HS_BG_Video_Page::template('/theme/index.php') === $base . 'template.php', 'Own template');
ob_start();
require HS_BG_Video_Page::template('/theme/index.php');
$page = ob_get_clean();
check(str_contains($page, 'hs-cat-head__title') && str_ends_with($GLOBALS['header_styles']['hs-category-archive'] ?? '', '/category-archive.css'), 'Load the video masthead stylesheet before the theme renders its header');
check(HS_BG_Video_Page::body_class(['home', 'blog']) === ['hs-bg-video-page'], 'Body class');
check(in_array('/wp-content/mu-plugins/hs-bg-video/video.js', HS_BG_Video_Page::exclude_script([]), true), 'Player script not delayed');

// ---------- SEO ----------
check(HS_BG_Video_Seo::title('x') === 'Видео по Полям сражений Hearthstone — партии и разборы на русском | Манакост', 'Title');
check(str_starts_with((string) HS_BG_Video_Seo::description('x'), 'Ролики по Полям сражений Hearthstone на русском'), 'Description');
check(HS_BG_Video_Seo::canonical('https://hs-manacost.ru/video/') === 'https://hs-manacost.ru/battleground/video/', 'Self canonical');
check(HS_BG_Video_Seo::robots(['index' => true, 'follow' => true]) === ['index' => true, 'follow' => true], 'Page with videos is indexable');
$social = HS_BG_Video_Seo::social(['og:title' => 'x', 'og:image' => 'https://hs-manacost.ru/default.png']);
check(str_starts_with($social['og:image'], 'https://hs-manacost.ru/wp-content/uploads/hs-bg-video/YnfRZP5tvXY-') && $social['og:url'] === 'https://hs-manacost.ru/battleground/video/', 'Share image is the newest cover');
$graph = HS_BG_Video_Seo::graph(HS_BG_Video_Sync::feed()['videos']);
check($graph['@type'] === 'ItemList' && $graph['numberOfItems'] === 2, 'ItemList');
$object = $graph['itemListElement'][0]['item'];
check($object['@type'] === 'VideoObject' && $object['uploadDate'] === '2026-12-05T16:38:56+00:00' && $object['embedUrl'] === 'https://www.youtube.com/embed/YnfRZP5tvXY', 'VideoObject');
check(str_starts_with($object['description'], 'Русский дубляж') && str_contains($object['thumbnailUrl'][0], '/hs-bg-video/'), 'VideoObject description and cover');
ob_start();
HS_BG_Video_Seo::structured_data();
$printed = (string) ob_get_clean();
check(str_starts_with($printed, '<script type="application/ld+json">') && json_decode(substr($printed, 35, -10), true)['@type'] === 'ItemList', 'Structured data printed');
// IndexPilot resolves the virtual page as the home page: its social tags and page schema node are corrected.
$indexpilot_head = '<!-- IndexPilot -->' . "\n" . '<meta property="og:title" content="Hearthstone">' . "\n" . '<meta property="og:description" content="Главная &amp; новости">' . "\n" . '<meta property="og:url" content="https://hs-manacost.ru/battleground/video/">' . "\n" . '<meta property="og:image" content="https://hs-manacost.ru/wp-content/uploads/2026/10/icon.png">' . "\n" . '<meta property="og:image:width" content="512">' . "\n" . '<meta property="og:image:height" content="512">' . "\n" . '<meta name="twitter:title" content="Hearthstone">' . "\n" . '<meta name="twitter:image" content="https://hs-manacost.ru/wp-content/uploads/2026/10/icon.png">' . "\n" . '<meta name="description" content="Лента">';
$corrected = HS_BG_Video_Seo::social_head($indexpilot_head);
check(substr_count($corrected, 'content="Видео по Полям сражений') === 2 && str_contains($corrected, 'og:description" content="Ролики по Полям сражений') && !str_contains($corrected, 'Hearthstone"') && !str_contains($corrected, 'Главная'), 'Social title and description replace the home page ones');
check(substr_count($corrected, '/wp-content/uploads/hs-bg-video/YnfRZP5tvXY-') === 2 && !str_contains($corrected, 'icon.png') && str_contains($corrected, 'og:image:width" content="1280"') && str_contains($corrected, 'og:image:height" content="720"'), 'Share image is the newest cover with its size');
check(str_contains($corrected, '<meta property="og:url" content="https://hs-manacost.ru/battleground/video/">') && str_contains($corrected, '<meta name="description" content="Лента">'), 'Other head tags are left alone');
$levels = ob_get_level();
ob_start();
HS_BG_Video_Seo::head_start();
HS_BG_Video_Seo::head_start();
check(ob_get_level() === $levels + 2, 'A second head_start keeps the same buffer');
echo $indexpilot_head;
HS_BG_Video_Seo::head_finish();
HS_BG_Video_Seo::head_finish();
check(ob_get_level() === $levels + 1, 'A second head_finish leaves the enclosing buffer alone');
$printed = (string) ob_get_clean();
check(ob_get_level() === $levels && str_contains($printed, '<meta property="og:title" content="Видео по Полям сражений'), 'The head is buffered and printed corrected');
final class Fixture_Graph {
    public array $nodes = [];
    public function add(array $node): void { $this->nodes[(string) $node['@id']] = $node; }
    public function nodes(): array { return array_values($this->nodes); }
}
$graph = new Fixture_Graph();
$graph->add(['@id' => 'https://hs-manacost.ru/#webpage', '@type' => 'CollectionPage', 'url' => 'https://hs-manacost.ru/', 'name' => 'Видео']);
$graph->add(['@id' => 'https://hs-manacost.ru/#website', '@type' => 'WebSite', 'url' => 'https://hs-manacost.ru/']);
HS_BG_Video_Seo::schema_graph($graph, null);
check($graph->nodes['https://hs-manacost.ru/#webpage']['url'] === 'https://hs-manacost.ru/battleground/video/' && $graph->nodes['https://hs-manacost.ru/#website']['url'] === 'https://hs-manacost.ru/' && count($graph->nodes) === 2, 'Schema page node points at the page, the site node stays');
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'][0]['title'] = '</script><script>alert(1)</script>';
ob_start();
HS_BG_Video_Seo::structured_data();
check(!str_contains((string) ob_get_clean(), '</script><script>'), 'Structured data cannot close its script');
$GLOBALS['options'][HS_BG_Video_Sync::OPTION]['videos'] = [];
check(HS_BG_Video_Seo::robots(['index' => true]) === ['noindex' => true, 'follow' => true], 'Empty page is not indexed');
check(HS_BG_Video_Seo::graph([]) === null, 'No structured data without videos');
$GLOBALS['options'][HS_BG_Video_Page::DISABLE_OPTION] = 1;
check(!HS_BG_Video_Page::current() && HS_BG_Video_Seo::title('Как было') === 'Как было', 'Disabled page leaves other pages alone');
$levels = ob_get_level();
HS_BG_Video_Seo::head_start();
check(ob_get_level() === $levels && HS_BG_Video_Seo::social_head('<meta property="og:title" content="Hearthstone">') === '<meta property="og:title" content="Hearthstone">', 'Other pages keep their head');
$_SERVER['REQUEST_URI'] = '/battleground/video/';
check(HS_BG_Video_Page::request(['name' => 'video']) === ['name' => 'video'], 'Disabled page is not routed');

echo "PASS\n";
