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
function is_wp_error($result) { return false; }
function wp_clear_scheduled_hook($hook) { $GLOBALS['cleared'] = $hook; }
require __DIR__.'/provider.php';
class Manacost_Koloda_API {
    static function get($path, ...$args) {
        $GLOBALS['calls'][]=$path;
        if ($path==='/api/v1/constructed-cards/HERO_01a') {
            return ['data'=>['data'=>['card_id'=>'HERO_01a','name'=>['ru'=>'Джайна']]]];
        }
        $body=cosmetics_fixture($path);
        if ($path==='/api/v1/hero-skins') unset($body['data'][0]['name']['ru']);
        if (!empty($GLOBALS['broken'])) $body['pagination']['total']++;
        return ['data'=>$body,'fetched_at'=>time(),'stale'=>false];
    }
}
function wp_json_encode($data) {return json_encode($data);}
function wp_next_scheduled(...$args) {return false;}
function wp_schedule_single_event(...$args) {}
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
HS_Cosmetics::translate();
check(HS_Cosmetics_Data::view('heroes','HERO_01a',[])['title']==='Джайна','Localized card name');
$host='hs-manacost.ru';
check(in_array('/cosmetics/pets/PET_3_1/',HS_Cosmetics_Seo::paths(),true),'Discover each detail');
$host='hs-manacost.com';
check(!HS_Cosmetics_Seo::paths(),'No mirror sitemap');
$fallback=HS_Cosmetics_Data::summary('pets',['card_id'=>'PET_3_3','pet'=>['id'=>3],'variant'=>['name'=>'Круш'],'gallery'=>[['file_url'=>'/uploads/extra.png']]]);
check(str_ends_with($fallback['image'],'/extra.png'),'Missing pet picture needs gallery fallback');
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
$html=render_gallery('heroes','',['q'=>'джай','category'=>'battle_pass','class'=>'mage']);
check(str_contains($html,'Джайна') && !str_contains($html,'Медив'),'Search and grouped category');
check(!str_contains(render_gallery('heroes','',['rarity'=>'lite']),'Джайна'),'Rarity');
$html=render_gallery('heroes','HERO_01a');
check(str_contains($html,'greeting.wav') && str_contains($html,'Hello.') && !str_contains($html,'bad.invalid'),'Safe voice lines');
check(str_contains(render_gallery('coins'),'Торговец'),'Related cards');
check(str_contains(render_gallery('pets','PET_3_1'),'PET_3_2/'),'Family links');
check(HS_Cosmetics_Data::view('pets','wrong',[])['status']===404,'Missing item');
check(str_contains(render_gallery('coins','',['class'=>'mage']),'Test Coin'),'Class only filters heroes');
$rows=$options['hs_cosmetics_heroes']['items'];
for($n=1;$n<=50;++$n) {
    $options['hs_cosmetics_heroes']['items']['HERO_copy'.$n]=['id'=>'HERO_copy'.$n,'name'=>'Джайна']+$rows['HERO_01a'];
}
$html=render_gallery('heroes','',['page'=>'99','q'=>'Джайна']);
check(str_contains($html,'HERO_copy50/') && !str_contains($html,'HERO_copy1/'),'Clamped last page');
check(count($calls)===$count,'Rendering must be offline');
$options['hs_cosmetics_disabled']=1;
$_SERVER['REQUEST_URI']='/cosmetics/';
check(HS_Cosmetics::request([])===['error'=>'404'],'Kill switch');
echo "PASS\n";
