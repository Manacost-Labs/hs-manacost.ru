<?php
// Archetypes section: payload validation, import job, routing, markup, SEO and sitemap behind a fake provider.
declare(strict_types=1);

define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('ARRAY_A', 'ARRAY_A');

$options = [];
$autoload = [];
$transients = [];
$purged = [];
$scheduled = [];
$single = [];
$requests = [];
$down = false;

class WP_Error {
    public function __construct(public $code = '', public $message = '', public $data = []) {}
    public function get_error_code() { return $this->code; }
}
class WP_Term {
    public int $count = 1;
    public function __construct(public int $term_id = 0, public string $name = '', public string $slug = '') {}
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
// The real client's request rules under another name: the fake provider refuses what the client would refuse.
eval('?>' . str_replace('final class Manacost_Koloda_API {', 'final class Manacost_Koloda_API_Rules {', (string) file_get_contents(__DIR__ . '/../../wordpress/mu-plugins/manacost-koloda-api.php')));
final class Manacost_Koloda_API {
    public static array $files = [];
    public static function get(string $path, array $query = [], int $keep = 86400) {
        $GLOBALS['requests'][] = [$path, $query];
        $rules = static fn(string $name, ...$args): bool => (new ReflectionMethod('Manacost_Koloda_API_Rules', $name))->invoke(null, ...$args);
        if (!$rules('valid_path', $path) || !$rules('valid_query', $query, $path)) {
            return new WP_Error('koloda_invalid_request');
        }
        if ($GLOBALS['down']) {
            return new WP_Error('koloda_unavailable');
        }
        $body = self::answer($path, $query);
        return $body instanceof WP_Error ? $body : ['data' => $body, 'fetched_at' => time(), 'stale' => false, 'error' => null];
    }
    private static function answer(string $path, array $query) {
        $dir = __DIR__ . '/archetypes/';
        if ('/v1/hsguru/archetypes' === $path) {
            if (isset($query['period'])) {
                return self::$files['fallback-' . $query['format'] . '-' . $query['period']] ?? new WP_Error('missing');
            }
            check(!isset($query['has_decks']), 'Current stats must not require published decks');
            $body = self::$files['catalog-' . $query['format']] ??= json_decode((string) file_get_contents($dir . 'catalog-' . $query['format'] . '.json'), true);
            if ((int) $query['offset'] > 0) {
                $body['data'] = [];
            }
            return $body;
        }
        if ('/v1/hsguru/mulligan/coverage' === $path) { return ['data'=>['coverage'=>self::$files['coverage'] ?? []]]; }
        if (str_starts_with($path, '/v1/hsguru/mulligan')) {
            $key = $query['format'] . ':' . rawurldecode($query['archetype'] ?? '');
            $reports = self::$files['mulligan'][$key] ?? [];
            if (str_ends_with($path, '/slices')) {
                return ['data' => array_values($reports)];
            }
            return isset($reports[$query['coin']]) ? ['data' => $reports[$query['coin']]] : new WP_Error('missing');
        }
        if ('/v1/hsguru/meta' === $path) {
            $body = self::$files['meta-' . $query['format']] ??= json_decode((string) file_get_contents($dir . 'meta-' . $query['format'] . '.json'), true);
            $body['data']['rank'] = $query['rank'];
            $body['data']['period'] = $query['period'];
            if ('top_legend' === $query['rank']) {
                // A thin top bracket: only the five most played archetypes.
                usort($body['data']['items'], static fn($a, $b) => $b['games'] <=> $a['games']);
                $body['data']['items'] = array_slice($body['data']['items'], 0, 5);
            }
            if ('past_day' === $query['period'] && 'wild' === $query['format']) {
                $body['data']['items'] = [];
            }
            return $body;
        }
        if ('/v1/hsguru/archetypes/history' === $path) {
            return self::$files['history'] ??= json_decode((string) file_get_contents($dir . 'history.json'), true);
        }
        if ('/v1/hsguru/archetypes/analysis' === $path) {
            return 'wild' === $query['format'] ? new WP_Error('koloda_http_404') : (self::$files['analysis'] ??= json_decode((string) file_get_contents($dir . 'analysis.json'), true));
        }
        if ('/v1/constructed/decks' === $path) {
            return self::$files['examples'] ?? new WP_Error('koloda_http_404');
        }
        if (str_starts_with($path, '/api/v1/constructed-cards/by-dbf/')) {
            $cards = self::$files['cards'] ??= json_decode((string) file_get_contents($dir . 'cards.json'), true);
            $card = $cards[substr($path, strlen('/api/v1/constructed-cards/by-dbf/'))] ?? null;
            if (null !== $card && 254 === (int) $card['dbf']) {
                // As on production: the API lacks this Russian name; the site card dictionary has it.
                $card['name']['ru'] = '';
            }
            return null === $card ? new WP_Error('koloda_http_404') : ['data' => $card];
        }
        if (preg_match('#^/datasets/hsguru_matchups_(legend|wild_legend)$#', $path, $match)) {
            return self::$files['matchups-' . $match[1]] ??= json_decode((string) file_get_contents($dir . ('legend' === $match[1] ? 'matchups-standard' : 'matchups-wild') . '.json'), true);
        }
        return new WP_Error('koloda_http_404');
    }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_option($key, $default = false) { $GLOBALS['option_reads'][$key] = ($GLOBALS['option_reads'][$key] ?? 0) + 1; return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['writes'][] = $key; $GLOBALS['options'][$key] = $value; $GLOBALS['autoload'][$key] = $autoload; return true; }
function delete_option($key) { unset($GLOBALS['options'][$key]); return true; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transient_ttl'][$key] = $ttl; $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function add_filter($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook][] = $callback; $GLOBALS['priorities'][$hook][] = $args[0] ?? 10; return true; }
function add_action($hook, $callback, ...$args) { return add_filter($hook, $callback, ...$args); }
function apply_filters($hook, $value, ...$args) { foreach ($GLOBALS['hooks'][$hook] ?? [] as $callback) { $value = $callback($value, ...$args); } return $value; }
function do_action($hook, ...$args) { $GLOBALS['actions'][$hook][] = $args; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($url) { return preg_match('#^(https://|/|\#)#', (string) $url) ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8') : ''; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function home_url($path = '') { return ($GLOBALS['host'] ?? 'https://hs-manacost.ru') . $path; }
function plugin_dir_url($file) { return 'https://fixture.invalid/wp-content/mu-plugins/' . basename(dirname($file)) . '/'; }
// As WordPress: values go in as given, the caller encodes them.
function add_query_arg($args, $url) { return $url . '?' . implode('&', array_map(static fn($key, $value) => $key . '=' . $value, array_keys($args), $args)); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_strip_all_tags($text) { return trim(strip_tags((string) $text)); }
function wp_unslash($value) { return $value; }
function sanitize_text_field($text) { return trim((string) preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string) $text))); }
function wp_make_link_relative($url) { return (string) preg_replace('#^https?://[^/]+#', '', (string) $url); }
function status_header($code) { $GLOBALS['status'] = $code; }
function nocache_headers() { $GLOBALS['no_store'] = true; }
function taxonomy_exists($taxonomy) { return $taxonomy === 'deck_archetype' && !empty($GLOBALS['sitemap_terms']); }
function get_terms($args) { return $GLOBALS['sitemap_terms']; }
function get_term($id, $tax) { return $GLOBALS['sitemap_terms'][$id] ?? null; }
function get_term_link($term, $tax = '') { return home_url('/deck-archetype/' . $term->slug . '/'); }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_event($time, $recurrence, $hook) { $GLOBALS['scheduled'][$hook] = $time; $GLOBALS['recurrence'] = $recurrence; return true; }
function wp_schedule_single_event($time, $hook) { $GLOBALS['scheduled'][$hook] = $time; $GLOBALS['single'][] = $hook; return true; }
function wp_clear_scheduled_hook($hook) { unset($GLOBALS['scheduled'][$hook]); return 1; }
function rocket_clean_files($urls) { $GLOBALS['purged'][] = $urls; }
// Art downloads are refused by the network and recorded as misses; the art index is seeded directly.
$GLOBALS['uploads'] = ['error' => false, 'basedir' => '/nonexistent/uploads', 'baseurl' => 'https://fixture.invalid/wp-content/uploads'];
function wp_upload_dir($time = null, $create = true) { return $GLOBALS['uploads']; }
function wp_mkdir_p($dir) { return true; }
function set_url_scheme($url) { return $url; }
// The deck feed's card database knows the mana costs the card dictionary lacks.
add_filter('hs_decks_card_mana', static fn($map) => $map + [999999 => 7]);
/** Records every resize; $GLOBALS['broken_art'] names a file the editor cannot read. */
final class Fixture_Image_Editor {
    private int $width = 0;
    public function set_quality($quality) { return true; }
    public function resize($width, $height, $crop) { $this->width = $width; return true; }
    public function save($file, $mime) { $GLOBALS['resized'][] = [basename($file), $this->width, $mime]; return ['path' => $file]; }
}
function wp_get_image_editor($path) {
    $GLOBALS['tried_on_disk'] = ($GLOBALS['tried_on_disk'] ?? true) && isset($GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION]['files'][explode('-', basename($path))[0]]['tried']);
    return basename($path) === ($GLOBALS['broken_art'] ?? '') ? new WP_Error('invalid_image') : new Fixture_Image_Editor();
}
function wp_safe_remote_get($url, $args = []) { if (isset($GLOBALS['github']) && str_contains($url, 'github')) {
        $GLOBALS['fetches'][] = $url;
        check($args['redirection'] === 0 && $args['timeout'] <= 4 && $args['limit_response_size'] <= 262145, 'Bounded dictionary download');
        return $GLOBALS['github'][$url] ?? new WP_Error('missing');
    }
    $GLOBALS['downloads'][] = $url; return new WP_Error('http_request_blocked'); }
function wp_remote_retrieve_header($response, $header) { return $response[$header] ?? ''; }
function wp_remote_retrieve_body($response) { return is_array($response) ? $response['body'] : ''; }
function wp_remote_retrieve_response_code($response) { return is_array($response) ? $response['code'] : 0; }
// The site card tooltip dictionary, keyed by dbf and card id, as hs-smart-tooltip serves it.
function hs_smart_tooltip_get_dictionary($refresh = false) {
    $entry = ['img' => 'https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/EX1_169.png', 'rarity' => 'free', 'name' => 'Озарение'];
    return ['by_id' => ['254' => $entry, 'EX1_169' => $entry]];
}
final class Redirected extends RuntimeException {}
final class Manacost_Domain_Mirror {
    public static function is_mirror(): bool { return (bool) ($GLOBALS['mirror'] ?? false); }
}
final class Unified_HS_Archetype_Translations {
    public static function lookup($name) { return ["C'Thun Druid" => 'Друид К\'Туна', 'Ramp Druid' => 'Рамп Друид'][$name] ?? ''; }
}
final class HS_Category_Archive {
    public const ARTS = ['brann' => [1200, 400, 45], 'elise' => [1200, 400, 50]];
    public static function art(string $key, string $base): array {
        return ['kind' => str_starts_with($key, 'class-') ? 'class' : 'wide', 'src' => $base . 'art/' . $key . '-700.webp', 'srcset' => '', 'sizes' => '', 'width' => 700, 'height' => 233, 'focus' => 50];
    }
}
function wp_safe_redirect($location, $status = 302) { throw new Redirected($status . ' ' . $location); }
function get_post_type($id) { return 328131 === $id ? 'hs_deck' : 'post'; }
function get_post($id) {
    return (object) ['post_type' => get_post_type($id), 'post_title' => $GLOBALS['raw_title'] ?? 'Cannon Warrior'];
}
function get_post_status($id) { return $GLOBALS['deck_status'] ?? 'publish'; }
function is_admin() { return $GLOBALS['admin'] ?? false; }
function wp_doing_cron() { return $GLOBALS['cron'] ?? false; }
function get_post_meta($id, $key, $single = false) { return $GLOBALS['title_meta'][$id][$key] ?? ''; }
function wp_doing_ajax() { return $GLOBALS['ajax'] ?? false; }

function wp_json_file_decode($path, $options = []) {
    return json_decode(file_get_contents($path), $options['associative'] ?? false);
}
function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require __DIR__ . '/../../wordpress/mu-plugins/hs-card-tile.php';
foreach (['values', 'parse', 'data', 'names', 'matchups', 'assets', 'sync', 'render-parts', 'render-sections', 'render-detail', 'render', 'page', 'seo-sitemap', 'seo', 'links', 'decks-adapter'] as $file) {
    require __DIR__ . '/../../wordpress/mu-plugins/hs-archetypes/' . $file . '.php';
}
HS_Archetypes_Page::register();
HS_Archetypes_Labels::register();

// The same source title feeds the single deck H1, the public card, and image alt text.
check('Воин с Главным канониром' === apply_filters('the_title', 'Cannon Warrior', 328131), 'Published deck gets a complete Russian title');
check('Воин с Главным канониром' === apply_filters('post_title', 'Cannon Warrior', 328131, 'display'), 'The display field matches the deck heading');
check('Cannon Warrior' === apply_filters('post_title', 'Cannon Warrior', 328131, 'edit'), 'Only the public display field is translated');
check('Cannon Warrior' === apply_filters('the_title', 'Cannon Warrior', 5), 'Do not rename an article');
check('Cannon Warrior от MildreldHS' === apply_filters('the_title', 'Cannon Warrior от MildreldHS', 328131), 'Keep editorial wording');
$term = new WP_Term(13, 'Cannon Warrior', 'cannon-warrior');
$cron = true;
check('Cannon Warrior' === apply_filters('post_title', 'Cannon Warrior', 328131, 'display')
    && 'Cannon Warrior' === apply_filters('the_title', 'Cannon Warrior', 328131)
    && $term === apply_filters('get_the_terms', [$term], 328131, 'deck_archetype')[0], 'Cron needs the original deck title and term to persist translations');
unset($cron);
check($term === apply_filters('get_the_terms', [$term], 328131, 'deck_archetype')[0]
    && 'Cannon Warrior' === $term->name
    && 'Воин с Главным канониром' === apply_filters('hs_decks_related_archetype_name', $term->name),
    'Translate the related heading only, preserving terms for importers and matching');
foreach ([
    ['Cannon Warrior', 'Cannon Воин', 'Воин с Главным канониром'],
    ['Aggro DK', 'Агро ДК', 'Агро Рыцарь смерти'],
    ['Archmage Paladin', 'Чистый Паладин', 'Чистый Паладин'],
    ['Pure Paladin', 'Чистый Паладин', 'Чистый Паладин'],
] as [$source, $stored, $expected]) {
    $raw_title = $stored;
    $title_meta[328131] = ['_hs_english_title_source' => $source, '_hs_english_title_auto' => $stored];
    check($expected === apply_filters('the_title', $stored, 328131) && $expected === apply_filters('post_title', $stored, 328131, 'display'),
        'Translate a known stale automatic label only for its source');
    $title_meta[328131]['_hs_english_title_auto'] = 'Другой перевод';
    check($stored === apply_filters('the_title', $stored, 328131), 'Do not replace an editorial correction after automatic translation');
}
$raw_title = '777 Miracle Rogue';
unset($title_meta);
check('777 Миракл Разбойник' === apply_filters('the_title', $raw_title, 328131), 'Exact Morph keys can begin with digits');
$raw_title = 'Herald Shaman';
$title_meta[328131] = ['_hs_english_title_source' => 'STD Harold Shaman', '_hs_english_title_auto' => 'Шаман на возвещении'];
$card_label = apply_filters('hs_decks_card_title', $raw_title, 328131);
check($card_label === 'Шаман на возвещении'
    && $card_label === apply_filters('the_title', $raw_title, 328131)
    && $card_label === apply_filters('the_title', $card_label, 328131)
    && $card_label === apply_filters('post_title', $card_label, 328131, 'display'),
    'A translated card must not be translated again using obsolete automatic title metadata');
unset($title_meta, $raw_title);
// The archetype Morph found by the code names the deck, whatever the import guessed.
$morph_formats = ['standard' => 'Summoner Mage'];
add_filter('hs_morph_deck_identity', static fn($identity, $id = 0, $format = '') => 328131 === $id ? ($GLOBALS['morph_formats'][$format] ?? $identity) : $identity, 10, 3);
$raw_title = 'Маг с Бурей маны';
check('Манашторм Маг' === apply_filters('hs_decks_card_title', $raw_title, 328131)
    && 'Манашторм Маг' === apply_filters('the_title', $raw_title, 328131)
    && 'Манашторм Маг' === apply_filters('post_title', $raw_title, 328131, 'display'), 'The card, the heading and the page title of a deck use its Morph archetype');
check($raw_title === apply_filters('post_title', $raw_title, 328131, 'edit'), 'The stored title is not touched');
check('Summoner Mage' === HS_Archetypes_Labels::source(328131, $raw_title), 'Lists of player decks group by the same archetype');
$morph_formats = ['wild' => 'XL HL Shudder Shaman'];
$raw_title = 'Рено Шаман';
check('Ренатал Рено Дрыжеглот Шаман' === apply_filters('hs_decks_card_title', $raw_title, 328131), 'A Wild deck is named the same way');
$raw_title = 'Herald Shaman';
check('Ренатал Рено Дрыжеглот Шаман' === apply_filters('hs_decks_card_title', $raw_title, 328131), 'The code is more exact than an imported English name');
$title_meta[328131] = ['_hs_english_title_source' => 'Herald Shaman', '_hs_english_title_auto' => 'Шаман на возвещении'];
$raw_title = 'Шаман Манакоста';
check($raw_title === apply_filters('hs_decks_card_title', $raw_title, 328131), 'A title an editor wrote over the automatic one stays');
unset($title_meta);
$title_meta[328131] = ['_hide_from_feed' => '1'];
check($raw_title === apply_filters('hs_decks_card_title', $raw_title, 328131), 'A deck of an article keeps the name written there');
$title_meta[328131] = ['_hide_from_feed' => '0'];
check('Ренатал Рено Дрыжеглот Шаман' === apply_filters('hs_decks_card_title', $raw_title, 328131), 'A feed deck without the mark of a translation is named by its code');
unset($title_meta);
$morph_formats = ['standard' => 'Brand New Mage'];
check($raw_title === apply_filters('hs_decks_card_title', $raw_title, 328131), 'An archetype without a Russian name does not bring English to the card');
$morph_formats = [];
check($raw_title === apply_filters('hs_decks_card_title', $raw_title, 328131), 'Without an answer the saved title stays');
unset($raw_title);
$deck_status = 'draft';
check('Cannon Warrior' === apply_filters('the_title', 'Cannon Warrior', 328131), 'Leave drafts as written');
unset($deck_status);
$admin = true;
check('Cannon Warrior' === apply_filters('the_title', 'Cannon Warrior', 328131), 'Keep the editing title unchanged');
$ajax = true;
check('Воин с Главным канониром' === apply_filters('the_title', 'Cannon Warrior', 328131), 'The AJAX feed uses the same label');
unset($admin, $ajax);

function request(string $uri): array {
    global $wp_query;
    $GLOBALS['no_store'] = false;
    $_SERVER['REQUEST_URI'] = $uri;
    $query = parse_url($uri, PHP_URL_QUERY);
    $_SERVER['QUERY_STRING'] = is_string($query) ? $query : '';
    parse_str($_SERVER['QUERY_STRING'], $_GET);
    $wp_query = new WP_Query();
    $wp_query->vars = (array) HS_Archetypes_Page::request(['pagename' => 'archetypes']);
    if ('404' === ($wp_query->vars['error'] ?? '')) {
        $wp_query->is_404 = true;
    }
    HS_Archetypes_Page::forget();
    return $wp_query->vars;
}
function redirect_of(string $uri): string {
    request($uri);
    try {
        HS_Archetypes_Page::prepare();
    } catch (Redirected $redirect) {
        return $redirect->getMessage();
    }
    return '';
}
function page(string $uri): string {
    request($uri);
    HS_Archetypes_Page::prepare();
    return HS_Archetypes_Page::body();
}
function visible(string $html): string {
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
}

// --- Identity and validation -----------------------------------------------------------
check('c-thun-druid' === HS_Archetypes_Data::slug("C'Thun Druid"), 'Slugs keep the old addresses');
check('wild-deck' === HS_Archetypes_Data::slug('Wild') && !HS_Archetypes_Data::valid_slug('wild'), '«wild» is never an archetype slug');
check('demonhunter' === HS_Archetypes_Data::class_of('Void DH') && 'warlock' === HS_Archetypes_Data::class_of('Wallow Lock') && 'druid' === HS_Archetypes_Data::class_of('Anything', 'Druid'), 'Classes come from the deck class or the name');
$catalog = json_decode((string) file_get_contents(__DIR__ . '/archetypes/catalog-standard.json'), true);
$decoded = HS_Archetypes_Data::decode($catalog['data'][0]['decks'][0]['deck_code']);
check(null !== $decoded && 30 === array_sum(array_column($decoded['cards'], 1)), 'A deck code decodes to thirty cards');
check(null === HS_Archetypes_Data::decode('AAEC<script>') && null === HS_Archetypes_Data::decode('QUJDREVGR0g='), 'Garbage is not a deck');
$broken = $catalog;
$broken['data'][0]['archetype'] = str_repeat('x', 200);
$broken['data'][1]['games'] = -5;
$broken['data'][2]['winrate'] = 140;
$parsed = HS_Archetypes_Data::parse_catalog($broken, 'standard');
check(null !== $parsed && count($catalog['data']) - 2 === count($parsed['items']), 'Invalid rows are dropped');
check(null === $parsed['items'][HS_Archetypes_Data::slug($catalog['data'][2]['archetype'])]['wr'], 'An impossible winrate is unknown, not shown');
check(null === HS_Archetypes_Data::parse_catalog(['data' => []], 'standard') && null === HS_Archetypes_Data::parse_catalog($catalog, 'wild'), 'A payload without time or of another format is rejected');
$first = HS_Archetypes_Data::parse_catalog($catalog, 'standard')['items']['c-thun-druid'];
check('druid' === $first['class'] && count($first['decks']) <= HS_Archetypes_Data::DECKS && count($first['decks']) >= 3, 'Archetype keeps class and a few decks');
$analysis = HS_Archetypes_Data::parse_analysis(json_decode((string) file_get_contents(__DIR__ . '/archetypes/analysis.json'), true));
check(11 === count($analysis['classes']) && count($analysis['cards']) > 20, 'Analysis keeps class matchups and card statistics');
check(2 === $analysis['cards'][0]['cost'] && 'Spider Rider' === $analysis['cards'][0]['en'], 'The cost and name are read from the provider label');

// --- Import ----------------------------------------------------------------------------
HS_Archetypes_Sync::schedule();
check(isset($scheduled[HS_Archetypes_Sync::HOOK]) && 'hourly' === $recurrence, 'The import is booked hourly');
$stats = HS_Archetypes_Sync::run();
check(30 === $stats['updated'] && 4 === $stats['failed'], 'Both catalogues and every slice with data are imported; the four empty Wild day slices fail: ' . json_encode($stats));
$snapshot = HS_Archetypes_Data::snapshot();
check(14 === count($snapshot['formats']['standard']['items']) && 8 === count($snapshot['formats']['wild']['items']), 'Both catalogues are stored');
check(!isset($snapshot['slices']['wild:all:day']) && isset($snapshot['slices']['standard:top:patch']), 'An empty slice is not stored');
check(false === $autoload[HS_Archetypes_Data::OPTION] && false === $autoload[HS_Archetypes_Data::CARDS_OPTION], 'Index and cards are not autoloaded');
// Split storage: the index has list fields only; decks and terms live in one option per archetype, numbers in one per slice.
$index_items = $options[HS_Archetypes_Data::OPTION]['formats']['standard']['items'];
check(14 === count($index_items) && !isset($index_items['c-thun-druid']['decks']), 'The index holds no decks');
check(!empty($options[HS_Archetypes_Data::extra_option('standard', 'c-thun-druid')]['decks']) && false === $autoload[HS_Archetypes_Data::extra_option('standard', 'c-thun-druid')], 'Decks are in a non-autoloaded archetype option');
check(isset($options[HS_Archetypes_Data::slice_option('standard', 'top', 'patch')]['rows']) && !isset($options[HS_Archetypes_Data::slice_option('wild', 'all', 'day')]), 'Each slice has its own option; an empty one is not stored');
check(!isset($options['hs_archetypes_snapshot']), 'No combined snapshot option');
check('Друид К\'Туна' === $snapshot['formats']['standard']['items']['c-thun-druid']['name'], 'Russian names come from the site dictionary');
check(22 === $stats['details'], 'Every archetype gets its detail');
$detail = HS_Archetypes_Data::detail('standard', 'c-thun-druid');
check(null !== $detail['analysis'] && count($detail['history']) >= 3, 'Standard detail has analysis and history');
check(false === $autoload[HS_Archetypes_Data::detail_option('standard', 'c-thun-druid')], 'Details are not autoloaded');
check(null === HS_Archetypes_Data::detail('wild', array_key_first($snapshot['formats']['wild']['items']))['analysis'], 'Wild has no analysis');
// A batch of 150 from the API plus Innervate, named by the site card dictionary without a request.
check($stats['cards'] > 100 && $stats['cards'] <= 151 && $stats['backlog'] && isset($scheduled[HS_Archetypes_Sync::MORE_HOOK]), 'Cards are fetched in a bounded batch and a follow-up is booked');
check(!empty($purged), 'Cached pages are purged after an update');
check(is_int($stats['elapsed']) && 0 === $stats['art'] && true === $stats['art_left'], 'Runs report elapsed time and art; distinct portraits require another bounded batch');
// Matchups: per format the shares and stored archetypes, per archetype page its own row (non-autoloaded).
$matrix = HS_Archetypes_Matchups::get('standard');
$row    = HS_Archetypes_Matchups::row('standard', 'c-thun-druid');
check(null !== $matrix && 13 === count($row) && !isset($row["C'Thun Druid"]) && $matrix['pop']["C'Thun Druid"] > 0 && "C'Thun Druid" === $matrix['slugs']['c-thun-druid'] && !isset($matrix['rows']), 'The Standard matchups are stored, one row per archetype');
check(false === $autoload[HS_Archetypes_Matchups::PREFIX . 'standard'] && false === $autoload[HS_Archetypes_Matchups::PREFIX . 'wild'] && false === $autoload[HS_Archetypes_Matchups::row_option('standard', 'c-thun-druid')], 'Matchups are not autoloaded');
// A matrix stored before the split still serves its row until the next import.
$split = $GLOBALS['options'][HS_Archetypes_Matchups::row_option('standard', 'c-thun-druid')];
unset($GLOBALS['options'][HS_Archetypes_Matchups::row_option('standard', 'c-thun-druid')]);
$meta = $GLOBALS['options'][HS_Archetypes_Matchups::PREFIX . 'standard'];
$GLOBALS['options'][HS_Archetypes_Matchups::PREFIX . 'standard'] = ['fetched' => 1, 'checked' => 1, 'pop' => [], 'rows' => ["C'Thun Druid" => ['X' => 51.0]]];
check(['X' => 51.0] === HS_Archetypes_Matchups::row('standard', 'c-thun-druid', "C'Thun Druid"), 'A matrix of the old shape still serves its rows');
$GLOBALS['options'][HS_Archetypes_Matchups::PREFIX . 'standard'] = $meta;
$GLOBALS['options'][HS_Archetypes_Matchups::row_option('standard', 'c-thun-druid')] = $split;
check(null === HS_Archetypes_Matchups::parse(['data' => ['tables' => [['headers' => ['a', 'b'], 'rows' => [[1]]]]]]) && null === HS_Archetypes_Matchups::parse('x') && null === HS_Archetypes_Matchups::parse(['data' => []]), 'A short or broken matrix is refused');
$parsed = HS_Archetypes_Matchups::parse(['fetched_at' => '2026-12-14T00:00:00Z', 'data' => ['tables' => [['headers' => ['wr', 'name', 'A', 'B', 'C'], 'rows' => [['Popularity', '10%', '20%', '30%'], [50, 'A', '', 55.5, ''], [50, 'B', 44.5, '', 'x'], [50, 'C', 101, 50, '']]]]]]);
check(['A' => ['B' => 55.5], 'B' => ['A' => 44.5], 'C' => ['B' => 50.0]] === $parsed['rows'] && 20.0 === (float) $parsed['pop']['B'], 'Empty, invalid and out-of-range cells are skipped');
// A shared legendary and its reprint must not occupy three portraits across two formats.
$original_cards = HS_Archetypes_Data::cards();
HS_Archetypes_Data::save_cards([
    1 => ['EX_001', 'Дракон', 10, 'legendary'], 2 => ['CORE_EX_001', 'Дракон', 10, 'legendary'],
    3 => ['EX_002', 'Акула', 1, 'common'], 4 => ['EX_003', 'Волк', 2, 'common'],
]);
$portraits = ['formats' => [
    'standard' => ['items' => [
        'aggro' => ['name' => 'Агро', 'decks' => [['cards' => [[1, 1], [3, 2]]]]],
        'dragon' => ['name' => 'Дракон', 'decks' => [['cards' => [[1, 1]]]]],
    ]],
    'wild' => ['items' => ['wolves' => ['name' => 'Агро', 'decks' => [['cards' => [[2, 1], [4, 1]]]]]]],
]];
$expected_art = ['standard:aggro' => 'EX_002', 'standard:dragon' => 'EX_001', 'wild:wolves' => 'EX_003'];
check(HS_Archetypes_Assets::signatures($portraits) === $expected_art, 'Distinct deck portraits including reprints across both formats');
$portraits['formats']['standard']['items'] = array_reverse($portraits['formats']['standard']['items'], true);
check(HS_Archetypes_Assets::signatures($portraits) === $expected_art, 'Popularity order cannot change the portraits');
HS_Archetypes_Data::save_cards([1 => ['CORE_RLK_086', 'Ледяная Скорбь', 6, 'legendary'], 2 => ['TLC_433', 'Возрождение кошмара', 1, 'legendary']]);
$quest = ['formats' => ['standard' => ['items' => ['quest-dk' => ['name' => 'Квест ДК', 'decks' => [['cards' => [[1, 1], [2, 1]]], ['cards' => [[1, 1]]]]]]]]];
check(HS_Archetypes_Assets::signatures($quest) === ['standard:quest-dk' => 'TLC_433'], 'The quest represents the deck even when another legendary appears more often');
// Neither builds nor mulligan data: the art of the other format, then of the legendary the archetype is called after.
HS_Archetypes_Data::save_cards([
    1 => ['EX_001', 'Дракон', 10, 'legendary'], 2 => ['BE_004', 'Радж', 5, 'legendary'],
    3 => ['BE_784', "И'Шарадж, Гроза Титанов", 9, 'legendary'], 4 => ['AA_005', 'Охотник', 1, 'common'],
]);
$bare = ['formats' => [
    'standard' => ['items' => ['dragon' => ['name' => 'Без сборок'], 'y-shaarj' => ['name' => "И'Шарадж Охотник"], 'control' => ['name' => 'Контроль Воин'], 'xl-dragon' => ['name' => 'Большая колода']]],
    'wild' => ['items' => ['dragon' => ['name' => 'Без сборок', 'decks' => [['cards' => [[1, 1]]]]]]],
]];
check(HS_Archetypes_Assets::signatures($bare) === ['standard:dragon' => 'EX_001', 'standard:xl-dragon' => 'EX_001', 'standard:y-shaarj' => 'BE_784', 'wild:dragon' => 'EX_001'], 'An archetype without cards borrows art only from its other format, the deck it varies or its own name');
// The catalogue has no builds of it, the feed of the site does.
add_filter('hs_morph_archetype_cards', static fn($lists, $format, $name) => $GLOBALS['feed_builds'][$format . ':' . $name] ?? $lists);
$GLOBALS['feed_builds'] = ['standard:Control Warrior' => [[[4, 2], [2, 1]]]];
$bare['formats']['standard']['items']['control']['en'] = 'Control Warrior';
check('BE_004' === (HS_Archetypes_Assets::signatures($bare)['standard:control'] ?? null), 'An archetype without catalogue builds takes art from the decks of the feed');
unset($GLOBALS['feed_builds']);
HS_Archetypes_Data::save_cards($original_cards);
$art = $options[HS_Archetypes_Assets::ART_OPTION];
// Only C'Thun Druid has matching mulligan statistics. The rest depend on the card import.
check(false === $autoload[HS_Archetypes_Assets::ART_OPTION] && isset($art['sig']['standard:c-thun-druid'], $art['sig']['wild:shadow-priest']) && !in_array('GAME_005', $art['sig'], true), 'Archetypes get a signature card');
check(count($GLOBALS['downloads'] ?? []) >= 1 && count($GLOBALS['downloads']) <= 12 && [] === $art['files'] && count($art['miss']) === count($GLOBALS['downloads']), 'Art downloads are batched and a failed one is remembered');
check(str_starts_with($GLOBALS['downloads'][0], 'https://art.hearthstonejson.com/v1/512x/') && str_ends_with($GLOBALS['downloads'][0], '.jpg'), 'Art comes from the 512px card art, not the image proxy');
unset($scheduled[HS_Archetypes_Sync::MORE_HOOK]);
$runs = 0;
do {
    $more = HS_Archetypes_Sync::run(false);
    unset($scheduled[HS_Archetypes_Sync::MORE_HOOK]);
} while (($more['backlog'] || $more['art_left']) && ++$runs < 6);
check(!$more['backlog'] && count(HS_Archetypes_Data::cards()) > 400, 'Follow-up runs finish the card dictionary');
$art = $options[HS_Archetypes_Assets::ART_OPTION];
check(14 === count(array_filter(array_keys($art['sig']), static fn($key) => str_starts_with($key, 'standard:'))) && !in_array('GAME_005', $art['sig'], true), 'Every Standard deck has a portrait after the card dictionary is ready');
// A previous importer retained just three builds. The provider may keep the same timestamp for days.
$extra_key = HS_Archetypes_Data::extra_option('standard', 'c-thun-druid');
$complete = $options[$extra_key];
check(count($complete['decks']) > 3, 'Fixture includes more than three builds');
$options[$extra_key]['decks'] = array_slice($complete['decks'], 0, 3);
$limited = $options[$extra_key];
$options[$extra_key]['decks'] = array_reverse($limited['decks']);
check(0 === HS_Archetypes_Sync::run()['updated'] && $options[$extra_key]['decks'] === array_reverse($limited['decks']), 'A mismatched prefix is never replaced at equal time');
$options[$extra_key] = $limited;
$expanded = HS_Archetypes_Sync::run();
check(1 === $expanded['updated'] && $options[$extra_key] === $complete, 'The same snapshot extends the old three builds and preserves site links');
$purged = [];
$writes = [];
$again = HS_Archetypes_Sync::run();
check([] === $writes, 'An unchanged provider rewrites no option: ' . implode(', ', $writes));
check(0 === $again['updated'] && 30 === $again['unchanged'] && [] === $purged, 'An unchanged provider writes and purges nothing');
$paused = HS_Archetypes_Data::snapshot();
$counts = $again;
$args = [&$paused, &$counts, time()-60, 26];
(new ReflectionMethod(HS_Archetypes_Sync::class, 'import_lists'))->invokeArgs(null, $args);
check(26 === get_transient('hs_archetypes_next_slice'), 'Expired pass retains first pending slice');
$resumed = HS_Archetypes_Sync::run(false);
check(2 === $resumed['unchanged'] && 4 === $resumed['failed'] && false === get_transient('hs_archetypes_next_slice'), 'Resume final six Wild slices without repeating Standard');

$art = $GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION];
check([] === array_diff(array_keys($art['miss']), array_values($art['sig'])) && [] === array_diff(array_values($art['sig']), array_keys($art['miss'])), 'Misses are kept for used cards only and stop retries');
// The matrix keeps only archetypes with a page; a changed row purges that archetype's page only.
$names = array_column(array_merge(array_values(HS_Archetypes_Data::items('standard'))), 'en');
$matrix = HS_Archetypes_Matchups::get('standard');
check([] === array_diff(array_values($matrix['slugs']), $names) && [] === array_diff(array_keys($matrix['pop']), $names) && [] === array_diff(array_keys(HS_Archetypes_Matchups::row('standard', 'c-thun-druid')), $names), 'The stored matchups keep archetypes with a page only');
Manacost_Koloda_API::$files['matchups-legend']['data']['tables'][0]['rows'][1][3] = 12.3;
Manacost_Koloda_API::$files['matchups-legend']['data']['tables'][0]['rows'][] = [50, 'Unlisted Deck'] + array_fill(2, 20, 50);
$GLOBALS['options'][HS_Archetypes_Matchups::PREFIX . 'standard']['checked'] = 0;
$synced = HS_Archetypes_Assets::sync(HS_Archetypes_Data::snapshot(), time() + 5);
check(['/archetypes/c-thun-druid/'] === $synced['paths'] && !in_array('Unlisted Deck', HS_Archetypes_Matchups::get('standard')['slugs'], true) && 12.3 === HS_Archetypes_Matchups::row('standard', 'c-thun-druid')[Manacost_Koloda_API::$files['matchups-legend']['data']['tables'][0]['headers'][3]], 'A changed matchup row purges its own page only: ' . implode(', ', $synced['paths']));
// An archetype that leaves the catalogue loses its deck and detail options; the others keep theirs.
$gone_snapshot = HS_Archetypes_Data::snapshot();
$gone = array_key_last($gone_snapshot['formats']['standard']['items']);
check('c-thun-druid' !== $gone && isset($options[HS_Archetypes_Data::extra_option('standard', $gone)]), 'Every archetype has a deck option');
unset($gone_snapshot['formats']['standard']['items'][$gone]);
HS_Archetypes_Data::save($gone_snapshot);
check(!isset($options[HS_Archetypes_Data::extra_option('standard', $gone)]) && isset($options[HS_Archetypes_Data::extra_option('standard', 'c-thun-druid')]), 'A departed archetype loses its deck option');
check(null === HS_Archetypes_Data::item('standard', $gone) && 13 === count(HS_Archetypes_Data::items('standard')), 'A departed archetype leaves the index');
// Its matchup row goes at the next matrix import; the other rows stay.
$matchup_options = array_filter($GLOBALS['options'], static fn($key) => str_starts_with((string) $key, HS_Archetypes_Matchups::PREFIX), ARRAY_FILTER_USE_KEY);
$row_gone = array_key_last(array_diff_key(HS_Archetypes_Matchups::get('standard')['slugs'], ['c-thun-druid' => 1]));
$row_snapshot = HS_Archetypes_Data::snapshot();
unset($row_snapshot['formats']['standard']['items'][$row_gone]);
check(isset($GLOBALS['options'][HS_Archetypes_Matchups::row_option('standard', $row_gone)]), 'A departing archetype had a matchup row');
$GLOBALS['options'][HS_Archetypes_Matchups::PREFIX . 'standard']['checked'] = 0;
HS_Archetypes_Matchups::import('standard', $row_snapshot);
check(!isset($GLOBALS['options'][HS_Archetypes_Matchups::row_option('standard', $row_gone)]) && !isset(HS_Archetypes_Matchups::get('standard')['slugs'][$row_gone]) && [] !== HS_Archetypes_Matchups::row('standard', 'c-thun-druid'), 'A departed archetype loses its matchup row; the others keep theirs');
$GLOBALS['options'] = $matchup_options + $GLOBALS['options'];
// Art of a card no archetype uses any more stays a day, for cached feed cards and pages, then goes; a change
// of the art set rebuilds the feed cards.
$art_before = $GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION];
$GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION]['files']['OLD_CARD'] = ['at' => 1, 'avif' => false];
(new ReflectionProperty(HS_Archetypes_Assets::class, 'art'))->setValue(null, null);
HS_Archetypes_Assets::sync(HS_Archetypes_Data::snapshot(), time() - 1);
$kept = $GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION]['files']['OLD_CARD'] ?? null;
check(is_array($kept) && abs(time() - $kept['gone']) < 5, 'Unused art is kept for a day');
$hour_ago = time() - 3600;
$GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION]['files']['OLD_CARD']['gone'] = $hour_ago;
HS_Archetypes_Assets::sync(HS_Archetypes_Data::snapshot(), time() - 1);
check($hour_ago === ($GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION]['files']['OLD_CARD']['gone'] ?? null), 'Art gone an hour ago survives the next sync with its first unused time');
$GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION]['files']['OLD_CARD']['gone'] = time() - DAY_IN_SECONDS - 1;
HS_Archetypes_Assets::sync(HS_Archetypes_Data::snapshot(), time() - 1);
check(!isset($GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION]['files']['OLD_CARD']), 'Unused art goes after a day');
$GLOBALS['actions']['hs_archetypes_lookup_updated'] = [];
$GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION]['sig']['standard:c-thun-druid'] = 'OTHER_CARD';
HS_Archetypes_Assets::sync(HS_Archetypes_Data::snapshot(), time() - 1);
check([] !== $GLOBALS['actions']['hs_archetypes_lookup_updated'], 'A changed signature card rebuilds the feed cards');
$GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION] = $art_before;
(new ReflectionProperty(HS_Archetypes_Assets::class, 'art'))->setValue(null, null);
// The next import brings it back only when the provider refreshes: restore the stored data for the rest of the checks.
$gone_snapshot['formats']['standard']['items'][$gone] = $snapshot['formats']['standard']['items'][$gone];
HS_Archetypes_Data::save($gone_snapshot);
check(isset($options[HS_Archetypes_Data::extra_option('standard', $gone)]), 'A returning archetype gets its deck option back');
$down = true;
$failed = HS_Archetypes_Sync::run();
check(34 === $failed['failed'] && 14 === count(HS_Archetypes_Data::items('standard')), 'A provider outage keeps the stored data');
$down = false;
$transients['hs_archetypes_sync_lock'] = time();
check('locked' === HS_Archetypes_Sync::run()['skipped'], 'Parallel imports are refused');
unset($transients['hs_archetypes_sync_lock']);
foreach ($requests as [$path, $query]) {
    check(!str_contains(json_encode($query), 'limit=500') && (int) ($query['limit'] ?? 1) <= 100, 'Requests stay inside the client limits');
}

