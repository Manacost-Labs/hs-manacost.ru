<?php
// Synthetic Reader and admin boundary. Never contacts a service.
define('ABSPATH', '/fixture/');
define('HS_MANACOST_READER_EDITORIAL_KEY', str_repeat('a', 43));
$mode = $argv[1];
function current_user_can($cap) { return $cap === 'manage_options' && $GLOBALS['mode'] !== 'editor'; }
function wp_get_current_user() { return (object)['roles' => [$GLOBALS['mode'] === 'custom' ? 'custom' : 'administrator']]; }
function wp_die($message, $status) { exit("denied:$status"); }
function check_ajax_referer($action, $key) { if ($GLOBALS['mode'] === 'csrf') exit('nonce'); }
function hs_manacost_reader_send_private_headers() {}
function sanitize_key($s) { return $s; }
function wp_unslash($s) { return $s; }
function esc_attr($s) { return htmlspecialchars($s, ENT_QUOTES); }
function esc_html($s) { return htmlspecialchars($s, ENT_QUOTES); }
function esc_url($s) { return $s; }
function plugins_url($path, $file) { return '/reader/' . $path; }
function hs_manacost_reader_default_avatar_url() { return '/reader/default-avatar.webp'; }
function wp_json_encode($v) { return json_encode($v); }
function wp_send_json_error($v, $status) { exit("error:$status"); }
function wp_send_json_success($v) { exit(json_encode($v)); }
function is_wp_error($v) { return false; }
function wp_remote_retrieve_body($v) { return $v; }
function wp_remote_retrieve_response_code($v) { return 200; }
function wp_remote_post($url, $args) {
    $headers = $args['headers'];
    $payload = "reader-admin-report-v1\n" . $headers['X-Reader-Time'] . "\n" . $headers['X-Reader-Nonce'] . "\n" . $args['body'];
    if ($url !== 'http://127.0.0.1:18183/reader-internal/interest-report' || $args['redirection'] !== 0 ||
        $headers['Host'] !== 'hs-manacost.ru' || $headers['X-Reader-Signature'] !== hash_hmac('sha256', $payload, HS_MANACOST_READER_EDITORIAL_KEY)) exit('wrong transport');
    $in = json_decode($args['body'], true);
    if ($in === ['directory'=>['page'=>1,'hero'=>'mage','days'=>7,'sort'=>'time','search'=>$GLOBALS['argv'][2] ?? '']]) {
        return json_encode(['readers'=>[['number'=>42,'nickname'=>'Игрок','avatarVersion'=>null,'favoriteClass'=>'mage','articles'=>2,'activeSeconds'=>3725,
            'days'=>1,'saved'=>1,'lastDate'=>'2027-01-01','private'=>'hidden']],
            'total'=>21,'sums'=>['articles'=>2,'saved'=>1,'activeSeconds'=>3725,'private'=>'hidden'],'private'=>'hidden']);
    }
    if ($in !== ['number'=>42]) exit('wrong query');
    if ($GLOBALS['mode'] === 'invalid') return 'broken';
    if ($GLOBALS['mode'] === 'empty') return '{"report":null}';
    return json_encode(['report'=>['number'=>42,'articles'=>2,'activeSeconds'=>3725,'nickname'=>'Игрок','avatarVersion'=>null,
        'activeDays'=>[['date'=>'2027-01-02','seconds'=>125],['date'=>'2027-01-01','seconds'=>3600]],
        'reading'=>[['postId'=>10,'date'=>'2027-01-01','seconds'=>60,'saved'=>true],
                    ['postId'=>11,'date'=>'2027-01-01','seconds'=>15,'saved'=>false]],'favoriteClass'=>'mage','readIds'=>[10,11],
        'activity'=>[['date'=>'2027-01-01','reads'=>2,'saved'=>1,'longReads'=>1]],
        'classes'=>[['tag'=>'mage-hearthstone','score'=>8,'reads'=>1,'longReads'=>1,'saved'=>1,'days'=>1]],'topics'=>[]]]);
}
function _prime_post_caches(...$args) {}
function get_posts($args) { return array_map(fn($id)=>(object)['ID'=>$id], [10,11,12,13]); }
function get_the_category($id) { return [(object)['slug'=>$id===13?'novosti':'mage-hearthstone']]; }
function wp_list_pluck($rows,$col) { return array_column($rows,$col); }
function hs_reader_favorite_article($id) { return ['allowed'=>$id!==11,'title'=>"Статья $id",'path'=>"/guide-$id/"]; }
function home_url($path='') { return 'https://hs-manacost.ru'.$path; }
$_SERVER['REQUEST_METHOD'] = $mode==='get'?'GET':'POST';
$_POST = ['number'=>$mode==='bad'?'0':'42'];
if ($mode === 'directory') $_POST = ['page'=>'1','hero'=>'mage','days'=>'7','sort'=>'time','search'=>$argv[2] ?? ''];
if ($mode === 'directory' && isset($argv[3])) $_POST = array_replace($_POST, json_decode($argv[3], true));
require __DIR__.'/../../wordpress/mu-plugins/hs-manacost-reader/admin/analytics.php';
function wp_nonce_field($action,$key,$ref) { echo "<input type=hidden name=hs_report_nonce value=fixture>"; }
if ($mode === "screen") { HS_Reader_Analytics::screen(); exit; }
HS_Reader_Analytics::lookup();
