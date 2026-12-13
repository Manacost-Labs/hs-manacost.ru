<?php
defined('ABSPATH') || exit;
require_once ABSPATH . '.integration/sample.php';
add_filter('pre_http_request', static function ($pre, $args, $url) {
    if (!str_starts_with($url, 'https://api.kolodahearthstone.com/v1/hsreplay/assemble')) {
        return $pre;
    }
    parse_str(wp_parse_url($url, PHP_URL_QUERY), $query);
    $payload = assemble_sample(wp_parse_url($url, PHP_URL_PATH), $query);
    return ['headers'=>['content-type'=>'application/json'], 'body'=>wp_json_encode($payload), 'response'=>['code'=>200]];
}, 99, 3);