// --- Routing -----------------------------------------------------------------------------
check(in_array(20, $priorities['pre_handle_404'], true), 'pre_handle_404 runs after Newspaper (10)');
check('list' === request('/archetypes/')['hs_archetypes'] && 'standard' === request('/archetypes/')['hs_archetypes_format'], '/archetypes/ is the Standard list');
check('wild' === request('/archetypes/wild/')['hs_archetypes_format'] && 'list' === request('/archetypes/wild/')['hs_archetypes'], '/archetypes/wild/ is the Wild list');
check('detail' === request('/archetypes/c-thun-druid/')['hs_archetypes'], 'An archetype page');
$wild_slug = array_key_first(HS_Archetypes_Data::items('wild'));
check('detail' === request('/archetypes/wild/' . $wild_slug . '/')['hs_archetypes'] && 'wild' === request('/archetypes/wild/' . $wild_slug . '/')['hs_archetypes_format'], 'A Wild archetype page');
check(['error' => '404'] === request('/archetypes/no-such-deck/'), 'An unknown archetype is a 404');
check(['error' => '404'] === request('/archetypes/wild/wild/') && ['error' => '404'] === request('/archetypes/a/b/c/'), 'Other section paths are a 404');
check(['pagename' => 'archetypes'] === request('/archetypes-guide/') && ['pagename' => 'archetypes'] === request('/standard/assemble/'), 'Other paths are untouched');
$reads = $option_reads[HS_Archetypes_Page::DISABLE_OPTION] ?? 0;
request('/some-article/');
check($reads === ($option_reads[HS_Archetypes_Page::DISABLE_OPTION] ?? 0), 'Other pages never read the switch');
check('301 /archetypes/wild/' === redirect_of('/archetypes/wild'), 'The path without a slash redirects');
check('301 /archetypes/' === redirect_of('/Archetypes/') && '301 /archetypes/wild/' === redirect_of('/ARCHETYPES/Wild'), 'Any letter case redirects to the lowercase list');
check('301 /archetypes/c-thun-druid/?utm=1' === redirect_of('/Archetypes/C-Thun-Druid/?utm=1'), 'Any letter case redirects to the lowercase archetype page');
check(['error' => '404'] === request('/Archetypes/No-Such-Deck/'), 'An unknown archetype in any case is a 404');

