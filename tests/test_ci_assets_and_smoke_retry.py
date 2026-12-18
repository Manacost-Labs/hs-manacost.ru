import os
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
RUNTIME_PHP = ROOT / "wordpress/mu-plugins/manacost-cache-purge/runtime.php"
SMOKE_SH = ROOT / "ops/smoke-check.sh"

PHP_TEST = r"""
define('ABSPATH', __DIR__ . '/');
define('WP_CLI', true);

class WP_Error {}
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
function wp_remote_retrieve_response_code($r) { return $r['response']['code'] ?? 0; }

$GLOBALS['mock_calls'] = [];
$GLOBALS['mock_mode'] = 'targeted';
function wp_remote_post($url, $args) {
    $GLOBALS['mock_calls'][] = [$url, $args];
    return [
        'response' => ['code' => 200],
        'body' => json_encode(['ok' => true, 'mode' => $GLOBALS['mock_mode']]),
    ];
}

require $argv[1];

class TestRuntime {
    use Manacost_Cache_Purge_Runtime;
    private static function reverse_proxy_config(): array {
        return [
            'endpoints' => ['https://edge.example.com/purge'],
            'token'     => 'secret',
            'host'      => 'hs-manacost.ru',
            'tls_host'  => 'edge.example.com',
        ];
    }
    private static function run_purge_and_store_results(string $source): void {}
}

$valid = base64_encode(json_encode(['/wp-content/mu-plugins/a.css?ver=1', '/pwa-icons/icon.svg']));
TestRuntime::ci_assets($valid);
if (count($GLOBALS['mock_calls']) !== 1 || ($GLOBALS['mock_calls'][0][1]['body']['urls'] ?? '') !== "/wp-content/mu-plugins/a.css?ver=1\n/pwa-icons/icon.svg") {
    fwrite(STDERR, "Targeted urls payload mismatch\n");
    exit(1);
}

$invalidCases = [
    base64_encode('[]'),
    base64_encode(json_encode(array_fill(0, 11, '/pwa-icons/a.svg'))),
    base64_encode(json_encode(['/wp-content/themes/../secret.css'])),
    base64_encode(json_encode(['/wp-admin/admin.js'])),
];
foreach ($invalidCases as $idx => $batch) {
    $threw = false;
    try {
        TestRuntime::ci_assets($batch);
    } catch (RuntimeException $e) {
        $threw = true;
    }
    if (!$threw) {
        fwrite(STDERR, "Invalid case $idx did not throw\n");
        exit(1);
    }
}

$GLOBALS['mock_mode'] = 'full';
$threw = false;
try {
    TestRuntime::ci_assets($valid);
} catch (RuntimeException $e) {
    $threw = true;
}
if (!$threw) {
    fwrite(STDERR, "Non-targeted mode did not throw\n");
    exit(1);
}
"""


class TestCiAssetsAndSmokeRetry(unittest.TestCase):
    def test_ci_assets_targeted_purge_and_validation(self) -> None:
        if not shutil.which("php"):
            if os.environ.get("CI"):
                self.fail("php is required in CI")
            self.skipTest("php not installed")

        res = subprocess.run(
            ["php", "-r", PHP_TEST, str(RUNTIME_PHP)],
            capture_output=True,
            text=True,
        )
        self.assertEqual(res.returncode, 0, res.stderr)

    def test_smoke_check_syntax_and_novosibirsk_retry_timeout(self) -> None:
        res = subprocess.run(["bash", "-n", str(SMOKE_SH)], capture_output=True, text=True)
        self.assertEqual(res.returncode, 0, res.stderr)
        src = SMOKE_SH.read_text(encoding="utf-8")
        self.assertIn('if [[ "$domain" == hs-manacost.ru && "$ip" == 186.246.28.244 ]]; then', src)
        self.assertIn("curl_args+=(--connect-timeout 12 --max-time 50)", src)


if __name__ == "__main__":
    unittest.main()
