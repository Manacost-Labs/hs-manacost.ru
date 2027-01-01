<?php
// Battlegrounds games: replay parsing, game records, markup, routing and the import job behind a fake provider.
declare(strict_types=1);

define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);

$tmp = sys_get_temp_dir() . '/bg-games-test-' . getmypid();
@mkdir($tmp);
define('WP_CONTENT_DIR', $tmp . '/content');
function remove_tree(string $path): void {
    foreach (glob($path . '/*') ?: [] as $entry) { is_dir($entry) ? remove_tree($entry) : unlink($entry); }
    @rmdir($path);
}
register_shutdown_function(static function () use ($tmp) { remove_tree($tmp); });

$options = [];
$transients = [];
$purged = [];
$actions = [];
$scheduled = [];
$filters = [];

class WP_Error {
    public function __construct(public $code, public $message = '', public $data = []) {}
    public function get_error_code() { return $this->code; }
}
class WP_Query {
    public array $vars = [];
    public bool $is_home = true;
    public bool $is_front_page = false;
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
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_option($key, $default = false) {
    if ($key === 'hs_bg_games_hero_archive') {
        $GLOBALS['archive_reads'] = ($GLOBALS['archive_reads'] ?? 0) + 1;
    }
    return $GLOBALS['options'][$key] ?? $default;
}
function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; $GLOBALS['autoload'][$key] = $autoload; return true; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function wp_using_ext_object_cache() { return false; }
function add_filter($hook, ...$args) { $GLOBALS['filters'][$hook][] = $args; return true; }
function add_action($hook, ...$args) { $GLOBALS['filters'][$hook][] = $args; return true; }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_single_event($timestamp, $hook) { $GLOBALS['scheduled'][$hook] = $timestamp; return true; }
function do_action($hook, ...$args) { $GLOBALS['actions'][] = [$hook, $args]; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($url) { return str_starts_with((string) $url, 'https://') ? htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8') : ''; }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function home_url($path = '') { return 'https://hs-manacost.ru' . $path; }
function plugin_dir_url($file) { return str_replace(dirname(__DIR__, 2) . '/wordpress/mu-plugins', 'https://fixture.invalid/wp-content/mu-plugins', dirname($file)) . '/'; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args, '', '&', PHP_QUERY_RFC3986); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_strip_all_tags($text) { return trim(strip_tags((string) $text)); }
function sanitize_text_field($text) { return trim((string) $text); }
function wp_unslash($value) { return $value; }
function wp_delete_file($file) { @unlink($file); }
function rocket_clean_files($urls) { $GLOBALS['purged'][] = $urls; }
final class Redirected extends RuntimeException {}
function wp_safe_redirect($location, $status = 302) { throw new Redirected($status . ' ' . $location); }
function status_header($code) { $GLOBALS['status'] = $code; }
class WP_Term { public function __construct(public string $name = '', public string $slug = '') {} }
class WP_Post { public function __construct(public int $ID = 1, public string $post_content = '') {} }
function get_category_by_slug($slug) { $names = ['polya-srazhenij' => 'Поля сражений', 'gajdy-po-strategijam-polej-srazhenij' => 'Гайды по стратегиям', 'gajdy-geroi-polej-srazhenij' => 'Гайды по героям']; return isset($names[$slug]) ? new WP_Term($names[$slug], $slug) : false; }
function get_category_link($term) { return 'https://hs-manacost.ru/category/' . ($term->slug ?: 'polya-srazhenij') . '/'; }
function add_shortcode($tag, $callback) { $GLOBALS['shortcodes'][$tag] = $callback; }
function shortcode_atts($pairs, $atts, $tag = '') { return array_merge($pairs, array_intersect_key((array) $atts, $pairs)); }
function has_shortcode($content, $tag) { return str_contains((string) $content, '[' . $tag); }
function is_singular() { return $GLOBALS['singular'] ?? false; }
function get_post() { return $GLOBALS['post'] ?? null; }
function wp_is_post_revision($id) { return false; }
function wp_is_post_autosave($id) { return false; }
function current_user_can($capability) { return $GLOBALS['can'] ?? false; }
function wp_json_encode($value) { return json_encode($value); }
function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
function wp_generate_password($length, $special = true) { return substr(bin2hex(random_bytes(8)), 0, $length); }
function wp_safe_remote_get($url, $args = []) { $GLOBALS['remote'][] = $url; return $GLOBALS['remote_response'] ?? new WP_Error('http_request_failed'); }
function wp_remote_retrieve_body($response) { return is_array($response) ? $response['body'] : ''; }
function wp_remote_retrieve_header($response, $header) { return is_array($response) ? ($response['headers'][$header] ?? '') : ''; }
function wp_remote_retrieve_response_code($response) { return is_array($response) ? $response['code'] : ''; }
function check($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }

/** Deterministic provider: listing, match JSON and replay archives. */
final class Manacost_Koloda_API {
    public static array $calls = [];
    public static array $broken = [];
    public static array $pages = [];
    public static string $explode = '';
    public static array $cards = [];
    public static array $early = [];
    public static array $offsets = [];
    public static function get(string $path, array $query = []) {
        self::$calls[] = $path;
        if ($path === '/v1/battlegrounds/matches') {
            self::$offsets[] = (int) ($query['offset'] ?? 0);
            return ['data' => ['data' => array_slice($GLOBALS['listing'], (int) ($query['offset'] ?? 0), (int) ($query['limit'] ?? 100))], 'stale' => false];
        }
        if (preg_match('#^/v1/battlegrounds/matches/([0-9a-f-]{36})$#', $path, $m)) {
            if (in_array($m[1], self::$broken, true)) { return new WP_Error('koloda_http_500'); }
            $match = json_decode((string) file_get_contents(__DIR__ . '/bg-games/match.json'), true)['data'];
            $match['review_id'] = $m[1];
            $match['played_at_ms'] = $GLOBALS['played'][$m[1]] ?? 1796478726000;
            if (in_array($m[1], self::$early, true)) { $match['turns'] = 20; }
            return ['data' => ['data' => $match], 'stale' => false];
        }
        if (preg_match('#^/api/v1/(?:cards|timewarped-cards)/([A-Za-z0-9_]+)$#', $path, $m) && isset(self::$cards[$m[1]])) {
            return ['data' => ['data' => self::$cards[$m[1]]], 'stale' => false];
        }
        if (isset(self::$pages[$path][$query['page'] ?? 1])) {
            return ['data' => self::$pages[$path][$query['page'] ?? 1], 'stale' => false];
        }
        return new WP_Error('koloda_http_404');
    }
    public static function download(string $path, int $max) {
        self::$calls[] = $path;
        if (self::$explode !== '' && str_contains($path, self::$explode)) { throw new RuntimeException('simulated fatal'); }
        $file = tempnam($GLOBALS['tmp'], 'replay-');
        copy($GLOBALS['replay_zip'], $file);
        return $file;
    }
}

$base = dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-bg-games/';
foreach (['replay', 'summary', 'catalog', 'sync', 'token', 'charts', 'figures', 'meta', 'filters', 'render', 'path', 'page', 'seo', 'sitemap', 'share', 'share-image', 'embed'] as $part) {
    require $base . $part . '.php';
}

function zip_with(string $name, string $xml): string {
    $file = $GLOBALS['tmp'] . '/' . bin2hex(random_bytes(6)) . '.zip';
    $zip = new ZipArchive();
    $zip->open($file, ZipArchive::CREATE);
    $zip->addFromString($name, $xml);
    $zip->close();
    return $file;
}

// ---------- Replay: purchases per tier and Black Market picks ----------
$xml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?><HSReplay><Game><GameEntity id="1"/>
<Player id="2" playerID="5" isMainPlayer="true"/><Player id="3" playerID="6" isMainPlayer="false"/>
<FullEntity id="10" cardID="TB_BaconShop_DragBuy"/><FullEntity id="11" cardID="TB_BaconShop_DragBuy_Spell"/>
<FullEntity id="12" cardID="BG34_BlackMarket"/><FullEntity id="13" cardID="BGS_131"/>
<FullEntity id="20" cardID="BG31_149"/><FullEntity id="21" cardID="BG28_Spell_01"/>
<FullEntity id="30" cardID="BG37_Giant_805"/><FullEntity id="31" cardID="BG34_Treasure_934"/><FullEntity id="32" cardID="BG22_202"/>
<Block entity="10" type="7" target="20"/><Block entity="11" type="7" target="21"/>
<Block entity="10" type="7" target="0"/><Block entity="10" type="3" target="20"/><Block entity="13" type="7" target="20"/>
<TagChange entity="3" tag="1377" value="5"/><TagChange entity="2" tag="1377" value="3"/>
<Block entity="10" type="7" target="20"><TagChange entity="20" tag="49" value="1"/></Block>
<ShowEntity entity="40" cardID="BG26_354"/><Block entity="10" type="7" target="40"/>
<FullEntity id="50" cardID="BG26_HERO_102p"><Tag tag="202" value="10"/><Tag tag="50" value="5"/></FullEntity>
<FullEntity id="51" cardID="BG26_HERO_102p2"><Tag tag="50" value="5"/><Tag tag="202" value="10"/></FullEntity>
<FullEntity id="52" cardID="TB_BaconShop_HP_044"><Tag tag="202" value="10"/><Tag tag="50" value="6"/></FullEntity>
<FullEntity id="53" cardID="BG31_150"><Tag tag="202" value="4"/><Tag tag="50" value="5"/></FullEntity>
<Block entity="50" type="7"/><Block entity="50" type="7"/><Block entity="51" type="7"/><Block entity="52" type="7"/><Block entity="52" type="7"/><Block entity="52" type="7"/><Block entity="53" type="7"/>
<Choices id="0" playerID="2" source="12" type="2"><Choice entity="30" index="0"/><Choice entity="31" index="1"/></Choices>
<ChosenEntities entity="1" playerID="2" count="1"><Choice entity="30" index="0"/></ChosenEntities>
<ChosenEntities entity="2" playerID="2" count="1"><Choice entity="31" index="0"/></ChosenEntities>
<Choices id="0" playerID="2" source="13" type="2"><Choice entity="32" index="0"/></Choices>
<ChosenEntities entity="3" playerID="2" count="1"><Choice entity="32" index="0"/></ChosenEntities>
<Choices id="0" playerID="3" source="12" type="2"><Choice entity="31" index="0"/></Choices>
<ChosenEntities entity="4" playerID="3" count="1"><Choice entity="31" index="0"/></ChosenEntities>
<TagChange entity="2" tag="1377" value="5"/>
<Choices id="0" playerID="2" source="12" type="2"><Choice entity="31" index="0"/></Choices>
<ChosenEntities entity="5" playerID="2" count="1"><Choice entity="31" index="0"/></ChosenEntities>
</Game></HSReplay>
XML;
$replay_zip = zip_with('replay.xml', $xml);
$parsed = HS_BG_Games_Replay::parse($replay_zip);
check(!is_wp_error($parsed), 'Synthetic replay parses');
check($parsed['power'] === 'BG26_HERO_102p', 'Most used hero power of the recording player, not a rival\'s or a minion: ' . $parsed['power']);
check($parsed['tiers'] === [
    1 => ['minions' => ['BG31_149' => 1], 'spells' => ['BG28_Spell_01' => 1]],
    3 => ['minions' => ['BG31_149' => 1, 'BG26_354' => 1], 'spells' => []],
], 'Purchases are counted per tavern tier of the recording player: ' . json_encode($parsed['tiers']));
check($parsed['timewarp'] === [['tier' => 3, 'id' => 'BG37_Giant_805'], ['tier' => 5, 'id' => 'BG34_Treasure_934']],
    'Only the main player\'s Black Market choices are chronomal picks: ' . json_encode($parsed['timewarp']));

libxml_use_internal_errors(true);
simplexml_load_string('<broken');
check(array() !== libxml_get_errors() && !is_wp_error(HS_BG_Games_Replay::parse($replay_zip)), 'Errors left by other libxml users do not reject a valid replay');
libxml_use_internal_errors(false);
check(is_wp_error(HS_BG_Games_Replay::parse(zip_with('replay.xml', '<HSReplay><Game><Player id="2" isMainPlayer="true"/>'))), 'Truncated XML is rejected');
check(is_wp_error(HS_BG_Games_Replay::parse(zip_with('replay.xml', '<HSReplay><Game></Game></HSReplay>'))), 'A replay without the recording player is rejected');
check(is_wp_error(HS_BG_Games_Replay::parse(zip_with('other.xml', $xml))), 'An archive without replay.xml is rejected');
$plain = $tmp . '/plain.zip';
file_put_contents($plain, 'not a zip');
check(is_wp_error(HS_BG_Games_Replay::parse($plain)), 'A non-ZIP file is rejected');
check(!HS_BG_Games_Replay::valid_id('BG"><script>') && !HS_BG_Games_Replay::valid_id('') && HS_BG_Games_Replay::valid_id('TB_BaconUps_045'), 'Card ids are strict');

// ---------- Game record from the real match JSON ----------
$match = json_decode((string) file_get_contents(__DIR__ . '/bg-games/match.json'), true)['data'];
$game = HS_BG_Games_Summary::build($match, $parsed);
check(is_array($game), 'Game record builds');
check($game['id'] === 'ba83a873-08af-4f1a-adba-b77182c76f73' && $game['hero'] === 'TB_BaconShop_HERO_55_SKIN_E' && $game['turns'] === 14, 'Identity fields');
check($game['patch'] === '37.2' && $game['rating'] === 4587 && $game['tribe'] === 'MURLOC' && $game['played_at'] === 1796478726, 'Metadata fields');
check(array_column($game['final'], 'id') === ['BG27_556_G', 'BG34_142', 'TB_BaconUps_045', 'BG22_402', 'BG34_142_G', 'BG26_354', 'BG33_823_G'], 'Final board keeps board order');
check(array_column($game['final'], 'f') === ['gtx', 'sx', 'gl', 'vx', 'gsx', 'tx', 'gtlx'], 'Visible keywords: ' . json_encode(array_column($game['final'], 'f')));
check($game['final'][0]['a'] === 1047 && $game['final'][0]['h'] === 921, 'Final stats');
$spans = array_map(static fn($t) => [$t['tier'], $t['from'], $t['to'], $t['turn']], $game['tiers']);
check($spans === [[1, 1, 1, 1], [2, 2, 3, 3], [3, 4, 5, 5], [4, 6, 6, 6], [5, 7, 7, 7], [6, 8, 14, 14]], 'Tier spans and board snapshots: ' . json_encode($spans));
check($game['tiers'][2]['minions'] === [['BG31_149', 1], ['BG26_354', 1]] && $game['tiers'][0]['spells'] === [['BG28_Spell_01', 1]], 'Purchases land on their tier');
check(array_column($game['tiers'][5]['board'], 'id') === array_column($game['final'], 'id'), 'The last tier ends on the final board');
check($game['power'] === 'BG26_HERO_102p', 'Hero power from the replay is stored');

$skipped = $match;
$skipped['post_match']['tavernTimings'] = [['turn' => 2, 'tavernTier' => 2], ['turn' => 4, 'tavernTier' => 3], ['turn' => 6, 'tavernTier' => 4], ['turn' => 7, 'tavernTier' => 5], ['turn' => 7, 'tavernTier' => 6]];
$tiers = HS_BG_Games_Summary::build($skipped, $parsed)['tiers'];
check($tiers[4]['tier'] === 5 && $tiers[4]['to'] < $tiers[4]['from'] && null === $tiers[4]['board'], 'A tier skipped in the same turn has no board');
check($tiers[5]['from'] === 7 && $tiers[5]['to'] === 14, 'The next tier starts on that turn');

$hostile = $match;
$hostile['post_match']['boardHistory'][7]['board'][0]['cardID'] = '"><img src=x onerror=alert(1)>';
$hostile['post_match']['boardHistory'][7]['board'][1]['tags']['ATK'] = 'NaN';
$clean = HS_BG_Games_Summary::build($hostile, $parsed);
check(count($clean['final']) === 6 && $clean['final'][0]['a'] === 0, 'Invalid provider entities and numbers are dropped or clamped');
check(HS_BG_Games_Summary::build(['review_id' => '../../etc'] + $match, $parsed) === null, 'Invalid review id is rejected');
check(HS_BG_Games_Summary::build(['played_at_ms' => (time() + 2 * 86400) * 1000] + $match, $parsed) === null && HS_BG_Games_Summary::build(['played_at_ms' => $match['played_at_ms'] * 1000] + $match, $parsed) === null, 'A future or microsecond play time is rejected, not clamped');
$history_free = $match;
$history_free['post_match']['boardHistory'] = [];
$fallback = HS_BG_Games_Summary::build($history_free, $parsed);
check(array_column($fallback['final'], 'f') === ['g', '', 'g', '', 'g', '', 'g'], 'Without history the plain final board is used, golden from the id');

// ---------- Catalog: paged refresh, names, skins ----------
Manacost_Koloda_API::$pages = [
    '/api/v1/cards' => [
        1 => ['data' => [
            ['card_id' => 'BG27_556', 'name' => ['ru' => 'Трясинный собиратель'], 'attack' => 4, 'health' => 5, 'golden_variant' => ['card_id' => 'BG27_556_G', 'name' => ['ru' => 'Трясинный собиратель'], 'attack' => 8, 'health' => 10]],
            ['card_id' => 'blizzard:1', 'name' => ['ru' => 'skip'], 'golden_variant' => null],
        ], 'pagination' => ['has_next' => true]],
        2 => ['data' => [['card_id' => 'BG34_142', 'name' => ['ru' => 'Любитель <b>костюмов</b>'], 'attack' => 4, 'health' => 4]], 'pagination' => ['has_next' => false]],
    ],
    '/api/v1/timewarped-cards' => [1 => ['data' => [['card_id' => 'BG37_Giant_805', 'name' => ['ru' => 'Хрономальный грибовед'], 'attack' => 5, 'health' => 7]], 'meta' => ['has_next' => false]]],
    '/api/v1/heroes' => [1 => ['data' => [['card_id' => 'TB_BaconShop_HERO_55', 'name' => ['ru' => 'Грибомант Флургл'], 'attack' => null, 'health' => 30]], 'meta' => ['has_next' => false]]],
];
check(HS_BG_Games_Catalog::refresh(1) === 1 && $options[HS_BG_Games_Catalog::OPTION]['page'] === 2, 'Refresh stops at the page budget and keeps the cursor');
check(HS_BG_Games_Catalog::refresh(10) === 3 && $options[HS_BG_Games_Catalog::OPTION]['complete_at'] > 0, 'Refresh walks every library');
check(HS_BG_Games_Catalog::refresh(10) === 0, 'A complete catalog is not refetched within a day');
check(HS_BG_Games_Catalog::name('BG34_142') === 'Любитель костюмов', 'Names are plain text');
check(HS_BG_Games_Catalog::name('TB_BaconShop_HERO_55_SKIN_E') === 'Грибомант Флургл', 'Hero skins resolve to their hero');
check(HS_BG_Games_Catalog::stats('BG27_556_G') === [8, 10] && HS_BG_Games_Catalog::stats('BG27_556') === [4, 5] && HS_BG_Games_Catalog::stats('TB_BaconShop_HERO_55') === null, 'Base stats of the card and its golden variant');
check(HS_BG_Games_Catalog::name('blizzard:1') === '' && HS_BG_Games_Catalog::name('UNKNOWN_1') === '', 'Unknown ids have no name');
Manacost_Koloda_API::$cards = ['BG37_Giant_885' => ['card_id' => 'BG37_Giant_885', 'name' => ['ru' => 'Хрономальная новинка'], 'attack' => 3, 'health' => 4]];
Manacost_Koloda_API::$calls = [];
check(HS_BG_Games_Catalog::resolve(['BG37_Giant_885', 'BG37_HeroPowerSpell_004', 'BG34_142', 'bad id'], 5) === 1, 'Unlisted cards are looked up one by one');
check(HS_BG_Games_Catalog::name('BG37_Giant_885') === 'Хрономальная новинка' && !in_array('/api/v1/cards/BG34_142', Manacost_Koloda_API::$calls, true), 'Known cards are not asked for');
Manacost_Koloda_API::$calls = [];
check(HS_BG_Games_Catalog::resolve(['BG37_HeroPowerSpell_004'], 5) === 0 && Manacost_Koloda_API::$calls === [], 'A card no library has is not asked for again within a week');

// ---------- Markup ----------
check(HS_BG_Games_Token::stat(999) === '999' && HS_BG_Games_Token::stat(1047) === '1k' && HS_BG_Games_Token::stat(1234) === '1,2k' && HS_BG_Games_Token::stat(12345) === '12k', 'Stat shortening');
$card = HS_BG_Games_Render::card($game);
check(str_contains($card, '<h2 class="hs-bgg-card__name"><a href="https://hs-manacost.ru/battleground/games/ba83a873/">Грибомант Флургл</a></h2>'), 'Hero name links to the game page');
check(str_contains($card, '<a class="hs-bgg-button" href="https://hs-manacost.ru/battleground/games/ba83a873/" target="_blank" rel="noopener"><span>Путь к столу<span class="hs-bgg-button__more"> по уровням таверны</span></span><span class="screen-reader-text">: Грибомант Флургл (откроется в новой вкладке)</span>'), 'Visible button opens the path in a new tab and says so');
check(str_contains($card, 'src="https://art.hearthstonejson.com/v1/256x/TB_BaconShop_HERO_55.webp"'), 'Hero portrait uses the base hero art');
check(preg_match_all('/<li class="hs-bgg-m[ "]/', $card) === 7 && !str_contains($card, 'class="hs-bgg-tier"'), 'Feed card shows only the final board');
check(str_contains($card, '<li class="hs-bgg-m is-g is-t">'), 'Golden taunt token');
check(str_contains($card, 'hs-bgg-m__icon--x') && str_contains($card, 'hs-bgg-m__icon--v'), 'Keyword icons');
check(str_contains($card, 'hs-bgg-m__stat--atk is-up" aria-hidden="true">1k</span>'), 'Buffed attack is marked');
check(str_contains($card, '<a class="hs-bgg-m__hit" href="https://art.hearthstonejson.com/v1/bgs/latest/ruRU/512x/BG27_556.png" data-hs-lightbox data-card="BG27_556" data-caption="Трясинный собиратель, 1047 атаки, 921 здоровья, золотое, провокация" aria-label="Трясинный собиратель, 1047 атаки, 921 здоровья, золотое, провокация"><img class="hs-bgg-lb" src="https://art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/BG27_556.png"'), 'Golden token opens its normal card in the lightbox and is announced');
check(str_contains($card, '<ul class="hs-bgg-board gallery">'), 'A board is one lightbox gallery');
check(str_contains($card, '<a class="hs-bgg-tile" href="https://art.hearthstonejson.com/v1/bgs/latest/ruRU/512x/BG37_Giant_805.png" data-hs-lightbox data-card="BG37_Giant_805" data-caption="Хрономальный грибовед · таверна 3">') && !str_contains($card, 'hs-bgg-tile__tier') && !str_contains($card, 'tier3.webp'), 'Feed chronomal tile opens the card and shows no tavern tier');
check(str_contains($card, '<span class="hs-bgg-crop hs-bgg-tile__art"><img src="https://art.hearthstonejson.com/v1/256x/BG37_Giant_805.webp"'), 'Chronomal art is cropped past white margins');
check(str_contains($card, '<li class="hs-bgg-badge hs-bgg-badge--rating"><span class="hs-bgg-badge__crown" aria-hidden="true"></span><span class="screen-reader-text">Рейтинг </span>4' . "\u{00A0}" . '587</li>'), 'Rating badge');
check(str_contains($card, 'hs-bgg-badge--tribe"><span class="hs-bgg-crop hs-bgg-badge__art"><img src="https://art.hearthstonejson.com/v1/256x/BGS_020.webp"') && str_contains($card, '</span>Мурлоки</li>'), 'Minion type badge with its portrait');
check(str_contains($card, 'data-card-base') === false && str_contains(HS_BG_Games_Render::page([$game], 1, 1, 0, [$game], ['hero' => '', 'type' => '', 'rating' => 0], 1), 'data-card-base="https://art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/"'), 'Root tells the script where rendered cards live');
check(!str_contains($card, '<script') && !str_contains($card, 'onerror'), 'No raw markup');
check(str_contains($card, '<a class="hs-bgg-button hs-bgg-button--quiet" href="https://hs-manacost.ru/battleground/games/ba83a873/share/" download="manacost-bg-ba83a873.jpg">') && str_contains($card, '<span class="hs-bgg-button__text">Скачать картинку</span><span class="screen-reader-text">: Грибомант Флургл</span></a><a class="hs-bgg-button"'), 'Download button before the path button');
check(str_contains($card, '<button type="button" class="hs-bgg-copy hs-bgg-copy--corner" data-shortcode="[hs_bg_game id=&quot;ba83a873&quot;]"') && str_contains($card, '" hidden>'), 'Hidden shortcode button in the card corner');
$embedded = HS_BG_Games_Render::card($game, 'embed');
check(str_contains($embedded, '<h3 class="hs-bgg-card__name">') && str_contains($embedded, '<h4 class="hs-bgg-label">Хрономальные карты</h4>') && !str_contains($embedded, 'hs-bgg-copy') && str_contains($embedded, 'data-group="embed-ba83a873"'), 'In an article: lower headings, no shortcode button');
check(str_contains(HS_BG_Games_Render::card(['timewarp' => [['tier' => 4, 'id' => 'BG37_HeroPowerSpell_000']]] + $game), '<span class="hs-bgg-tile__name">Хрономальная сила героя</span>'), 'Unknown timewarped hero power is labelled as one');
check(str_contains(HS_BG_Games_Render::card(['hero' => 'UNKNOWN_HERO', 'timewarp' => [], 'tribe' => 'NOPE', 'rating' => 0] + $game), '>Герой</a>') && str_contains(HS_BG_Games_Render::card(['timewarp' => []] + $game), 'Не выбирались'), 'Fallbacks for unknown hero, type, rating and no picks');

$detail = HS_BG_Games_Render::game($game);
check(str_contains($detail, '<header class="hs-bgg-head hs-bgg-head--game">') && str_contains($detail, '<h1 class="hs-bgg-head__title">Грибомант Флургл: путь к итоговому столу</h1>'), 'Game page heading band with the title');
check(str_contains($detail, '<img class="hs-bgg-head__art hs-bgg-head__art--hero" src="https://art.hearthstonejson.com/v1/512x/TB_BaconShop_HERO_55.webp"'), 'The band shows the game\'s own hero (base art for a skin)');
check(str_contains($detail, '<a href="https://hs-manacost.ru/battleground/games/">Финальные столы</a><span class="hs-bgg-head__sep" aria-hidden="true">›</span><span aria-current="page">Грибомант Флургл</span></nav>') && !str_contains($detail, 'hs-bgg-back'), 'Breadcrumbs lead back to the feed');
check(str_contains($detail, 'class="hs-bgg-button hs-bgg-button--quiet" href="https://replays.firestoneapp.com/?reviewId=ba83a873-08af-4f1a-adba-b77182c76f73" rel="nofollow noopener" target="_blank"') && preg_match('~</header>.*<div class="hs-bgg-toolbar"><nav class="hs-bgg-jump".*</nav><p class="hs-bgg-actions">~s', $detail) === 1, 'Section links and the actions open the content, so the band keeps the size of every other head');
check(preg_match_all('/<li class="hs-bgg-m[ "]/', $detail) === 7 + array_sum(array_map(static fn($t) => count($t['board'] ?? []), $game['tiers'])), 'Every board minion is rendered on the game page');
check(substr_count($detail, '<li class="hs-bgg-tier" id="tier-') === 6 && str_contains($detail, 'ходы 8–14'), 'Path has every tier with its turns');
check(substr_count($detail, '<a href="#tier-') === 6 && str_contains($detail, 'assets/tier6.webp" alt="" width="42" height="44"'), 'Tier shields link to each tier');
check(str_contains($detail, '<a href="https://art.hearthstonejson.com/v1/bgs/latest/ruRU/512x/BG37_Giant_805.png" data-hs-lightbox data-caption="Хрономальный грибовед · таверна 3"><img src="https://art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/BG37_Giant_805.png" alt="Хрономальный грибовед"'), 'Chronomal pick as a rendered card that opens larger');
check(str_contains($detail, '<nav class="hs-bgg-jump" aria-label="Разделы партии"><ul><li><a href="#board">Итоговый стол</a></li><li><a href="#chrono">Хрономальные карты</a></li><li><a href="#stats">Статистика</a></li><li><a href="#path">Путь по тавернам</a></li></ul></nav>'), 'Jump links to every section');
check(str_contains($detail, '<section class="hs-bgg-section" id="stats">') && substr_count($detail, '<figure class="hs-bgg-chart') === 4, 'Four charts on the game page');
check(str_contains($detail, '<h4 class="hs-bgg-label">Куплены существа</h4><ul class="hs-bgg-buys gallery"><li><a class="hs-bgg-buy" href="https://art.hearthstonejson.com/v1/bgs/latest/ruRU/512x/BG31_149.png" data-hs-lightbox data-card="BG31_149" data-caption="Карта" aria-label="Карта" title="Карта">'), 'Purchases are portraits that open the card');
check(str_contains($detail, 'href="https://replays.firestoneapp.com/?reviewId=ba83a873-08af-4f1a-adba-b77182c76f73" rel="nofollow noopener" target="_blank"'), 'Replay link');
check(str_contains($detail, '<p class="hs-bgg-actions"><a class="hs-bgg-button hs-bgg-button--quiet" href="https://hs-manacost.ru/battleground/games/ba83a873/share/" download="manacost-bg-ba83a873.jpg">') && str_contains($detail, 'class="hs-bgg-copy hs-bgg-copy--inline"'), 'Game page offers the picture and the shortcode');
check(str_contains(HS_BG_Games_Render::game(['timewarp' => []] + $game), 'хрономальные карты не выбирались'), 'Game page without picks');
$skipped_page = HS_BG_Games_Render::game(HS_BG_Games_Summary::build($skipped, $parsed));
check(str_contains($skipped_page, 'Таверну сразу повысили дальше.'), 'Skipped tier note');
$empty = HS_BG_Games_Render::page([], 1, 1, 0, [], ['hero' => '', 'type' => '', 'rating' => 0], 0);
check(str_contains($empty, 'Партии загружаются') && str_contains($empty, 'id="hs-bg-games"'), 'Empty state');
$paged = HS_BG_Games_Render::page([$game], 2, 3, 1796480000, [$game], ['hero' => '', 'type' => '', 'rating' => 0], 1);
check(str_contains($paged, '<span aria-current="page">2</span>') && str_contains($paged, 'href="https://hs-manacost.ru/battleground/games/"') && str_contains($paged, 'href="https://hs-manacost.ru/battleground/games/page/3/"'), 'Pager links');

$pager_filter = ['hero' => '', 'type' => 'MURLOC', 'rating' => 8000];
foreach ([1, 2, 12, 23, 24] as $current) {
    $long_feed = HS_BG_Games_Render::page([$game], $current, 24, 1796480000, [$game], $pager_filter, 236);
    preg_match('~<nav class="hs-bgg-pager".*?</nav>~s', $long_feed, $pager);
    check(isset($pager[0]) && substr_count($pager[0], '<a ') <= 4 && str_contains($pager[0], '<span aria-current="page">' . $current . '</span>'), 'Long feed keeps a compact current page ' . $current);
    foreach ([1, $current - 1, $current + 1, 24] as $target) {
        if ($target !== $current && $target >= 1 && $target <= 24) {
            check(str_contains($pager[0], 'href="' . esc_url(HS_BG_Games_Filters::url($pager_filter, $target)) . '">' . $target . '</a>'), 'Reach page ' . $target . ' from ' . $current . ' with both filters');
        }
    }
}

// ---------- Series and charts ----------
check($game['series']['stats'] === [4, 4, 8, 12, 69, 125, 205, 182, 1577, 2457, 6195, 7370, 13124, 22209], 'Board strength per turn');
check($game['series']['mmr'] === [4587, 4887] && $game['series']['streak'] === 5 && count($game['series']['rivals']) === 7 && count($game['series']['hp']) === 14, 'Rating, streak and health of all eight heroes');
check($game['series']['damage'][0] === ['BG26_354', 13221] && $game['series']['damage'][1] === ['BG34_142', 10333], 'Damage dealers, golden copies counted with their normal card');
check(array_sum($game['series']['bought']) === 63, 'Purchases per turn add up to the replay count');
check($game['series']['v'] === HS_BG_Games_Summary::SERIES_VERSION && count($game['series']['powers']) === 14 && array_sum($game['series']['powers']) === 0, 'Hero power uses per turn (a passive power is never pressed)');
check($game['series']['triples'] === [[4, 6], [5, 6], [5, 6], [7, 6]] && array_sum($game['series']['freezes']) === 2 && $game['series']['kills'] === 69, 'Triples, freezes and kills');
check($game['series']['offered'] === ['TB_BaconShop_HERO_36', 'TB_BaconShop_HERO_39_SKIN_F', 'TB_BaconShop_HERO_55_SKIN_E', 'TB_BaconShop_HERO_72'], 'Heroes offered at the start');
$odd = $match;
$odd['post_match']['tripleTimings'] = [['turn' => 99, 'tierOfTripledMinion' => 3], 'x', ['turn' => 2, 'tierOfTripledMinion' => 'NaN']];
$odd['post_match']['heroesOffered'] = ['"><b>', 'TB_BaconShop_HERO_36', 'TB_BaconShop_HERO_36', 5];
$odd_series = HS_BG_Games_Summary::series_of($odd);
check($odd_series['triples'] === [[2, 0]] && $odd_series['offered'] === ['TB_BaconShop_HERO_36'], 'Invalid triples and heroes are dropped');
$noseries = HS_BG_Games_Summary::series_of(['turns' => 3]);
check($noseries['stats'] === [0, 0, 0] && $noseries['hp'] === [] && $noseries['mmr'] === [] && $noseries['damage'] === [], 'Missing provider data gives empty series');
$charts = HS_BG_Games_Charts::section($game);
check(str_contains($charts, '<dt>Рейтинг после игры</dt><dd><span class="hs-bgg-figure__value">4' . "\u{00A0}" . '887</span><span class="hs-bgg-figure__note is-up">+300 за игру</span>'), 'Rating figure with its change');
check(str_contains($charts, '<span class="hs-bgg-figure__value">22' . "\u{00A0}" . '209</span>') && str_contains($charts, '<dt>Лучшая серия побед</dt>'), 'Final strength and best streak');
check(preg_match('#<span style="bottom:100%">100k</span>#', $charts) === 1 && str_contains($charts, '<span style="bottom:0%">1</span>'), 'Logarithmic strength axis from 1 to 100k');
check(substr_count($charts, 'class="hs-bgg-plot__mark"') === 5, 'Tavern upgrades are marked on the strength chart');
check(str_contains($charts, 'data-tip="Ход 14' . "\n" . 'Сила стола: 22' . "\u{00A0}" . '209"'), 'Strength tooltip per turn');
check(substr_count($charts, '<li data-tip="Ход ') === 14 && str_contains($charts, '--hs-bgg-turns:14'), 'One column group per turn');
check(str_contains($charts, '<li><span class="hs-bgg-key hs-bgg-key--line hs-bgg-s1"></span>Грибомант Флургл</li>'), 'Health legend names the hero');
check(substr_count($charts, '<details class="hs-bgg-chart__table">') === 4 && substr_count($charts, '<table>') === 4, 'Every chart has a table view');
check(!str_contains($charts, 'left:%') && !str_contains($charts, 'bottom:%') && !str_contains($charts, 'NAN') && !str_contains($charts, 'INF'), 'No empty or invalid coordinates');
check(HS_BG_Games_Charts::section(['series' => ['stats' => [0, 0]]] + $game) === '' && HS_BG_Games_Charts::section(array_diff_key($game, ['series' => 1])) === '', 'Games without series render no statistics');
check(str_contains($charts, '<dt>Тройки</dt><dd><span class="hs-bgg-figure__value">4</span><span class="hs-bgg-figure__note">на ходах 4, 5, 7</span>') && str_contains($charts, '<dt>Убито существ соперников</dt>') && str_contains($charts, '<dt>Заморозок таверны</dt>'), 'Triples, kills and freezes figures');
check(str_contains($charts, '<h3 class="hs-bgg-label">Выбор героя в начале партии</h3>') && substr_count($charts, '<li class="hs-bgg-offer') === 4 && str_contains($charts, '<li class="hs-bgg-offer is-chosen" data-card="TB_BaconShop_HERO_55" tabindex="0">') && str_contains($charts, '<span class="hs-bgg-offer__mark">выбран</span>'), 'Offered heroes, the chosen one marked');
check(!str_contains($charts, 'Сила героя по ходам'), 'No hero power chart for a power never pressed');
$pressed = $game;
$pressed['series']['powers'] = [0, 1, 1, 0, 2, 1, 1, 1, 1, 1, 1, 1, 1, 2];
$power_charts = HS_BG_Games_Charts::section($pressed);
check(substr_count($power_charts, '<figure class="hs-bgg-chart') === 5 && str_contains($power_charts, 'Сила героя по ходам') && str_contains($power_charts, 'Нажата 14 раз за 12 ходов'), 'Hero power chart with total uses and turns');
check(str_contains($power_charts, '<p class="hs-bgg-power" data-card="BG26_HERO_102p" tabindex="0">') && str_contains($power_charts, '<li data-tip="Ход 5' . "\n" . 'Сила героя: 2">'), 'Hero power card above its per-turn columns');
check(!str_contains(substr($power_charts, strpos($power_charts, 'Сила героя по ходам')), '<ul class="hs-bgg-legend"><li><span class="hs-bgg-key hs-bgg-s1"></span>Сила героя'), 'A single series has no legend');
check(HS_BG_Games_Figures::plural(1, 'ход', 'хода', 'ходов') === 'ход' && HS_BG_Games_Figures::plural(3, 'ход', 'хода', 'ходов') === 'хода' && HS_BG_Games_Figures::plural(12, 'ход', 'хода', 'ходов') === 'ходов' && HS_BG_Games_Figures::times(21) === '21 раз', 'Russian plurals');

// ---------- Route and SEO ----------
check(HS_BG_Games_Page::route('/battleground/games/') === ['page' => 1, 'game' => '', 'share' => false] && HS_BG_Games_Page::route('/battleground/games') === ['page' => 1, 'game' => '', 'share' => false], 'Base path');
check(HS_BG_Games_Page::route('/battleground/games/page/4/') === ['page' => 4, 'game' => '', 'share' => false], 'Page path');
check(HS_BG_Games_Page::route('/battleground/games/ba83a873/') === ['page' => 1, 'game' => 'ba83a873', 'share' => false], 'Game path');
check(HS_BG_Games_Page::route('/battleground/games/ba83a873/share/') === ['page' => 1, 'game' => 'ba83a873', 'share' => true] && HS_BG_Games_Page::route('/battleground/games/ba83a873/share') === ['page' => 1, 'game' => 'ba83a873', 'share' => true], 'Share picture path (no file extension: nginx answers *.jpg from disk)');
foreach (['/battleground/', '/battleground/games/page/0/', '/battleground/games/page/1000/', '/battleground/games/x/', '/battlegrounds/games/', '/battleground/games/BA83A873/', '/battleground/games/ba83a873-08af/', '/battleground/games/ba83a873/share.jpg', '/battleground/games/ba83a873/share/x/', '/battleground/games/share/'] as $other) {
    check(HS_BG_Games_Page::route($other) === null, 'Foreign path ' . $other);
}
$_SERVER['REQUEST_URI'] = '/battleground/games/page/2/?utm=x';
check(HS_BG_Games_Page::request(['pagename' => 'battleground/games']) === ['hs_bg_games' => 2], 'Request is replaced by the private query var');
$_SERVER['REQUEST_URI'] = '/battleground/games/ba83a873/';
check(HS_BG_Games_Page::request(['attachment' => 'ba83a873']) === ['hs_bg_games' => 1, 'hs_bg_game' => 'ba83a873'], 'Game request');
$_SERVER['REQUEST_URI'] = '/battleground/games/ba83a873/share/';
check(HS_BG_Games_Page::request(['attachment' => 'share']) === ['hs_bg_games' => 1, 'hs_bg_game' => 'ba83a873', 'hs_bg_share' => 1], 'Share picture request');
$_SERVER['REQUEST_URI'] = '/any-article/?hs_bg_share=1';
check(HS_BG_Games_Page::request(['name' => 'any-article', 'hs_bg_share' => '1']) === ['name' => 'any-article'], 'The share var cannot be injected either');
$_SERVER['REQUEST_URI'] = '/battlegrounds/';
check(HS_BG_Games_Page::request(['pagename' => 'battlegrounds']) === ['pagename' => 'battlegrounds'], 'Other requests are untouched');
$_SERVER['REQUEST_URI'] = '/any-article/?hs_bg_games=1&hs_bg_game=a';
check(HS_BG_Games_Page::request(['name' => 'any-article', 'hs_bg_games' => '1', 'hs_bg_game' => 'a']) === ['name' => 'any-article'], 'Private vars cannot be injected on other URLs');
$_SERVER['REQUEST_URI'] = '/battleground/games/page/2/%41';
check(HS_BG_Games_Page::request(['error' => '404']) === ['error' => '404'], 'Encoded junk after a feed path is not routed');
$options[HS_BG_Games_Page::DISABLE_OPTION] = 1;
$_SERVER['REQUEST_URI'] = '/battleground/games/';
check(HS_BG_Games_Page::request(['error' => '404']) === ['error' => '404'], 'Disabled page falls back to WordPress');
unset($options[HS_BG_Games_Page::DISABLE_OPTION]);

$wp_query = new WP_Query();
check(HS_BG_Games_Seo::title('Home') === 'Home' && HS_BG_Games_Seo::canonical('https://x/') === 'https://x/', 'Filters ignore other pages');
check(HS_BG_Games_Seo::indexpilot_title('Site', null) === 'Site' && HS_BG_Games_Seo::indexpilot_canonical('https://x/', null) === 'https://x/' && HS_BG_Games_Seo::indexpilot_description('d', null) === 'd', 'IndexPilot filters ignore other pages');
$levels = ob_get_level();
HS_BG_Games_Seo::head_start();
check(ob_get_level() === $levels && HS_BG_Games_Seo::social_head('<meta property="og:title" content="Hearthstone">') === '<meta property="og:title" content="Hearthstone">', 'Other pages keep their head');
$wp_query->vars['hs_bg_games'] = 2;
HS_BG_Games_Page::parse_query($wp_query);
check(!$wp_query->is_home && !$wp_query->is_404, 'Feed is not home or 404');
check(HS_BG_Games_Page::posts_pre_query(null, $wp_query) === [] && HS_BG_Games_Page::pre_handle_404(false, $wp_query) === true, 'No posts query and no 404');
check(HS_BG_Games_Seo::canonical('https://hs-manacost.ru/') === 'https://hs-manacost.ru/battleground/games/page/2/', 'Self canonical');
check(str_contains((string) HS_BG_Games_Seo::title('Home'), 'страница 2'), 'Paged title');
check(HS_BG_Games_Seo::robots(['index' => true, 'max-image-preview' => 'large']) === ['noindex' => true, 'follow' => true], 'Deeper pages are noindex, follow');
check(HS_BG_Games_Seo::aioseo_robots(['noindex' => '', 'nofollow' => 'nofollow'])['noindex'] === 'noindex', 'AIOSEO robots too');
$wp_query->vars['hs_bg_games'] = 1;
check(HS_BG_Games_Seo::robots(['noindex' => true]) === ['noindex' => true] && HS_BG_Games_Seo::robots(['max-image-preview' => 'large']) === ['max-image-preview' => 'large'], 'First page keeps the site directives (a noindex staging stays noindex)');
check(HS_BG_Games_Seo::aioseo_robots(['noindex' => '']) === ['noindex' => ''], 'First page adds no AIOSEO noindex');
check(HS_BG_Games_Seo::document_title('Home') === esc_html((string) HS_BG_Games_Seo::title('Home')), 'Core title is escaped');
$context = (object) ['type' => 'home', 'subtype' => ''];
check(HS_BG_Games_Seo::indexpilot_title('Манакост Hearthstone', $context) === HS_BG_Games_Seo::title('Home') && str_starts_with((string) HS_BG_Games_Seo::indexpilot_title('Манакост Hearthstone', $context), 'Сборки и финальные столы Полей сражений'), 'IndexPilot title (Newspaper prints it through wp_title)');
check(HS_BG_Games_Seo::indexpilot_canonical('', $context) === 'https://hs-manacost.ru/battleground/games/' && str_starts_with((string) HS_BG_Games_Seo::indexpilot_description('', $context), 'Финальные столы сильных игроков на Полях сражений'), 'IndexPilot canonical and description');
$wp_query->is_404 = true;
check(HS_BG_Games_Seo::title('Home') === 'Home' && HS_BG_Games_Seo::canonical('https://x/') === 'https://x/' && HS_BG_Games_Page::body_class(['error404']) === ['error404'], 'A 404 answer keeps the 404 metadata');
$wp_query->is_404 = false;
$options[HS_BG_Games_Page::DISABLE_OPTION] = 1;
check(HS_BG_Games_Page::current() === 0 && HS_BG_Games_Page::posts_pre_query(null, $wp_query) === [] , 'Disabled page turns every filter off');
unset($options[HS_BG_Games_Page::DISABLE_OPTION]);
$social = HS_BG_Games_Seo::social(['og:url' => 'https://hs-manacost.ru/', 'og:type' => 'article']);
check($social['og:url'] === 'https://hs-manacost.ru/battleground/games/' && $social['og:type'] === 'website', 'Social tags');
// IndexPilot resolves the virtual page as the home page: its social tags and page schema node are corrected.
$indexpilot_head = '<!-- IndexPilot -->' . "\n" . '<meta property="og:title" content="Hearthstone">' . "\n" . '<meta property="og:description" content="Главная &amp; новости">' . "\n" . '<meta property="og:url" content="https://hs-manacost.ru/battleground/games/">' . "\n" . '<meta name="twitter:title" content="Hearthstone">' . "\n" . '<meta name="twitter:description" content="Главная">' . "\n" . '<meta name="description" content="Лента">';
$corrected       = HS_BG_Games_Seo::social_head($indexpilot_head);
check(substr_count($corrected, 'content="Сборки и финальные столы') === 2 && substr_count($corrected, 'content="Финальные столы сильных игроков') === 2 && !str_contains($corrected, 'Hearthstone"') && !str_contains($corrected, 'Главная'), 'Social title and description of the feed replace the home page ones');
check(str_contains($corrected, '<meta property="og:url" content="https://hs-manacost.ru/battleground/games/">') && str_contains($corrected, '<meta name="description" content="Лента">'), 'Other head tags are left alone');
$levels = ob_get_level();
ob_start();
HS_BG_Games_Seo::head_start();
echo $indexpilot_head;
HS_BG_Games_Seo::head_finish();
$printed = (string) ob_get_clean();
check(ob_get_level() === $levels && str_contains($printed, '<meta property="og:title" content="Сборки и финальные столы'), 'The feed head is buffered and printed corrected');
final class Fixture_Graph {
    /** @var array<string, array<string, mixed>> */
    public array $nodes = [];
    public function add(array $node): void { $this->nodes[(string) $node['@id']] = $node; }
    public function nodes(): array { return array_values($this->nodes); }
}
$graph = new Fixture_Graph();
$graph->add(['@id' => 'https://hs-manacost.ru/#webpage', '@type' => 'CollectionPage', 'url' => 'https://hs-manacost.ru/', 'name' => 'Игры на Полях сражений']);
$graph->add(['@id' => 'https://hs-manacost.ru/#primaryimage', '@type' => 'ImageObject', 'url' => 'https://hs-manacost.ru/logo.png', 'width' => 512, 'height' => 512]);
$graph->add(['@id' => 'https://hs-manacost.ru/#website', '@type' => 'WebSite', 'url' => 'https://hs-manacost.ru/']);
HS_BG_Games_Seo::graph($graph, null);
check($graph->nodes['https://hs-manacost.ru/#webpage']['url'] === 'https://hs-manacost.ru/battleground/games/' && $graph->nodes['https://hs-manacost.ru/#website']['url'] === 'https://hs-manacost.ru/' && count($graph->nodes) === 4, 'Schema page node points at the feed, the site node stays');
check($graph->nodes['https://hs-manacost.ru/#primaryimage']['url'] === 'https://fixture.invalid/wp-content/mu-plugins/hs-bg-games/assets/masthead-1640.webp' && $graph->nodes['https://hs-manacost.ru/#primaryimage']['width'] === 1640, 'Primary schema image uses the Battlegrounds masthead instead of the site logo');
check(($graph->nodes['https://hs-manacost.ru/battleground/games/#breadcrumb']['@type'] ?? '') === 'BreadcrumbList' && $graph->nodes['https://hs-manacost.ru/#webpage']['breadcrumb'] === ['@id' => 'https://hs-manacost.ru/battleground/games/#breadcrumb'], 'The page node points at its breadcrumbs');

$options[HS_BG_Games_Sync::OPTION] = ['games' => [$game], 'failed' => [], 'updated' => 1];
$wp_query->vars['hs_bg_game'] = 'ba83a873';
check(HS_BG_Games_Page::current_game()['id'] === $game['id'], 'Game page finds its game by the short id');
check(HS_BG_Games_Seo::canonical('https://hs-manacost.ru/') === 'https://hs-manacost.ru/battleground/games/ba83a873/', 'Game page canonical');
check(str_starts_with((string) HS_BG_Games_Seo::title('Home'), 'Грибомант Флургл: путь к итоговому столу'), 'Game page title');
check(HS_BG_Games_Seo::indexpilot_canonical('', null) === 'https://hs-manacost.ru/battleground/games/ba83a873/' && str_starts_with((string) HS_BG_Games_Seo::indexpilot_title('Site', null), 'Грибомант Флургл'), 'IndexPilot meta of a game page');
check(isset(HS_BG_Games_Seo::robots([])['noindex']) && HS_BG_Games_Seo::aioseo_robots(['noindex' => ''])['noindex'] === 'noindex', 'Game pages are noindex, follow');
$game_social = HS_BG_Games_Seo::social([]);
check($game_social['og:image'] === 'https://hs-manacost.ru/battleground/games/ba83a873/share/' && $game_social['og:image:width'] === '1200' && $game_social['twitter:card'] === 'summary_large_image', 'Game page shares its picture');
$with_image = HS_BG_Games_Seo::social_head('<!-- IndexPilot -->' . "\n" . '<meta property="og:image" content="https://hs-manacost.ru/default.png">' . "\n" . '<meta property="og:image:width" content="512">' . "\n" . '<meta name="twitter:card" content="summary">' . "\n" . '<!-- /IndexPilot -->');
check(substr_count($with_image, 'og:image:alt') === 1 && str_contains($with_image, '<meta property="og:image" content="https://hs-manacost.ru/battleground/games/ba83a873/share/">') && str_contains($with_image, 'content="1200"') && str_contains($with_image, '<meta name="twitter:card" content="summary_large_image">') && !str_contains($with_image, 'default.png'), 'The site picture is replaced by the game picture');
$without_image = HS_BG_Games_Seo::social_head('<!-- IndexPilot -->' . "\n" . '<meta property="og:title" content="Hearthstone">' . "\n" . '<!-- /IndexPilot -->');
check(substr_count($without_image, '/share/') === 2 && strpos($without_image, 'og:image') < strpos($without_image, '<!-- /IndexPilot -->'), 'Without a site picture the game picture is added inside the SEO block');
$redirect = static function (string $uri): string {
    $_SERVER['REQUEST_URI'] = $uri;
    $_SERVER['QUERY_STRING'] = (string) parse_url($uri, PHP_URL_QUERY);
    try {
        HS_BG_Games_Page::prepare();
    } catch (Redirected $redirect) {
        return $redirect->getMessage();
    }
    return 'no redirect';
};
check($redirect('/battleground/games/ba83a873?utm_source=tg') === '301 /battleground/games/ba83a873/?utm_source=tg', 'Game path without a slash redirects and keeps campaign tags');
$wp_query->vars['hs_bg_game'] = 'deadbeef';
check(HS_BG_Games_Page::current_game() === null, 'Unknown game is not found');
$GLOBALS['status'] = 0;
check($redirect('/battleground/games/deadbeef') === 'no redirect' && $GLOBALS['status'] === 404 && $wp_query->is_404, 'Unknown game is a 404 before any redirect');
$wp_query->is_404 = false;
unset($wp_query->vars['hs_bg_game']);
$wp_query->vars['hs_bg_games'] = 1;
check($redirect('/battleground/games/page/1/') === '301 /battleground/games/', 'First page alias redirects to the feed');
// IndexPilot hooks its title, description and canonical on template_redirect (priority 10): the page must not
// print and exit before that, so it is built there and printed from its template.
HS_BG_Games_Page::forget();
$GLOBALS['status'] = 0;
ob_start();
$prepared = $redirect('/battleground/games/');
$printed  = (string) ob_get_clean();
check($prepared === 'no redirect' && $printed === '' && $GLOBALS['status'] === 200 && str_contains(HS_BG_Games_Page::body(), '<header class="hs-bgg-head">'), 'The feed is built on template_redirect without printing');
check(str_ends_with(HS_BG_Games_Page::template('/theme/index.php'), '/hs-bg-games/template.php') && is_file(HS_BG_Games_Page::template('/theme/index.php')), 'The feed is printed from its own template');
$wp_query->is_404 = true;
check(HS_BG_Games_Page::template('/theme/404.php') === '/theme/404.php', 'A 404 set after the page was built keeps the theme template');
$wp_query->is_404 = false;
HS_BG_Games_Page::forget();
check(HS_BG_Games_Page::template('/theme/index.php') === '/theme/index.php' && HS_BG_Games_Page::body() === '', 'Other requests keep their template');
$wp_query->vars['hs_bg_game'] = 'deadbeef';
unset($wp_query->vars['hs_bg_game'], $options[HS_BG_Games_Sync::OPTION]);
$other = new WP_Query(false);
$other->vars['hs_bg_games'] = 1;
check(HS_BG_Games_Page::posts_pre_query(null, $other) === null, 'Secondary queries are untouched');

// ---------- Filters ----------
$other_game = ['id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'hero' => 'BG36_HERO_002_SKIN_A', 'tribe' => 'PIRATE', 'rating' => 8400] + $game;
$pool = [$game, $other_game, ['id' => 'aaaaaaaa-0000-4000-8000-000000000002', 'rating' => 6100] + $game];
check(HS_BG_Games_Filters::parse(['hero' => 'TB_BaconShop_HERO_55', 'type' => 'pirate', 'rating' => '8000'], $pool) === ['hero' => 'TB_BaconShop_HERO_55', 'type' => 'PIRATE', 'rating' => 8000], 'Valid filter values');
check(HS_BG_Games_Filters::parse(['hero' => 'TB_BaconShop_HERO_99', 'type' => '<script>', 'rating' => '7777', 'x' => ['a']], $pool) === ['hero' => '', 'type' => '', 'rating' => 0], 'Unknown heroes, types and thresholds are ignored');
check(count(HS_BG_Games_Filters::apply($pool, ['hero' => 'BG36_HERO_002', 'type' => '', 'rating' => 0])) === 1 && count(HS_BG_Games_Filters::apply($pool, ['hero' => '', 'type' => 'MURLOC', 'rating' => 6000])) === 1, 'Filters combine');
check(HS_BG_Games_Filters::url(['hero' => '', 'type' => 'MURLOC', 'rating' => 6000], 2) === 'https://hs-manacost.ru/battleground/games/page/2/?type=murloc&rating=6000', 'Filter URL keeps the page');
$bar = HS_BG_Games_Filters::render($pool, ['hero' => '', 'type' => 'MURLOC', 'rating' => 0], 2);
check(str_contains($bar, '<a class="hs-bgg-opt is-current" href="https://hs-manacost.ru/battleground/games/?type=murloc" aria-current="true"><span class="hs-bgg-crop hs-bgg-opt__art"><img src="https://art.hearthstonejson.com/v1/256x/BGS_020.webp"'), 'Selected type with its portrait');
check(str_contains($bar, '<span class="hs-bgg-opt__name">Пираты</span><span class="hs-bgg-opt__count">1</span>'), 'Other types keep their own counts');
check(str_contains($bar, '<span class="hs-bgg-opt__name">Все герои</span><span class="hs-bgg-opt__count">2</span>') && str_contains($bar, 'Найдено 2 партии') && str_contains($bar, '>Сбросить фильтры</a>'), 'Hero counts follow the type filter; summary and reset');
check(str_contains($bar, '<span class="hs-bgg-opt__crown" aria-hidden="true"></span><span class="hs-bgg-opt__name">8' . "\u{00A0}" . '000+</span><span class="hs-bgg-opt__count">0</span>') === false && str_contains($bar, '6' . "\u{00A0}" . '000+'), 'Only reachable rating thresholds are offered');
ob_start();
HS_BG_Games_Page::preload();
$mobile_preload = (string) ob_get_clean();
check(1 === substr_count($mobile_preload, '<link') && str_contains($mobile_preload, '/heads/bg-games-960.webp?ver=') && str_contains($mobile_preload, ' 1680w" imagesizes="' . HS_Section_Masthead::HEAD_SIZES . '"'), 'A cold visit requests the heading picture from the head');
$other_hints = '<link rel="preload" data-rocket-preload as="image" href="other.jpg"><link data-rocket-preload as="style" href="game.css">';
$old_hint = '<link rel="preload" data-rocket-preload as="image" href="https://fixture.invalid/wp-content/mu-plugins/hs-bg-games/assets/masthead-820.webp" imagesrcset="https://fixture.invalid/wp-content/mu-plugins/hs-bg-games/assets/masthead-1640.webp 1640w">';
$wide_hint = '<link as="image" imagesrcset="/wp-content/mu-plugins/hs-bg-games/assets/masthead-1640.webp 1640w" data-rocket-preload rel="preload">';
$own_hint = '<link rel="preload" data-rocket-preload as="image" href="https://fixture.invalid/wp-content/mu-plugins/hs-manacost-category-archive/heads/bg-games-960.webp">';
check(HS_BG_Games_Page::drop_band_hints($other_hints . $old_hint . $wide_hint . $own_hint . $mobile_preload) === $other_hints . $mobile_preload, 'Only stale or duplicate WP Rocket masthead hints are removed');
$feed_page = HS_BG_Games_Render::page([$game], 1, 1, 1796480000, $pool, ['hero' => '', 'type' => '', 'rating' => 0], 3);
preg_match('/imagesrcset="([^"]+)" imagesizes="([^"]+)"/', $mobile_preload, $hint);
check(str_contains($feed_page, 'srcset="' . $hint[1] . '" sizes="' . $hint[2] . '" alt="" width="960" height="260" fetchpriority="high"'), 'The picture has the candidates of its preload, so only one of them is downloaded');
check(str_contains($feed_page, '<div class="td-container-wrap hs-bgg-headwrap"><header class="hs-bgg-head">') && str_contains($feed_page, 'hs-bgg-head__art--own') && str_contains($feed_page, '<b>3</b> партии в ленте</li>'), 'Heading band with art and archive size, outside the content column');
check(str_contains($feed_page, '<nav class="hs-bgg-head__crumbs" aria-label="Вы здесь"><a href="https://hs-manacost.ru/">Главная</a><span class="hs-bgg-head__sep" aria-hidden="true">›</span><a href="https://hs-manacost.ru/category/polya-srazhenij/">Поля сражений</a><span class="hs-bgg-head__sep" aria-hidden="true">›</span><span aria-current="page">Финальные столы</span></nav>'), 'Breadcrumbs like the category pages');
check(str_contains($feed_page, '<h1 class="hs-bgg-head__title">Сборки и финальные столы Полей сражений</h1>') && !str_contains($feed_page, 'средний рейтинг') && !str_contains($feed_page, 'Наведите на карту'), 'Heading without the average rating or the usage hint');
check(str_contains($bar, '<details class="hs-bgg-drop"><summary class="hs-bgg-drop__toggle" aria-describedby="hs-bgg-filter-hero"><span class="hs-bgg-drop__name">Все герои</span><span class="hs-bgg-opt__count">2</span>') && str_contains($bar, '<ul class="hs-bgg-drop__list" aria-labelledby="hs-bgg-filter-hero">'), 'Heroes are a dropdown');
$hero_bar = HS_BG_Games_Filters::render($pool, ['hero' => 'BG36_HERO_002', 'type' => '', 'rating' => 0], 1);
check(str_contains($hero_bar, '<summary class="hs-bgg-drop__toggle" aria-describedby="hs-bgg-filter-hero"><span class="hs-bgg-crop hs-bgg-opt__art"><img src="https://art.hearthstonejson.com/v1/256x/BG36_HERO_002.webp"') && str_contains($hero_bar, '<span class="hs-bgg-opt__count">1</span><span class="hs-bgg-drop__chevron"'), 'The dropdown shows the chosen hero');
check(!str_contains($feed_page, 'Партии из архива Firestone') && !str_contains($feed_page, 'hs-bgg__source'), 'No source line');
check(str_contains(HS_BG_Games_Render::page([], 1, 1, 0, $pool, ['hero' => '', 'type' => 'NAGA', 'rating' => 0], 0), 'Таких партий пока нет'), 'Empty filtered state');
$options[HS_BG_Games_Sync::OPTION] = ['games' => $pool, 'failed' => [], 'updated' => 1];
$_GET = ['type' => 'murloc'];
HS_BG_Games_Page::forget();
$wp_query = new WP_Query();
$wp_query->vars['hs_bg_games'] = 1;
check(HS_BG_Games_Page::filter() === ['hero' => '', 'type' => 'MURLOC', 'rating' => 0], 'Request filter');
check(isset(HS_BG_Games_Seo::robots([])['noindex']) && HS_BG_Games_Seo::canonical('') === 'https://hs-manacost.ru/battleground/games/', 'Filtered selections are noindex and point to the feed');
// A known hero can roll off the feed. Keep the requested selection and the reset link.
$_GET = ['hero' => 'TB_BaconShop_HERO_55'];
$options[HS_BG_Games_Sync::OPTION]['games'] = [$other_game];
HS_BG_Games_Page::forget();
$redirect('/battleground/games/');
check($GLOBALS['status'] === 200 && str_contains(HS_BG_Games_Page::body(), 'Таких партий пока нет')
    && str_contains(HS_BG_Games_Page::body(), 'Сбросить фильтры') && isset(HS_BG_Games_Seo::robots([])['noindex']), 'No more games for a named hero must not show the entire feed');
foreach ([['type' => 'imaginary'], ['hero' => 'UNKNOWN'], ['rating' => '7777'], ['hero' => ['nested']]] as $invalid) {
    $_GET = $invalid;
    HS_BG_Games_Page::forget();
    $redirect('/battleground/games/');
    check($GLOBALS['status'] === 404 && HS_BG_Games_Page::body() === '', 'Invalid filters must not duplicate the indexable feed');
    $wp_query->is_404 = false;
}
$_GET = ['type' => 'murloc'];
// A minion type or named hero with enough games is its own landing page: indexable, self-canonical, its own title and text.
$murlocs = [$game, ['id' => 'aaaaaaaa-0000-4000-8000-000000000003'] + $game, ['id' => 'aaaaaaaa-0000-4000-8000-000000000004', 'rating' => 7300] + $game, $other_game];
foreach (['type' => 'murloc', 'hero' => 'TB_BaconShop_HERO_55'] as $facet => $wanted) {
    $_GET = [$facet => $wanted, 'utm_source' => 'test'];
    $endpoint = "https://hs-manacost.ru/battleground/games/?$facet=$wanted";
    foreach ([2, 3, 2] as $n) {
        $selection = array_slice($murlocs, 0, $n);
        $options[HS_BG_Games_Sync::OPTION]['games'] = $selection;
        HS_BG_Games_Page::forget();
        $redirect('/battleground/games/');
        check($GLOBALS['status'] === 200 && (3 === $n) === str_contains(HS_BG_Games_Page::body(), 'id="meta"')
            && (3 === $n) === !isset(HS_BG_Games_Seo::robots([])['noindex'])
            && (3 === $n) === (HS_BG_Games_Seo::canonical('') === $endpoint)
            && (3 === $n) === str_contains((string) HS_BG_Games_Sitemap::xml($selection), "<loc>$endpoint</loc>"), "Threshold changed at $n for $facet");
    }
}
$_GET = ['type' => 'murloc'];
$options[HS_BG_Games_Sync::OPTION] = ['games' => $murlocs, 'failed' => [], 'updated' => 1];
HS_BG_Games_Page::forget();
check(HS_BG_Games_Meta::landing($murlocs, ['hero' => '', 'type' => 'MURLOC', 'rating' => 0], 1) === ['kind' => 'type', 'key' => 'MURLOC']
    && HS_BG_Games_Meta::landing($murlocs, ['hero' => '', 'type' => 'PIRATE', 'rating' => 0], 1) === null
    && HS_BG_Games_Meta::landing($murlocs, ['hero' => '', 'type' => 'MURLOC', 'rating' => 0], 2) === null
    && HS_BG_Games_Meta::landing($murlocs, ['hero' => 'TB_BaconShop_HERO_55', 'type' => '', 'rating' => 0], 1) === ['kind' => 'hero', 'key' => 'TB_BaconShop_HERO_55']
    && HS_BG_Games_Meta::landing($murlocs, ['hero' => 'TB_BaconShop_HERO_55', 'type' => 'MURLOC', 'rating' => 0], 1) === null
    && HS_BG_Games_Meta::landing($murlocs, ['hero' => 'BG36_HERO_002', 'type' => '', 'rating' => 0], 1) === null
    && HS_BG_Games_Meta::landing($murlocs, ['hero' => '', 'type' => '', 'rating' => 0], 1) === ['kind' => 'feed', 'key' => ''],
    'Landing pages: feed, minion types and named heroes with three games, single facet and first page only');
$unnamed_hero = [['id' => '11111111-0000-4000-8000-000000000001', 'hero' => 'BG99_HERO_999'] + $game, ['id' => '11111111-0000-4000-8000-000000000002', 'hero' => 'BG99_HERO_999'] + $game, ['id' => '11111111-0000-4000-8000-000000000003', 'hero' => 'BG99_HERO_999'] + $game];
check(HS_BG_Games_Meta::landing($unnamed_hero, ['hero' => 'BG99_HERO_999', 'type' => '', 'rating' => 0], 1) === null, 'An unnamed hero never becomes an indexable landing page');
check(HS_BG_Games_Seo::landing() === ['kind' => 'type', 'key' => 'MURLOC'] && HS_BG_Games_Seo::robots(['index' => true]) === ['index' => true] && HS_BG_Games_Seo::canonical('') === 'https://hs-manacost.ru/battleground/games/?type=murloc', 'A minion-type page is indexable and its own canonical');
check(HS_BG_Games_Seo::title('') === 'Сборка через Мурлоков на Полях сражений — финальные столы, патч 37.2 | Манакост', 'Minion-type title with the patch: ' . HS_BG_Games_Seo::title(''));
$type_desc = (string) HS_BG_Games_Seo::description('');
check(str_starts_with($type_desc, 'Сборка через Мурлоков на Полях сражений, патч 37.2: 3 финальных стола сильных игроков, ключевые существа — ') && mb_strlen($type_desc) <= 152 && str_ends_with($type_desc, '.'), 'Minion-type description fits without mid-word clipping: ' . $type_desc);
$tribe_page = HS_BG_Games_Render::page(array_slice($murlocs, 0, 3), 1, 1, 1796480000, $murlocs, ['hero' => '', 'type' => 'MURLOC', 'rating' => 0], 3);
check(str_contains($tribe_page, '<h1 class="hs-bgg-head__title">Сборка через Мурлоков: финальные столы</h1>') && str_contains($tribe_page, '<span aria-current="page">Мурлоки</span></nav>'), 'Minion-type heading and crumbs');
check(str_contains($tribe_page, '<section class="hs-bgg-section hs-bgg-builds" id="meta"><h2 class="hs-bgg-section__title">Сборка через Мурлоков: что стоит в финальных столах</h2>') && str_contains($tribe_page, 'В ленте 3 финальных стола со сборкой через Мурлоков, рейтинг игроков от 4' . "\u{00A0}" . '587 до 7' . "\u{00A0}" . '300.') && str_contains($tribe_page, '<h3 class="hs-bgg-label">Ключевые существа</h3>'), 'Minion-type builds section with a factual lead');
check(str_contains($tribe_page, '<a href="https://hs-manacost.ru/battleground/games/?hero=TB_BaconShop_HERO_55"><span>Грибомант Флургл</span>'), 'Qualifying hero in #meta links to its hero landing page (not a combined noindex filter)');
check(str_contains($tribe_page, '<li class="hs-bgg-badge hs-bgg-badge--tribe hs-bgg-badge--link"><a href="https://hs-manacost.ru/battleground/games/?type=murloc">'), 'Card tribe badge links to qualifying build page');
$schema = HS_BG_Games_Seo::breadcrumbs('x#breadcrumb');
check(array_column($schema['itemListElement'], 'name') === ['Главная', 'Поля сражений', 'Финальные столы', 'Мурлоки'] && end($schema['itemListElement'])['item'] === 'https://hs-manacost.ru/battleground/games/?type=murloc', 'Breadcrumb schema matches the visible crumbs');

// Hero landing page (?hero=TB_BaconShop_HERO_55).
$_GET = ['hero' => 'TB_BaconShop_HERO_55'];
HS_BG_Games_Page::forget();
check(HS_BG_Games_Seo::landing() === ['kind' => 'hero', 'key' => 'TB_BaconShop_HERO_55'] && HS_BG_Games_Seo::robots(['index' => true]) === ['index' => true] && HS_BG_Games_Seo::canonical('') === 'https://hs-manacost.ru/battleground/games/?hero=TB_BaconShop_HERO_55', 'A named hero with three games is an indexable self-canonical landing page');
check(HS_BG_Games_Seo::title('') === 'Грибомант Флургл на Полях сражений — сборки и финальные столы, патч 37.2 | Манакост', 'Hero landing title: ' . HS_BG_Games_Seo::title(''));
$hero_desc = (string) HS_BG_Games_Seo::description('');
check(str_starts_with($hero_desc, 'Грибомант Флургл на Полях сражений, патч 37.2: 3 финальных стола сильных игроков, чаще через Мурлоков') && mb_strlen($hero_desc) <= 152 && str_ends_with($hero_desc, '.'), 'Hero landing description: ' . $hero_desc);
$hero_crumbs = HS_BG_Games_Seo::breadcrumbs('h#breadcrumb');
check(array_column($hero_crumbs['itemListElement'], 'name') === ['Главная', 'Поля сражений', 'Финальные столы', 'Грибомант Флургл'] && end($hero_crumbs['itemListElement'])['item'] === 'https://hs-manacost.ru/battleground/games/?hero=TB_BaconShop_HERO_55', 'Hero breadcrumb schema');
$hero_page = HS_BG_Games_Render::page(array_slice($murlocs, 0, 3), 1, 1, 1796480000, $murlocs, ['hero' => 'TB_BaconShop_HERO_55', 'type' => '', 'rating' => 0], 3);
check(str_contains($hero_page, '<header class="hs-bgg-head hs-bgg-head--hero">') && str_contains($hero_page, '/512x/TB_BaconShop_HERO_55.webp') && str_contains($hero_page, '<h1 class="hs-bgg-head__title">Грибомант Флургл: сборки и финальные столы</h1>'), 'Hero landing heading band with hero art');
check(str_contains($hero_page, '<h2 class="hs-bgg-section__title">Грибомант Флургл: сборки в финальных столах</h2>') && str_contains($hero_page, 'В ленте 3 финальных стола за героя Грибомант Флургл') && str_contains($hero_page, '<th scope="row"><a href="https://hs-manacost.ru/battleground/games/?type=murloc">Мурлоки</a></th><td>100%</td>'), 'Hero landing builds section links qualifying builds');
ob_start();
HS_BG_Games_Page::preload();
$hero_preload = (string) ob_get_clean();
check(str_contains($hero_preload, 'rel="preload" as="image" href="https://art.hearthstonejson.com/v1/512x/TB_BaconShop_HERO_55.webp"'), 'Hero landing page preloads its band art');

// Game page links to qualifying hero and build landing pages, and its schema uses WebPage + share image + dateModified.
$links = HS_BG_Games_Meta::landing_links($murlocs);
$game_linked = HS_BG_Games_Render::game($game, $links);
check(str_contains($game_linked, 'href="https://hs-manacost.ru/battleground/games/?type=murloc"') && str_contains($game_linked, 'href="https://hs-manacost.ru/battleground/games/?hero=TB_BaconShop_HERO_55">Все столы героя'), 'Game page header links to qualifying build and hero landing pages');
$wp_query->vars['hs_bg_game'] = 'ba83a873';
$game_graph = new Fixture_Graph();
$game_graph->add(['@id' => 'https://hs-manacost.ru/#webpage', '@type' => 'CollectionPage', 'url' => 'https://hs-manacost.ru/']);
$game_graph->add(['@id' => 'https://hs-manacost.ru/#primaryimage', '@type' => 'ImageObject', 'url' => 'https://hs-manacost.ru/logo.png', 'width' => 512, 'height' => 512]);
HS_BG_Games_Seo::graph($game_graph, null);
check($game_graph->nodes['https://hs-manacost.ru/#webpage']['@type'] === 'WebPage' && ($game_graph->nodes['https://hs-manacost.ru/#webpage']['dateModified'] ?? '') === gmdate('c', $game['played_at']) && $game_graph->nodes['https://hs-manacost.ru/#primaryimage']['url'] === 'https://hs-manacost.ru/battleground/games/ba83a873/share/', 'Game page schema uses WebPage, dateModified and share primary image');
unset($wp_query->vars['hs_bg_game']);

$_GET = [];
HS_BG_Games_Page::forget();
check(HS_BG_Games_Seo::title('') === 'Сборки и финальные столы Полей сражений, патч 37.2 | Манакост' && HS_BG_Games_Seo::social([])['og:image'] === 'https://fixture.invalid/wp-content/mu-plugins/hs-bg-games/assets/masthead-1640.webp', 'Feed title with the patch and a real social picture');
$feed_graph = new Fixture_Graph();
$feed_graph->add(['@id' => 'https://hs-manacost.ru/#webpage', '@type' => 'CollectionPage', 'url' => 'https://hs-manacost.ru/']);
HS_BG_Games_Seo::graph($feed_graph, null);
check(($feed_graph->nodes['https://hs-manacost.ru/battleground/games/#builds']['@type'] ?? '') === 'ItemList' && ($feed_graph->nodes['https://hs-manacost.ru/#webpage']['mainEntity'] ?? null) === ['@id' => 'https://hs-manacost.ru/battleground/games/#builds'] && ($feed_graph->nodes['https://hs-manacost.ru/#webpage']['dateModified'] ?? '') === gmdate('c', $game['played_at']), 'Feed schema includes ItemList of qualifying builds and dateModified');
$feed_meta = HS_BG_Games_Render::page(array_slice($murlocs, 0, 3), 1, 1, 1796480000, $murlocs, ['hero' => '', 'type' => '', 'rating' => 0], 4);
check(str_contains($feed_meta, '<h2 class="hs-bgg-section__title">Сборки патча 37.2 по финальным столам</h2>') && str_contains($feed_meta, 'Чаще всего встречаются сборки через Мурлоков (75%), Пиратов (25%).'), 'Feed builds section names the leading builds');
check(str_contains($feed_meta, '<th scope="row"><a href="https://hs-manacost.ru/battleground/games/?type=murloc">Мурлоки</a></th><td>75%</td>') && str_contains($feed_meta, '<th scope="row">Пираты</th><td>25%</td>'), 'Builds with a page link to it; thin builds do not');
check(!str_contains($feed_meta, 'Доли рассчитаны') && !str_contains($feed_meta, 'Для следующей партии пригодятся') && !str_contains($feed_meta, 'hs-bgg-builds__guides'), 'Builds section omits SEO disclaimer and interlinking prose');
check(!str_contains(HS_BG_Games_Render::page(array_slice($murlocs, 0, 3), 2, 2, 1796480000, $murlocs, ['hero' => '', 'type' => '', 'rating' => 0], 4), 'id="meta"'), 'Deeper pages have no builds section');

// ---------- Sitemap, robots.txt, IndexNow and native lazyload ----------
check(HS_BG_Games_Sitemap::matches('/sitemap-bg-games.xml') && !HS_BG_Games_Sitemap::matches('/sitemap.xml') && !HS_BG_Games_Sitemap::matches('/battleground/games/'), 'Sitemap path matching');
check(HS_BG_Games_Sitemap::xml([]) === null, 'Empty feed produces no sitemap');
$xml_out = (string) HS_BG_Games_Sitemap::xml($murlocs);
check(str_contains($xml_out, '<loc>https://hs-manacost.ru/battleground/games/</loc>')
    && str_contains($xml_out, '<loc>https://hs-manacost.ru/battleground/games/?type=murloc</loc>')
    && str_contains($xml_out, '<loc>https://hs-manacost.ru/battleground/games/?hero=TB_BaconShop_HERO_55</loc>')
    && !str_contains($xml_out, 'type=pirate')
    && !str_contains($xml_out, 'BG36_HERO_002')
    && str_contains($xml_out, '<lastmod>' . gmdate('c', $game['played_at']) . '</lastmod>'),
    'Sitemap lists feed, qualifying builds and qualifying named heroes with lastmod');
$parsed_xml = simplexml_load_string($xml_out);
check($parsed_xml instanceof SimpleXMLElement && count($parsed_xml->url) === 3, 'Sitemap is well-formed XML with 3 URLs');
check(str_contains(HS_BG_Games_Sitemap::robots("User-agent: *\nDisallow: /wp-admin/\n", true), 'Sitemap: https://hs-manacost.ru/sitemap-bg-games.xml'), 'robots.txt advertises the sitemap on public hosts');
check(!str_contains(HS_BG_Games_Sitemap::robots("User-agent: *\nDisallow: /\n", false), 'sitemap-bg-games.xml'), 'Non-public (staging) robots.txt never advertises the sitemap');
$options[HS_BG_Games_Page::DISABLE_OPTION] = 1;
check(!str_contains(HS_BG_Games_Sitemap::robots("User-agent: *\n", true), 'sitemap-bg-games.xml'), 'Disabled plugin never advertises the sitemap');
unset($options[HS_BG_Games_Page::DISABLE_OPTION]);

$fake_queue = new class {
    /** @var list<string> */
    public array $urls = [];
    public function add(string $url): void { $this->urls[] = $url; }
};
$fake_notifier = new class($fake_queue) {
    public bool $is_enabled = true;
    public function __construct(private object $q) {}
    public function enabled(): bool { return $this->is_enabled; }
    public function queue(): object { return $this->q; }
};
unset($options[HS_BG_Games_Sitemap::INDEXNOW_OPTION]);
$GLOBALS['scheduled'] = [];
$t0 = 1796500000;
check(HS_BG_Games_Sitemap::notify($murlocs, $fake_notifier, $t0) === 3 && count($fake_queue->urls) === 3 && isset($GLOBALS['scheduled']['indexpilot_indexnow_send']) && false === $autoload[HS_BG_Games_Sitemap::INDEXNOW_OPTION], 'First IndexNow notification queues all landing URLs, schedules send and stores non-autoloaded state');
$fake_queue->urls = [];
check(HS_BG_Games_Sitemap::notify($murlocs, $fake_notifier, $t0 + 600) === 0 && $fake_queue->urls === [], 'Repeated sync within 24h without new landings queues nothing');
$with_pirates = array_merge($murlocs, [['id' => 'bbbbbbbb-0000-4000-8000-000000000002'] + $other_game, ['id' => 'bbbbbbbb-0000-4000-8000-000000000003'] + $other_game]);
check(HS_BG_Games_Sitemap::notify($with_pirates, $fake_notifier, $t0 + 1200) === 2 && in_array('https://hs-manacost.ru/battleground/games/?type=pirate', $fake_queue->urls, true) && in_array('https://hs-manacost.ru/battleground/games/', $fake_queue->urls, true), 'A newly qualifying build queues itself and the feed immediately');
$fake_queue->urls = [];
check(HS_BG_Games_Sitemap::notify($murlocs, $fake_notifier, $t0 + 1800) === 0 && HS_BG_Games_Sitemap::notify($with_pirates, $fake_notifier, $t0 + 2400) === 0, 'Oscillating landing count does not re-notify within the same day');
check(HS_BG_Games_Sitemap::notify($with_pirates, $fake_notifier, $t0 + DAY_IN_SECONDS + 1) === 4, 'After 24h all current landing URLs are refreshed');
$options['blog_public'] = '0';
$fake_queue->urls = [];
check(!HS_BG_Games_Sitemap::is_public() && HS_BG_Games_Sitemap::notify($with_pirates, $fake_notifier, $t0 + 2 * DAY_IN_SECONDS + 1) === 0 && $fake_queue->urls === [], 'Non-public (staging) site never serves sitemap or queues IndexNow');
$_SERVER['REQUEST_URI'] = '/sitemap-bg-games.xml';
$GLOBALS['status'] = 0;
HS_BG_Games_Sitemap::serve();
check($GLOBALS['status'] === 0, 'Sitemap serve() returns early on non-public site without sending 200');
// Non-landing routes never downgrade staging noindex, nofollow to noindex, follow.
$wp_query->vars['hs_bg_games'] = 2;
check(HS_BG_Games_Seo::robots(['noindex' => true, 'nofollow' => true]) === ['noindex' => true, 'nofollow' => true]
    && HS_BG_Games_Seo::aioseo_robots(['noindex' => 'noindex', 'nofollow' => 'nofollow']) === ['noindex' => 'noindex', 'nofollow' => 'nofollow'],
    'Non-landing routes preserve noindex, nofollow when blog_public is 0');
$wp_query->vars['hs_bg_games'] = 1;
unset($options['blog_public']);
$options[HS_BG_Games_Page::DISABLE_OPTION] = 1;
check(HS_BG_Games_Sitemap::notify($with_pirates, $fake_notifier, $t0 + 2 * DAY_IN_SECONDS + 1) === 0, 'Disabled plugin never queues IndexNow');
unset($options[HS_BG_Games_Page::DISABLE_OPTION]);
$fake_notifier->is_enabled = false;
$fake_queue->urls = [];
check(HS_BG_Games_Sitemap::notify($with_pirates, $fake_notifier, $t0 + 2 * DAY_IN_SECONDS + 1) === 0 && $fake_queue->urls === [], 'Disabled IndexNow queues nothing');
// Empty-tribe games never crowd out real tribes from the top-3 lead summary.
$with_empty_tribe = array_merge(
    array_map(static fn(int $n) => ['id' => sprintf('eeeeeeee-0000-4000-8000-%012d', $n), 'tribe' => ''] + $game, range(1, 5)),
    $murlocs,
    [['id' => 'dddddddd-0000-4000-8000-000000000001', 'tribe' => 'DRAGON'] + $game, ['id' => 'dddddddd-0000-4000-8000-000000000002', 'tribe' => 'UNDEAD'] + $game]
);
$lead_html = HS_BG_Games_Meta::section($with_empty_tribe, ['kind' => 'feed', 'key' => '']);
$aberrations = array_map(static fn($row) => ['tribe' => 'ABERRATION'] + $row, $murlocs);
$aberration_feed = HS_BG_Games_Meta::section($aberrations, ['kind' => 'feed', 'key' => '']);
check(str_contains($aberration_feed, 'сборки через Аберрации (100%)'), 'Use the accusative for aberrations in the composition summary');
check(str_contains($lead_html, 'Мурлоков') && str_contains($lead_html, 'Пиратов') && (str_contains($lead_html, 'Драконов') || str_contains($lead_html, 'Нежить')), 'Empty-tribe bucket does not consume a top-3 slot in the lead');
unset($options[HS_BG_Games_Sitemap::INDEXNOW_OPTION]);

check(HS_BG_Games_Page::native_lazyload(false) === true, 'Feed pages force native lazy-loading under WP Rocket');
$wp_query = null;
check(HS_BG_Games_Page::native_lazyload(false) === false && HS_BG_Games_Page::native_lazyload(true) === true, 'Other pages keep the site-wide WP Rocket lazy-load choice');
$GLOBALS['filters'] = [];
HS_BG_Games_Page::register();
check(isset($GLOBALS['filters']['rocket_use_native_lazyload_images']), 'Native lazy-load filter is registered');
HS_BG_Games_Sitemap::register();
check(isset($GLOBALS['filters']['robots_txt']) && isset($GLOBALS['filters']['parse_request']), 'Sitemap and robots hooks are registered');

unset($options[HS_BG_Games_Sync::OPTION]);
$_GET = [];
HS_BG_Games_Page::forget();
unset($options[HS_BG_Games_Sync::OPTION]);
$wp_query = null;

// ---------- Only real final boards ----------
check(HS_BG_Games_Summary::showable($game), 'A finished strong board is shown');
check(!HS_BG_Games_Summary::showable(['final' => [['a' => 5, 'h' => 3], ['a' => 3, 'h' => 9]]] + $game), 'A nearly empty board is not');
check(!HS_BG_Games_Summary::showable(['final_turn' => 7, 'turns' => 10] + $game), 'A board recorded turns before the end is not');
$early = $match;
$early['turns'] = 10;
$early['final_board']['turn'] = 7;
$early['post_match']['boardHistory'] = array_values(array_filter($early['post_match']['boardHistory'], static fn($row) => $row['turn'] <= 7));
check(!HS_BG_Games_Summary::showable(HS_BG_Games_Summary::build($early, [])), 'An archive that stopped recording boards early is rejected');
$legacy = array_diff_key($game, ['final_turn' => 1]);
check(HS_BG_Games_Summary::showable($legacy) && !HS_BG_Games_Summary::showable(['turns' => 20] + $legacy), 'Records stored before final_turn use their last tier snapshot');

// ---------- Import job ----------
$wp_query = null;
$ids = ['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222', '33333333-3333-4333-8333-333333333333'];
$listing = [
    ['review_id' => $ids[0], 'has_replay' => true, 'has_post_match' => true],
    ['review_id' => 'not-a-uuid', 'has_replay' => true, 'has_post_match' => true],
    ['review_id' => '44444444-4444-4444-8444-444444444444', 'has_replay' => false, 'has_post_match' => true],
    ['review_id' => $ids[1], 'has_replay' => true, 'has_post_match' => true],
    ['review_id' => $ids[2], 'has_replay' => true, 'has_post_match' => true],
];
$played = [$ids[0] => 1796478000000, $ids[1] => 1796479000000, $ids[2] => 1796477000000];
Manacost_Koloda_API::$broken = [$ids[1]];
Manacost_Koloda_API::$calls = [];
require_once $base . '../hs-bg-heroes/page.php';
$stats = HS_BG_Games_Sync::run(2, 0);
check($stats['added'] === 1 && $stats['failed'] === 1, 'Run stops at its match budget: ' . json_encode($stats));
check(!in_array('/v1/battlegrounds/matches/44444444-4444-4444-8444-444444444444', Manacost_Koloda_API::$calls, true), 'Matches without a replay are skipped');
check((glob($tmp . '/replay-*') ?: []) === [], 'Replay archives are deleted after parsing');
$feed = HS_BG_Games_Sync::feed();
check(array_column($feed['games'], 'id') === [$ids[0]] && $feed['failed'] === [$ids[1] => 1], 'Feed and failure count are stored');
check(false === $autoload[HS_BG_Games_Sync::OPTION], 'Feed option is not autoloaded');
check($purged === [
    ['https://hs-manacost.ru/battleground/games/', 'https://hs-manacost.com/battleground/games/', 'https://hs-manacost.ru/sitemap-bg-games.xml'],
    ['https://hs-manacost.ru/battleground/heroes/', 'https://hs-manacost.com/battleground/heroes/'],
], 'New games invalidate final boards, sitemap and hero example counts on both hosts');
$options[HS_BG_Heroes_Page::DISABLE_OPTION] = true;

Manacost_Koloda_API::$broken = [];
$stats = HS_BG_Games_Sync::run(5, 0);
check(count($purged) === 3 && in_array('https://hs-manacost.ru/battleground/games/?type=murloc', $purged[2], true) && in_array('https://hs-manacost.ru/battleground/games/?hero=TB_BaconShop_HERO_55', $purged[2], true) && in_array('https://hs-manacost.ru/sitemap-bg-games.xml', $purged[2], true), 'Disabled hero list is not purged while qualifying hero/type landings and sitemap are purged');
unset($options[HS_BG_Heroes_Page::DISABLE_OPTION]);
check($stats['added'] === 2 && array_column(HS_BG_Games_Sync::feed()['games'], 'id') === [$ids[1], $ids[0], $ids[2]], 'Retried match is imported and the feed is newest first');
check(HS_BG_Games_Sync::feed()['failed'] === [], 'Recovered failures are cleared');
Manacost_Koloda_API::$calls = [];
$stats = HS_BG_Games_Sync::run(5, 0);
check($stats['added'] === 0 && Manacost_Koloda_API::$calls === ['/v1/battlegrounds/matches'], 'Known matches are not fetched again');

$options[HS_BG_Games_Sync::OPTION]['games'] = array_values(array_filter(HS_BG_Games_Sync::feed()['games'], static fn($g) => $g['id'] !== $ids[2]));
Manacost_Koloda_API::$explode = $ids[2];
try {
    HS_BG_Games_Sync::run(5, 0);
    check(false, 'The simulated fatal propagates');
} catch (RuntimeException $error) {
    check($error->getMessage() === 'simulated fatal', 'The simulated fatal propagates');
}
check((HS_BG_Games_Sync::feed()['failed'][$ids[2]] ?? 0) === 1 && !isset($transients['hs_bg_games_sync_lock']), 'An interrupted import keeps its attempt and releases the lock');
Manacost_Koloda_API::$explode = '';
$old = HS_BG_Games_Sync::feed();
$old['games'][0] = array_diff_key($old['games'][0], ['series' => 1]);
$options[HS_BG_Games_Sync::OPTION] = $old;
Manacost_Koloda_API::$calls = [];
$stats = HS_BG_Games_Sync::run(5, 0);
check($stats['backfilled'] >= 1 && isset(HS_BG_Games_Sync::feed()['games'][0]['series']['stats']), 'Games stored before the charts get their series');
$v1 = HS_BG_Games_Sync::feed();
$v1['games'][0]['series'] = array_diff_key($v1['games'][0]['series'], ['v' => 1, 'powers' => 1, 'triples' => 1]);
$options[HS_BG_Games_Sync::OPTION] = $v1;
HS_BG_Games_Sync::run(5, 0);
check(HS_BG_Games_Sync::feed()['games'][0]['series']['v'] === HS_BG_Games_Summary::SERIES_VERSION && isset(HS_BG_Games_Sync::feed()['games'][0]['series']['triples']), 'Games with older series get the new statistics');
$stuck = HS_BG_Games_Sync::feed();
$stuck['games'][0]['series'] = ['stats' => [1]];
$options[HS_BG_Games_Sync::OPTION] = $stuck;
Manacost_Koloda_API::$broken = [$stuck['games'][0]['id']];
$purged = [];
$tries = [];
for ($run = 0; $run < 4; $run++) {
    $tries[] = HS_BG_Games_Sync::run(5, 0)['backfilled'];
}
check($tries === [0, 0, 0, 0] && HS_BG_Games_Sync::feed()['games'][0]['series_tries'] === 3 && $purged === [], 'A match that cannot be read is retried three times, is not counted and purges nothing');
Manacost_Koloda_API::$broken = [];
check(!in_array('/v1/battlegrounds/matches/' . $old['games'][0]['id'] . '/replay', Manacost_Koloda_API::$calls, true), 'Backfill reads only the match JSON');
$long = [];
for ($i = 0; $i < 150; $i++) {
    $long[] = ['review_id' => sprintf('%08x-0000-4000-8000-000000000000', 0x70000000 + $i), 'has_replay' => true, 'has_post_match' => true];
}
$listing = $long;
Manacost_Koloda_API::$offsets = [];
$candidates = (new ReflectionMethod(HS_BG_Games_Sync::class, 'candidates'))->invoke(null, 3);
check(count($candidates) === 150 && Manacost_Koloda_API::$offsets === [0, 100], 'Older list pages are read until a short page: ' . json_encode(Manacost_Koloda_API::$offsets));
Manacost_Koloda_API::$offsets = [];
check(count((new ReflectionMethod(HS_BG_Games_Sync::class, 'candidates'))->invoke(null, 1)) === 100 && Manacost_Koloda_API::$offsets === [0], 'A full feed reads only the newest page');
$early_id = '66666666-6666-4666-8666-666666666666';
$listing = [['review_id' => $early_id, 'has_replay' => true, 'has_post_match' => true]];
Manacost_Koloda_API::$early = [$early_id];
Manacost_Koloda_API::$calls = [];
HS_BG_Games_Sync::run(5, 0);
check((HS_BG_Games_Sync::feed()['failed'][$early_id] ?? 0) === 3 && !in_array('/v1/battlegrounds/matches/' . $early_id . '/replay', Manacost_Koloda_API::$calls, true), 'A match without a real final board is skipped for good, before its replay is downloaded');
$listing = [['review_id' => $ids[0], 'has_replay' => true, 'has_post_match' => true]];
$transients['hs_bg_games_sync_lock'] = 1;
check(HS_BG_Games_Sync::run(5, 0)['skipped'] === 'locked', 'Concurrent runs are skipped');
unset($transients['hs_bg_games_sync_lock']);
$options[HS_BG_Games_Page::DISABLE_OPTION] = 1;
check(HS_BG_Games_Sync::run(5, 0)['skipped'] === 'disabled', 'Disabled import does nothing');
unset($options[HS_BG_Games_Page::DISABLE_OPTION]);

$many = [];
for ($i = 0; $i < 3005; $i++) {
    $many[] = ['id' => sprintf('%08d-0000-4000-8000-000000000000', $i), 'played_at' => 1700000000 + $i] + $game;
}
$listing = $long;
foreach ([240 => [0, 100], 300 => [0]] as $size => $expected_offsets) {
    $options[HS_BG_Games_Sync::OPTION] = ['games' => array_slice($many, 0, $size), 'failed' => [], 'updated' => 1];
    Manacost_Koloda_API::$offsets = [];
    HS_BG_Games_Sync::run(0, 0);
    check(Manacost_Koloda_API::$offsets === $expected_offsets, "Import at $size games only fetches older pages while filling the initial history");
}
$options[HS_BG_Games_Sync::OPTION] = ['games' => $many, 'failed' => ['55555555-5555-4555-8555-555555555555' => 2], 'updated' => 1];
Manacost_Koloda_API::$broken = [$ids[0]];
$listing = [['review_id' => $ids[0], 'has_replay' => true, 'has_post_match' => true]];
$options[HS_BG_Games_Sync::OPTION]['games'] = array_values(array_filter($options[HS_BG_Games_Sync::OPTION]['games'], static fn($g) => $g['id'] !== $ids[0]));
HS_BG_Games_Sync::run(1, 0);
$feed = HS_BG_Games_Sync::feed();
check(count($feed['games']) === 3000 && $feed['games'][2999]['played_at'] === 1700000005 && $feed['games'][0]['played_at'] === 1700003004, 'Feed keeps the newest 3000 games and drops the oldest five');
check($feed['failed'] === [$ids[0] => 1], 'Failures of unlisted matches are forgotten');
check(isset($options[HS_BG_Games_Sync::ARCHIVE_OPTION]['TB_BaconShop_HERO_55']) && count($options[HS_BG_Games_Sync::ARCHIVE_OPTION]['TB_BaconShop_HERO_55']) === HS_BG_Games_Sync::ARCHIVE_PER_HERO && false === $autoload[HS_BG_Games_Sync::ARCHIVE_OPTION], 'Pruned games are preserved per hero in a non-autoloaded archive');
$stored = $options[HS_BG_Games_Sync::OPTION]['games'];
check(strlen(serialize($stored)) < strlen(serialize($many)) / 2, 'The full feed takes less than half the space of raw records');
check(!isset($feed['games'][2999]['series']['stats']), 'Listing games does not inflate old charts');
$_GET = [];
foreach ([100 => 200, 300 => 200, 301 => 404] as $page => $status) {
    $uri = "/battleground/games/page/$page/";
    $_SERVER['REQUEST_URI'] = $uri;
    $wp_query = new WP_Query();
    $wp_query->vars = HS_BG_Games_Page::request([]);
    HS_BG_Games_Page::forget();
    $GLOBALS['status'] = 0;
    $redirect($uri);
    check($GLOBALS['status'] === $status, "Expected HTTP $status on page $page");
    if ($page === 300) {
        check(str_contains(HS_BG_Games_Page::body(), '/battleground/games/00000005/'), 'The oldest retained game appears on the last page');
    }
}
foreach (['00000005', '00000004'] as $slug) {
    $wp_query = new WP_Query();
    $wp_query->vars = ['hs_bg_games' => 1, 'hs_bg_game' => $slug];
    HS_BG_Games_Page::forget();
    $redirect("/battleground/games/$slug/");
    $detail = HS_BG_Games_Page::current_game();
    check($detail['tiers'] === $game['tiers'] && $detail['series'] === $game['series'], 'Live and archived details round-trip without losing any turns');
    check(str_contains(HS_BG_Games_Page::body(), 'id="path"') && str_contains(HS_BG_Games_Page::body(), 'id="stats"'), 'Full history renders tavern steps and charts');
}
$packed = $stored[2999];
check(HS_BG_Games_Storage::pack($packed) === $packed, 'Repeated checkpoints reuse packed details');
check(HS_BG_Games_Storage::bought_ids($packed) === array_values(array_unique(HS_BG_Games_Storage::bought_ids($game))), 'Card lookup includes old purchases');
$damaged = $packed;
$damaged['details'] = substr($damaged['details'], 0, -4);
check(HS_BG_Games_Storage::expand($damaged) === $damaged && HS_BG_Games_Summary::showable($damaged), 'Truncated charts leave a usable final board');
$damaged['details'] = hash('crc32b', '!!!!') . '!!!!';
check(HS_BG_Games_Storage::expand($damaged) === $damaged, 'Invalid Base64 preserves the summary without a fatal error');
$legacy = array_diff_key($game, ['final_turn' => true]);
check(HS_BG_Games_Storage::pack($legacy) === $legacy, 'Legacy records keep their fallback final turn');
$older = $many[5];
$older['series'] = ['v' => 1, 'stats' => [42]];
$options[HS_BG_Games_Sync::OPTION]['games'][2999] = HS_BG_Games_Storage::pack($older);
$listing = [];
$stats = HS_BG_Games_Sync::run(0, 0);
$refreshed = HS_BG_Games_Storage::expand(HS_BG_Games_Sync::feed()['games'][2999]);
check($stats['backfilled'] === 1 && $refreshed['tiers'] === $game['tiers'] && $refreshed['series']['v'] === HS_BG_Games_Summary::SERIES_VERSION, 'Backfill updates only stale charts and preserves compressed purchases');
$options[HS_BG_Games_Embed::OPTION]['00000005'] = $packed;
$options[HS_BG_Games_Sync::OPTION]['games'] = [];
$wp_query->vars['hs_bg_game'] = '00000005';
check(HS_BG_Games_Page::current_game()['series'] === $game['series'], 'Article pins retain charts after the match leaves the feed');
unset($options[HS_BG_Games_Embed::OPTION]);
// Even when a hero drops out of the 3000-game rolling window, archived examples keep the hero landing indexable, in sitemap, and marked as archive.
$other_only = [['id' => '99999999-0000-4000-8000-000000000001', 'hero' => 'BG36_HERO_002', 'tribe' => 'PIRATE', 'rating' => 8100] + $game];
$options[HS_BG_Games_Sync::OPTION] = ['games' => $other_only, 'failed' => [], 'updated' => 1];
$_GET = ['hero' => 'TB_BaconShop_HERO_55'];
HS_BG_Games_Page::forget();
$wp_query = new WP_Query();
$wp_query->vars['hs_bg_games'] = 1;
$redirect('/battleground/games/');
check($GLOBALS['status'] === 200
    && !isset(HS_BG_Games_Seo::robots([])['noindex'])
    && HS_BG_Games_Seo::canonical('') === 'https://hs-manacost.ru/battleground/games/?hero=TB_BaconShop_HERO_55'
    && str_contains((string) HS_BG_Games_Sitemap::xml($other_only), '<loc>https://hs-manacost.ru/battleground/games/?hero=TB_BaconShop_HERO_55</loc>')
    && str_contains(HS_BG_Games_Page::body(), 'hs-bgg-badge--archive')
    && str_contains(HS_BG_Games_Page::body(), 'hs-bgg-archive-note'),
    'Archived hero examples keep landing indexable, in sitemap and visibly marked as archive');
check(HS_BG_Games_Page::cache_query_strings(['utm_foo']) === ['utm_foo', 'hero', 'type'], 'WP Rocket cache query strings include hero and type');
// Hero guide reverse link for Vechnos (BG37_HERO_301).
Manacost_Koloda_API::$cards['BG37_HERO_301'] = ['card_id' => 'BG37_HERO_301', 'name' => ['ru' => 'Вечнос'], 'attack' => null, 'health' => 30];
HS_BG_Games_Catalog::resolve(['BG37_HERO_301'], 5);
$vechnos = [
    ['id' => '77777777-0000-4000-8000-000000000001', 'hero' => 'BG37_HERO_301', 'tribe' => 'MURLOC', 'rating' => 8000] + $game,
    ['id' => '77777777-0000-4000-8000-000000000002', 'hero' => 'BG37_HERO_301', 'tribe' => 'MURLOC', 'rating' => 8100] + $game,
    ['id' => '77777777-0000-4000-8000-000000000003', 'hero' => 'BG37_HERO_301', 'tribe' => 'MURLOC', 'rating' => 8200] + $game,
];
$archive_reads = 0;
$entries = array_column(HS_BG_Games_Meta::landings([$vechnos[0], $game]), null, 'key');
check($archive_reads === 1, 'Building all hero links must read the archive once, even with multiple sparse heroes');
check($entries['TB_BaconShop_HERO_55']['count'] === 3 && !isset($entries['BG37_HERO_301']), 'Only heroes with enough distinct live and archived games qualify');
$vechnos_html = HS_BG_Games_Render::page($vechnos, 1, 1, 1796480000, $vechnos, ['hero' => 'BG37_HERO_301', 'type' => '', 'rating' => 0], 3);
check(str_contains($vechnos_html, 'https://hs-manacost.ru/gajd-po-vechnosu-na-polyah-srazhenij/'), 'Vechnos hero page links back to Vechnos guide');
unset($options[HS_BG_Games_Sync::ARCHIVE_OPTION]);
$_GET = [];
HS_BG_Games_Page::forget();
$wp_query = null;

// ---------- Article embeds ----------
$options[HS_BG_Games_Sync::OPTION] = ['games' => [$game], 'failed' => [], 'updated' => 1];
unset($options[HS_BG_Games_Embed::OPTION]);
$html = HS_BG_Games_Embed::shortcode(['id' => 'BA83A873']);
check(str_starts_with($html, '<div class="hs-bgg-embed" data-card-base="https://art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/"><article class="hs-bgg-card">') && str_contains($html, '<h3 class="hs-bgg-card__name">'), 'Shortcode renders the game card');
check(isset($options[HS_BG_Games_Embed::OPTION]['ba83a873']) && false === $autoload[HS_BG_Games_Embed::OPTION], 'A shown embed pins its game (not autoloaded)');
check(HS_BG_Games_Embed::shortcode(['id' => 'deadbeef']) === '<!-- hs_bg_game: партия не найдена -->' && HS_BG_Games_Embed::shortcode(['id' => '"><b>']) === '<!-- hs_bg_game: партия не найдена -->' && HS_BG_Games_Embed::shortcode('') === '<!-- hs_bg_game: партия не найдена -->', 'Unknown or invalid ids render nothing visible');
$options[HS_BG_Games_Sync::OPTION] = ['games' => [], 'failed' => [], 'updated' => 1];
check(str_contains(HS_BG_Games_Embed::shortcode(['id' => 'ba83a873']), 'Грибомант Флургл'), 'A pinned game still renders after it leaves the feed');
$wp_query = new WP_Query();
$wp_query->vars['hs_bg_games'] = 1;
$wp_query->vars['hs_bg_game'] = 'ba83a873';
check(HS_BG_Games_Page::current_game()['id'] === $game['id'], 'Its game page stays reachable');
$wp_query = null;
$second = ['id' => 'bbbbbbbb-0000-4000-8000-000000000001'] + $game;
$options[HS_BG_Games_Sync::OPTION] = ['games' => [$second], 'failed' => [], 'updated' => 1];
HS_BG_Games_Embed::save_post(7, new WP_Post(7, 'Текст [hs_bg_game id="bbbbbbbb"] и [hs_bg_game id=cccccccc]'));
check(isset($options[HS_BG_Games_Embed::OPTION]['bbbbbbbb']) && !isset($options[HS_BG_Games_Embed::OPTION]['cccccccc']), 'Saving an article pins the games it embeds');
$GLOBALS['singular'] = true;
$GLOBALS['post'] = new WP_Post(7, 'x [hs_bg_game id="bbbbbbbb"]');
$singular_with = HS_BG_Games_Embed::on_page();
$GLOBALS['post'] = new WP_Post(8, 'Обычная статья');
check($singular_with && !HS_BG_Games_Embed::on_page(), 'Assets load only on articles with an embed');
$GLOBALS['singular'] = false;
unset($options[HS_BG_Games_Sync::OPTION], $options[HS_BG_Games_Embed::OPTION]);

// ---------- Share picture ----------
check(HS_BG_Games_Share::enabled(), 'GD with FreeType and WebP is available');
check(HS_BG_Games_Share::url($game) === 'https://hs-manacost.ru/battleground/games/ba83a873/share/' && HS_BG_Games_Share::filename($game) === 'manacost-bg-ba83a873.jpg', 'Picture address and file name');
$art = imagecreatetruecolor(256, 256);
imagefill($art, 0, 0, imagecolorallocate($art, 30, 140, 90));
ob_start();
imagewebp($art);
$webp = (string) ob_get_clean();
$GLOBALS['remote_response'] = ['code' => 200, 'headers' => ['content-type' => 'image/webp'], 'body' => $webp];
$GLOBALS['remote'] = [];
$started = new ReflectionProperty(HS_BG_Games_Share::class, 'started');
$started->setValue(null, time());
$picture = HS_BG_Games_Share_Image::draw($game);
check($picture instanceof GdImage && imagesx($picture) === 1200 && imagesy($picture) === 630, 'The picture is 1200×630');
check(count($GLOBALS['remote']) >= 9 && str_starts_with($GLOBALS['remote'][0], 'https://art.hearthstonejson.com/v1/256x/') && is_file(WP_CONTENT_DIR . '/cache/hs-bg-games/art/256/BG27_556_G.webp'), 'Art is fetched from HearthstoneJSON once and kept: ' . count($GLOBALS['remote']));
$GLOBALS['remote'] = [];
HS_BG_Games_Share_Image::draw($game);
check($GLOBALS['remote'] === [], 'Kept art is not fetched again');
$GLOBALS['remote_response'] = ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<html>'];
check(HS_BG_Games_Share::art('BG99_NEW', 256) === null && !is_file(WP_CONTENT_DIR . '/cache/hs-bg-games/art/256/BG99_NEW.webp'), 'A non-image answer is not kept');
$GLOBALS['remote'] = [];
$GLOBALS['remote_response'] = ['code' => 200, 'headers' => ['content-type' => 'image/webp'], 'body' => $webp];
check(HS_BG_Games_Share::art('BG99_NEW', 256) === null && $GLOBALS['remote'] === [], 'Missing art is not asked for again for a while');
check(HS_BG_Games_Share::art('../etc', 256) === null, 'Only card ids are fetched');
$started->setValue(null, time() - 60);
$GLOBALS['remote'] = [];
check(HS_BG_Games_Share::art('BG99_LATE', 256) === null && $GLOBALS['remote'] === [], 'No downloads past the drawing budget');
touch(WP_CONTENT_DIR . '/cache/hs-bg-games/art/256/BG27_556_G.webp', time() - 40 * 86400);
$kept_picture = HS_BG_Games_Share::path($game);
file_put_contents($kept_picture, 'jpg');
touch($kept_picture, time() - 40 * 86400);
file_put_contents(WP_CONTENT_DIR . '/cache/hs-bg-games/aaaaaaaa-0123456789abcdef.jpg', 'jpg');
file_put_contents(WP_CONTENT_DIR . '/cache/hs-bg-games/x.jpg.ab12.tmp', 'part');
touch(WP_CONTENT_DIR . '/cache/hs-bg-games/x.jpg.ab12.tmp', time() - 7200);
check(HS_BG_Games_Share::cleanup([$game]) === 3 && is_file($kept_picture) && !is_file(WP_CONTENT_DIR . '/cache/hs-bg-games/aaaaaaaa-0123456789abcdef.jpg') && !is_file(WP_CONTENT_DIR . '/cache/hs-bg-games/art/256/BG27_556_G.webp'), 'Cleanup keeps pictures of kept games, removes others, old art and leftovers');
check(str_ends_with(HS_BG_Games_Share::path($game), '.jpg') && HS_BG_Games_Share::path($game) !== HS_BG_Games_Share::path(['hero' => 'TB_BaconShop_HERO_36'] + $game), 'The picture key follows the drawn data');
unset($GLOBALS['remote_response']);

echo "PASS\n";