// Bytes a request loads: lists read the index and one slice, an unknown slug only the index.
$loaded = static function (string $uri, bool $render): array {
    HS_Archetypes_Data::forget();
    $GLOBALS['option_reads'] = [];
    $render ? page($uri) : request($uri);
    $names = array_values(array_filter(array_keys($GLOBALS['option_reads']), static fn($name) => str_starts_with($name, 'hs_archetypes_') && isset($GLOBALS['options'][$name])));
    return [$names, array_sum(array_map(static fn($name) => strlen(serialize($GLOBALS['options'][$name])), $names))];
};
$all_bytes = array_sum(array_map(static fn($name) => strlen(serialize($options[$name])), array_filter(array_keys($options), static fn($name) => str_starts_with($name, 'hs_archetypes_'))));
[$names, $bytes] = $loaded('/archetypes/', true);
sort($names);
// The art index (signature card per archetype, file versions) is the only extra read: row thumbnails.
check([HS_Archetypes_Assets::ART_OPTION, HS_Archetypes_Data::OPTION, HS_Archetypes_Data::slice_option('standard', 'all', 'patch')] === $names && $bytes * 10 < $all_bytes, 'The list loads the index and its slice only: ' . implode(', ', $names) . " ($bytes of $all_bytes bytes)");
[$names, $bytes] = $loaded('/archetypes/no-such-deck/', false);
check([HS_Archetypes_Data::OPTION] === $names && $bytes * 20 < $all_bytes, 'An unknown slug loads only the index: ' . implode(', ', $names) . " ($bytes of $all_bytes bytes)");
[$names] = $loaded('/archetypes/c-thun-druid/', true);
check(in_array(HS_Archetypes_Data::extra_option('standard', 'c-thun-druid'), $names, true) && !in_array(HS_Archetypes_Data::extra_option('standard', $gone), $names, true) && !in_array(HS_Archetypes_Data::STATE_OPTION, $names, true), 'An archetype page loads its own decks only');
check('301 /archetypes/c-thun-druid/?utm=1' === redirect_of('/archetypes/c-thun-druid?utm=1'), 'Query strings survive the redirect');
check('301 /archetypes/' === redirect_of('/standard/archetypes/'), 'The old list address redirects');
check('301 /archetypes/wild/' === redirect_of('/standard/archetypes?format=wild'), 'The old Wild filter redirects');
check('301 /archetypes/wild/' === redirect_of('/standard/archetypes/wild/'), 'The old Wild list redirects');
check('301 /archetypes/?class=druid' === redirect_of('/standard/archetypes?format=standard&class=druid'), 'The old class filter is kept');
check('301 /archetypes/wild/' . $wild_slug . '/' === redirect_of('/standard/archetypes/wild/' . $wild_slug . '/') && '301 /archetypes/c-thun-druid/' === redirect_of('/standard/archetypes/standard/c-thun-druid'), 'Known old archetype addresses redirect');

