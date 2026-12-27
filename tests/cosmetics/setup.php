<?php
if (wp_get_environment_type() !== 'local' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Requires disposable local WordPress');
}
require __DIR__.'/cosmetics-provider.php';
delete_option('hs_cosmetics_disabled');
add_filter('pre_http_request', static function ($pre, $args, $url) {
    if (!preg_match('~^https://api\.kolodahearthstone\.com(/api/v1/(hero-skins|coins|pets))\?page=1&per_page=25$~D',$url,$match)) {
        return new WP_Error('unexpected_request');
    }
    return ['headers'=>['content-type'=>'application/json'],'body'=>wp_json_encode(cosmetics_fixture($match[1])),
            'response'=>['code'=>200,'message'=>'OK'],'cookies'=>[],'filename'=>null];
}, 10, 3);
HS_Cosmetics::schedule();
do_action('hs_cosmetics_sync');
if (!wp_next_scheduled('hs_cosmetics_sync') || has_filter('pre_handle_404',[HS_Cosmetics::class,'pre_handle_404']) !== 20) {
    throw new RuntimeException('Cron or virtual route missing');
}
foreach (array_keys(HS_Cosmetics_Data::KINDS) as $kind) {
    $data=HS_Cosmetics_Data::snapshot($kind);
    if (empty($data['items']) || isset(wp_load_alloptions()['hs_cosmetics_'.$kind])) {
        throw new RuntimeException('Missing or autoloaded '.$kind);
    }
}
