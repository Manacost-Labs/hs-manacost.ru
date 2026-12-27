<?php
// No HTML is served by this fixture. Browser tests run on a disposable WordPress.
define('ABSPATH', '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
function check($ok, $what) { if (!$ok) throw new RuntimeException($what); }
function add_filter($hook, $callback, $priority = 10, ...$args) { $GLOBALS['hooks'][$hook][] = $priority; $GLOBALS['callbacks'][$hook][] = $callback; }
function add_action(...$args) { add_filter(...$args); }
function do_action($hook, ...$args) {
    $GLOBALS['events'][$hook] = $args;
    foreach ($GLOBALS['callbacks'][$hook] ?? [] as $callback) $callback(...$args);
}
function home_url($path = '') { return 'https://' . ($GLOBALS['host'] ?? 'fixture.invalid') . $path; }
function esc_url($url) { return htmlspecialchars($url); }
function esc_attr($value) { return htmlspecialchars($value); }
function esc_html($value) { return htmlspecialchars($value); }
function sanitize_key($value) { return $value; }
function apply_filters($hook, $value) { return $value; }
function plugin_dir_url($file) { return 'http://127.0.0.1/wp-content/mu-plugins/' . basename(dirname($file)) . '/'; }
function wp_date($format, $time) { return gmdate($format, $time); }
function add_query_arg($args, $url) { return $url . ($args ? '?' . http_build_query($args) : ''); }
function rocket_clean_files($urls) { $GLOBALS['purges'][] = $urls; }
function wp_strip_all_tags($s) { return strip_tags($s); }
function wp_unslash($s) { return $s; }
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) {
    check(false === $autoload && str_starts_with($key, 'hs_cosmetics_'), 'Only owned, non-autoloaded snapshots');
    $GLOBALS['options'][$key] = $value;
    return true;
}
function get_transient($key) { return $GLOBALS['lock'] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['lock'] = $value; }
function delete_transient($key) { unset($GLOBALS['lock']); }
function is_wp_error($result) { return $result instanceof WP_Error; }
class WP_Error {
    public string $code;
    public function __construct(string $code) { $this->code = $code; }
    public function get_error_code(): string { return $this->code; }
}
function wp_clear_scheduled_hook($hook) { $GLOBALS['cleared'] = $hook; }
function sanitize_text_field($s) { return trim(strip_tags((string)$s)); }
require __DIR__.'/provider.php';
class Manacost_Koloda_API {
    static function get($path, ...$args) {
        $GLOBALS['calls'][]=$path;
        if (!empty($GLOBALS['rate_limit']) && str_starts_with($path, '/api/v1/constructed-cards/')) {
            return new WP_Error('koloda_http_429');
        }
        if ($path==='/api/v1/constructed-cards/HERO_01a') {
            return ['data'=>['data'=>['card_id'=>'HERO_01a','name'=>['ru'=>'Джайна']]]];
        }
        if ($path==='/api/v1/constructed-cards/HERO_03') {
            return ['data'=>['data'=>['card_id'=>'HERO_03','name'=>['ru'=>'Черный Клинок']]]];
        }
        if ($path==='/api/v1/constructed-cards/PET_3_1') {
            return ['data'=>['data'=>['card_id'=>'PET_3_1','name'=>['ru'=>'Классический Круш']]]];
        }
        if ($path==='/api/v1/constructed-cards/COIN_1') {
            return ['data'=>['data'=>['card_id'=>'COIN_1','name'=>['ru'=>'Монетка'],'flavor'=>['ru'=>'Порча тоже валюта.<br><br>Ярмарка Новолуния.']]]];
        }
        if (str_starts_with($path, '/api/v1/constructed-cards/')) {
            return new WP_Error('koloda_http_404');
        }
        $body=cosmetics_fixture($path);
        if ($path==='/api/v1/hero-skins') {
            unset($body['data'][0]['name']['ru']);
            $body['data'][0]['images']['full_art'] = 'https://hearthstone.wiki.gg/images/Jaina_full.jpg';
            $body['data'][0]['gallery'] = [
                ['caption'=>'Jaina, full art','file_url'=>'https://hearthstone.wiki.gg/images/thumb/Jaina_full.jpg/375px-Jaina_full.jpg?abc123'],
            ];
            $body['data'][0]['sounds'][] = ['file_url'=>'https://hearthstone.wiki.gg/images/atk.wav','type'=>'Attack underlay','transcript'=>''];
            $body['data'][0]['sounds'][] = ['file_url'=>'https://hearthstone.wiki.gg/images/gen.wav','type'=>'Generic','transcript'=>'Hi'];
            $body['data'][] = [
                'card_id'=>'HERO_03','dbf'=>3,'release_date'=>'2026-01-15',
                'name'=>['en'=>'Black Blade'],'class'=>['slug'=>'deathknight'],'rarity'=>['slug'=>'unknown'],
                'categories'=>[],'images'=>['static'=>'/uploads/c.png'],
            ];
            $body['pagination']['total'] = count($body['data']);
        }
        if ($path==='/api/v1/coins') {
            $body['data'][0]['text'] = ['ru'=>'Вы получаете 1 кристалл маны.','en'=>'Gain 1 Mana Crystal.'];
            $body['data'][0]['flavor'] = 'First line.<br><br>Second line.';
        }
        if ($path==='/api/v1/pets') {
            $body['data'][1]['variant']['name'] = 'Classic Krush';
        }
        if (!empty($GLOBALS['broken'])) $body['pagination']['total']++;
        return ['data'=>$body,'fetched_at'=>time(),'stale'=>false];
    }
}
function wp_json_encode($data) {return json_encode($data);}
function wp_next_scheduled(...$args) {return false;}
function wp_schedule_single_event($time, $hook, ...$args) { $GLOBALS['scheduled'][] = [$time, $hook]; }
function delete_option($name) {unset($GLOBALS['options'][$name]);}
$dir = dirname(__DIR__, 2).'/wordpress/mu-plugins/';
require $dir.'hs-soft-nav.php';
require $dir.'hs-archetypes.php';
require $dir.'hs-card-library/render.php';
if (file_exists($dir.'hs-cosmetics.php')) require $dir.'hs-cosmetics.php';
check(class_exists('HS_Cosmetics'), 'Cosmetics module missing');
check(in_array([HS_Cosmetics::class,'pre_handle_404'],$callbacks['pre_handle_404'],true) && in_array(20,$hooks['pre_handle_404'],true),'After Newspaper');
$_SERVER['REQUEST_URI']='/cosmetics/heroes/HERO_01a/';
check(isset(HS_Cosmetics::request([])['hs_cosmetics']), 'Public detail');
$_SERVER['REQUEST_URI']='/cosmetics/nope/';
check(HS_Cosmetics::request([])===['error'=>'404'],'Unknown kind');
$_SERVER['REQUEST_URI']='/article/';
check(HS_Cosmetics::request(['p'=>3])===['p'=>3],'Unrelated page');
HS_Cosmetics::sync();
check(HS_Cosmetics_Data::view('heroes','HERO_01a',[])['title']==='Jaina','English name before translation');
$GLOBALS['scheduled'] = [];
$GLOBALS['rate_limit'] = true;
HS_Cosmetics::translate();
check(!empty($GLOBALS['scheduled']), 'Transient rate limit must reschedule translation');
$GLOBALS['rate_limit'] = false;
HS_Cosmetics::translate();
check(HS_Cosmetics_Data::view('heroes','HERO_01a',[])['title']==='Джайна','Localized hero name');
check(HS_Cosmetics_Data::view('heroes','HERO_03',[])['title']==='Черный Клинок','Localized second hero name');
check(HS_Cosmetics_Data::view('pets','PET_3_1',[])['title']==='Классический Круш','Localized pet variant name');
$host='hs-manacost.ru';
check(in_array('/cosmetics/pets/PET_3_1/',HS_Cosmetics_Seo::paths(),true),'Discover each detail');
$host='hs-manacost.com';
check(!HS_Cosmetics_Seo::paths(),'No mirror sitemap');
$fallback=HS_Cosmetics_Data::summary('pets',['card_id'=>'PET_3_3','pet'=>['id'=>3],'variant'=>['name'=>'Круш'],'gallery'=>[['file_url'=>'/uploads/extra.png']]]);
check(str_ends_with($fallback['image'],'/extra.png'),'Missing pet picture needs gallery fallback');
check(HS_Cosmetics_Data::text('First line.<br><br>Second line.') === 'First line. Second line.', 'HTML line breaks become spaces');
check(HS_Cosmetics_Data::filters(['q'=>'   ']) === [], 'Whitespace search must be ignored');
$before=$options;
$broken=true;
HS_Cosmetics::sync();
check($before===$options,'Incomplete snapshot replaced catalogue');
$count=count($calls);
function render_gallery($kind,$id='',$filters=[]) {
    return HS_Cosmetics_Render::page(HS_Cosmetics_Data::view($kind,$id,$filters));
}
$html=render_gallery('heroes');
check(strpos($html,'Медив') < strpos($html,'Джайна') && str_contains($html,'/cosmetics/heroes/HERO_01a/'),'Newest first with details');
check(!str_contains($html,'>Сбросить</a>'), 'Unfiltered list hides reset link');
check(str_contains($html,'class="hsc-skin hs-cover"') && str_contains($html,'/v1/512x/HERO_01a.webp 512w'), 'Skins are covers with the clean illustration');
check(str_contains($html,'<h2>Январь 2026</h2>'), 'Skins are grouped by release month');
check(str_contains($html,'aria-label="Класс"') && str_contains($html,'class=mage') && !str_contains($html,'name="class"'), 'Classes are crest links, not a list');
check(str_contains($html,'loading="eager"') && str_contains($html,'data-no-lazy="1"'), 'First hero image loads eagerly without lazy conflict');
check(str_contains($html,'onerror='), 'Images include broken-image fallback handler');
check(str_contains($html,'<span>Рыцарь смерти</span>'), 'Unknown rarity falls back to Russian class label');
$html=render_gallery('heroes','',['q'=>'джай','category'=>'battle_pass','class'=>'mage']);
check(str_contains($html,'Джайна') && !str_contains($html,'Медив'),'Search and grouped category');
check(str_contains($html,'>Сбросить</a>'), 'Filtered list shows reset link');
check(str_contains(render_gallery('heroes','',['q'=>'чёрный']),'Черный Клинок'), 'Search normalizes ё and е');
check(!str_contains(render_gallery('heroes','',['rarity'=>'lite']),'Джайна'),'Rarity');
$html=render_gallery('heroes','HERO_01a');
check(str_contains($html,'greeting.wav') && str_contains($html,'Hello.') && !str_contains($html,'bad.invalid'),'Safe voice lines');
check(str_contains($html,'Атака (подложка)') && str_contains($html,'Общая реплика'), 'Localized extra sound labels');
check(!str_contains($html,'<i lang="en"></i>'), 'Empty transcript omits empty italic element');
check(!str_contains($html,'375px-Jaina_full.jpg') && !str_contains($html,'Jaina, full art'), 'Duplicate wiki full-art thumbnail removed');
check(str_contains($html,'01.01.2026'), 'Russian date format on detail page');
$coins_html=render_gallery('coins');
check(str_contains($coins_html,'Торговец'),'Related cards');
check(strpos($coins_html,'COIN_1/') < strpos($coins_html,'Карты, которые дают монетку'), 'Coins grid appears before related cards');
$coin_detail=render_gallery('coins','COIN_1');
check(str_contains($coin_detail,'Порча тоже валюта. Ярмарка Новолуния.'), 'Localized Russian coin flavor');
check(!str_contains($coin_detail,'Текст на английском'), 'Omit English text when Russian effect exists');
check(str_contains(render_gallery('pets','PET_3_1'),'PET_3_2/'),'Family links');
check(HS_Cosmetics_Data::view('pets','wrong',[])['status']===404,'Missing item');
check(str_contains(render_gallery('coins','',['class'=>'mage']),'Test Coin'),'Class only filters heroes');
$rows=$options['hs_cosmetics_heroes']['items'];
for($n=1;$n<=500;++$n) {
    $options['hs_cosmetics_heroes']['items']['HERO_copy'.$n]=['id'=>'HERO_copy'.$n,'name'=>'Джайна']+$rows['HERO_01a'];
}
$html=render_gallery('heroes','',['page'=>'99','q'=>'Джайна']);
check(str_contains($html,'HERO_copy500/') && !str_contains($html,'HERO_copy1/'),'Clamped last page');
check(str_contains($html,'rel="prev"') && str_contains($html,'…'), 'Windowed pagination with prev/ellipsis');
check(count($calls)===$count,'Rendering must be offline');
$options['hs_cosmetics_disabled']=1;
$_SERVER['REQUEST_URI']='/cosmetics/';
check(HS_Cosmetics::request([])===['error'=>'404'],'Kill switch');
echo "PASS\n";