// The deck feed shares the patch ranking. A class winner can be outside the overall five.
check(is_callable([HS_Archetypes_Data::class, 'leaders']), 'Deck feed ranking is available');
$leaders = HS_Archetypes_Data::leaders();
check(['chef-druid', 'zee-shaman', 'zee-c-thun-shaman', 'c-thun-druid', 'void-c-thun-dh'] === array_column($leaders['top'], 'slug'), 'Winrate ranking breaks ties by games');
check('chef-druid' === $leaders['by_class']['druid']['slug'] && 'https://hs-manacost.ru/archetypes/burn-mage/' === $leaders['by_class']['mage']['url'], 'Class winners have direct links');
check(str_contains(HS_Archetypes_Data::leaders('wild')['top'][0]['url'], '/archetypes/wild/'), 'Wild winners stay in Wild');
check([] === HS_Archetypes_Data::leaders('invalid')['top'], 'An unknown format returns no recommendations');
$history = $detail['history'];
$weekly = HS_Archetypes_Data::weekly_change($history);
check(1.5 === $weekly['wr'] && 17.1 === $weekly['pop'], 'Daily snapshots exactly seven UTC dates apart give percentage point changes');
$end = end($history);
$start = ['t' => $end['t'] - 7 * DAY_IN_SECONDS, 'games' => 10000, 'wr' => 61.0, 'pop' => null];
check([] === HS_Archetypes_Data::weekly_change([array_replace($start, ['t' => $start['t'] + DAY_IN_SECONDS]), $end]), 'No estimate across missing dates');
$fall = HS_Archetypes_Data::weekly_change([$start, $end]);
check(-4.0 === $fall['wr'] && !isset($fall['pop']), 'Falling winrate is signed and missing popularity stays unknown');
check($weekly === $index_items['c-thun-druid']['weekly'], 'Import projects the comparison into the existing list index');
check(empty($index_items['chef-druid']['weekly']), 'A history for another archetype cannot supply a trend');
$modified = $snapshot;
$modified['formats']['standard']['items']['chef-druid']['weekly'] = $fall;
$modified['slices']['standard:all:patch']['rows']['chef-druid']['games'] = 999;
$modified['slices']['standard:all:patch']['rows']['zee-shaman']['wr'] = null;
HS_Archetypes_Data::save($modified);
check(1 === preg_match('#</a><small class="hs-arch-phone">[\d\x{A0}]+\x{A0}игр[аы]?(?: · [\d,]+\x{A0}хода)?(?: · [\d,]+\x{A0}мин)?</small></th>#u', page('/archetypes/')), 'A phone reads games, turns and minutes under the name');
check(!str_contains(page('/archetypes/'), 'hs-arch-overview') && !str_contains(page('/archetypes/'), 'Лидеры по винрейту'), 'The list stays free of SEO overview prose');
check('zee-c-thun-shaman' === HS_Archetypes_Data::leaders()['top'][0]['slug'], 'Small samples and unknown winrates cannot lead');
HS_Archetypes_Data::save($snapshot);

