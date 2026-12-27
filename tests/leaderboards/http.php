<?php
/** Isolated fixture for cron and public Ajax. */
if (wp_get_environment_type() !== 'local') return;
add_filter('pre_http_request', static function ($pre, $args, $url) {
    if (!str_starts_with($url, 'https://api.kolodahearthstone.com/v1/leaderboards')) return $pre;
    $responses = require ABSPATH . '.integration/leaderboards-provider.php';
    $path = wp_parse_url($url, PHP_URL_PATH);
    parse_str((string)wp_parse_url($url, PHP_URL_QUERY), $query);
    $data = $responses[$path] ?? [];
    if ($path === '/v1/leaderboards' && ($query['season'] ?? '') === '157') {
        $data['board']['season_id'] = 157;
        $data['board']['final'] = true;
        $data['snapshot']['as_of_day'] = '2026-11-30';
        $data['rows'][0]['name'] = 'EarlyBird';
    }
    return ['headers'=>['content-type'=>'application/json'], 'body'=>wp_json_encode(['data'=>$data]),
        'response'=>['code'=>200,'message'=>'OK'], 'cookies'=>[], 'filename'=>null];
}, 10, 3);
