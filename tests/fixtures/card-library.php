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
                return new WP_Error(str_contains($key, $GLOBALS['too_large'] ?? "\0") ? 'koloda_too_large' : 'koloda_unavailable');
            }
        }
        $data = card_library_sample($path, $query);
        return null === $data ? new WP_Error('koloda_http_404') : ['data' => $data, 'fetched_at' => time(), 'stale' => false, 'error' => null];
    }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_option($key, $default = false) { $GLOBALS['reads'][] = $key;
    if (isset($GLOBALS['fail_read'][$key]) && --$GLOBALS['fail_read'][$key] === 0) { return $default; }
    return $GLOBALS['options'][$key] ?? $default; }
// Like core: false when the value is unchanged; a matching «write_fail» pattern is a refused database write.
function update_option($key, $value, $autoload = null) {
    foreach ($GLOBALS['write_fail'] ?? [] as $pattern) {
        if ('/' === $pattern[0] ? 1 === preg_match($pattern, $key) : str_contains($key, $pattern)) {
            return false;
        }
    }
    if (array_key_exists($key, $GLOBALS['options']) && $GLOBALS['options'][$key] === $value) {
        return false;
    }
    $GLOBALS['options'][$key] = $value;
    $GLOBALS['autoload'][$key] = $autoload;
    return true;
}
function delete_option($key) { $GLOBALS['deleted'][] = $key; unset($GLOBALS['options'][$key]); return true; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
// Only what the sweep needs: names of the options with a prefix.
final class Fake_Wpdb {
    public string $options = 'wp_options';
    public function esc_like($text) { return addcslashes((string) $text, '_%\\'); }
    public function prepare($query, ...$args) { return [$query, $args]; }
    public function get_col($prepared) {
        $prefix = stripslashes(rtrim($prepared[1][0], '%'));
        return array_values(array_filter(array_keys($GLOBALS['options']), static fn($name) => str_starts_with($name, $prefix)));
    }
    // The lock's INSERT IGNORE and compare-and-delete, as the database answers them.
    public function query($prepared) {
        [$name, $value] = $prepared[1];
        if (str_starts_with($prepared[0], 'INSERT IGNORE')) {
            if (array_key_exists($name, $GLOBALS['options'])) {
                return 0;
            }
            $GLOBALS['options'][$name] = $value;
            return 1;
        }
        if (str_starts_with($prepared[0], 'DELETE') && ($GLOBALS['options'][$name] ?? null) === $value) {
            unset($GLOBALS['options'][$name]);
            return 1;
        }
        return 0;
    }
    public function get_var($prepared) { return $GLOBALS['options'][$prepared[1][0]] ?? null; }
}
function wp_generate_password($length = 12, $special = true) { return substr(md5(uniqid('', true)), 0, $length); }
$wpdb = new Fake_Wpdb();
function maybe_serialize($value) { return is_array($value) || is_object($value) ? serialize($value) : $value; }
ini_set('error_log', '/dev/null');
ini_set('display_errors', 'stderr'); // Without a log a failed check would not say which one it was.
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function add_filter($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook][] = $callback; $GLOBALS['priorities'][$hook][] = $args[0] ?? 10; return true; }
function add_action($hook, $callback, ...$args) { return add_filter($hook, $callback, ...$args); }
function do_action($hook, ...$args) { $GLOBALS['actions'][$hook][] = $args; }
function apply_filters($hook, $value, ...$args) { foreach ($GLOBALS['hooks'][$hook] ?? [] as $callback) { $value = $callback($value, ...$args); } return $value; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($url) { return preg_match('#^(https?:)?//|^/#', (string) $url) ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8') : ''; }
function wp_kses($text, $allowed) { return strip_tags((string) $text, '<' . implode('><', array_keys($allowed)) . '>'); }
function wp_date($format, $timestamp) { return gmdate('j.m.Y H:i', $timestamp); }
function home_url($path = '') { return 'https://hs-manacost.ru' . $path; }
function content_url($path = '') { return 'https://fixture.invalid/wp-content/' . $path; }
class WP_Dependencies {
    /** @param array<string, object> $registered */
    public function __construct(public array $registered = []) {}
    public function get_data($handle, $key) { return $this->registered[$handle]->extra[$key] ?? false; }
}
function wp_styles() { return $GLOBALS['styles'] ??= new WP_Dependencies(); }
function wp_scripts() { return $GLOBALS['scripts'] ??= new WP_Dependencies(); }
function wp_style_is($handle) { return isset(wp_styles()->registered[$handle]); }
function wp_script_is($handle) { return isset(wp_scripts()->registered[$handle]); }
function wp_dequeue_style($handle) { unset($GLOBALS['queued_styles'][$handle]); }
function wp_dequeue_script($handle) { unset($GLOBALS['queued_scripts'][$handle]); }
function add_query_arg($key, $value, $url) { return $url . '?' . $key . '=' . rawurlencode($value); }
function plugin_dir_url($file) { return str_replace(dirname(__DIR__, 2) . '/wordpress/mu-plugins', 'https://fixture.invalid/wp-content/mu-plugins', dirname($file)) . '/'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_strip_all_tags($text, $breaks = false) { return trim(strip_tags((string) $text)); }
function wp_unslash($value) { return $value; }
function status_header($code) { $GLOBALS['status'] = $code; }
// Uploads live in a throwaway folder: the art cache writes real files there.
$GLOBALS['uploads'] = sys_get_temp_dir() . '/hscl-art-' . getmypid();
register_shutdown_function(static function (): void { exec('rm -rf ' . escapeshellarg($GLOBALS['uploads'])); });
function wp_upload_dir($time = null, $create = true) { return ['basedir' => $GLOBALS['uploads'], 'baseurl' => 'https://fixture.invalid/wp-content/uploads', 'error' => false]; }
function set_url_scheme($url) { return $url; }
function wp_installing() { return false; }
function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
function wp_delete_file($file) { @unlink($file); }
function hs_smart_tooltip_image_proxy_url($url) { return 'https://hs-manacost.ru/?hs_tooltip_img=' . rawurlencode($url); }
// Art downloads: every fetched address is recorded; «art_status» maps an address part to a status.
function wp_safe_remote_get($url, $args = []) {
    if (str_starts_with($url, 'https://api.hs-manacost.ru/v1/cards?')) {
        $rows = $GLOBALS['extraRows'] ?? [['collectible'=>false]];
        return $GLOBALS['extraResponse'] ?? ['response'=>['code'=>200], 'body'=>json_encode([
            'data'=>$rows, 'pagination'=>['page'=>1, 'total'=>count($rows), 'per_page'=>200, 'total_pages'=>1],
        ])];
    }
    $GLOBALS['art_fetched'][] = $url;
    foreach ($GLOBALS['art_status'] ?? [] as $part => $status) {
        if (str_contains($url, $part)) {
            return ['response' => ['code' => $status], 'body' => ''];
        }
    }
    foreach ($GLOBALS['art_body'] ?? [] as $part => $body) {
        if (str_contains($url, $part)) {
            return ['response' => ['code' => 200], 'body' => $body];
        }
    }
    // A real 4×4 webp with clear corners, like a card: the store reads its size before keeping it.
    return ['response' => ['code' => 200], 'body' => base64_decode('UklGRiAAAABXRUJQVlA4TBQAAAAvA8AAEA8wPKM1HvMf8BiBiP4HAQ==')];
}
function wp_remote_retrieve_response_code($response) { return is_array($response) ? $response['response']['code'] : ''; }
function wp_remote_retrieve_body($response) { return is_array($response) ? $response['body'] : ''; }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_event($time, $recurrence, $hook) { $GLOBALS['scheduled'][$hook] = $time; $GLOBALS['recurrence'][$hook] = $recurrence; return true; }
function wp_schedule_single_event($time, $hook) { $GLOBALS['scheduled'][$hook] = $time; $GLOBALS['single'][] = $hook; return true; }
function wp_clear_scheduled_hook($hook) { unset($GLOBALS['scheduled'][$hook]); return 1; }
function rocket_clean_files($urls) { $GLOBALS['purged'][] = $urls; }
final class Redirected extends RuntimeException {}
final class Manacost_Domain_Mirror {
    public static function is_mirror(): bool { return (bool) ($GLOBALS['mirror'] ?? false); }
}
function is_user_logged_in() { return !empty($GLOBALS['logged_in']); }
function is_preview() { return false; }
$_SERVER['REQUEST_METHOD'] = 'GET';
function wp_safe_redirect($location, $status = 302) { throw new Redirected($status . ' ' . $location); }
function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require WPMU_PLUGIN_DIR . '/hs-bg-timewarp/data.php';
require WPMU_PLUGIN_DIR . '/hs-bg-timewarp/card.php';
require WPMU_PLUGIN_DIR . '/hs-bg-timewarp/render.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/data.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/store.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/snapshot.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/parse.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/parse-bg.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/filters.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/build.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/sync.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/art-files.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/art.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-card-tile/tile.php';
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
check(!str_contains(HS_Card_Tile::html('TILE_TEST', 'A', 1, 'rare'), 'data-fallback='), 'The tile works without an art provider');
HS_Card_Library_Art::register();
check(str_contains(HS_Card_Tile::html('TILE_TEST', 'A', 1, 'rare'), 'data-fallback="https://art.hearthstonejson.com/v1/256x/TILE_TEST.jpg"'), 'The library provides a fallback for the default strip');
check(str_contains(HS_Card_Tile::html('TILE_TEST', 'A', 1, 'rare', 1, ['fallback'=>'https://example.test/a']), 'data-fallback="https://example.test/a"'), 'Explicit fallback wins over the crop');
check(!str_contains(HS_Card_Tile::html('TILE_TEST', 'A', 1, 'rare', 1, ['fallback'=>'']), 'data-fallback='), 'Empty fallback disables the crop');
check(!str_contains(HS_Card_Tile::html('TILE_TEST', 'A', 1, 'rare', 1, ['art'=>'https://example.test/b']), 'data-fallback='), 'Explicit art bypasses the provider');

/**
 * Route a request like WordPress would and build the page.
 *
 * @return string|null Body, or null when the path is not claimed.
 */
function request(string $uri): ?string {
    global $wp_query;
    HS_Card_Library_Page::forget();
    HS_Card_Library_Snapshot::forget();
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
$pluralForms = json_decode(file_get_contents(WPMU_PLUGIN_DIR . '/hs-card-library/plural-forms.json'), true, 512, JSON_THROW_ON_ERROR);
check(count($pluralForms) === 51, 'Verified plural repairs');
foreach ($pluralForms as $gameId => [$dbfId, $original, $corrected]) {
    $sample = ['card_id'=>$gameId, 'dbf'=>$dbfId, 'text'=>['ru'=>$original]] + $rows[0];
    $readText = static fn(array $r): string => HS_Card_Library_Parse::constructed($r)['texts']['text'];
    check($readText($sample) === HS_Card_Library_Parse::rich($corrected), 'Repair ' . $gameId);
    check($readText(['card_id'=>'OTHER'] + $sample) === HS_Card_Library_Parse::rich($original), 'Skip mismatched game ID');
    if ('CATA_190h' === $gameId) {
        check(str_contains($readText($sample), '1 катаклизм!'), 'Deathwing uses the singular form');
    }
    check($readText(['dbf'=>1] + $sample) === HS_Card_Library_Parse::rich($original), 'Skip mismatched dbf');
    $sample['text']['ru'] .= ' Новый текст.';
    check($readText($sample) === HS_Card_Library_Parse::rich($sample['text']['ru']), 'Preserve later hotfix');
}
$evil = $rows[0];
$evil['text']['ru'] = '<b onclick="x()">Hi</b><script>alert(1)</script><a href="https://x">link</a>';
check('<b>Hi</b>alert(1)link' === HS_Card_Library_Parse::constructed($evil)['texts']['text'], 'Only bare b/i tags survive');
$evil['text']['ru'] = '<b>Урон</b> < 3 & "x" 2>1 <img src=x onerror=alert(1)> &lt;script&gt;';
check('<b>Урон</b> &lt; 3 &amp; &quot;x&quot; 2&gt;1 &lt;script&gt;' === HS_Card_Library_Parse::constructed($evil)['texts']['text'], 'Text outside b/i is escaped once: ' . HS_Card_Library_Parse::constructed($evil)['texts']['text']);
$moved = $rows[0];
$moved['images']['card'] = preg_replace('/\?v=.*/', '?v=2030-01-01%2000%3A00%3A00', (string) $moved['images']['card']);
$art = HS_Card_Library_Parse::constructed($rows[0])['card']['img'];
check(1 === preg_match('#^https://api\.[a-z.]+/uploads/[^?]+\.png\?v=[0-9a-f]{10}$#', $art) && $art === HS_Card_Library_Parse::constructed($moved)['card']['img'], 'Art version follows the card, not the provider render time: ' . $art);
$moved['mana_cost'] = 9;
check($art !== HS_Card_Library_Parse::constructed($moved)['card']['img'], 'A changed card gets a new art address');
check(100 === HS_Card_Library_Parse::constructed(['mana_cost' => 100] + $rows[0])['card']['cost'] && 0 === HS_Card_Library_Parse::constructed(['mana_cost' => 0] + $rows[0])['card']['cost'], 'Costs of 0 and 100 (The Ceaseless Expanse) are kept');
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
require __DIR__ . '/../card-library/supplement.php';
HS_Card_Library_Sync::schedule();
check('hourly' === ($recurrence[HS_Card_Library_Sync::HOOK] ?? ''), 'Hourly import is booked');
$fail = ['constructed-cards?format=wild&collectible=1&per_page=50&page=4'];
$first = HS_Card_Library_Sync::run();
$warpRequest = ['/v1/battlegrounds/timewarped', ['mmr' => 'TOP_50_PERCENT', 'period' => 'LAST_7_DAYS']];
check(in_array($warpRequest, $requests, true), 'Library explicitly requests the weekly top-50% timewarp sample');
check(19 === $first['stats'], 'Sixteen rank datasets and three Battlegrounds statistics are imported: ' . json_encode($first));
check(null === HS_Card_Library_Parse::deck_stats(card_library_dataset('hsreplay_cards_legend_3d'), 'standard', 'legend', '1'), 'Reject mismatched windows');
foreach (['1','3','7','patch'] as $window) { check(null !== HS_Card_Library_Snapshot::stats('standard','legend',$window), 'Stored window ' . $window); }
$manifestKey = HS_Card_Library_Snapshot::STATS_OPTION;
$patchInfo = $options[$manifestKey]['standard:legend:patch'];
check('patch' === HS_Card_Library_Snapshot::default_period('standard','legend') && $patchInfo['gen'] === HS_Card_Library_Snapshot::stats_info('standard','legend')['gen'], 'Prefer the patch generation');
unset($options[$manifestKey]['standard:legend:patch']);
HS_Card_Library_Snapshot::forget();
check('7 дней' === HS_Card_Library_Snapshot::default_period_label('standard','legend') && null === HS_Card_Library_Snapshot::stats('standard','legend','patch') && null !== HS_Card_Library_Snapshot::stats('standard','legend'), 'Only implicit periods fall back to weekly data');
check('patch' === HS_Card_Library_Snapshot::default_period('wild','legend'), 'Fallback is scoped to the format');
$options[$manifestKey]['standard:legend:patch'] = $patchInfo;
HS_Card_Library_Snapshot::forget();
check(3 === $first['pages'] && 1 === $first['failed'] && !$first['completed'], 'A failed page stops the rebuild: ' . json_encode($first));
check(isset($scheduled[HS_Card_Library_Sync::CONTINUE_HOOK]), 'An unfinished rebuild continues soon');
check([] === HS_Card_Library_Snapshot::cards(), 'Nothing is published before the rebuild is complete');
check(false === $autoload[HS_Card_Library_Sync::BUILD_OPTION], 'Import state is not autoloaded');
$fail = [];
unset($scheduled[HS_Card_Library_Sync::CONTINUE_HOOK]);
$second = HS_Card_Library_Sync::run();
check(!empty($options[HS_Card_Library_Sync::BUILD_OPTION]['media_ready']), 'Successful import marks both catalogs upgraded');
check($second['completed'] && 0 === $second['stats'], 'The rebuild resumes and completes; statistics are not refetched: ' . json_encode($second));
$cards = HS_Card_Library_Snapshot::cards();
check(0 === apply_filters('hs_deck_card_cost', null, 900011, 'SAMPLE_11'), 'A zero-cost card is not missing from deck tiles');
check(1 === apply_filters('hs_deck_card_cost', null, 900001, 'SAMPLE_1'), 'A missing deck cost comes from the matching catalog card');
check(null === apply_filters('hs_deck_card_cost', null, 900011, 'OTHER'), 'Never borrow a mana cost from another printing');
check(null === apply_filters('hs_deck_card_cost', null, 0, 'UNKNOWN'), 'Unknown mana stays unknown');
$costs = apply_filters('hs_deck_card_costs', [], [900001=>'SAMPLE_1', 900011=>'SAMPLE_11', 900002=>'OTHER', 0=>'UNKNOWN']);
check([900001=>1, 900011=>0] === $costs, 'Batch refresh accepts a free card, ignores a different printing and omits missing cards');
check(count($cards) === count(card_library_constructed()), 'Every constructed card is stored: ' . count($cards));
$manifest = HS_Card_Library_Snapshot::manifest(HS_Card_Library_Snapshot::CARDS_OPTION);
check(count($manifest['chunks']) >= 6 && $manifest['count'] === count($cards) && $manifest['std'] > 0, 'Cards are stored in chunks: ' . count($manifest['chunks']));
foreach ($manifest['chunks'] as $chunk) {
    check($chunk[2] <= HS_Card_Library_Build::CHUNK && count($options[$chunk[0]]) === $chunk[2] && isset($options[$chunk[0] . '_t'], $options[$chunk[0] . '_s']), 'Chunk ' . $chunk[0] . ' holds what the manifest says');
    foreach ($options[$chunk[0]] as $row) {
        check($chunk[1] === ($row['std'] ? 'std:' : 'wild:') . $row['class'], 'Chunk partition matches its cards');
    }
}
foreach ($options as $name => $value) {
    if (str_starts_with($name, 'hs_card_library_')) {
        check(false === $autoload[$name], $name . ' is not autoloaded');
        check(strlen(serialize($value)) <= HS_Card_Library_Store::MAX_BYTES, $name . ' stays below the packet budget');
    }
}
check(isset($options[HS_Card_Library_Snapshot::stats_part('wild:legend', HS_Card_Library_Snapshot::stats_info('wild', 'legend', '7')['gen'], 3)]), 'Statistics slices are stored in parts');
check(!isset($scheduled[HS_Card_Library_Sync::CONTINUE_HOOK]), 'A finished rebuild books no continuation');
check(str_contains(HS_Card_Library_Snapshot::texts(122871)['text'], 'драконы'), 'Texts are stored in chunks');
check(count(HS_Card_Library_Snapshot::bg_cards('minion')) > 20 && count(HS_Card_Library_Snapshot::bg_cards('trinket')) > 5, 'Battlegrounds kinds are stored');
$timewarped = HS_Card_Library_Snapshot::bg_cards('timewarped');
$minionCount = count(array_filter(card_library_timewarped_cards(), static fn($c) => 'minion' === $c['card_type']['slug']));
check(count($timewarped) === $minionCount && isset($timewarped[900123]), 'Every timewarped minion across pages, no spells, even without stats or tier');
check(str_contains($timewarped[136135]['text'], '2 кровавых самоцвета') && !str_contains($timewarped[136135]['text'], '|4('), 'Russian tooltip resolves game plurals around bold tags');
check('BG37_Giant_523' === $timewarped[136270]['id'] && 'aberration' === $timewarped[136270]['tribe'] && str_ends_with($timewarped[136270]['img'], '/ruRU/256x/BG37_Giant_523.png'), 'Resolve opaque Blizzard images through the validated statistics DBF map');
check('BG37_Giant_400' === $timewarped[136405]['id'] && 'dragon' === $timewarped[136405]['tribe'], 'Resolve Blizzard render ID and normalize minion type');
$bad = ['card_id' => 'blizzard:123', 'dbf' => 123, 'card_type' => ['slug' => 'minion'], 'name' => ['ru' => 'Карта'], 'tavern_tier' => 3, 'images' => ['card' => 'https://invalid.example/BG_123.png']];
check(null === HS_Card_Library_Parse_Bg::timewarped($bad), 'A foreign image cannot supply a Blizzard render ID');
$sample = card_library_timewarp();
$sample['meta']['stale'] = true;
check(null === HS_Card_Library_Parse_Bg::timewarped_stats($sample), 'A stale timewarp sample is rejected');
$sample['meta']['stale'] = false;
array_pop($sample['data']);
check(null === HS_Card_Library_Parse_Bg::timewarped_stats($sample), 'A truncated timewarp sample is rejected');
check(null !== HS_Card_Library_Snapshot::bg_stats('minion') && null !== HS_Card_Library_Snapshot::bg_stats('trinket'), 'Battlegrounds statistics are stored');
check([] !== $purged && ['https://hs-manacost.ru/library/', 'https://hs-manacost.com/library/'] === end($purged), 'The library folder is purged on both hosts');
check(isset($actions['hs_card_library_sync_result']), 'Import result is observable');
check([] === $second['errors'] && $second['memory'] > 0, 'A clean import reports no errors and its peak memory');
$third = HS_Card_Library_Sync::run();
check(0 === $third['pages'] && 0 === $third['stats'], 'Nothing is fetched again within the refresh windows');
/** Generation options that neither a manifest, a retired list nor a running rebuild references. */
function orphans(): array {
    global $options;
    HS_Card_Library_Snapshot::forget();
    $keep = HS_Card_Library_Build::live();
    $build = $options[HS_Card_Library_Sync::BUILD_OPTION] ?? [];
    foreach ($build['retired'] ?? [] as $entry) {
        $keep = array_merge($keep, $entry['names']);
    }
    if (isset($build['job'])) {
        $keep = array_merge($keep, HS_Card_Library_Build::written($build['job']));
    }
    return array_values(array_filter(array_keys($options), static fn($name) => 1 === preg_match('/^hs_card_library_(?:[cb][0-9a-f]{10}_[0-9]+(?:_[ts])?|(?:ci|cd|bi)[0-9a-f]{10}|stats_[a-z]+_[a-z]+_[0-9a-f]{10}_[0-9]+)$/', $name) && !in_array($name, $keep, true)));
}
/** Every published chunk holds exactly what the manifest says, of one partition, within the size. */
function chunks_consistent(): void {
    global $options;
    HS_Card_Library_Snapshot::forget();
    $manifest = HS_Card_Library_Snapshot::manifest(HS_Card_Library_Snapshot::CARDS_OPTION);
    $total = 0;
    foreach ($manifest['chunks'] as $chunk) {
        check($chunk[2] <= HS_Card_Library_Build::CHUNK && count($options[$chunk[0]]) === $chunk[2] && count($options[$chunk[0] . '_t']) <= $chunk[2], 'Chunk ' . $chunk[0] . ' holds what the manifest says: ' . count($options[$chunk[0]]) . '/' . $chunk[2]);
        foreach ($options[$chunk[0]] as $row) {
            check($chunk[1] === ($row['std'] ? 'std:' : 'wild:') . $row['class'], 'Chunk partition matches its cards');
        }
        $total += $chunk[2];
    }
    check($total === count(card_library_constructed()) && $total === $manifest['count'], 'Every card is published once: ' . $total);
}
/** Let the retired options age past the delay. */
function age_retired(): void {
    global $options;
    foreach ($options[HS_Card_Library_Sync::BUILD_OPTION]['retired'] ?? [] as $i => $entry) {
        $options[HS_Card_Library_Sync::BUILD_OPTION]['retired'][$i]['at'] = 0;
    }
}
/** Start a catalog rebuild on the next pass. */
function rebuild_due(): void {
    global $options;
    $options[HS_Card_Library_Sync::BUILD_OPTION]['catalog_done'] = 0;
    unset($GLOBALS['scheduled'][HS_Card_Library_Sync::CONTINUE_HOOK]);
}
check([] === orphans(), 'The first import leaves no orphan');

// The lock: a running import blocks a second one, a crashed run's lock expires, and a run always releases it.
check(!isset($options['hs_card_library_sync_lock']), 'A finished run releases its lock');
$options['hs_card_library_sync_lock'] = $held = time() . ':other';
check('locked' === HS_Card_Library_Sync::run()['skipped'] && $held === $options['hs_card_library_sync_lock'], 'A held lock skips the run and stays with its owner');
$options['hs_card_library_sync_lock'] = (time() - 301) . ':crashed';
check('' === HS_Card_Library_Sync::run()['skipped'] && !isset($options['hs_card_library_sync_lock']), 'An expired lock is taken over and released');
check('' !== HS_Card_Library_Store::lock('hs_card_library_probe_lock', 300) && '' === HS_Card_Library_Store::lock('hs_card_library_probe_lock', 300), 'Only one taker gets the lock');
unset($options['hs_card_library_probe_lock']);

// A rebuild that was published but whose state was not saved is not published twice.
$parsed_all = array_values(array_filter(array_map([HS_Card_Library_Parse::class, 'constructed'], card_library_constructed())));
$twice = HS_Card_Library_Build::add_cards(HS_Card_Library_Build::start(), $parsed_all);
$first_commit = HS_Card_Library_Build::commit_cards($twice, 1000, 300);
HS_Card_Library_Snapshot::forget();
$second_commit = HS_Card_Library_Build::commit_cards($twice, 1000, 300);
check($first_commit[0] && [false, []] === $second_commit && [] === array_diff(HS_Card_Library_Build::written($twice), array_keys($options)), 'A second commit of the same rebuild changes and removes nothing');
HS_Card_Library_Build::abandon($twice);
check([] === array_diff(HS_Card_Library_Build::written($twice), array_keys($options)), 'Dropping a rebuild that is already published keeps its live options');
$options[HS_Card_Library_Sync::BUILD_OPTION]['retired'][] = ['at' => 0, 'names' => $first_commit[1]];
HS_Card_Library_Sync::run();
check([] === orphans(), 'No orphan after the double commit: ' . json_encode(orphans()));

// A shrunken catalog or Battlegrounds kind does not replace a complete one, and leaves nothing behind.
$before = [count(HS_Card_Library_Snapshot::cards()), count(HS_Card_Library_Snapshot::bg_cards('minion')), $options[HS_Card_Library_Snapshot::CARDS_OPTION], $options[HS_Card_Library_Snapshot::BG_OPTION]];
$cut = HS_Card_Library_Build::start();
$cut = HS_Card_Library_Build::add_cards($cut, array_values(array_filter(array_map([HS_Card_Library_Parse::class, 'constructed'], array_slice(card_library_constructed(), 0, 900)))));
$cut = HS_Card_Library_Build::add_bg($cut, 'minion', array_values(array_slice(HS_Card_Library_Snapshot::bg_cards('minion'), 0, 3)));
check(empty($cut['failed']) && [] !== HS_Card_Library_Build::written($cut), 'A rebuild writes chunks as it goes');
check([false, []] === HS_Card_Library_Build::commit_cards($cut, 1000, 300) && [false, []] === HS_Card_Library_Build::commit_bg($cut), 'A partial rebuild changes nothing');
HS_Card_Library_Snapshot::forget();
check($before === [count(HS_Card_Library_Snapshot::cards()), count(HS_Card_Library_Snapshot::bg_cards('minion')), $options[HS_Card_Library_Snapshot::CARDS_OPTION], $options[HS_Card_Library_Snapshot::BG_OPTION]], 'A partial catalog never replaces the stored one');
check([] === array_intersect(HS_Card_Library_Build::written($cut), array_keys($options)), 'A rejected rebuild removes its chunks');
// A refused chunk write is reported and keeps the published library.
rebuild_due();
$write_fail = ['hs_card_library_c'];
$refused = HS_Card_Library_Sync::run();
$write_fail = [];
HS_Card_Library_Snapshot::forget();
check(1 === $refused['failed'] && [] !== $refused['errors'] && str_contains(implode(' ', $refused['errors']), 'not saved: hs_card_library_c'), 'A refused write is reported: ' . json_encode($refused['errors']));
check(!isset($options[HS_Card_Library_Sync::BUILD_OPTION]['job']) && $before[2] === $options[HS_Card_Library_Snapshot::CARDS_OPTION], 'A refused write drops the rebuild and keeps the library');
check([] === orphans(), 'A dropped rebuild leaves no orphan: ' . json_encode(orphans()));
// A refused manifest keeps the published catalog and removes the unpublished chunks.
rebuild_due();
$write_fail = [HS_Card_Library_Snapshot::CARDS_OPTION];
$manifest_refused = HS_Card_Library_Sync::run();
$write_fail = [];
HS_Card_Library_Snapshot::forget();
check(str_contains(implode(' ', $manifest_refused['errors']), 'not saved: ' . HS_Card_Library_Snapshot::CARDS_OPTION) && $before[2] === $options[HS_Card_Library_Snapshot::CARDS_OPTION], 'A refused manifest is reported and keeps the catalog');
age_retired();
HS_Card_Library_Sync::run();
check([] === orphans(), 'A refused manifest leaves no orphan: ' . json_encode(orphans()));
chunks_consistent();

// A second full rebuild retires the previous generation; it is removed only after the delay.
$old = HS_Card_Library_Snapshot::manifest(HS_Card_Library_Snapshot::CARDS_OPTION);
rebuild_due();
$purges = count($purged);
$again = HS_Card_Library_Sync::run();
HS_Card_Library_Snapshot::forget();
$new = HS_Card_Library_Snapshot::manifest(HS_Card_Library_Snapshot::CARDS_OPTION);
check($again['completed'] && $new['index'] !== $old['index'], 'A second rebuild publishes a new generation');
check(isset($options[$old['chunks'][0][0]], $options[$old['index']]) && in_array($old['chunks'][0][0], array_merge(...array_column($options[HS_Card_Library_Sync::BUILD_OPTION]['retired'], 'names')), true), 'The previous generation stays readable after the swap');
HS_Card_Library_Sync::run();
check(isset($options[$old['chunks'][0][0]]), 'Retired chunks survive a pass within the delay');
age_retired();
$purges = count($purged);
HS_Card_Library_Sync::run();
check(!isset($options[$old['chunks'][0][0]]) && !isset($options[$old['index']]) && !isset($options[$old['ids']]) && [] === ($options[HS_Card_Library_Sync::BUILD_OPTION]['retired'] ?? []), 'Retired chunks are removed after the delay');
check(count($purged) > $purges, 'Pages are purged again once the old chunks are gone');
check([] === orphans(), 'A second rebuild leaves no orphan: ' . json_encode(orphans()));
chunks_consistent();

// A step that dies after writing chunks but before saving its state: the retry overwrites, never merges.
rebuild_due();
$fail = ['constructed-cards?format=wild&collectible=1&per_page=50&page=3'];
HS_Card_Library_Sync::run();
$saved_state = $options[HS_Card_Library_Sync::BUILD_OPTION];
$fail = ['constructed-cards?format=wild&collectible=1&per_page=50&page=13'];
HS_Card_Library_Sync::run();
check(count($options[HS_Card_Library_Sync::BUILD_OPTION]['job']['cards']['chunks']) > count($saved_state['job']['cards']['chunks']), 'The lost step opened chunks of its own');
$options[HS_Card_Library_Sync::BUILD_OPTION] = $saved_state;
$fail = [];
unset($scheduled[HS_Card_Library_Sync::CONTINUE_HOOK]);
$retry = HS_Card_Library_Sync::run();
check($retry['completed'] && [] === $retry['errors'], 'The rebuild completes after a lost step');
chunks_consistent();
age_retired();
HS_Card_Library_Sync::run();
check([] === orphans(), 'A lost step leaves no orphan: ' . json_encode(orphans()));

// A step replayed after its state was lost, when the source changed meanwhile: the rebuild publishes
// only the rows its state lists, even in chunks the replay never opens again.
$parsed = array_values(array_filter(array_map([HS_Card_Library_Parse::class, 'constructed'], card_library_constructed())));
$replay = HS_Card_Library_Build::add_cards(HS_Card_Library_Build::start(), array_slice($parsed, 0, 120));
$saved_job = $replay;
$gone = $replay['cards']['chunks'][0][1];
HS_Card_Library_Build::add_cards($replay, array_slice($parsed, 120));
$replay = HS_Card_Library_Build::add_cards($saved_job, array_values(array_filter(array_slice($parsed, 120), static fn($item) => $gone !== ($item['card']['std'] ? 'std:' : 'wild:') . $item['card']['class'])));
check(count($options[$replay['cards']['chunks'][0][0]]) > $replay['cards']['chunks'][0][2], 'The lost step left extra rows in a chunk the replay never opens');
$published = HS_Card_Library_Build::commit_cards($replay, 0, 0);
HS_Card_Library_Snapshot::forget();
$manifest = HS_Card_Library_Snapshot::manifest(HS_Card_Library_Snapshot::CARDS_OPTION);
check($published[0] && $manifest['index'] === 'hs_card_library_ci' . $replay['id'], 'The replayed rebuild is published');
foreach ($manifest['chunks'] as $at => $chunk) {
    check(count($options[$chunk[0]]) === $chunk[2] && count($options[$chunk[0] . '_t']) <= $chunk[2] && count($options[$chunk[0] . '_s']) <= $chunk[2], 'A published chunk holds only its listed rows: ' . $chunk[0] . ' ' . count($options[$chunk[0]]) . '/' . $chunk[2]);
    foreach ($options[$chunk[0]] as $dbf => $row) {
        check($chunk[1] === ($row['std'] ? 'std:' : 'wild:') . $row['class'] && $at === $replay['cards']['index'][$dbf], 'A published chunk keeps one partition');
    }
}
check(count(HS_Card_Library_Snapshot::cards()) === $manifest['count'], 'Lists show each listed card once');
$options[HS_Card_Library_Sync::BUILD_OPTION]['retired'][] = ['at' => 0, 'names' => $published[1]];

// A rebuild whose whole state was lost leaves chunks no state names; the next completed rebuild sweeps them.
rebuild_due();
$fail = ['constructed-cards?format=wild&collectible=1&per_page=50&page=5'];
HS_Card_Library_Sync::run();
$lost = HS_Card_Library_Build::written($options[HS_Card_Library_Sync::BUILD_OPTION]['job']);
unset($options[HS_Card_Library_Sync::BUILD_OPTION]['job']);
check([] !== $lost && $lost === array_values(array_intersect($lost, orphans())), 'A lost rebuild state leaves orphans behind');
$fail = [];
rebuild_due();
check(HS_Card_Library_Sync::run()['completed'], 'The next rebuild completes');
check([] === array_intersect($lost, array_keys($options)), 'The completed rebuild sweeps the lost chunks');
age_retired();
HS_Card_Library_Sync::run();
check([] === orphans(), 'No orphan after the sweep: ' . json_encode(orphans()));
chunks_consistent();

// Statistics: a new generation is written beside the old one and the manifest pointer swaps.
$stats_old = HS_Card_Library_Snapshot::stats_info('standard', 'legend', '7');
$options[HS_Card_Library_Snapshot::STATS_OPTION]['standard:legend']['fetched'] = 0;
$options[HS_Card_Library_Sync::BUILD_OPTION]['stats_checked'] = 0;
$write_fail = ['/^hs_card_library_stats_standard_legend_[0-9a-f]{10}_2$/'];
$stats_refused = HS_Card_Library_Sync::run();
$write_fail = [];
HS_Card_Library_Snapshot::forget();
check($stats_old['gen'] === HS_Card_Library_Snapshot::stats_info('standard', 'legend', '7')['gen'] && 0 === $stats_refused['stats'] && str_contains(implode(' ', $stats_refused['errors']), 'not saved: hs_card_library_stats_standard_legend_'), 'A refused part keeps the published slice: ' . json_encode($stats_refused));
check([] === orphans(), 'A refused part leaves no part behind: ' . json_encode(orphans()));
$options[HS_Card_Library_Snapshot::STATS_OPTION]['standard:legend']['fetched'] = 0;
$options[HS_Card_Library_Sync::BUILD_OPTION]['stats_checked'] = 0;
$stats_manifest = $options[HS_Card_Library_Snapshot::STATS_OPTION];
$write_fail = ['/^hs_card_library_stats$/'];
$manifest_refused = HS_Card_Library_Sync::run();
$write_fail = [];
check($stats_manifest === $options[HS_Card_Library_Snapshot::STATS_OPTION] && 0 === $manifest_refused['stats'] && [] === orphans(), 'A refused statistics manifest keeps the slice and leaves no part behind: ' . json_encode(orphans()));
$options[HS_Card_Library_Sync::BUILD_OPTION]['stats_checked'] = 0;
$stats_new = HS_Card_Library_Sync::run();
HS_Card_Library_Snapshot::forget();
$stats_now = HS_Card_Library_Snapshot::stats_info('standard', 'legend', '7');
check(1 === $stats_new['stats'] && $stats_old['gen'] !== $stats_now['gen'] && isset($options[HS_Card_Library_Snapshot::stats_part('standard:legend', $stats_old['gen'], 0)]), 'A new slice generation is published and the old one kept for now');
age_retired();
HS_Card_Library_Sync::run();
check(!isset($options[HS_Card_Library_Snapshot::stats_part('standard:legend', $stats_old['gen'], 0)]) && [] === orphans(), 'The old slice generation is removed after the delay');
$before = [count(HS_Card_Library_Snapshot::cards()), count(HS_Card_Library_Snapshot::bg_cards('minion')), $options[HS_Card_Library_Snapshot::CARDS_OPTION], $options[HS_Card_Library_Snapshot::BG_OPTION]];
check(false === HS_Card_Library_Store::put('hs_card_library_probe', [str_repeat('x', HS_Card_Library_Store::MAX_BYTES)]) && str_contains(implode(' ', HS_Card_Library_Store::take_errors()), 'too large: hs_card_library_probe') && !isset($options['hs_card_library_probe']), 'An oversized option is refused before the database');
$options[HS_Card_Library_Sync::BUILD_OPTION]['catalog_done'] = time();
// Statistics older than the stored ones are ignored.
$stats = array_filter($options, static fn($key) => str_starts_with($key, HS_Card_Library_Snapshot::STATS_OPTION) || HS_Card_Library_Snapshot::BG_STATS_OPTION === $key, ARRAY_FILTER_USE_KEY);
$options[HS_Card_Library_Sync::BUILD_OPTION]['stats_checked'] = 0;
$fail = ['hsreplay_cards', '/v1/battlegrounds/minions/stats', '/api/bg/trinkets', '/v1/battlegrounds/timewarped'];
$too_large = 'hsreplay_cards_wild_diamond_7d';
$failed = HS_Card_Library_Sync::run();
$fail = [];
HS_Card_Library_Snapshot::forget();
check(19 === $failed['failed'] && $stats === array_filter($options, static fn($key) => str_starts_with($key, HS_Card_Library_Snapshot::STATS_OPTION) || HS_Card_Library_Snapshot::BG_STATS_OPTION === $key, ARRAY_FILTER_USE_KEY), 'Provider errors keep the stored statistics');
check(str_contains(implode(' ', $failed['errors']), 'statistics standard:legend: koloda_unavailable') && str_contains(implode(' ', $failed['errors']), 'statistics wild:diamond: koloda_too_large'), 'Statistics failures name the dataset and reason, including an exceeded size limit');

// A missing weekly sample must not remove cards with opaque Blizzard image paths.
$warpBackup = HS_BG_Timewarp_Data::parse(card_library_timewarp(), $warpRequest[1]);
$options[HS_BG_Timewarp_Data::OPTION] = ['version' => 1, 'updated' => time(), 'cards' => $warpBackup['cards'], 'slices' => []];
HS_BG_Timewarp_Data::forget();
unset($options[HS_Card_Library_Snapshot::BG_STATS_OPTION]['timewarped']);
HS_Card_Library_Snapshot::forget();
rebuild_due();
check(HS_Card_Library_Sync::run()['completed'], 'Rebuild without the library timewarp statistics completes');
$opaquePath = HS_Card_Library_Page::bg_card_path($timewarped[136270]);
check(null === HS_Card_Library_Snapshot::bg_stats('timewarped') && null !== request($opaquePath) && 200 === $status, 'Saved timewarp dictionary keeps the original card URL live without weekly statistics');
check(str_contains(HS_Card_Library_Sitemap::sitemap_xml(), $opaquePath . '</loc>'), 'Fallback card remains in the sitemap');

// Simulate reaching the BG phase after the datasets have consumed the pass budget.
rebuild_due();
$options[HS_Card_Library_Sync::BUILD_OPTION]['stats_checked'] = 1;
$requests = [];
$initial = ['stats' => 0, 'pages' => 0, 'failed' => 0, 'completed' => false, 'skipped' => '', 'errors' => [], 'memory' => 0];
$expired = (new ReflectionMethod(HS_Card_Library_Sync::class, 'pass'))->invoke(null, $initial, time() - 60);
$datasetCalls = static fn(array $calls): array => array_filter(array_column($calls, 0), static fn($path) => str_starts_with($path, '/datasets/'));
check([] === $requests, 'An exhausted pass defers constructed datasets too');
check(str_contains(implode(' ', $expired['errors']), 'statistics timewarped: time budget exhausted'), 'Deferred statistics report the exhausted budget');
check(0 === $expired['pages'] && isset($scheduled[HS_Card_Library_Sync::CONTINUE_HOOK]), 'Exhausted budget leaves the catalog for a continuation');
$deferred = $options[HS_Card_Library_Sync::BUILD_OPTION];
unset($scheduled[HS_Card_Library_Sync::CONTINUE_HOOK]);
$requests = [];
$resumed = HS_Card_Library_Sync::run();
check(16 === count($datasetCalls($requests)), 'A continuation resumes every deferred dataset');
check($resumed['pages'] > 0 && $resumed['completed'], 'A continuation has time to import catalog pages');
check($deferred['stats_checked'] > 1 && 19 === count($deferred['stats_pending']), 'Full statistics pass records its check time and defers skipped sources');
check(in_array($warpRequest, $requests, true) && null !== HS_Card_Library_Snapshot::bg_stats('timewarped') && empty($options[HS_Card_Library_Sync::BUILD_OPTION]['stats_pending']), 'Continuation finishes pending BG statistics and clears the queue');

// With no catalog job, the next cron run must also limit itself to the remaining kind.
$options[HS_Card_Library_Sync::BUILD_OPTION]['stats_checked'] = time() - 600;
$options[HS_Card_Library_Sync::BUILD_OPTION]['stats_pending'] = ['timewarped'];
$checked = $options[HS_Card_Library_Sync::BUILD_OPTION]['stats_checked'];
$requests = [];
HS_Card_Library_Sync::run();
check([$warpRequest] === $requests && $checked === $options[HS_Card_Library_Sync::BUILD_OPTION]['stats_checked'], 'Retry only the outstanding kind without moving the next full refresh');
HS_Card_Library_Sync::run();
check([$warpRequest] === $requests, 'Finished retries do not restart statistics on every cron run');

// ---------- Routing ----------
$std = HS_Card_Library_Snapshot::card(122871);
check('/library/ebyssian-122871/' === HS_Card_Library_Page::card_path($std), 'Card path');
check('301 /library/' === redirect('/library/standard/'), '/library/standard/ redirects to /library/');
check('301 /library/' === redirect('/library'), 'Trailing slash');
check('301 /library/?class=mage' === redirect('/library/standard/?class=mage'), 'Query survives redirects');
foreach ([
    '/library/?view=grid&rank=legend&page=1&sort=popular&q=' => '/library/',
    '/library/standard/?view=table&class=mage' => '/library/?class=mage&view=table',
    '/library/?page=2&reverse=1&cost=0&sort=cost&set=CORE' => '/library/?cost=0&set=core&sort=cost&reverse=1&page=2',
    '/library/wild/?period=patch&rank=diamond' => '/library/wild/?rank=diamond&period=patch',
    '/library/battlegrounds/minions/?tribe=beast&sort=tier&tier=2' => '/library/battlegrounds/minions/?tier=2&tribe=beast',
    '/library/?class=mage&q=one+two' => '/library/?q=one%20two&class=mage',
] as $variant => $target) {
    check('301 ' . $target === redirect($variant), 'Canonical library filters in one redirect: ' . $variant);
    check('' === redirect($target), 'Stable library URL: ' . $target);
}
foreach (['preview=true', '_wpnonce=abc', 'utm_source=x', 'window=patch', 'tier=2', 'class[]=mage', 'class=mage&class=rogue', 'q=%ZZ', 'q=%FF', 'q=' . str_repeat('a', 59) . '+xx', 'q=' . str_repeat('a', 2100)] as $extra) {
    check('' === redirect('/library/?view=grid&' . $extra), 'Leave ambiguous or private query alone: ' . substr($extra, 0, 20));
}
$_SERVER['REQUEST_METHOD'] = 'POST';
check('' === redirect('/library/?page=1'), 'No redirect on POST');
$_SERVER['REQUEST_METHOD'] = 'HEAD';
check('301 /library/' === redirect('/library/?page=1'), 'HEAD matches GET');
$_SERVER['REQUEST_METHOD'] = 'GET';
$GLOBALS['logged_in'] = true;
check('' === redirect('/library/?page=1'), 'Skip authenticated requests');
$GLOBALS['logged_in'] = false;
check('301 /library/ebyssian-122871/' === redirect('/library/CATA_553/'), 'Game id redirects to the card');
check('301 /library/ebyssian-122871/' === redirect('/library/wild/ebyssian-122871/'), 'Wild alias redirects to the single card page');
check('301 /library/ebyssian-122871/' === redirect('/library/standard/122871/'), 'Bare dbf redirects');
check('301 /library/ebyssian-122871/' === redirect('/library/old-name-122871/'), 'Renamed slug redirects');
check(null === request('/library/nothing-1/'), 'Unknown card is not claimed (404)');
check(null === request('/library/battlegrounds/heroes/'), 'Unknown kind is not claimed');
check(null === request('/library/a/b/c/d/'), 'Deep paths are not claimed');
check(null === request('/libraryx/'), 'Other paths are untouched');
$minion = array_values(array_filter(HS_Card_Library_Snapshot::bg_cards('minion'), static fn($c) => $c['pool']))[0];
$bgpath = HS_Card_Library_Page::bg_card_path($minion);
check(1 === preg_match('#^/library/battlegrounds/minions/[a-z0-9-]+-\d+/$#', $bgpath), 'Battlegrounds card path');
check('301 ' . $bgpath === redirect('/library/battlegrounds/minions/x-' . $minion['dbf'] . '/'), 'Battlegrounds card slug redirects');
check(null === request('/library/battlegrounds/spells/x-' . $minion['dbf'] . '/'), 'A minion is not a spell');

// ---------- Pages ----------
$forbidden = '/hearth\s*pulse|hsreplay|kolodahearthstone\.ru|источник|по данным|подписк|войти|firestone|hsguru/iu';
$warpPath = '/library/battlegrounds/timewarped-minions/';
$warpCard = $warpPath . 'timewarped-mount-136405/';
$pages = [
    $warpPath => null,
    $warpCard => null,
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
// Run late enqueue hooks on a populated queue, after the theme and plugins have loaded.
$styles_to_keep = ['hs-card-library', 'hs-tool-controls', 'td-theme'];
$scripts_to_keep = ['hs-card-library', 'hs-soft-nav', 'hs-manacost-lightbox', 'td-site-min'];
$all_styles = array_merge($styles_to_keep, ['dlm-frontend', 'khs-poll-style', 'manacost-smart-sidebar']);
$all_scripts = array_merge($scripts_to_keep, ['dlm-xhr', 'khs-poll-script', 'manacost-smart-sidebar', 'tdSmartSidebar']);
foreach ([['/library/', false], ['/library/?q=dragon', false], ['/library/wild/', false],
          ['/library/ebyssian-122871/', false], ['/article/', false], ['/library/', true]] as [$uri, $logged_in]) {
    request($uri);
    $queued_styles = array_fill_keys($all_styles, true);
    $queued_scripts = array_fill_keys($all_scripts, true);
    foreach ($hooks['wp_enqueue_scripts'] as $i => $callback) {
        if ($priorities['wp_enqueue_scripts'][$i] > 20) {
            $callback();
        }
    }
    $trim = '/library/' === $uri && !$logged_in;
    check(array_keys($queued_styles) === ($trim ? $styles_to_keep : $all_styles), 'Widget styles on ' . $uri);
    check(array_keys($queued_scripts) === ($trim ? $scripts_to_keep : $all_scripts), 'Widget scripts on ' . $uri);
}
$logged_in = false;
$html = (string) request('/library/');
check(str_contains($html, 'aria-current="page">Стандарт<'), 'Standard mode is current');
foreach (['/library/', '/library/?q=dragon&view=table', '/library/battlegrounds/minions/'] as $plain) {
    check(str_contains((string) request($plain), '>Фильтры</button>'), 'No count for an empty filter panel on ' . $plain);
}
check(48 === substr_count($html, 'class="hscl-card"'), 'One page holds 48 cards');
preg_match_all('/<span class="hscl-card__art"><img [^>]+>/', $html, $grid_images);
check(4 === substr_count(implode('', $grid_images[0]), 'loading="eager"'), 'First grid row stays eager');
check($grid_images[0] === preg_grep('/ data-hs-skeleton="card"/', $grid_images[0]) && !str_contains(HS_Card_Library_Render::image('/a.webp', '', 32, 32), 'data-hs-skeleton'), 'A card shows its shape while it loads, an icon does not');
check([0, 1] === array_keys(preg_grep('/fetchpriority="high"/', $grid_images[0])), 'Only the two leading cards share high priority with the masthead');
check(preg_match('/<img class="hs-cat-head__art"[^>]+fetchpriority="high"/', $html) === 1, 'Masthead still has high priority');
foreach (['standard', 'wild'] as $format) {
    $source = HS_Card_Library_Snapshot::cards($format);
    $format_page = (string) request($format === 'wild' ? '/library/wild/?class=mage' : '/library/?class=mage');
    check(str_contains($format_page, HS_Card_Library_Render::count(count($source)) . ' '), 'Format total ignores class');
    foreach (array_intersect(array_keys(HS_Card_Library_Data::SETS), array_column($source, 'set')) as $code) {
        if (is_file(WPMU_PLUGIN_DIR . '/hs-card-library/icons/sets/' . strtolower($code) . '.webp')) {
            check(str_contains($format_page, 'icons/sets/' . strtolower($code) . '.webp'), 'Set choices ignore filters');
        }
    }
}
$html = (string) request('/library/');
check(48 === substr_count($html, 'data-rarity="') && !str_contains($html, 'data-hscl-art='), 'Only compact tiles use previews, grid cards carry rarity');
check(1 === substr_count($html, 'rarity-common.webp') && str_contains($html, '>Базовая</a>'), 'Basic stays selectable without a second common gem');
check(str_contains($html, 'rel="next"'), 'Pages link onwards');
check(1 === preg_match('/<li class="hscl-card"[^>]*><a class="hscl-card__link" href="([^"]+)"><span class="hscl-card__art"><img [^>]+><\/span><span class="hscl-card__name">/', $html, $first) && !str_contains($html, 'data-hs-lightbox') && !str_contains($html, 'hscl-card__zoom') && str_contains($html, 'В колодах <b>'), 'Grid shows deck share; the whole card leads to the card page without a grid lightbox');
$popular = HS_Card_Library_Filters::constructed(HS_Card_Library_Snapshot::cards('standard'), 'standard', HS_Card_Library_Filters::selection(['view' => 'list'], []), HS_Card_Library_Snapshot::stats('standard')['rows'])[0];
check(home_url(HS_Card_Library_Page::card_path($popular)) === $first[1], 'Most popular card comes first');
$html = (string) request('/library/wild/');
check(str_contains($html, 'aria-current="page">Вольный<') && str_contains($html, 'Карты Вольного формата'), 'Wild mode');
$filtered = (string) request('/library/?class=mage&cost=7&sort=name');
check(!HS_Card_Library_Meta::indexable() && isset(robots()['noindex']) && robots()['follow'], 'Filtered lists are noindex, follow');
check('https://hs-manacost.ru/library/' === HS_Card_Library_Seo::canonical(''), 'Filtered lists point to the clean list');
check(str_contains($filtered, 'type="range"') && str_contains($filtered, 'Карт в ряду'), 'Grid density control');
check(str_contains($filtered, 'aria-label="Убрать: Маг"') && str_contains($filtered, 'href="https://hs-manacost.ru/library/?cost=7&amp;sort=name"'), 'Removing the class keeps the mana and order');
check(str_contains($filtered, 'сбросить всё') && !str_contains($filtered, 'hscl-intro'), 'Filtered list offers a reset and no intro');
check(1 === preg_match('/<div class="hscl-links hscl-icons hscl-icons--class">.*?<a href="[^"]*class=mage[^"]*" rel="nofollow" title="Маг" aria-current="true"><img src="[^"]+\/classes\/mage\.webp" width="32" height="32" alt="Маг"/s', $filtered), 'Selected class is the current crest (two filters: not followed)');
check(1 === preg_match('/<div class="hscl-links hscl-icons hscl-icons--class">.*?<a href="[^"]*\/library\/\?class=mage" title="Маг">/s', (string) request('/library/')), 'A link of one filter is followed');
check(str_contains($filtered, '<input type="hidden" name="class" value="mage">') && str_contains($filtered, '<input type="hidden" name="cost" value="7">'), 'The form keeps the picture filters when it is sent');
check(1 === preg_match('/hscl-icons--cost.*?aria-current="true"><img src="[^"]+icons\/mana\.webp"[^>]*alt=""[^>]*><span class="hscl-icons__on" aria-hidden="true">7\+<\/span><span class="screen-reader-text">Мана 7 и больше<\/span>/s', $filtered), 'Mana crystals with the cost on them');
check(str_contains($filtered, '<details class="hscl-setpick"><summary>') && str_contains($filtered, 'icons/sets/core.webp'), 'Set picker with set logos');
$nothing = (string) request('/library/?q=zzzzzzzzz');
check(str_contains($nothing, 'Таких карт нет') && !str_contains($nothing, 'class="hscl-grid"'), 'Empty results show a reset, not an empty grid');
$table = (string) request('/library/?view=table');
check(str_contains($table, '<table class="hscl-table hscl-table--cards">') && str_contains($table, '>Винрейт колод</a>') && str_contains($table, '<caption>'), 'Table view');
$with_cost = array_filter($rows, static fn($row) => is_int($row['mana_cost'] ?? null));
$wild_table = (string) request('/library/wild/?view=table');
check(count($with_cost) === count($rows) && !str_contains($table . $wild_table, '<span class="hs-alg-tile__cost"></span>') && 1 === preg_match('#data-card="GDB_142"[^>]*><span class="hs-alg-tile__cost hs-alg-tile__cost--wide">100</span>#', $wild_table), 'No tile of a card with a cost has an empty cost box; 100 fits the wide box');
check(48 === substr_count($table, '<th scope="row"><a class="hs-alg-tile') && 48 === substr_count($table, 'class="hs-alg-tile__art" src="https://art.hearthstonejson.com/v1/tiles/') && !str_contains($table, '<th scope="col">Мана</th>'), 'Table rows are deck-list tiles (cost on the tile), with the same framed art for every card type');
check(!str_contains($table, 'hscl-table__class') && !str_contains($table, 'hscl-help') && preg_match_all('/class="hscl-order"[^>]+title="[^"]+" aria-label="[^"]+"/', $table) === 6, 'Sortable headings offer help without a class column');
check(str_contains($table, 'aria-sort="descending"') && str_contains($table, 'reverse=1'), 'Active sort toggles direction');
$asc_table = (string) request('/library/?sort=copies&reverse=1&view=table');
check(str_contains($asc_table, 'aria-sort="ascending"') && str_contains($asc_table, 'sort=copies'), 'Copies sort can be reversed');
$one_class = (string) request('/library/?class=mage&view=table');
check(!str_contains($one_class, 'hscl-table__class') && !str_contains($one_class, 'hscl-crest'), 'With a class filter the class column is dropped');
$search = (string) request('/library/?q=' . rawurlencode('абисс'));
check(1 === substr_count($search, 'class="hscl-card"') && str_contains($search, 'Абиссиан'), 'Search by Russian name, case-insensitive');
check(str_contains((string) request('/library/?q=Ebyssian'), 'Абиссиан'), 'Search by English name');
check(str_contains((string) request('/library/?q=' . rawurlencode('ДРАКОНЫ ПОЛУЧАЮТ')), 'Абиссиан'), 'Search in card text');
$chunks = [];
foreach (HS_Card_Library_Snapshot::manifest(HS_Card_Library_Snapshot::CARDS_OPTION)['chunks'] as $chunk) {
    $chunks[$chunk[0]] = $chunk[1];
}
$read_chunks = static fn(): array => array_values(array_unique(array_filter(array_map(static fn($name) => preg_replace('/_[ts]$/', '', $name), $GLOBALS['reads']), static fn($name) => isset($chunks[$name]))));
$reads = [];
request('/library/?class=mage');
check([] === array_filter($reads, static fn($name) => 1 === preg_match('/_[ts]$/', $name)), 'Lists read neither texts nor the search index');
check([] === array_filter($read_chunks(), static fn($name) => !str_starts_with($chunks[$name], 'std:')), 'The Standard list reads only Standard chunks');
$reads = [];
check(null === request('/library/nothing-1/'), 'Unknown dbf is a 404');
check([] === $read_chunks(), 'An unknown card reads the index and no chunk');
$reads = [];
check(null === request('/library/junk-slug/'), 'Junk slug is a 404');
check([] === array_filter($reads, static fn($name) => str_starts_with($name, 'hs_card_library_') && HS_Card_Library_Page::DISABLE_OPTION !== $name), 'A junk slug reads no card data: ' . json_encode($reads));
$reads = [];
$before_card = count($requests);
$card = (string) request('/library/ebyssian-122871/');
check([] === array_filter($read_chunks(), static fn($name) => 'std:HUNTER' !== $chunks[$name]), 'A card page reads only its class chunks: ' . json_encode(array_map(static fn($name) => $chunks[$name], $read_chunks())));
check(str_contains($card, '<b>Боевой клич:</b>') && str_contains($card, 'Статистика в колодах') && str_contains($card, '<h3>Стандарт</h3>'), 'Card page text and statistics');
check(str_contains($card, 'Похожие карты Охотника') && str_contains($card, '/hearthstone-top-decks/oxotnik/'), 'Card page links to similar cards and class decks');
check(str_contains($card, '/uploads/art/test.jpg') && str_contains($card, '/render/latest/ruRU/256x/EX1_116t.png') && !str_contains($card, 'invalid.example') && !str_contains($card, '../../invalid'), 'Constructed art and validated related cards survive sync');
check(!str_contains($card, 'href="https://api.kolodahearthstone.com/') && str_contains($card, '<figure class="hscl-illustration" data-hs-lightbox>'), 'No outbound provider link on art');
check(str_contains($card, '34.0.1.12345') && str_contains($card, '01.12.2025') && str_contains($card, '/256x/EX1_001.png'), 'Patch history and generated cards');
check(1 === substr_count($card, 'class="hscl-gallery"') && !str_contains($card, 'Связанная карта EX1_'), 'One compact gallery without internal token IDs');
check(str_contains($card, 'VO_Play.wav?123abc') && str_contains($card, '<audio controls preload="none"') && str_contains($card, 'Signature.jpg?123abc'), 'Additional illustration and opt-in playback from trusted media URLs');
check(str_contains($card, 'class="hscl-extras"') && substr_count($card, '<details class="hscl-extra"') >= 2, 'Sounds and history share one disclosure bar');
preg_match_all('~hscl-related__art"><img src="([^"]+)~', $card, $banner_art);
check(count($banner_art[1]) >= 3 && count(array_unique($banner_art[1])) === count($banner_art[1]), 'Distinct art for every card banner');
check($before_card === count($requests), 'No provider call rendering the gallery');
HS_Card_Library_Sync::refresh_related();
$localized = (string) request('/library/ebyssian-122871/');
check(str_contains($localized, 'Дракончик') && str_contains($localized, 'Рывок') && !str_contains($localized, 'invalid.example'), 'Background enrichment supplies localized token details');
check(!str_contains($localized, "hscl-token-art") && str_contains($localized, "Эффекты и иллюстрации") && str_contains($localized, "/uploads/art/dragon.jpg") && !str_contains($localized, "/constructed-crops/dragon.jpg"), "Original art in the disclosure, no overlay thumbnails");
$cthun = (string) request('/library/c-thun-eye-of-the-empire-132339/');
check(str_contains($cthun, 'Око Империи') && !str_contains($cthun, 'Амитут'), 'Skip the formula in the real flavor field');
$transients['hscl_tokens_CATA_553']['next'] = 1;
$fail = ['/api/v1/constructed-cards/CATA_553'];
$before_generated = count($requests);
$generated = HS_Card_Library_Render_Card::gallery(['id' => 'CATA_553'], '{"generated":["EX1_116t"]}');
check(isset($transients['hscl_related_queue']['CATA_553']), 'Generated-only gallery schedules token refresh');
check(count($requests) === $before_generated && str_contains($generated, 'Дракончик') && str_contains($generated, 'Рывок') && str_contains($generated, '/uploads/art/dragon.jpg'), 'Generated-only gallery uses cached names, effects and art without provider calls');
HS_Card_Library_Sync::refresh_related();
$fail = [];
check(isset(HS_Card_Library_Sync::related('CATA_553')['EX1_116t']) && $transients['hscl_tokens_CATA_553']['next'] > time(), 'A failed refresh keeps good data and backs off');
check(str_contains($card, 'fetchpriority="high"'), 'Card art is the LCP image');
request('/library/ebyssian-122871/?rank=diamond');
check(!HS_Card_Library_Meta::indexable(), 'Other rank groups are noindex');
// A Wild-only vanilla card without statistics: a real page, kept out of the index and the sitemap.
$vanilla = null;
foreach (HS_Card_Library_Snapshot::cards() as $candidate) {
    if (!$candidate['std'] && empty($candidate['txt']) && !isset(HS_Card_Library_Snapshot::stats('wild')['rows'][$candidate['dbf']]) && !isset(HS_Card_Library_Snapshot::stats('standard')['rows'][$candidate['dbf']])) {
        $vanilla = $candidate;
        break;
    }
}
check(null !== $vanilla, 'Fixture has a vanilla card without statistics');
$html = (string) request(HS_Card_Library_Page::card_path($vanilla));
check(!str_contains($html, 'Статистика в колодах') && !HS_Card_Library_Meta::indexable(), 'No empty statistics section; thin page is noindex');
$bg = (string) request('/library/battlegrounds/');
check(str_contains($bg, 'Существа, которые сильнее всего улучшают место') || str_contains($bg, 'hscl-overview'), 'Battlegrounds overview');
check(!str_contains($bg, 'best-trinkets') && str_contains($bg, 'Все хрономальные существа</a>'), 'Timewarped picks replace the trinket section');
check(preg_match('/id="best-timewarped".*?class="hscl-card__name">Хрономальный компаньон<.*?Тир <b>D<.*?Место <b>4,22<.*?Выбирают <b>64,9%/su', $bg) === 1, 'Top pick, tier, placement and pick rate');
check(!str_contains((string) request($warpPath), 'data-minion='), 'Timewarped cards keep direct navigation');
$warps = (string) request($warpPath);
check(str_contains($warps, 'hscl-icons--tribe') && str_contains($warps, 'tribe-dragon.webp') && !str_contains($warps, '<select name="tribe"') && str_contains($warps, 'hscl-icons--tier') && str_contains($warps, 'Уровень таверны') && str_contains($warps, 'page=2'), 'Timewarped tribe icons, tier and pagination');
check(str_contains($warps, 'class="hscl-density"') && str_contains($warps, 'class="hscl-kinds"') && 1 === preg_match('#class="hscl-kinds".*?aria-current="page"[^>]*>Хрономальные существа<#su', $warps), 'Timewarped list keeps the density slider and its own kind tab');
check(!str_contains($warps, 'data-hs-lightbox') && !str_contains($warps, 'Открыть карту') && str_contains($warps, $warpCard) && 1 === preg_match('/Хрономы <b>\d+<\/b>/u', $warps), 'The whole timewarped card leads to its page; the price is one of its figures');
$filtered = (string) request($warpPath . '?q=' . rawurlencode('компаньон') . '&tier=5&tribe=dragon');
check(1 === substr_count($filtered, 'class="hscl-card"') && str_contains($filtered, $warpCard) && !HS_Card_Library_Meta::indexable() && 'https://hs-manacost.ru' . $warpPath === HS_Card_Library_Seo::canonical(''), 'Combined search and filters with clean canonical');
check(!str_contains((string) request($warpPath . '?tier=3'), $warpCard) && !str_contains((string) request($warpPath . '?tribe=mech'), $warpCard), 'Both filters exclude mismatched minions');
$detail = (string) request($warpCard);
check(str_contains($detail, 'Частота выбора') && str_contains($detail, 'Дракон') && str_contains($detail, '4 / 6') && str_contains($detail, 'Бурю') && str_contains($detail, 'data-hs-lightbox'), 'Minion facts, stats and art on the detail page');
check(str_contains($detail, 'class="hscl-neighbours"') && !str_contains($detail, 'hscl-density'), 'A card page has neighbours and no density slider');
$minions = (string) request('/library/battlegrounds/minions/');
check(str_contains($minions, 'tribe-beast.webp') && !str_contains($minions, '<select name="tribe"') && str_contains($minions, '/tier1.webp'), 'Local tribe and tier pictures');
check(str_contains((string) request('/library/battlegrounds/minions/?tribe=beast'), '<input type="hidden" name="tribe" value="beast">'), 'Tribe survives form submission');
check(1 === preg_match('~<h2 class="hscl-tier"><img [^>]+/tier1.webp"[^>]*>Уровень таверны 1</h2>~u', $minions), 'Minions grouped by tavern tier with a badge');
$seen = [];
foreach ([[3], [3, 5], [5], [5, 0]] as $index => $expected) {
    $sorted = (string) request($warpPath . '?sort=tier' . ($index ? '&page=' . ($index + 1) : ''));
    preg_match_all('~<h2 class="hscl-tier">(?:<img [^>]+>Уровень таверны (\d)|Без уровня)</h2>~u', $sorted, $headings);
    check(array_map('intval', $headings[1]) === $expected, 'Each page repeats the continuing tier and keeps unranked cards last');
    preg_match_all('~class="hscl-card__link" href="([^"]+)"~', $sorted, $links);
    check(count($links[1]) === ($index < 3 ? 48 : 20), 'Tier dividers do not consume card slots');
    $seen = array_merge($seen, $links[1]);
}
check(count(array_unique($seen)) === count($timewarped), 'No timewarped cards lost or repeated across pages');
$archive = (string) request('/library/battlegrounds/minions/?pool=archive');
check(str_contains($archive, 'aria-current="true">Архив<') && !HS_Card_Library_Meta::indexable(), 'Archive is a noindex filter');
$impact = (string) request('/library/battlegrounds/minions/?sort=impact');
check(!str_contains($impact, 'class="hscl-tier"'), 'Impact sort keeps a global ranking');
check(str_contains($impact, 'data-minion=') && !str_contains($impact, 'hscl-card__stats'), 'Impact ranking has comparisons instead of captions');
$listed = static function (string $html): array {
    preg_match_all('~<a class="hscl-card__link"[^>]*href="[^"]*-(\d+)/"~', $html, $links);
    $rows = HS_Card_Library_Snapshot::bg_stats('minion')['rows'];
    return array_values(array_filter(array_map(static fn($dbf) => $rows[(int) $dbf] ?? null, $links[1])));
};
$ranking = $listed($impact);
check(count($ranking) > 5 && $ranking[0]['place'] < $ranking[0]['without'], 'Impact order starts with a minion that improves the average place');
check(end($ranking)['place'] > end($ranking)['without'], 'Minions that worsen the place close the impact order');
$promoted = $listed(explode('id="best-timewarped"', explode('id="best-minions"', $bg)[1] ?? '')[0]);
check($promoted && !array_filter($promoted, static fn($row) => $row['place'] > $row['without']), 'The overview promotes only minions that improve the place');
$trinkets = (string) request('/library/battlegrounds/trinkets/');
check(!str_contains(HS_Card_Library_Meta::current()['description'], 'частота выбора'), 'Trinket listing description reflects the available filters');
check(!str_contains($trinkets, 'Выбирают <b>') && str_contains($trinkets, 'name="group"'), 'Trinkets omit pick rate but keep the group filter');
check(!str_contains($trinkets, '<option value="place"'), 'A statistic empty for every card is not offered as an order');
$trinket = array_values(array_filter(HS_Card_Library_Snapshot::bg_cards('trinket'), static fn($c) => isset(HS_Card_Library_Snapshot::bg_stats('trinket')['rows'][$c['dbf']])))[0];
$short = array_replace($trinket, ['name' => 'Приз', 'text' => '', 'pool' => true]);
$shortMeta = (new ReflectionMethod(HS_Card_Library_Meta::class, 'bg_card_meta'))->invoke(null, $short);
check(!preg_match('/статистик|среднее место/iu', $shortMeta['description']), 'Short trinket descriptions do not advertise statistics');
$html = (string) request(HS_Card_Library_Page::bg_card_path($trinket));
check(!str_contains($html, 'Частота выбора') && !str_contains($html, 'hscl-metrics'), 'Trinkets omit the entire statistics section');
$savedStats = $options[HS_Card_Library_Snapshot::BG_STATS_OPTION]['minion'];
$bothStats = $savedStats;
$bothStats['rows'][$minion['dbf']] = array_replace($bothStats['rows'][$minion['dbf']], ['impact'=>0.27, 'combat'=>41.6, 'pop'=>2.3]);
$bothStats['golden'][$minion['dbf']] = array_replace($bothStats['rows'][$minion['dbf']], ['impact'=>-0.06, 'combat'=>55.5, 'pop'=>0.3]);
$options[HS_Card_Library_Snapshot::BG_STATS_OPTION]['minion'] = $bothStats;
HS_Card_Library_Snapshot::forget();
$detail = explode('Похожие', strip_tags((string) request($bgpath)), 2)[0];
foreach (['+0,27', '41,6%', '2,3%', '−0,06', '55,5%', '0,3%'] as $value) {
    check(substr_count($detail, $value) === 1, 'Show each finish metric once: ' . $value);
}
check(str_contains($detail, 'Среднее место без него') && str_contains($detail, 'Партий с существом'), 'Keep additional minion statistics');
$options[HS_Card_Library_Snapshot::BG_STATS_OPTION]['minion'] = $savedStats;
HS_Card_Library_Snapshot::forget();
$bgcard = (string) request($bgpath);
check(str_contains($bgcard, 'Среднее место, когда существо взяли') && str_contains($bgcard, 'Уровень таверны'), 'Minion page statistics and facts');
check(str_contains($bgcard, '<dl class="hscl-metrics">') && !str_contains($bgcard, '<table'), 'Additional minion statistics use a definition list');
check(str_contains($bgcard, '/bgs/latest/ruRU/256x/BG_ICC_026t.png') && str_contains($bgcard, 'Золотая'), 'BG tokens and golden variant survive sync');
check(str_contains(HS_Card_Library_Meta::current()['description'], $minion['text']), 'Minion effect in SEO description');
check(str_contains($bgcard, 'Обычная ' . $minion['atk'] . '/' . $minion['hp']) && str_contains($bgcard, 'Золотая 6/8'), 'Compare both minion versions');
check(!str_contains($bgcard, 'Золотая версия') && !str_contains($bgcard, 'Атака / здоровье') && substr_count($bgcard, 'Призывает двух драконов.') === 1, 'No duplicate minion facts or golden effect');
check(str_contains($bgcard, 'Призывает двух драконов.') && !str_contains($bgcard, 'Summon two dragons.'), 'Localized golden minion stats and ability');
$finish = new ReflectionMethod(HS_Card_Library_Render_BG::class, 'version_row');
check('' === $finish->invoke(null, 'Золотая', '', '', []), 'Do not invent a golden finish');
$oneFinish = $finish->invoke(null, 'Золотая', '0/1', '<effect>', ['impact'=>0.0, 'combat'=>null, 'pop'=>12.3]);
check(str_contains($oneFinish, '0/1') && str_contains($oneFinish, '&lt;effect&gt;') && str_contains($oneFinish, '12,3%') && str_contains($oneFinish, 'Влияние на место 0') && !str_contains($oneFinish, 'Винрейт'), 'Keep zeroes, escape the effect and omit missing metrics');
check(1 === preg_match('~<figure class="hscl-detail__card"[^>]*><a [^>]+512x/[^>]+data-hs-lightbox[^>]*><img [^>]*srcset=~', $bgcard), 'Regular BG detail links to the larger picture');
// Snapshots keep provider codes until the next import, so both detail pages name them for the player.
$codes = json_encode(['terms' => 'Боевой клич, KEYWORD_RESILIENT, BACON_MISSION, ADJACENT_BUFF, UNKNOWN_CODE_9, Боевой клич'], JSON_UNESCAPED_UNICODE);
$bgFacts = (new ReflectionMethod(HS_Card_Library_Render_BG::class, 'facts'))->invoke(null, $minion, json_decode($codes, true));
check(str_contains($bgFacts, '<dt>Механики</dt><dd>Боевой клич, Стойкость, Цель</dd>'), 'Battlegrounds mechanics are named in Russian: ' . $bgFacts);
$cardFacts = (new ReflectionMethod(HS_Card_Library_Render_Card::class, 'facts_rows'))->invoke(null, $parsed_all[0]['card'], ['media' => $codes, 'artist' => ''], ['Набор', '']);
check('Боевой клич, Стойкость, Цель' === ($cardFacts['Механики'] ?? ''), 'Constructed mechanics are named in Russian');
$cardFacts = (new ReflectionMethod(HS_Card_Library_Render_Card::class, 'facts_rows'))->invoke(null, $parsed_all[0]['card'], ['media' => '{"terms":"UNKNOWN_CODE_9"}', 'artist' => ''], ['Набор', '']);
check(!isset($cardFacts['Механики']), 'Without a readable mechanic the row is left out');
$imported = json_decode(HS_Card_Library_Parse::media(['mechanics' => [['name_ru' => 'IMMUNE'], ['name_ru' => 'Рывок'], ['name_ru' => 'CHARGE']]], 'TEST_1'), true);
check('Неуязвимость, Рывок' === $imported['terms'], 'The import stores readable mechanics once');
$clip = new ReflectionMethod(HS_Card_Library_Meta::class, 'clip');
foreach (['повтор', 'аксессуар', 'маг'] as $word) {
    $prefix = str_repeat('а', 153) . ' ' . $word;
    check($clip->invoke(null, $prefix . ' продолжение') === $prefix . '…', 'UTF-8 description ending: ' . $word);
}
foreach ([$bgpath, '/library/ebyssian-122871/'] as $detailPath) {
    request($detailPath);
    $meta = HS_Card_Library_Meta::current();
    check(!str_contains($meta['title'], '№') && !str_contains($meta['description'], '№'), 'No numbers on unique names');
    $tag = '<meta name="description" content="' . esc_attr($meta['description']) . '">';
    check(str_contains(HS_Card_Library_Seo::social_head(''), $tag), 'Missing description supplied');
    check(substr_count(HS_Card_Library_Seo::social_head($tag), 'name="description"') === 1, 'No duplicate description');
}
$keys = 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/BG27_Anomaly_753.png';
$picture = HS_Card_Library_Render::image($keys, 'Ключи к победе', 256, 388, true, str_replace('256x', '512x', $keys));
check(str_contains($picture, 'normal_256.webp') && str_contains($picture, 'normal_512.webp') && str_contains($picture, ' 2x"'), 'Both densities of the missing anomaly');
check(str_contains((string) request('/library/?class=mage&cost=0'), 'Фильтры (2)'), 'Count includes zero mana');
// A single published variant map covers retained BG kinds and only ambiguous names.
$previous = $options;
unset($options[HS_Card_Library_Snapshot::BG_OPTION]);
HS_Card_Library_Snapshot::forget();
$variants = [];
foreach ([1, 1, 1, 1, 1, 1, 1, 2] as $idx => $level) {
    $variants[] = array_replace($minion, ['name' => 'Щупальце Озумата', 'tier' => $level, 'dbf' => 86227 + $idx]);
}
$job = HS_Card_Library_Build::add_bg(HS_Card_Library_Build::start(), 'minion', $variants);
check(HS_Card_Library_Build::commit_bg($job)[0], 'Variant snapshot published');
HS_Card_Library_Snapshot::forget();
$reads = [];
$headings = array_map([HS_Card_Library_Meta::class, 'card_heading'], $variants);
check(count(array_unique($headings)) === 8 && str_contains($headings[0], '№86227') && !str_contains($headings[7], '№'), 'Use level before number');
check(array_unique($reads) === [HS_Card_Library_Snapshot::BG_OPTION], 'Heading reads the manifest only');
$variantMeta = array_map(static fn($v) => HS_Card_Library_Meta::meta(['view' => 'bgcard', 'kind' => 'minions', 'dbf' => $v['dbf']]), $variants);
foreach (['title', 'description'] as $field) {
    check(count(array_unique(array_column($variantMeta, $field))) === 8, 'Different Ozumat variants have different ' . $field);
}
unset($options[HS_Card_Library_Snapshot::CARDS_OPTION]);
HS_Card_Library_Snapshot::forget();
$examples = [];
foreach (['CORE', 'LEGACY', 'LEGACY'] as $i => $code) {
    $examples[] = ['card' => ['dbf' => $i + 1, 'name' => 'Пример', 'id' => 'DEMO_' . $i, 'set' => $code,
        'type' => $i < 2 ? 'MINION' : 'SPELL', 'std' => true, 'class' => 'MAGE'], 'texts' => []];
}
$job = HS_Card_Library_Build::add_cards(HS_Card_Library_Build::start(), $examples);
check(HS_Card_Library_Build::commit_cards($job, 3, 3)[0], 'Publish constructed variants');
$published_manifest = $options[HS_Card_Library_Snapshot::CARDS_OPTION];
$retry = HS_Card_Library_Build::add_cards(HS_Card_Library_Build::start(), $examples);
$fail_read = [$retry['cards']['chunks'][0][0] => 2];
check([false, []] === HS_Card_Library_Build::commit_cards($retry, 3, 3), 'Reject failed variant read after settle');
check($published_manifest === $options[HS_Card_Library_Snapshot::CARDS_OPTION], 'Previous variants remain published');
unset($fail_read);
HS_Card_Library_Snapshot::forget();
$labels = array_map([HS_Card_Library_Meta::class, 'card_heading'], array_column($examples, 'card'));
check(count(array_unique($labels)) === 3 && !str_contains(implode('', $labels), '№'), 'Set and type distinguish variants without numbers');
$options = $previous;
HS_Card_Library_Snapshot::forget();
// Disabled switch.
$options[HS_Card_Library_Page::DISABLE_OPTION] = 1;
check(null === request('/library/'), 'Disabled library is not claimed');
check('disabled' === HS_Card_Library_Sync::run()['skipped'] && !isset($scheduled[HS_Card_Library_Sync::HOOK]), 'Disabled import unschedules itself');
unset($options[HS_Card_Library_Page::DISABLE_OPTION]);
$tree = require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-site-header/tree.php';
check(3 === substr_count(json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '"label":"Библиотека карт"') && in_array(['label' => 'Библиотека карт', 'url' => '/library/'], $tree['secondary'], true), 'Menu links under decks and Battlegrounds, and in the second row of the header');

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
HS_Card_Library_Snapshot::forget();

// ---------- Pages of a list in search ----------
foreach (['/library/' => ['Карты Стандарта Hearthstone', 'standard'], '/library/wild/' => ['Карты Вольного формата Hearthstone', 'wild'], $warpPath => ['Хрономальные существа Полей сражений', 'timewarped']] as $path => [$name, $kind]) {
    $cards = 'timewarped' === $kind ? array_filter(HS_Card_Library_Snapshot::bg_cards('timewarped'), static fn($c) => $c['pool']) : HS_Card_Library_Snapshot::cards($kind);
    $last = (int) ceil(count($cards) / HS_Card_Library_Page::PER_PAGE);
    check($last > 1, $path . ' has several pages');
    $html = (string) request($path . '?page=2');
    $meta = HS_Card_Library_Meta::current();
    check(HS_Card_Library_Meta::indexable() && !isset(robots()['noindex']), $path . ' page 2 is indexable');
    check('https://hs-manacost.ru' . $path . '?page=2' === HS_Card_Library_Seo::canonical(''), $path . ' page 2 is its own canonical');
    check($name . ' — страница 2 | Манакост' === $meta['title'] && mb_strlen($meta['title']) <= 65, 'Own title of page 2: ' . $meta['title']);
    check(str_starts_with($meta['description'], 'Страница 2 из ' . $last . '. ') && mb_strlen($meta['description']) <= 165, 'Own description of page 2: ' . $meta['description']);
    check(str_contains($html, 'href="https://hs-manacost.ru' . $path . '" rel="prev"'), 'The way back to page 1 is the clean address');
    preg_match('~class="hscl-card__link" href="([^"]+)"~', $html, $shown);
    $entity = (new ReflectionMethod(HS_Card_Library_Seo::class, 'main_entity'))->invoke(null, HS_Card_Library_Page::route(), HS_Card_Library_Seo::canonical(''), '', '');
    check('ItemList' === $entity['@type'] && $shown[1] === $entity['itemListElement'][0]['url'], 'The schema lists the cards of page 2');
    request($path . '?page=' . $last);
    check(HS_Card_Library_Meta::indexable(), 'The last page exists');
    foreach (['?page=' . ($last + 1), '?sort=name&page=2', '?q=a&page=2'] as $query) {
        request($path . $query);
        check(!HS_Card_Library_Meta::indexable() && isset(robots()['noindex']) && 'https://hs-manacost.ru' . $path === HS_Card_Library_Seo::canonical(''), $query . ' stays out of the index');
    }
}
request('/library/?page=2&utm_source=telegram');
check(HS_Card_Library_Meta::indexable() && 'https://hs-manacost.ru/library/?page=2' === HS_Card_Library_Seo::canonical(''), 'Campaign tags do not change the page');

// ---------- English names ----------
foreach (['/library/ebyssian-122871/' => 'Ebyssian', $bgpath => HS_Card_Library_Meta::english_name(HS_Card_Library_Snapshot::bg_card('minion', $minion['dbf']))] as $path => $english) {
    request($path);
    $meta = HS_Card_Library_Meta::current();
    check('' !== $english && str_contains($meta['title'], ' (' . $english . ') — ') && str_contains($meta['description'], '(' . $english . ')') && mb_strlen($meta['title']) <= 65, 'English name in the title: ' . $meta['title']);
    $entity = (new ReflectionMethod(HS_Card_Library_Seo::class, 'main_entity'))->invoke(null, HS_Card_Library_Page::route(), HS_Card_Library_Seo::canonical(''), '', '');
    check($english === $entity['alternateName'], 'English name in the schema');
}
$long = ['name' => str_repeat('Длинное имя ', 3) . 'карты', 'en' => str_repeat('Long name ', 4), 'dbf' => 0];
$title = (new ReflectionMethod(HS_Card_Library_Meta::class, 'card_title'))->invoke(null, $long, 'карта Hearthstone');
check(!str_contains($title, 'Long') && str_contains($title, 'Длинное') && mb_strlen($title) <= 65, 'A long English name gives way to the Russian one: ' . $title);
check('' === HS_Card_Library_Meta::english_name(['name' => 'Same', 'en' => 'Same']) && '' === HS_Card_Library_Meta::english_name(['name' => 'Имя', 'media' => 'broken']), 'No repeated or invented English name');

// ---------- Opening a card in place ----------
wp_styles()->registered['hs-decks-front'] = (object) ['src' => 'https://fixture.invalid/decks.css', 'ver' => '1.2'];
wp_scripts()->registered['hs-deck-picture'] = (object) ['src' => 'https://fixture.invalid/picture.js', 'ver' => '1.2'];
wp_scripts()->registered['hs-decks-front'] = (object) ['src' => 'https://fixture.invalid/decks.js', 'ver' => '1.2', 'extra' => []];
wp_scripts()->registered['hs-card-versions'] = (object) ['src' => 'https://fixture.invalid/versions.js', 'ver' => null];
wp_scripts()->registered['hs-decks-front']->extra['data'] = 'var hsDecks = {"ajax":"https:\/\/fixture.invalid\/a?b=1&c=\"2\""};';
$files = static fn(string $html): ?array => preg_match('/<div id="hscl-root" class="hscl-root" data-hscl-files="([^"]+)">/', $html, $m) ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR) : null;
check(null === $files((string) request('/library/')) && null === $files((string) request('/library/battlegrounds/minions/')), 'Lists name no extra files');
foreach (['/library/ebyssian-122871/', $bgpath] as $path) {
    $named = $files((string) request($path));
    check([['id' => 'hs-decks-front-css', 'url' => 'https://fixture.invalid/decks.css?ver=1.2']] === $named['styles'], 'A card page names its deck styles');
    check(['hs-deck-picture-js', 'hs-decks-front-js', 'hs-card-versions-js'] === array_column($named['scripts'], 'id') && ['hsDecks', ['ajax' => 'https://fixture.invalid/a?b=1&c="2"']] === $named['scripts'][1]['config'] && !isset($named['scripts'][0]['config']) && !isset($named['scripts'][2]['config']), 'Scripts keep their order and settings');
}
wp_scripts()->registered['hs-decks-front']->extra['data'] = 'var hsDecks = {"a":1}; alert(1); var other = {"b":2};';
check(!isset($files((string) request($bgpath))['scripts'][1]['config']), 'Only a plain settings object is passed on');
$GLOBALS['styles'] = $GLOBALS['scripts'] = null;
request('/library/');
check(['/feed/*', '/library/*'] === HS_Card_Library_Page::speculation(['/feed/*']), 'Library links are not prerendered on library pages');
HS_Card_Library_Page::forget();
check(['/feed/*'] === HS_Card_Library_Page::speculation(['/feed/*']), 'Other pages keep prerendering library links');

// ---------- Nothing but the card ----------
foreach (['/library/ebyssian-122871/', $bgpath, $warpCard] as $path) {
    $text = strip_tags((string) request($path));
    check(!str_contains($text, 'DBF ID') && !str_contains($text, 'ID карты') && !str_contains($text, 'Статус') && !str_contains($text, 'Карт в ряду'), $path . ' shows no internal numbers and no list controls');
    check(0 === preg_match('/[←→↗]/u', $text), $path . ' has no arrow signs');
}
check(!str_contains((string) request('/library/battlegrounds/'), 'hscl-density'), 'The overview has no list controls');

// ---------- Sitemap ----------
$_SERVER['REQUEST_URI'] = '/';
$xml = HS_Card_Library_Sitemap::sitemap_xml();
check(str_contains($xml, '<loc>https://hs-manacost.ru/library/ebyssian-122871/</loc>') && str_contains($xml, '<loc>https://hs-manacost.ru/library/battlegrounds/minions/</loc>'), 'Sitemap lists landings and cards');
check(str_contains($xml, $warpPath . '</loc>') && str_contains($xml, $warpCard . '</loc>'), 'Timewarped library and card in sitemap');
check(!str_contains($xml, HS_Card_Library_Page::card_path($vanilla) . '<'), 'Sitemap leaves out thin pages');
check(0 === preg_match('#<loc>[^<]*\?#', $xml), 'Sitemap has no filter addresses');
check(substr_count($xml, '<loc>') === count(HS_Card_Library_Sitemap::sitemap_urls()) && substr_count($xml, '<loc>') > 1000, 'Sitemap lists every indexable page');
check(str_contains(HS_Card_Library_Sitemap::robots_txt("User-agent: *\n", true), 'Sitemap: https://hs-manacost.ru/sitemap-library.xml'), 'robots.txt advertises the sitemap');
$mirror = true;
check(!str_contains(HS_Card_Library_Sitemap::robots_txt('', true), 'sitemap-library'), 'The mirror advertises no sitemap');
$mirror = false;
require __DIR__ . '/card-library/discovery.php';

// ---------- Related sections as picture tiles ----------
$html = (string) request('/library/');
check(str_contains($html, '<li><a href="https://hs-manacost.ru/library/battlegrounds/"><span class="hscl-related__art"><img src="https://fixture.invalid/wp-content/mu-plugins/hs-manacost-category-archive/art/battlegrounds-820.webp" width="480" height="240" alt=""'), 'Related sections are picture tiles');
$card = (string) request('/library/ebyssian-122871/');
check(str_contains($card, 'href="https://hs-manacost.ru/hearthstone-top-decks/oxotnik/"><span class="hscl-related__art"><img src="https://fixture.invalid/wp-content/mu-plugins/hs-manacost-category-archive/art/card-hunter.webp"'), 'Class decks show the class picture');
check(1 === preg_match('/<ul class="hs-alg-tiles hscl-tiles"><li data-hscl-art="[^"]+"><a class="hs-alg-tile[^"]*" href="https:\/\/hs-manacost\.ru\/library\/[a-z0-9-]+\/" data-card="[A-Z0-9_]+"><span class="hs-alg-tile__cost">\d+<\/span>/', $card), 'Similar cards are deck-list tiles leading to their pages');
foreach (array_unique(array_merge(...array_map(static fn($page) => (preg_match_all('#/wp-content/mu-plugins/([^"?, ]+\.webp)#', $page, $m) ? $m[1] : []), [$html, $card]))) as $file) {
    check(is_file(__DIR__ . '/../../wordpress/mu-plugins/' . $file), 'Picture exists: ' . $file);
}

// ---------- Card art served from the site ----------
// Pictures of the pages above were collected for the end of their requests: start from a clean queue.
HS_Card_Library_Art::enqueue();
unset($options['hs_card_library_art_queue'], $scheduled[HS_Card_Library_Art::HOOK]);
$art_fetched = [];
$html = (string) request('/library/');
preg_match('/<li class="hscl-card"[^>]*><a class="hscl-card__link" href="([^"]+)"><span class="hscl-card__art"><img src="([^"]+)"([^>]*)>/', $html, $first_art);
check(str_starts_with($first_art[2], 'https://api.kolodahearthstone.com/') && str_contains($first_art[3], 'data-fallback="https://hs-manacost.ru/?hs_tooltip_img=' . rawurlencode('https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/')), 'Before the art is stored a card shows the provider picture with the proxied render as its one fallback');
check(str_contains($first_art[3], 'onerror="') && str_contains(html_entity_decode($first_art[3]), "classList.add('is-broken')"), 'A picture that fails twice is hidden over its placeholder');
check(!str_contains($html, 'href="https://hs-manacost.ru/?hs_tooltip_img='), 'Grid links never point to the rate-limited proxy');
check(8 === substr_count($html, 'data-fallback="https://hs-manacost.ru/?hs_tooltip_img='), 'Only the first 8 pictures of a page may fall back to the rate-limited proxy: ' . substr_count($html, 'data-fallback='));
check(!isset($options['hs_card_library_art_queue']), 'Nothing is queued before the request ends');
HS_Card_Library_Art::enqueue();
$queue = $options['hs_card_library_art_queue'] ?? [];
check(48 === count($queue) && false === $autoload['hs_card_library_art_queue'] && isset($scheduled[HS_Card_Library_Art::HOOK]), 'The pictures a page showed are queued (not autoloaded) and the job is woken');
$detail_before_store = (string) request('/library/ebyssian-122871/');
check(1 === preg_match('/<figure class="hscl-detail__card"[^>]*><a class="hscl-card__zoom"[^>]*href="(https:\/\/art\.hearthstonejson\.com\/v1\/render\/latest\/ruRU\/512x\/[^"]+)"[^>]*data-hs-lightbox/', $detail_before_store) && !str_contains($detail_before_store, 'href="https://hs-manacost.ru/?hs_tooltip_img='), 'The card page lightbox opens the 512 px render from its source until it is stored, never a proxy link');
request('/library/?view=table');
HS_Card_Library_Art::enqueue();
$wild = HS_Card_Library_Snapshot::cards('wild');
$total = count($wild);
// The render of every card is missing upstream: the job falls back to the provider picture.
$art_status = ['/v1/render/' => 404];
$art_fetched = [];
// Other pages that print card tiles (the Arena modules) list their cards for the job.
add_filter('hs_card_tile_ids', static fn($ids) => array_merge($ids, ['TOY_ARENA_1', '../bad']));
$result = HS_Card_Library_Art::run(60);
check(in_array('https://art.hearthstonejson.com/v1/256x/TOY_ARENA_1.jpg', $art_fetched, true) && [] === array_filter($art_fetched, static fn($url) => str_contains($url, '../bad') || str_contains($url, '/bad.')), 'The job stores the tiles other modules list, and only valid card ids');
check(0 === $result['left'] && $result['stored'] >= 48 + $total, 'One pass stores the queue and the rest of the library: ' . json_encode($result));
check(in_array('https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/' . reset($wild)['id'] . '.png', $art_fetched, true) && [] === array_filter($art_fetched, static fn($url) => str_contains($url, 'hs_tooltip_img')), 'The job asks the render host first and never the rate-limited proxy');
check([] === ($options['hs_card_library_art_queue'] ?? []) && !empty($purged), 'The queue is empty and cached pages are dropped');
$html = (string) request('/library/');
preg_match('/<li class="hscl-card"[^>]*><a class="hscl-card__link" href="[^"]+"><span class="hscl-card__art"><img src="([^"]+)"([^>]*)>/', $html, $first_art);
check(1 === preg_match('#^https://fixture\.invalid/wp-content/uploads/hs-card-library/art/c/[0-9a-f]{2}/c[0-9a-f]{32}\.webp$#', $first_art[1]) && !str_contains($first_art[2], 'data-fallback'), 'A stored card is served from uploads without a fallback: ' . $first_art[1]);
$table = (string) request('/library/?view=table');
check(48 === preg_match_all('#<img class="hs-alg-tile__art" src="https://fixture\.invalid/wp-content/uploads/hs-card-library/art/u/[^"]+"[^>]+data-fallback="https://fixture\.invalid/wp-content/uploads/hs-card-library/art/t/#', $table), 'Table tiles come from uploads');
HS_Card_Library_Art::enqueue();
check(!isset($options['hs_card_library_art_queue']) || [] === $options['hs_card_library_art_queue'], 'A page of stored pictures queues nothing');
// A card whose pictures fail everywhere is remembered for a day and not fetched again.
$card_one = reset($wild);
$missing = ['id' => 'ZZZ_001', 'img' => 'https://api.kolodahearthstone.com/uploads/constructed-related/ZZZ_001.png?v=1'];
$art_status = ['ZZZ_001' => 404];
HS_Card_Library_Art::card($missing);
HS_Card_Library_Art::enqueue();
$art_fetched = [];
$result = HS_Card_Library_Art::run(60);
check(1 === $result['failed'] && 2 === count(array_filter($art_fetched, static fn($url) => str_contains($url, 'ZZZ_001'))), 'Both sources of a missing card are tried once');
HS_Card_Library_Art::card($missing);
HS_Card_Library_Art::enqueue();
$art_fetched = [];
HS_Card_Library_Art::run(60);
check([] === array_filter($art_fetched, static fn($url) => str_contains($url, 'ZZZ_001')), 'A recent failure is not fetched again');
// A picture larger than any card render is refused from its header, before anything decodes it.
$dir = $GLOBALS['uploads'] . '/huge';
check(false === HS_Card_Library_Art_Files::store($dir . '/x.webp', base64_decode('iVBORw0KGgoAAAANSUhEUgAAC7gAAAABCAAAAABrvLziAAAAGklEQVR4nO3BMQEAAADCoPVPbQ0PoAAAgHsDC7kAAfTKO28AAAAASUVORK5CYII='), null) && !is_file($dir . '/x.webp'), 'A 3000 px picture is refused before decoding');
check(false === HS_Card_Library_Art_Files::store($dir . '/y.webp', 'not a picture', null) && [] === glob($dir . '/{,.}*.{webp,png,jpg}', GLOB_BRACE), 'A broken body leaves no file and no temporary file');
// Queue entries are keyed by kind and hash: anything else is never fetched or written.
$options['hs_card_library_art_queue'] = ['../../evil' => ['https://art.hearthstonejson.com/v1/256x/EVIL.jpg'], 'tzz' => ['https://art.hearthstonejson.com/v1/256x/EVIL.jpg']];
$art_fetched = [];
HS_Card_Library_Art::run(60);
check([] === array_filter($art_fetched, static fn($url) => str_contains($url, 'EVIL')), 'Queue keys outside the key pattern are ignored');
$art_status = [];
// Cards drawn on solid black: the render of EDR_856 fills its corners, the provider's picture of it does not.
$picture = static function (bool $clear, int $mark): string {
    $image = imagecreatetruecolor(20, 30);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, $clear ? 127 : 0));
    imagefilledrectangle($image, 5, 8, 14, 29, imagecolorallocatealpha($image, $mark, 90, 60, 0));
    // The opaque renders of the host are clear in the lower right corner: only the upper ones tell them apart.
    imagesetpixel($image, 19, 29, imagecolorallocatealpha($image, 0, 0, 0, 120));
    ob_start();
    imagewebp($image, null, IMG_WEBP_LOSSLESS);
    return (string) ob_get_clean();
};
$black = $picture(false, 200);
$clear = $picture(true, 200);
check(HS_Card_Library_Art_Frames::opaque($black) && !HS_Card_Library_Art_Frames::opaque($clear) && !HS_Card_Library_Art_Frames::opaque('not a picture'), 'A card without transparent upper corners is recognised');
$stored_card = static fn(array $card): string => (string) file_get_contents(HS_Card_Library_Art::path(HS_Card_Library_Art::card_keys($card['id'], $card)[0]));
$fresh = ['id' => 'ZZZ_BLACK1', 'img' => 'https://api.kolodahearthstone.com/uploads/constructed-related/ZZZ_BLACK1.png?v=1'];
$art_body = ['/render/latest/ruRU/256x/ZZZ_BLACK1.png' => $black, '/constructed-related/ZZZ_BLACK1.png' => $clear];
HS_Card_Library_Art::card($fresh);
HS_Card_Library_Art::enqueue();
HS_Card_Library_Art::run(60);
check($clear === $stored_card($fresh), 'An opaque render gives way to the next source of the same card');
$lonely = ['id' => 'ZZZ_BLACK2', 'img' => 'https://api.kolodahearthstone.com/uploads/constructed-related/ZZZ_BLACK2.png?v=1'];
$art_body = ['/render/latest/ruRU/256x/ZZZ_BLACK2.png' => $black, '/constructed-related/ZZZ_BLACK2.png' => $picture(false, 100)];
HS_Card_Library_Art::card($lonely);
HS_Card_Library_Art::enqueue();
$result = HS_Card_Library_Art::run(60);
check($black === $stored_card($lonely) && 0 === $result['failed'], 'With no transparent source the first picture is kept: a card on black is better than none');
$zoom = HS_Card_Library_Art::big('ZZZ_BLACK3');
$art_body = ['/render/latest/ruRU/512x/ZZZ_BLACK3.png' => $black, '/constructed-related/ZZZ_BLACK3.png' => $clear];
HS_Card_Library_Art::url($zoom);
HS_Card_Library_Art::enqueue();
HS_Card_Library_Art::run(60);
check($clear === file_get_contents(HS_Card_Library_Art::path('u' . md5($zoom))), 'A full render alone in its job finds the provider picture of its card');
$board = 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/ZZZ_BLACK4.png';
$art_body = ['ZZZ_BLACK4' => $black];
$art_fetched = [];
HS_Card_Library_Art::url($board);
HS_Card_Library_Art::enqueue();
HS_Card_Library_Art::run(60);
check($black === file_get_contents(HS_Card_Library_Art::path('u' . md5($board))) && [$board] === array_values(array_filter($art_fetched, static fn($url) => str_contains($url, 'ZZZ_BLACK4'))), 'Pictures that are not whole cards may fill their rectangle');

// Pictures stored before that check: one pass over the library, in parts, then never again.
$state = $options['hs_card_library_art_frames'];
check(true === $state['over'] && false === $autoload['hs_card_library_art_frames'], 'The pass over the stored pictures ends and its mark is not autoloaded');
$old = reset($wild);
$old_file = HS_Card_Library_Art::path(HS_Card_Library_Art::card_keys($old['id'], $old)[0]);
$new_file = HS_Card_Library_Art::path(HS_Card_Library_Art::card_keys($old['id'], $old)[0], true);
file_put_contents($old_file, $black);
$provider = '/constructed-related/' . $old['id'] . '.png';
$art_body = [$provider => $clear];
$art_fetched = [];
HS_Card_Library_Art::run(60);
check([] === $art_fetched && !is_file($new_file), 'A finished pass reads and downloads nothing');
unset($options['hs_card_library_art_frames']);
$art_status = [$provider => 503];
unset($scheduled[HS_Card_Library_Art::HOOK]);
$result = HS_Card_Library_Art::run(60);
check(0 === $result['replaced'] && false === $options['hs_card_library_art_frames']['over'] && isset($scheduled[HS_Card_Library_Art::HOOK]) && !is_file($new_file), 'A silent provider stops the pass at the card and the job comes back');
$art_status = [];
$art_fetched = [];
$result = HS_Card_Library_Art::run(60);
check(1 === $result['replaced'] && $clear === file_get_contents($new_file) && $black === file_get_contents($old_file) && true === $options['hs_card_library_art_frames']['over'], 'The stored opaque card gets a transparent copy: ' . json_encode($result));
check(str_ends_with(HS_Card_Library_Art::card($old)[0], '-clear.webp') && ['https://api.kolodahearthstone.com/uploads' . $provider] === $art_fetched, 'Pages take the copy under its own name: browsers keep the old address for a year: ' . json_encode($art_fetched));
unset($options['hs_card_library_art_frames']);
unlink($new_file);
$art_status = [$provider => 503];
$waits = [];
for ($try = 0; $try < 3; $try++) {
    HS_Card_Library_Art::run(60);
    $waits[] = $options['hs_card_library_art_frames']['over'];
}
check([false, false, true] === $waits && true === $options['hs_card_library_art_frames']['over'] && !is_file($new_file), 'After three tries the pass goes on without the card: ' . json_encode($options['hs_card_library_art_frames']));
$art_status = [];
$result = HS_Card_Library_Art::run(60);
check(1 === $result['replaced'] && $clear === file_get_contents($new_file) && [] === $options['hs_card_library_art_frames']['later'], 'and asks about it again when the provider is back: ' . json_encode($options['hs_card_library_art_frames']));
$late = ['id' => 'ZZZ_BLACK5'];
$art_body = ['/render/latest/ruRU/256x/ZZZ_BLACK5.png' => $black, '/constructed-related/ZZZ_BLACK5.png' => $clear];
$art_status = ['/constructed-related/ZZZ_BLACK5.png' => 503];
HS_Card_Library_Art::card($late);
HS_Card_Library_Art::enqueue();
HS_Card_Library_Art::run(60);
check($black === $stored_card($late) && ['ZZZ_BLACK5'] === $options['hs_card_library_art_frames']['later'], 'A new card on black waits for the provider');
$art_status = [];
HS_Card_Library_Art::run(60);
check($clear === file_get_contents(HS_Card_Library_Art::path(HS_Card_Library_Art::card_keys('ZZZ_BLACK5', $late)[0], true)) && [] === $options['hs_card_library_art_frames']['later'], 'and gets its transparent picture on a later run');
$art_status = $art_body = [];

// Only art hosts are fetched.
check(['https://example.com/x.png', ''] === HS_Card_Library_Art::url('https://example.com/x.png'), 'Other hosts are left alone');

// Enable the shipped HQ index after exercising the legacy path in isolation.
require WPMU_PLUGIN_DIR . '/hs-card-library/renders.php';
$zoom = HS_Card_Library_Art::big('EDR_856');
$art_body = ['/render/latest/ruRU/512x/EDR_856.png' => $black, '/v1/renders/EDR_856/' => $clear, '/constructed-related/EDR_856.png' => $black];
unset($options['hs_card_library_art_miss']); // Earlier checks failed this very card.
HS_Card_Library_Art::url($zoom);
HS_Card_Library_Art::enqueue();
HS_Card_Library_Art::run(60);
check($clear === file_get_contents(HS_Card_Library_Art::path('u' . md5($zoom))), 'A render on black gives way to our picture before the provider');
$own = HS_Card_Renders::url('EDR_856', 512);
$queued = $options['hs_card_library_art_queue'] ?? [];
check([$own, ''] === HS_Card_Library_Art::url($own), 'Our own picture is used as it is');
HS_Card_Library_Art::enqueue();
check($queued === ($options['hs_card_library_art_queue'] ?? []), 'and is never copied into uploads');
$chain = [HS_Card_Library_Art::big('EDR_856'), 'https://api.kolodahearthstone.com/uploads/constructed-related/EDR_856.png'];
check([$chain[0], $chain[1], strtok($own, '#')] === HS_Card_Library_Art_Frames::with_provider($chain, 1) && [$chain[0], strtok($own, '#'), $chain[1]] === HS_Card_Library_Art_Frames::with_provider($chain, 0), 'Our picture follows the one just read');
$options['hs_card_library_art_frames'] = ['after' => 'ZZZ', 'over' => true, 'replaced' => 2, 'tries' => 0, 'later' => []];
HS_Card_Library_Art::run(60);
check('own' === $options['hs_card_library_art_frames']['sources'] && 0 === $options['hs_card_library_art_frames']['replaced'], 'A pass finished with the old sources starts again: ' . json_encode($options['hs_card_library_art_frames']));
$art_body = [];
$withPanel = (string) request('/library/battlegrounds/minions/');
check(preg_match('/data-minion="([^"]+)"/', $withPanel, $encodedPanel) === 1, 'Minion grid embeds comparison data');
$comparison = json_decode(html_entity_decode($encodedPanel[1], ENT_QUOTES), true);
check(isset($comparison['normal']['available'], $comparison['golden']['available'], $comparison['tokens']), 'Each minion exposes independent availability and tokens');
$hq = ['id' => 'VAC_446', 'img' => 'https://api.kolodahearthstone.com/uploads/test.png'];
[$src, $backup] = HS_Card_Library_Art::card($hq);
check(1 === preg_match('~^https://api.hs-manacost.ru/v1/renders/VAC_446/normal_256.webp[?]v=[a-f0-9]{12}#frame404$~D', $src) && $backup === $hq['img'], 'HQ with provider backup');
check(str_replace('_256.', '.', explode('#', $src, 2)[0]) === HS_Card_Library_Art::full($hq), 'Lightbox uses indexed full');
check(str_contains(HS_Card_Library_Render::preview($hq), 'data-image-raw="' . $backup . '"'), 'Table and related preview retain raw source');
$probe = card_library_sample( '/v1/battlegrounds/minions/stats', array() );
++$probe['meta']['count'];
check( null === HS_Card_Library_Parse_Bg::minion_stats( $probe ), 'Reject a truncated minion list' );
--$probe['meta']['count'];
$probe['data'][0]['golden'] = array_replace(
	$probe['data'][0]['normal'],
	array(
		'combat_winrate' => 61.1,
		'impact'         => 0,
		'popularity'     => 0.1,
	)
);
$probe['data'][0]['normal'] = null;
$probe['data'][1]['golden'] = null;
$nullable = HS_Card_Library_Parse_Bg::minion_stats( $probe );
check( isset( $nullable['rows'][ $probe['data'][1]['dbf_id'] ], $nullable['golden'][96758] ) && ! isset( $nullable['rows'][96758] ), 'A null finish keeps the opposite finish' );
$badFinish = $probe;
$badFinish['data'][1]['golden'] = 'bad';
check( null === HS_Card_Library_Parse_Bg::minion_stats( $badFinish ), 'Reject a malformed finish' );
$savedBg                    = $options[ HS_Card_Library_Snapshot::BG_STATS_OPTION ];
$options[ HS_Card_Library_Snapshot::BG_STATS_OPTION ]['minion'] = HS_Card_Library_Parse_Bg::minion_stats( $probe );
HS_Card_Library_Snapshot::forget();
$panel = HS_Card_Library_Snapshot::minion_panel(
	array(
		'dbf'  => 96758,
		'pool' => true,
	)
);
check( ! $panel['normal']['available'] && $panel['normal']['winrate'] === null && $panel['golden']['available'] && $panel['golden']['winrate'] === 61.1, 'Golden-only sample stays golden' );
$versions = new ReflectionMethod(HS_Card_Library_Render_BG::class, 'versions');
$sample = $versions->invoke(null, ['dbf'=>96758, 'pool'=>true, 'text'=>'Эффект'], ['premium'=>'6 / 8']);
check(str_contains($sample, 'Золотая 6/8') && substr_count($sample, '61,1%') === 1 && strpos($sample, '61,1%') > strpos($sample, 'Золотая'), 'Only golden row receives its combat rate');
check( str_contains( $panel['golden']['url'], 'TB_BaconUps_093/golden_512' ) && $panel['tokens'][0]['name'] === 'Домашняя кошка', 'Resolve nonstandard golden id and cat token' );
$options[ HS_Card_Library_Snapshot::BG_STATS_OPTION ] = $savedBg;
HS_Card_Library_Snapshot::forget();
check(str_contains(HS_Card_Renders::url('BG21_025'), '/BG21_025/normal_256.webp?v=') && str_contains(HS_Card_Renders::url('BG21_025_G', 512), '/BG21_025_G/golden_512.webp?v=') && '' === HS_Card_Renders::url('../VAC_446'), 'BG normal, golden and invalid ID');
foreach (['golden' => 'VAC_446', 'signature' => 'EDR_856', 'diamond' => 'VAC_446'] as $finish => $card) {
    check(1 === preg_match('~^https://api.hs-manacost.ru/v1/renders/' . $card . '/' . $finish . '_512.webp[?]v=[a-f0-9]{12}$~D', HS_Card_Renders::url($card, 512, $finish)), 'Finish ' . $finish);
}
check('' === HS_Card_Renders::url('EDR_856', 512, 'diamond') && '' === HS_Card_Renders::url('../VAC_446', 512, 'golden') && '' === HS_Card_Renders::url('VAC_446', 512, 'other'), 'Missing finish, invalid id and unknown kind');
check(HS_Card_Library_Art::card(['id'=>'ZZZ_NOT_RENDERED','img'=>$hq['img']])[0] === $hq['img'], 'Unknown card keeps provider');
check(HS_Card_Renders::from_image(HS_Card_Library_Art::RENDER . 'VAC_446.png') === $src, 'Tooltip lookup');
check(HS_Card_Renders::from_image('https://api.kolodahearthstone.com/uploads/constructed-related/VAC_446.png?v=2026-10-11%2016%3A26%3A40') === $src, 'Synced tooltip lookup');
check('' === HS_Card_Renders::from_image('https://invalid.example/VAC_446.png'), 'Only known paths');

rebuild_due();
$extraRows = $events;
$extraResponse = ['response'=>['code'=>503]];
$attempt = HS_Card_Library_Sync::run();
check(!$attempt['completed'] && $attempt['failed'] && !HS_Card_Library_Snapshot::card(132663), 'Keep old catalog during outage');
unset($extraResponse);
check(HS_Card_Library_Sync::run()['completed'], 'Retry completes');
foreach (['standard','wild'] as $mode) {
    $resultIds = array_column(HS_Card_Library_Snapshot::cards($mode), 'id');
    foreach ($events as $event) {
        check(in_array($event['id'], $resultIds, true), 'Missing EVENT in ' . $mode);
    }
}
check(str_contains(request('/library/?q=' . rawurlencode('Чародейская')), 'Чародейская печать'), 'Arcane Seal in search');
request(HS_Card_Library_Page::card_path(HS_Card_Library_Snapshot::card(132663)));
$tags = HS_Card_Library_Seo::social([]);
$preview = explode('#', HS_Card_Renders::url('BE_EVENT_106', 512), 2)[0];
check($preview !== '' && !str_contains($preview, '#') && $tags['og:image'] === $preview && $tags['twitter:image'] === $preview, 'Same clean indexed render on both networks');
check($tags['og:image:width'] === '512' && $tags['og:image:height'] === '776' && $tags['og:image:alt'] === 'Чародейская печать — карта Hearthstone на Манакост', 'Actual dimensions and card name');
$head = HS_Card_Library_Seo::social_head('<meta property="og:image" content="old">');
check(substr_count($head, $preview) === 2 && str_contains($head, 'property="og:image:height" content="776"'), 'Complete partial head');
$entity = (new ReflectionMethod(HS_Card_Library_Seo::class, 'main_entity'))->invoke(null, HS_Card_Library_Page::route(), $tags['og:url'], $preview, $tags['og:description']);
check($entity['@type'] === 'Thing' && $entity['@id'] === $entity['url'].'#card' && $entity['image'] === $preview && $entity['name'] === 'Чародейская печать' && $entity['description'] !== '', 'Stable card schema');
$picker = new ReflectionMethod(HS_Card_Library_Meta::class, 'card_preview');
check(null === $picker->invoke(null, ['id'=>'ZZZ_NOT_RENDERED']), 'Unknown card keeps cover');
check($picker->invoke(null, ['id'=>'BG20_101', 'name'=>'Турбохряк'])[0] === explode('#', HS_Card_Renders::url('BG20_101', 512), 2)[0], 'BG preview');
$rawFrame404 = HS_Card_Renders::url('VAC_446', 512);
check(str_ends_with($rawFrame404, '#frame404'), 'Fixture render keeps #frame404 for CSS');
$cleanFrame404 = $picker->invoke(null, ['id'=>'VAC_446', 'name'=>'Тест']);
check(is_array($cleanFrame404) && !str_contains($cleanFrame404[0], '#') && $cleanFrame404[0] === explode('#', $rawFrame404, 2)[0], 'Card preview strips #frame404 from OG/schema URL');

echo "PASS\n";