// A new catalogue can arrive while the statistics request still fails.
$rollover = $snapshot;
$rollover['formats']['standard']['patch'] = 'patch_38.0';
$rollover['slices']['standard:all:patch']['rows']['chef-druid']['wr'] = 99.9;
HS_Archetypes_Data::save($rollover);
check(!in_array(99.9, array_column(HS_Archetypes_Data::leaders()['top'], 'wr'), true), 'Deck leaders ignore the previous patch');
check(!str_contains(page('/archetypes/'), '99,9'), 'The table ignores the previous patch');
check(!str_contains(page('/archetypes/'), '?rank=top') && str_contains(page('/archetypes/'), '?period=day'), 'Hide obsolete patch ranks but keep daily filters');
$rollover['slices']['standard:all:patch']['period'] = 'patch_38.0';
HS_Archetypes_Data::save($rollover);
check(99.9 === HS_Archetypes_Data::leaders()['top'][0]['wr'] && str_contains(page('/archetypes/'), '99,9'), 'A matching refresh restores the new statistics');
HS_Archetypes_Data::save($snapshot);

// --- Lists --------------------------------------------------------------------------------
$html = page('/archetypes/');
check(!str_contains($html, 'hs-arch-overview') && !str_contains($html, 'Мета за период'), 'No SEO overview block on Standard list');
check(!str_contains(page('/archetypes/wild/'), 'hs-arch-overview') && !str_contains(page('/archetypes/wild/'), 'Мета за период'), 'No SEO overview block on Wild list');
// viewJobs needs matching child tags to replace only changed parts on a rank switch.
$viewTags = static function (string $markup): array {
    $document = new DOMDocument();
    $document->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    $children = (new DOMXPath($document))->query('//*[@class="hs-arch-view"]/*');
    return array_map(static fn($node) => $node->tagName, iterator_to_array($children));
};
$defaultTags = $viewTags($html);
check($defaultTags && $defaultTags === $viewTags(page('/archetypes/?rank=legend')), 'Rank changes keep the view eligible for incremental swaps');
// Search: the server keeps every row and marks the rest, so clearing the field needs no reload.
$searched = page('/archetypes/?q=' . rawurlencode('друид'));
$marked   = preg_match_all('#<tr data-class="[^"]*" data-search="[^"]*" class="is-unmatched">#', $searched);
$rows     = preg_match_all('#<tr data-class=#', $html);
check(preg_match_all('#<tr data-class=#', $searched) === $rows && $marked > 0 && $marked < $rows
    && str_contains($searched, '<p class="hs-arch-note" data-hs-arch-nomatch hidden>'), 'A search keeps every row and marks the unmatched ones');
check(!HS_Archetypes_Page::is_default(), 'A search address is not the default list');
// Every filter link keeps the search (encoded), so a rank, period, class, sort or format change never drops it;
// the «show all» of an empty search is the one link without it.
$q = rawurlencode('друид');
preg_match_all('#<a href="([^"]+)"[^>]*rel="nofollow"#', $searched, $filters);
check(count($filters[1]) > 10 && [] === array_filter($filters[1], static fn($href) => !str_contains($href, 'q=' . $q)), 'Every filter link keeps the search');
check(str_contains($searched, 'href="https://hs-manacost.ru/archetypes/wild/?q=' . $q . '"') && (bool) preg_match('#data-hs-arch-nomatch hidden>Ничего не найдено\. <a href="https://hs-manacost.ru/archetypes/">#u', $searched), 'The format switch keeps the search; the reset drops it');
check(str_contains(page('/archetypes/?q=' . rawurlencode('маг огня')), 'rank=top&amp;q=' . rawurlencode('маг огня')), 'A search with a space survives in the links');
$searched = page('/archetypes/?q=' . $q);
$nothing = page('/archetypes/?q=zzzz');
check(str_contains($nothing, '<p class="hs-arch-note" data-hs-arch-nomatch>') && preg_match_all('#class="is-unmatched">#', $nothing) === $rows, 'A search without matches shows the empty note over marked rows');
page('/archetypes/?q=%20%20');
check(HS_Archetypes_Page::is_default(), 'A blank search is the default list');
check(200 === $status && 1 === substr_count($html, '<h1'), 'The list has one heading');
check(14 === substr_count($html, 'class="hs-arch-name"'), 'Every Standard archetype is a row');
check(str_contains($html, 'href="https://hs-manacost.ru/archetypes/c-thun-druid/"') && str_contains($html, 'К&#039;Тун Друид'), 'Rows keep their URLs and use Morph names');
check(str_contains($html, 'aria-label="Класс"') && str_contains($html, '?class=druid'), 'The class strip filters');
check(str_contains($html, '?rank=top') && !str_contains($html, 'period=day&amp;rank=top'), 'Rank and period links');
check(!str_contains($html, 'Все ранги, текущий патч') && str_contains($html, '14 архетипов'), 'The facts do not repeat the selected filters');
foreach (['hearthpulse', 'hsguru', 'hsreplay', 'источник', 'kolodahearthstone'] as $term) {
    check(!str_contains(mb_strtolower($html), $term), 'No source names: ' . $term);
}
$wild = page('/archetypes/wild/');
check(8 === substr_count($wild, 'class="hs-arch-name"') && str_contains($wild, 'Архетипы Вольного формата') && !str_contains($wild, 'period=day"'), 'Wild list without the empty day slice');
check(str_contains($wild, 'Чернокнижник на Элвиннских вепрях'), 'Wild rows use Morph names');
check(str_contains(page('/archetypes/?q=' . rawurlencode("к'тун друид")), 'data-hs-arch-nomatch hidden'), 'Search uses Morph names');
check(str_contains(page('/archetypes/?q=' . rawurlencode("друид к'туна")), 'data-hs-arch-nomatch hidden'), 'Old labels remain searchable');
check(HS_Archetypes_Seo::item_list('list', 'standard')['itemListElement'][0]['name'] === "К'Тун Друид", 'ItemList matches the displayed Morph label');
$ascending = page('/archetypes/?sort=games&order=asc');
$descending = page('/archetypes/?sort=games');
check(str_contains($ascending, 'aria-sort="ascending"') && str_contains($ascending, '?sort=games" rel="nofollow" data-hs-arch-sort="num">Игры'), 'Ascending games links back to descending without JS');
check(str_contains($descending, 'aria-sort="descending"') && str_contains(html_entity_decode($descending), '?sort=games&order=asc'), 'Games can be reversed on the server');
check(str_contains($ascending, 'name="order" value="asc"'), 'Search preserves direction');
check('desc' === HS_Archetypes_Page::selection(['order' => 'invalid'])['order'], 'Reject invalid order');
check('asc' === HS_Archetypes_Page::selection(['sort' => 'name'])['order'], 'Names default to ascending');
$druids = page('/archetypes/?class=druid&sort=winrate');
check(substr_count($druids, 'class="hs-arch-name"') < 14 && substr_count($druids, 'class="hs-arch-name"') >= 1 && str_contains($druids, 'aria-sort="descending"'), 'Class filter and sort');
$top = page('/archetypes/?rank=top');
check(5 === substr_count($top, 'class="hs-arch-name"'), 'A rank slice shows its own archetypes');
$empty = page('/archetypes/wild/?period=day');
check(str_contains($empty, 'Для этой выборки статистики пока нет') && !str_contains($empty, '<table'), 'An empty slice says so without an empty table');

