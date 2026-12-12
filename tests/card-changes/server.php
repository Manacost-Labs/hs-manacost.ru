<?php
// Local HTTP stand-in for the history API, used to exercise the real WordPress transport (Requests): redirects, size and time limits, 404/5xx.
$fixture = file_get_contents(__DIR__ . '/card-changes/constructed_card-BE_285.json');

// CLI mode serves just the concurrency probe. A serial client cannot get its first
// response, even if all four loopback connections would fit in the accept queue.
if (PHP_SAPI === 'cli') {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    if (!$listener) exit(1);
    fwrite(STDOUT, stream_socket_get_name($listener, false) . "\n");
    $response = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " . strlen($fixture) . "\r\n\r\n" . $fixture;
    $seen = [];
    $pending = [];
    while (count($seen) < 4) {
        $client = @stream_socket_accept($listener, 3);
        if (!$client) exit(1);
        stream_set_timeout($client, 2);
        $headers = stream_get_line($client, 8192, "\r\n\r\n");
        if (!preg_match('#^GET /api/v1/card-history/constructed_card/(SCN_W[1-4]) HTTP/1\.[01]\r\n#', (string) $headers, $match)
            || isset($seen[$match[1]])) {
            exit(1);
        }
        $seen[$match[1]] = true;
        $pending[] = $client;
        if (count($seen) < 2) continue;
        foreach ($pending as $connection) {
            if (fwrite($connection, $response) !== strlen($response)) exit(1);
            fclose($connection);
        }
        $pending = [];
    }
    exit(0);
}

$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents('/tmp/hs-cc-server-hits.log', $path . "\n", FILE_APPEND);
if (!preg_match('#/card-history/[a-z_]+/(\w+)$#', $path, $m)) { http_response_code(404); return; }
$json = static function (string $body) { header('Content-Type: application/json; charset=utf-8'); echo $body; };
switch ($m[1]) {
    case 'SCN_OK': $json($fixture); break;
    case 'SCN_404': http_response_code(404); break;
    case 'SCN_500': http_response_code(500); header('Retry-After: 120'); break;
    case 'SCN_302': header('Location: http://' . $_SERVER['HTTP_HOST'] . '/redirected', true, 302); break;
    case 'SCN_BIG': $json('{"data":{"versions":[],"pad":"' . str_repeat('a', 700000) . '"}}'); break;
    case 'SCN_SLOW': sleep(9); $json($fixture); break;
    default: http_response_code(404);
}
