<?php
define('ABSPATH', '/');
define('DAY_IN_SECONDS', 86400);
function wp_strip_all_tags($s) { return strip_tags($s); }
function get_option($key, $default=false) { return $GLOBALS['opts'][$key] ?? $default; }
function update_option($key,$data,$autoload) {
    if ($autoload !== false) throw new Exception('Autoload');
    $GLOBALS['opts'][$key] = $data;
    return true;
}
function is_wp_error($data) { return false; }
function apply_filters($hook,$value,...$args) { return $value; }
class Manacost_Koloda_API {
    public static function get($path) {
        if ($path !== '/datasets/hsguru_fun_decks') throw new Exception('Unexpected resource');
        return ['data'=>$GLOBALS['payload']];
    }
}
class HS_Archetypes_Page {
    public static function purge($paths) { if ($paths !== ['/fun-decks/']) throw new Exception('Unexpected purge'); }
}
require 'wordpress/mu-plugins/hs-archetypes/values.php';
require 'wordpress/mu-plugins/hs-fun-decks/data.php';
function verify($condition,$why) { if (!$condition) throw new Exception($why); }
$deck = ['title'=>'<i>Маг</i>', 'class'=>'Mage', 'format'=>'Standard', 'deck_code'=>base64_encode("\0\1\2\1\4\1\6\0\0"),'games'=>10,'win_rate'=>60];
$wild = ['format'=>'Wild','deck_code'=>base64_encode("\0\1\1\1\4\1\6\0\0")] + $deck;
$payload = ['state'=>'ok','fetched_at'=>gmdate('c',time()-120),'data'=>['structured'=>['rows'=>[$deck,$wild,$deck,['deck_code'=>'???']]]]];
HS_Fun_Decks_Data::sync();
$rows = HS_Fun_Decks_Data::rows('standard','mage');
verify(count($rows)===1 && $rows[0]['title']==='Маг' && $rows[0]['games']===10, 'Standard deduplication');
verify(!HS_Fun_Decks_Data::rows('wild','priest'), 'Class filter');
verify(count(HS_Fun_Decks_Data::rows('wild',''))===1, 'Wild');
$payload['data']['structured']['rows'] = [$wild];
$payload['fetched_at'] = gmdate('c',time()-240);
HS_Fun_Decks_Data::sync();
verify($rows===HS_Fun_Decks_Data::rows('standard',''), 'Regression');
$payload['fetched_at'] = gmdate('c',time()-60);
$payload['data']['structured']['rows'] = [];
HS_Fun_Decks_Data::sync();
verify($rows===HS_Fun_Decks_Data::rows('standard',''), 'Empty replacement');
echo "PASS\n";