// --- Archetype pages ------------------------------------------------------------------------
// Stored art is served from uploads with its version; the masthead and rows use it.
$signature = $options[HS_Archetypes_Assets::ART_OPTION]['sig']['standard:c-thun-druid'];
$GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION]['files'][$signature] = ['at' => 1765700000, 'avif' => true];
(new ReflectionProperty(HS_Archetypes_Assets::class, 'art'))->setValue(null, null);
$art_urls = HS_Archetypes_Assets::art('standard', 'c-thun-druid');
check('https://fixture.invalid/wp-content/uploads/hs-archetypes/art/' . $signature . '-512.webp?ver=1765700000' === $art_urls['webp'][512] && isset($art_urls['avif'][128]), 'Art URLs carry the file version');
check(isset($options[HS_Archetypes_Assets::ART_OPTION]['sig']['wild:boarlock']) && null === HS_Archetypes_Assets::art('wild', 'boarlock') && null === HS_Archetypes_Assets::art('standard', 'no-such-deck'), 'An archetype without a stored file has no art');
// Files stored before the tiles get the middle width from their own large copy, without a download; a broken one is left alone.
$tile_before = $options[HS_Archetypes_Assets::ART_OPTION];
check(!isset($art_urls['webp'][256]), 'No address of a width that is not on the disk');
$others = array_slice(array_values(array_diff(array_unique($tile_before['sig']), [$signature])), 0, 2);
foreach ($others as $id) $GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION]['files'][$id] = ['at' => 1765700000, 'avif' => false];
$GLOBALS['broken_art'] = $others[1] . '-512.webp';
(new ReflectionProperty(HS_Archetypes_Assets::class, 'art'))->setValue(null, null);
$asked = count($GLOBALS['downloads']);
$tile_run = HS_Archetypes_Assets::sync(HS_Archetypes_Data::snapshot(), time() + 5);
$tiles = $options[HS_Archetypes_Assets::ART_OPTION]['files'];
check($tiles[$signature]['tile'] && !isset($tiles[$signature]['tried']) && $tiles[$others[0]]['tile'] && !isset($tiles[$others[1]]['tile']) && time() - $tiles[$others[1]]['tried'] < 60, 'Every stored file is tried once');
check($GLOBALS['tried_on_disk'] === true, 'An attempt is stored before the file is decoded');
check([] === array_diff(['/archetypes/', '/archetypes/wild/'], $tile_run['paths']), 'The lists are cleared once no file is left without a tile');
check([[$signature . '-256.webp', 256, 'image/webp'], [$signature . '-256.avif', 256, 'image/avif'], [$others[0] . '-256.webp', 256, 'image/webp']] === $GLOBALS['resized'], 'Only the formats the file has');
check(!in_array('https://art.hearthstonejson.com/v1/512x/' . $signature . '.jpg', array_slice($GLOBALS['downloads'], $asked), true), 'No second download');
check(str_contains(HS_Archetypes_Assets::art('standard', 'c-thun-druid')['webp'][256], $signature . '-256.webp?ver=1765700000'), 'Tiles are addressed once they exist');
HS_Archetypes_Assets::sync(HS_Archetypes_Data::snapshot(), time() + 5);
check(3 === count($GLOBALS['resized']), 'Neither made nor broken tiles are made again');
$GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION]['files'][$others[1]]['tried'] = time() - DAY_IN_SECONDS - 1;
unset($GLOBALS['broken_art']);
(new ReflectionProperty(HS_Archetypes_Assets::class, 'art'))->setValue(null, null);
HS_Archetypes_Assets::sync(HS_Archetypes_Data::snapshot(), time() + 5);
check($options[HS_Archetypes_Assets::ART_OPTION]['files'][$others[1]]['tile'] === true, 'A failed file is tried again after a day');
$GLOBALS['options'][HS_Archetypes_Assets::ART_OPTION] = $tile_before;
(new ReflectionProperty(HS_Archetypes_Assets::class, 'art'))->setValue(null, null);
$page = page('/archetypes/c-thun-druid/');
check(str_contains($page, 'hs-cat-head--own"><img class="hs-cat-head__art" src="https://fixture.invalid/wp-content/mu-plugins/scenes/druid-' . (crc32($signature) % 3) . '.webp?ver='), 'The hero stands in a scene of the class');
check(1 === substr_count($page, '<picture class="hs-cat-head__hero"'), 'The signature card is the hero of the masthead');
// The cut-out and its place come from heroes/; a card that is not there keeps its own ground.
$heroes = dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-manacost-category-archive/heroes/';
$places = json_decode((string) file_get_contents($heroes . 'places.json'), true);
foreach ([true, false] as $masked) {
    $card = current(array_filter(array_keys($places), static fn($id) => $masked === is_file($heroes . $id . '.webp') && $places[$id][0] !== $places[$id][1]));
    $hero = HS_Section_Masthead::hero_art($card, 'mage', 'https://fixture.invalid/a-512.webp')['hero'];
    check(str_starts_with($hero, sprintf('<picture class="hs-cat-head__hero" style="--x:%s;--y:%s;--light:#%s"><img src="https://fixture.invalid/a-512.webp"', ...$places[$card])), 'The place of the head comes from the list');
    check($masked === str_contains($hero, 'mask'), 'Only a card with a cut-out gets a mask: a missing one would hide the picture');
    check(!$masked || str_contains($hero, ';mask-image:url(/wp-content/mu-plugins/heroes/' . $card . '.webp?ver='), 'The mask is asked from the host of the page');
}
$newer = HS_Section_Masthead::hero_art('NEW_001', 'mage', 'https://fixture.invalid/a-512.webp', 'https://fixture.invalid/a-512.avif')['hero'];
check('<picture class="hs-cat-head__hero"><source type="image/avif" srcset="https://fixture.invalid/a-512.avif"><img src="https://fixture.invalid/a-512.webp" width="512" height="512" alt="" loading="eager" fetchpriority="high" decoding="async" data-no-lazy="1"></picture>' === $newer, 'A newer card needs no mask');
check(null === HS_Section_Masthead::hero_art('NEW_001', 'neutral', 'https://fixture.invalid/a-512.webp') && null === HS_Section_Masthead::hero_art('NEW_001', '../mage', 'https://fixture.invalid/a-512.webp'), 'No scene, no head');
check(str_contains($page, '<source type="image/avif"') && str_contains($page, $signature . '-512.webp?ver=1765700000'), 'The masthead shows the archetype art');
check(1 === substr_count($page, '<h1') && str_contains($page, 'К&#039;Тун Друид'), 'Archetype page heading');
foreach (['hs-arch-ranks', 'hs-arch-decks', 'hs-arch-mulligan', 'hs-arch-matchups', 'hs-arch-history'] as $id) {
    check(str_contains($page, 'id="' . $id . '"'), 'Section ' . $id);
}
// Without the decks plugin each build keeps its name, code field and card tiles.
check(str_contains($page, 'class="hs-arch-code" type="text" value="AAEC') && str_contains($page, '<ul class="hs-alg-tiles hs-arch-tiles" aria-label="Карты колоды '), 'Builds have codes and card lists');
check((bool) preg_match('#<a class="hs-alg-tile hs-alg-tile--[a-z]+" href="https://api\\.hs-manacost\\.ru/v1/renders/[A-Za-z0-9_]+/normal_512\\.webp\\?v=[a-f0-9]+(?:\\#frame404)?" rel="nofollow" data-hs-lightbox data-card="[A-Za-z0-9_]+" data-caption="[^"]+"><span class="hs-alg-tile__cost">\\d+</span><span class="hs-alg-tile__name">[^<]+</span>(?:<span class="hs-alg-tile__count"(?: aria-hidden="true")?>(?:<span class="screen-reader-text">, копий: </span>2|★)</span>)?<img class="hs-alg-tile__art" src="https://art\\.hearthstonejson\\.com/v1/tiles/[A-Za-z0-9_]+\\.webp" alt="" width="256" height="59" decoding="async" loading="lazy" onerror="[^"]+"></a>#u', $page), 'Cards are the shared card tiles that open the full card');
check(str_contains($page, '<span class="hs-alg-tile__count"><span class="screen-reader-text">, копий: </span>2</span>'), 'Tiles show two copies');
check(7 === HS_Archetypes_Names::stat_card(['dbf' => 999999, 'id' => 'TEST_001', 'en' => 'Test'])['cost'] && null === HS_Archetypes_Names::mana(999998), 'A card without a cost takes it from the deck feed');
check(!str_contains($page, 'hs-arch-portrait') && !str_contains($page, 'data-hs-arch-zoom'), 'No card portraits or own zoom');
check(str_contains($page, '<h3>Самая популярная сборка</h3>') && (bool) preg_match('/<h3>(С картой «[^<]+»|Сборка \d)<\/h3>/u', $page), 'Builds have names');
// No Latin-only card name where a Russian one exists (API, then the site dictionary).
$russian = [];
foreach (json_decode((string) file_get_contents(__DIR__ . '/archetypes/cards.json'), true) as $card) {
    $russian[$card['name']['en']] = $card['name']['ru'];
}
$russian['Innervate'] = 'Озарение';
preg_match_all('/class="hs-alg-tile__name">([^<]+)</u', $page, $named);
$latin = array_filter(array_map('html_entity_decode', $named[1]), static fn(string $name): bool => !preg_match('/\p{Cyrillic}/u', $name) && '' !== ($russian[$name] ?? ''));
check(count($named[1]) > 10 && [] === $latin, 'Card names are Russian when a Russian name exists: ' . implode(', ', $latin));
check(str_contains($page, 'Озарение') && !str_contains($page, '>Innervate<'), 'A name missing from the API comes from the site card dictionary');
// Matchups against archetypes, with the class heat grid.
check(str_contains($page, 'class="hs-arch-heat"') && str_contains($page, 'style="--hs-heat:') && !str_contains($page, 'data-hs-arch-order'), 'Class matchups are a heat grid without order buttons');
check(str_contains($page, 'hs-arch-table--versus') && str_contains($page, '<dt>Выгодных</dt>') && 1 === substr_count($page, '<tr class="is-folded">'), 'Archetype matchups table folds past twelve rows');
preg_match_all('#<tr(?: class="is-folded")?><th scope="row" class="hs-arch-table__text" data-value="[^"]*"><a class="hs-arch-name" href="https://hs-manacost.ru/archetypes/([a-z0-9-]+)/"#', $page, $versus);
check(count($versus[1]) === 13 && !in_array('c-thun-druid', $versus[1], true), 'Every other Standard archetype is a matchup row, the archetype itself is not');
check(str_contains($page, '>Все матчапы (13)</button>'), 'Matchups beyond the first twelve fold');
// Related: other archetypes of the class as rows, by popularity.
check(str_contains($page, 'id="hs-arch-siblings"') && str_contains($page, 'class="hs-arch-rows"') && str_contains($page, 'Другие архетипы: Друид'), 'Other archetypes of the class are rows');
check(!str_contains($page, 'hs-links'), 'No bare link lists on archetype pages');
check(str_contains($page, '<input id="hs-arch-code-0" class="hs-arch-code" type="text" value="') && str_contains($page, ' readonly '), 'Every build shows its deck code without a script');
check(2 >= substr_count($page, 'data-hs-decks-embed') && !preg_match('#class="hs-decks-container-server(?:(?!data-hs-decks-embed)[^>])*>#', $page), 'Embedded deck feeds carry the embed marker');
check(1 === preg_match('#<section class="hs-arch-section" id="hs-arch-(?:site|siblings)"(?:(?!</section>).)*<p class="hs-arch-also">(.*?)</p></section>#s', $page, $also)
    && str_contains($also[1], '<a href="https://hs-manacost.ru/archetypes/">Все архетипы Стандарта</a>'),
    'The related block links the format list');
check(str_contains($page, 'Чародейская печать'), 'Mulligan cards are Russian');
check(!str_contains($page, 'Наездник на пауке'), 'Rarely mulliganed cards are left out');
// Owner rule: no explanatory prose in the page body, only data, labels and real empty states.
foreach ([$html, $page] as $body) {
    check(!preg_match('/hs-arch-intro|hs-arch-lead|Как читать|Выберите|Откройте архетип|Ниже —|Здесь собран/u', $body), 'No explanatory prose blocks');
}
check(str_contains($page, '<p class="hs-arch-sample">Легенда · 7 дней · '), 'Mulligan and matchups name their sample in one label');
check(str_contains($page, '<svg viewBox="0 0 100 40"'), 'History chart is inline SVG');
check((bool) preg_match('#<ul class="hs-arch-rows"><li><a class="hs-arch-name" href="https://hs-manacost.ru/archetypes/chef-druid/">#', $page), 'Same-class archetypes are linked');
$wpage = page('/archetypes/wild/' . $wild_slug . '/');
check(!str_contains($wpage, 'id="hs-arch-mulligan"') && !str_contains($wpage, 'class="hs-arch-heat"') && str_contains($wpage, 'hs-arch-table--versus') && str_contains($wpage, 'id="hs-arch-decks"'), 'Wild pages leave out sections without data and keep archetype matchups');
check(!str_contains(mb_strtolower($page . $wpage), 'hsguru') && !str_contains(mb_strtolower($page . $wpage), 'hearthpulse'), 'No source names on archetype pages');

// --- SEO --------------------------------------------------------------------------------------
$seo = static function (string $uri): array {
    page($uri);
    return [HS_Archetypes_Seo::page_title(), HS_Archetypes_Seo::page_description(), HS_Archetypes_Seo::canonical(''), HS_Archetypes_Seo::robots(['index' => true, 'follow' => true]), HS_Archetypes_Seo::indexpilot_robots(['index', 'follow'])];
};
foreach (['/archetypes/', '/archetypes/wild/', '/archetypes/c-thun-druid/', '/archetypes/wild/' . $wild_slug . '/'] as $uri) {
    [$title, $description, $canonical, $robots] = $seo($uri);
    check(mb_strlen($title) >= 30 && mb_strlen($title) <= 65 && str_ends_with($title, '| Манакост'), 'Title length ' . $uri . ': ' . $title);
    check(mb_strlen($description) >= 70 && mb_strlen($description) <= 170, 'Description length ' . $uri . ': ' . mb_strlen($description));
    check(!str_contains($description, 'каждый час'), 'The description promises no refresh frequency');
    check('https://hs-manacost.ru' . strtok($uri, '?') === $canonical, 'Canonical ' . $uri);
}
[, , $canonical, $robots, $ip] = $seo('/archetypes/?rank=legend&class=mage');
check('https://hs-manacost.ru/archetypes/' === $canonical && !empty($robots['noindex']) && !empty($robots['follow']) && ['noindex', 'follow'] === $ip, 'Filtered lists are noindex, follow with the plain canonical');
[, , , $robots] = $seo('/archetypes/');
check(empty($robots['noindex']), 'The plain list is indexable');
// A hidden site (staging) keeps its own noindex, nofollow: filtered views must not turn it into follow.
$GLOBALS['options']['blog_public'] = '0';
[, , , $robots, $ip] = $seo('/archetypes/?rank=legend');
check(['noindex' => true, 'nofollow' => true] === HS_Archetypes_Seo::robots(['noindex' => true, 'nofollow' => true]) && ['index', 'follow'] === $ip, 'A hidden site keeps its robots');
unset($GLOBALS['options']['blog_public']);
$thin = array_filter(HS_Archetypes_Data::items('standard'), static fn($item) => $item['games'] < HS_Archetypes_Data::INDEX_GAMES);
if ($thin) {
    [, , , $robots] = $seo('/archetypes/' . array_key_first($thin) . '/');
    check(!empty($robots['noindex']), 'Thin archetype pages are noindex');
}
$sitemap = HS_Archetypes_Seo::sitemap_xml();
check(str_contains($sitemap, '<loc>https://hs-manacost.ru/archetypes/</loc>') && str_contains($sitemap, '<loc>https://hs-manacost.ru/archetypes/wild/</loc>') && str_contains($sitemap, '/archetypes/c-thun-druid/'), 'Sitemap lists the lists and archetype pages');
foreach ($thin as $slug => $item) {
    check(!str_contains($sitemap, '/archetypes/' . $slug . '/'), 'Thin archetypes stay out of the sitemap');
}
check(str_contains(HS_Archetypes_Seo::robots_txt('User-agent: *', true), 'Sitemap: https://hs-manacost.ru/sitemap-archetypes.xml'), 'robots.txt advertises the sitemap');
$mirror = true;
check(!str_contains(HS_Archetypes_Seo::robots_txt('User-agent: *', true), 'sitemap-archetypes'), 'Not on the mirror');
$mirror = false;
request('/archetypes/c-thun-druid/');
$graph = new class {
    public array $added = [];
    public function nodes() {
        $url = apply_filters('indexpilot_own_url', home_url('/'), null);
        return [['@type' => 'WebPage', '@id' => $url . '#webpage', 'url' => $url]];
    }
    public function add($node) { $this->added[] = $node; }
};
HS_Archetypes_Seo::graph($graph);
$types = array_column($graph->added, '@type');
check(in_array('BreadcrumbList', $types, true) && in_array('WebPage', $types, true), 'Schema has breadcrumbs and the page');
$web = $graph->added[array_search('WebPage', $types, true)];
check('https://hs-manacost.ru/archetypes/c-thun-druid/' === $web['url'] && 'Thing' === $web['about']['@type'], 'The page is about the archetype');
check($web['@id'] === $web['url'] . '#webpage', 'Each archetype owns its graph node');
check(!isset($web['about']['alternateName']), 'Schema has no name the page does not show');
$list_graph = static function (string $uri): array {
    page($uri);
    $graph = new class {
        public array $added = [];
        public function nodes() { return []; }
        public function add($node) { $this->added[] = $node; }
    };
    HS_Archetypes_Seo::graph($graph);
    return array_column($graph->added, '@type');
};
check(in_array('ItemList', $list_graph('/archetypes/'), true), 'The plain list has the top-10 ItemList');
check(!in_array('ItemList', $list_graph('/archetypes/?rank=legend&class=mage'), true), 'A filtered list has no ItemList');

// --- Switch and links --------------------------------------------------------------------------
$options[HS_Archetypes_Page::DISABLE_OPTION] = 1;
check(['top' => [], 'by_class' => []] === HS_Archetypes_Data::leaders(), 'A disabled section has no feed links');
check(['error' => '404'] === request('/archetypes/') && ['error' => '404'] === request('/archetypes/wild/'), 'The switch turns the section into a 404');
check('disabled' === HS_Archetypes_Sync::run()['skipped'] && !isset($scheduled[HS_Archetypes_Sync::HOOK]), 'The switch stops the import');
unset($options[HS_Archetypes_Page::DISABLE_OPTION]);
$snap = HS_Archetypes_Data::snapshot();
$snap['formats']['standard']['items']['c-thun-druid']['term'] = ['id' => 77, 'url' => '/deck-archetype/druid-ktuna/', 'name' => 'Друид К\'Туна', 'n' => 12];
$GLOBALS['actions']['hs_archetypes_lookup_updated'] = [];
add_filter('hs_archetypes_term_key', static fn($key, $title = '') => mb_strtolower(trim((string) $title)), 10, 2);
HS_Archetypes_Links::save($snap);
$first_build = $snap['formats']['standard']['items']['c-thun-druid']['decks'][0];
HS_Archetypes_Links::register();
check(empty($hooks['redis_object_cache_flush']), 'Frontend requests never warm the index');
define('WP_CLI', true);
check('Cannon Warrior' === apply_filters('post_title', 'Cannon Warrior', 328131, 'display')
    && 'Cannon Warrior' === apply_filters('the_title', 'Cannon Warrior', 328131), 'Command-line imports retain the English source');
foreach ([
    ['Cannon Warrior', 'Cannon Воин', 'Воин с Главным канониром'],
    ['Aggro DK', 'Агро ДК', 'Агро Рыцарь смерти'],
    ['Archmage Paladin', 'Чистый Паладин', 'Чистый Паладин'],
] as [$source, $stored, $expected]) {
    $raw_title = $stored;
    $title_meta[328131] = ['_hs_english_title_source' => $source, '_hs_english_title_auto' => $stored];
    check($stored === apply_filters('the_title', $stored, 328131)
        && $expected === apply_filters('hs_decks_card_title', $stored, 328131), 'CLI only translates a public card during cache warming');
    $title_meta[328131]['_hs_english_title_auto'] = 'Другой перевод';
    check($stored === apply_filters('hs_decks_card_title', $stored, 328131), 'CLI preserves an editorial change');
}
unset($title_meta, $raw_title);
HS_Archetypes_Links::register();
$transients = [];
$beforeWarm = [$requests, $options];
apply_filters('redis_object_cache_flush', [true]);
check([$requests, $options] === $beforeWarm, 'CLI cache warm uses local data without imports or option writes');
$containing = HS_Archetypes_Links::for_card($first_build['cards'][0][0]);
check(in_array($first_build['code'], array_column($containing, 'code'), true), 'Card lookup returns a real deck containing this DBF');
check(isset($containing[0]['class']) && !isset($containing[0]['path']), 'Card lookup keeps class and no local deck permalink');
$dbf = $first_build['cards'][0][0];
$shard = 'hs_arch_card_builds_' . ($dbf % 32);
$transients[$shard][$dbf][0] = ['name' => 'Агро Разбойник', 'slug' => 'garona-rogue', 'format' => 'standard', 'class' => 'rogue'] + $containing[0];
$feed = static function ($html, $args) {
    check(!isset($args['posts']) && !empty($args['rows'][0]['cards_html']) && str_contains($args['rows'][0]['cards_html'], 'hs-alg-tile'), 'Library uses decoded API decks with card tiles');
    $tiles = $args['rows'][0]['cards_html'];
    check(str_contains($tiles, 'class="hs-card-tooltip" data-image="') && str_contains($tiles, 'data-image-raw="')
        && str_contains($tiles, 'href="/library/known/"') && !str_contains($tiles, 'data-hs-lightbox') && str_contains($tiles, 'loading="lazy"'),
        'Each imported build uses linked lazy tiles with preview fallbacks');
    check(str_contains($args['rows'][0]['permalink'], '/archetypes/garona-rogue/#hs-arch-decks')
        && $args['rows'][0]['title'] === 'Агро Разбойник', 'Cached library decks keep their original URL and use the correct name');
    return '<div data-hs-decks-embed></div>';
};
add_filter('hs_deck_card_path', static fn($path, $dbf) => $dbf > 0 ? '/library/known/' : $path, 10, 2);
add_filter('hs_decks_embed', $feed);
$embed = HS_Archetypes_Render::card_builds($first_build['cards'][0][0]);
$transients[$shard][$dbf] = $containing;
check(str_contains($embed, 'data-hs-decks-embed'), 'Library uses the shared feed');
preg_match_all('/data-view="([^"]+)" aria-pressed="([^"]+)"[^>]*>.*?<span>([^<]+)<\/span>/s', $embed, $buttons);
check(['deckview', 'cards', 'list'] === $buttons[1] && ['true', 'false', 'false'] === $buttons[2]
    && ['Картинки', 'Плитки', 'Список'] === $buttons[3], 'Embedded choices match the feed order and select only pictures');
unset($GLOBALS['hooks']['hs_decks_embed'], $GLOBALS['hooks']['hs_deck_card_path']);
check([] === HS_Archetypes_Links::for_card(99999999), 'Unplayed cards have no suggested decks');
check(isset($GLOBALS['actions']['hs_archetypes_lookup_updated'][0]) && false === $autoload[HS_Archetypes_Links::LOOKUP], 'The deck card lookup is stored apart and tells the feed to rebuild');
$GLOBALS['actions']['hs_archetypes_lookup_updated'] = [];
HS_Archetypes_Links::save($snap);
check([] === $GLOBALS['actions']['hs_archetypes_lookup_updated'], 'An unchanged lookup is not rewritten');
$reordered = $snap;
foreach (array_keys($reordered['formats']) as $format) {
    $reordered['formats'][$format]['items'] = array_reverse($reordered['formats'][$format]['items'], true);
}
$writes = [];
HS_Archetypes_Links::save($reordered);
check([] === $GLOBALS['actions']['hs_archetypes_lookup_updated'] && !in_array(HS_Archetypes_Links::LOOKUP, $writes, true), 'The same archetypes in another API order are no change');
// Switching the section off or on rebuilds the feed's cached deck cards, so their links follow.
HS_Archetypes_Page::switched();
check(1 === count($GLOBALS['actions']['hs_archetypes_lookup_updated']), 'The switch rebuilds the feed cards');
$GLOBALS['actions']['hs_archetypes_lookup_updated'] = [];
// Feed deck cards: «Об архетипе» goes to the site's archetype page, by term, else by name within the class.
$deck_page = static fn(array $deck) => HS_Archetypes_Links::deck_page(null, $deck + ['format' => 'standard', 'terms' => [], 'names' => [], 'class' => '']);
$by_term = $deck_page(['terms' => [5, 77]]);
check(is_array($by_term) && 'https://hs-manacost.ru/archetypes/c-thun-druid/' === $by_term['url'] && 'К\'Тун Друид' === $by_term['name'] && str_contains($by_term['art'], '-128.webp'), 'A deck finds its archetype page and art by term');
check('https://hs-manacost.ru/archetypes/c-thun-druid/' === ($deck_page(['names' => ['Неизвестно', "C'Thun Druid"], 'class' => 'druid'])['url'] ?? ''), 'A deck finds its archetype page by English name');
check(null === $deck_page(['names' => ["C'Thun Druid"], 'class' => 'mage']), 'A name of another class does not match');
check(null === $deck_page(['terms' => [77], 'class' => 'mage']), 'A stale term cannot link a mage to a druid guide');
check(null === $deck_page(['names' => ["C'Thun Druid"], 'format' => 'wild']) && null === $deck_page(['names' => ['Нет такого']]), 'Without a page in the format there is no link');
check(['url' => 'x'] === HS_Archetypes_Links::deck_page(['url' => 'x'], ['format' => 'standard']), 'An earlier answer is kept');
// The archetype read from the deck code goes before the term and the names, within the class of the deck.
$by_code = static fn($slug, $name) => "C'Thun Druid" === $name ? 'c-thun-druid' : $slug;
add_filter('hs_morph_catalogue_slug', $by_code, 10, 4);
check('https://hs-manacost.ru/archetypes/c-thun-druid/' === ($deck_page(['identity' => "C'Thun Druid", 'names' => ['Нет такого']])['url'] ?? '')
    && null === $deck_page(['identity' => "C'Thun Druid", 'class' => 'mage']) && null === $deck_page(['identity' => 'No Such Deck']), 'The code names the page');
$hooks['hs_morph_catalogue_slug'] = [];
check('/archetypes/c-thun-druid/' === HS_Archetypes_Links::archive_path(77, ''), 'Mapped archive redirects to the current detail page');
require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-seo-audit/class-sections-sitemap.php';
$sitemap_terms = [(object)['term_id'=>77,'slug'=>'mapped','count'=>1], (object)['term_id'=>78,'slug'=>'legacy','count'=>1]];
check([home_url('/deck-archetype/legacy/')] === HS_Manacost_SEO_Sections_Sitemap::archetype_urls(), 'Only unmapped archives in legacy sitemap');
HS_Manacost_SEO_Sections_Sitemap::register();
apply_filters('update_option_hs_decks_cache_version', 2);
$hooks['hs_decks_archetype_sitemap_cacheable'][] = static fn() => false;
$hooks['hs_decks_archetype_primary_modes'][] = static fn() => [];
check([] === HS_Manacost_SEO_Sections_Sitemap::archetype_urls(), 'No fabricated formats during a failed lookup');
unset($hooks['hs_decks_archetype_sitemap_cacheable'], $hooks['hs_decks_archetype_primary_modes']);
$hooks['hs_decks_archetype_primary_modes'][] = static fn($fallback, $ids) => in_array(78, $ids, true) ? [78 => 'volnyj'] : [];
check([home_url('/deck-archetype/legacy/?hs_mode=volnyj')] === HS_Manacost_SEO_Sections_Sitemap::archetype_urls(),
    'After recovery the sitemap uses the public archive format and skips empty terms');
unset($hooks['hs_decks_archetype_primary_modes']);
apply_filters('update_option_hs_decks_cache_version', 3);
$sitemap_terms = [];
check('' === HS_Archetypes_Links::archive_path(78, ''), 'Unmapped archive remains available');
check('' === HS_Archetypes_Links::archive_path(77, 'unknown'), 'Unknown mode stays on the archive');
$sample = array_map(static fn($n) => ['code' => 'code'.$n, 'games' => 80-$n, 'wr' => null], range(1, 15));
check($sample === HS_Archetypes_Data::pick_decks($sample), 'Keep every available build even with a small sample');
$extraKey = HS_Archetypes_Data::extra_option('standard', 'c-thun-druid');
$original = $options[$extraKey]['decks'];
$options[$extraKey]['decks'] = array_fill(0, 7, $original[0]);
$one = page('/archetypes/c-thun-druid/');
check(str_contains($one, 'data-pages="2"') && str_contains($one, 'data-step="1"'), 'Pager exposes its limit and direction for quick clicks');
check(6 === substr_count($one, 'class="hs-arch-code"') && str_contains($one, '?builds=2#hs-arch-decks'), 'First page limits card renders and links to the remaining builds');
$two = page('/archetypes/c-thun-druid/?builds=2');
check(1 === substr_count($two, 'class="hs-arch-code"') && str_contains($two, 'Сборка 7') && str_contains($two, '/archetypes/c-thun-druid/#hs-arch-decks'), 'Page two preserves numbering and links back to the clean URL');
$options[$extraKey]['decks'] = $original;
check(!HS_Archetypes_Seo::indexable(), 'Paginated builds are not competing canonical pages');
unset($_GET['builds']);

$withExtras = 'AAECAR8B978HAAABARH3vwcAAA==';
require_once __DIR__ . '/../../wordpress/plugins/wp-manacost-decks_old/includes/class-deckstring-helper.php';
check([] === HS_Archetypes_Data::sideboard_ids($withExtras), 'Without the feed hook the archetypes module stays independent of the decoder');
Unified_HS_Deckstring_Helper::init();
check([17] === HS_Archetypes_Data::sideboard_ids($withExtras), 'Only the sideboard DBF crosses the feed hook');
check([] === HS_Archetypes_Data::sideboard_ids('invalid'), 'Malformed deck strings add no sideboard cards');

$hotfix = $snapshot;
$hotfix['formats']['standard']['items']['chef-druid']['decks'] = [];
$hotfix['formats']['standard']['items']['chef-druid']['ndeck'] = 0;
$hotfix['slices']['standard:all:week']['rows']['chef-druid']['wr'] = 88.8;
$hotfix['slices']['standard:all:patch']['period'] = 'arcane_seal_nerf';
$hotfix['slices']['standard:all:patch']['rows']['chef-druid']['wr'] = 77.7;
$hotfix['formats']['standard']['patch'] = 'arcane_seal_nerf';
HS_Archetypes_Data::save($hotfix);
$weekPage = page('/archetypes/?period=week');
check(!str_contains($weekPage, 'Нерф Чародейской печати') && str_contains($weekPage, '88,8'), 'Weekly statistics have their own label');
check(str_contains(page('/archetypes/'), '77,7'), 'Overview uses the balance window');
check(!str_contains(page('/archetypes/chef-druid/'), 'id="hs-arch-decks"'), 'No empty deck section');
foreach (['/archetypes/', '/archetypes/chef-druid/'] as $route) {
    check(str_contains(page($route), 'Нерф Чародейской печати'), 'Live period in ' . $route);
}
HS_Archetypes_Data::save($snapshot);
$balance = json_decode(file_get_contents(__DIR__ . '/archetypes/meta-standard.json'), true);
$balance['meta']['current_period'] = 'arcane_seal_nerf';
$balance['meta']['current_patch_period'] = 'patch_37.2.2';
check('arcane_seal_nerf' === HS_Archetypes_Data::parse_slice($balance, 'standard', 'all')['current'], 'Prefer the live balance window');
$balance['meta']['current_period'] = 'past_week';
check('patch_37.2.2' === HS_Archetypes_Data::parse_slice($balance, 'standard', 'all')['current'], 'Reject rolling windows');
check('патч 37.2.2' === HS_Archetypes_Render::patch('patch_37.2.2'), 'Numbered patch');
check('Нерф Чародейской печати' === HS_Archetypes_Render::patch('arcane_seal_nerf'), 'Named nerf');
check('Усиление: New Card' === HS_Archetypes_Render::patch('new_card_buff'), 'Unknown buff');

// A new window can have statistics but no builds, even after the initial import.
$current = $catalog;
unset($current['data'][0]['decks_period']);
$current['criteria']['period'] = 'arcane_seal_nerf';
$current['meta']['available_periods'] = ['arcane_seal_nerf', 'black_empire_ban', 'patch_37.2.2'];
$current['data'][0]['games'] = 12345;
$current['data'][0]['decks'] = [];
$current['data'][0]['deck_count'] = 0;
Manacost_Koloda_API::$files['catalog-standard'] = $current;
$older = $catalog;
$older['criteria']['period'] = 'black_empire_ban';
$older['data'][0]['decks_period'] = 'black_empire_ban';
Manacost_Koloda_API::$files['fallback-standard-black_empire_ban'] = $older;
$import = new ReflectionMethod(HS_Archetypes_Sync::class, 'import_format');
$state = [];
$reload = static function () use ($import, &$state) {
    return $import->invokeArgs(null, [&$state, 'standard']);
};
$reload();
$row = &$state['formats']['standard']['items']['c-thun-druid'];
check(12345 === $row['games'] && $first['decks'] === $row['decks'], 'Keep current games and recover previous builds');
HS_Archetypes_Data::save($state + ['slices'=>[], 'details'=>[]]);
$buildPage = page('/archetypes/c-thun-druid/');
check(str_contains($buildPage, 'id="hs-arch-decks"') && !str_contains($buildPage, 'id="hs-arch-decks-h">Лучшие колоды</h2><span>') && str_contains($buildPage, 'Нерф Чародейской печати'), 'Keep current period outside the builds heading');
$row['decks'] = [];
Manacost_Koloda_API::$files['fallback-standard-black_empire_ban']['criteria']['period'] = 'wrong';
check('unchanged' === $reload() && !$row['decks'], 'Reject mismatched catalogue periods');
Manacost_Koloda_API::$files['fallback-standard-patch_37.2.2'] = $catalog;
check('updated' === $reload() && 'patch_37.2.2' === $row['decks_period'], 'Try the next available window');
Manacost_Koloda_API::$files['fallback-standard-black_empire_ban'] = $older;
$row['decks'] = [];
check('updated' === $reload() && !empty($row['decks']), 'Repair empty builds at equal fetched_at');
unset(Manacost_Koloda_API::$files['fallback-standard-black_empire_ban']);
check('unchanged' === $reload() && 'black_empire_ban' === $row['decks_period'] && $first['decks'] === $row['decks'], 'An unavailable newer window keeps its cached builds ahead of an older patch');
Manacost_Koloda_API::$files['catalog-standard']['data'][0]['decks'] = $catalog['data'][0]['decks'];
check('updated' === $reload() && 'arcane_seal_nerf' === $row['decks_period'], 'Prefer current builds as soon as available');
// A build that is another archetype by its cards is left out, but an archetype never loses all of them.
$codes = array_column($row['decks'], 'code');
check(count($codes) > 1, 'The fixture has several builds');
$reject = new ReflectionMethod(HS_Archetypes_Sync::class, 'reject_builds');
foreach ([[[$codes[0]], array_slice($codes, 1)], [$codes, $codes]] as [$wrong, $left]) {
    $hooks['hs_archetypes_rejected_builds'] = [static fn() => ['c-thun-druid' => array_fill_keys($wrong, true)]];
    $items = ['c-thun-druid' => $row];
    $rejected = $reject->invokeArgs(null, [&$items, 'standard', []]);
    check($left === array_column($items['c-thun-druid']['decks'], 'code') && ($left === $codes ? [] : ['c-thun-druid' => [$codes[0] => true]]) === $rejected, 'Wrong builds are left out carefully');
}
$hooks['hs_archetypes_rejected_builds'] = [];
HS_Archetypes_Data::save($snapshot);

$known = [2 => ['OLD', 'B', 7, '']];
check($known === HS_Archetypes_Names::refresh_costs($known, [2]), 'No provider leaves the known cost intact');
add_filter('hs_deck_card_costs', static function ($costs, $ids) {
    $GLOBALS['bulk'][] = $ids;
    return [132663 => 5, 3 => 0] + $costs;
});
$costs = HS_Archetypes_Names::refresh_costs([132663=>['BE_EVENT_106','Чародейская печать',4,'epic'], 2=>['OLD','B',7,''], 3=>['FREE','C',1,''], 4=>['KEEP','D',2,'']], [132663,2,3,4,5]);
check(($bulk ?? []) === [[132663=>'BE_EVENT_106',2=>'OLD',3=>'FREE',4=>'KEEP']], 'Request current costs once, only for known printings in use');
check([5,7,0,2] === array_column($costs, 2), 'Refresh nerfed cards, accept zero and preserve missing or mismatched cards');

require __DIR__ . '/archetypes/availability.php';
require __DIR__ . '/archetypes/import.php';
require __DIR__ . '/archetypes/discovery.php';

// Imported impacts may have no sample sizes. Never turn those into keep advice.
(function () {
    $refresh = new ReflectionMethod(HS_Archetypes_Sync::class, 'import_detail');
    $now = gmdate('c', time() - 60);
    $report = [
        'kind'=>'cards', 'subject_type'=>'archetype', 'format'=>'wild', 'archetype'=>'Shadow Priest',
        'rank'=>'all', 'period'=>'arcane_seal_nerf', 'opponent_class'=>'any', 'stale'=>true,
        'last_success_at'=>$now, 'checked_at'=>$now, 'changed_at'=>$now, 'active'=>false,
        'latest_snapshot_id'=>71, 'snapshot_id'=>71, 'rows'=>[[
            'card_id'=>'EX1_169', 'dbf_id'=>254, 'card_name'=>'Innervate', 'mulligan_count'=>null,
            'mulligan_impact'=>13.7, 'kept_impact'=>4.1, 'kept_count'=>null, 'drawn_impact'=>-1.6,
        ]],
    ];
    $samples = &Manacost_Koloda_API::$files['mulligan'];
    $samples['wild:Shadow Priest']['any_player'] = $report + ['coin'=>'any_player'];
    $samples['wild:Shadow Priest']['on_coin'] = $report + ['coin'=>'on_coin'];
    $samples['brawl:Shadow Priest']['any_player'] = array_replace($report, ['format'=>'brawl','period'=>'brawl','coin'=>'any_player']);
    $state = &$GLOBALS['options'][HS_Archetypes_Data::STATE_OPTION];
    $state['details']['wild:shadow-priest'] = time() - 10;
    Manacost_Koloda_API::$files['coverage'] = [['subject_type'=>'archetype','kind'=>'cards','newest_success_at'=>$now]];
    HS_Archetypes_Sync::run();
    check($state['reports_since'] === strtotime($now), 'An import discovered after the last page check schedules an early refresh');
    $item = HS_Archetypes_Data::item('wild', 'shadow-priest');
    $html = page('/archetypes/wild/shadow-priest/');
    check(str_contains($html, '+13,7') && str_contains($html, 'С монеткой') && str_contains($html, 'Потасовка'),
        'Imported Wild and Brawl samples reach the public detail with distinct coin labels');
    check(!str_contains($html, 'Оставляйте') && !str_contains($html, 'Раз в руке'), 'Missing counts do not imply zero observations or justify advice');
    $saved = HS_Archetypes_Data::detail('wild', 'shadow-priest')['mulligans'];
    $GLOBALS['requests'] = [];
    HS_Archetypes_Sync::run();
    check(!in_array('/v1/hsguru/mulligan/slices', array_column($GLOBALS['requests'], 0), true), 'Unchanged coverage does not requeue fresh pages');
    $samples['wild:Shadow Priest']['any_player']['archetype'] = 'Other Priest';
    $samples['wild:Shadow Priest']['any_player']['latest_snapshot_id'] = 72;
    $refresh->invokeArgs(null, ['wild', 'shadow-priest', &$item]);
    check($saved === HS_Archetypes_Data::detail('wild', 'shadow-priest')['mulligans'], 'Reject mismatched reports and retain the saved sample');
})();

require __DIR__ . '/archetypes/morph.php';
echo "PASS\n";
