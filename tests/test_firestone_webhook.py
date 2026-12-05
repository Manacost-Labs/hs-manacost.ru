"""Contract checks for the Firestone server-to-server match receiver."""
import json
from pathlib import Path
import sqlite3
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-manacost-firestone-webhook.php"


class FirestoneWebhookTest(unittest.TestCase):
    def exercise(self, scenario):
        script = r"""<?php
define('ABSPATH', '/unused-wordpress/');
function add_action($hook, $callback) { $callback(); }
function register_rest_route($namespace, $path, $config) {
    $GLOBALS['route'] = [$namespace, $path, $config];
}
function __($message, $domain = '') { return $message; }
function wp_json_encode($value, $flags) { return json_encode($value, $flags); }
function wp_is_writable($path) { return is_writable($path); }
function wp_get_environment_type() { return $GLOBALS['site_environment'] ?? 'production'; }
class WP_REST_Request {
    function __construct(private string $body, private array $headers) {}
    function get_body() { return $this->body; }
    function get_header($key) { return $this->headers[$key] ?? ''; }
}
class WP_REST_Server { const CREATABLE = 'POST'; }
class WP_Error {
    function __construct(public $code, public $message, public $data) {}
}
class WP_REST_Response {
    function __construct(public $data, public $status) {}
}
function dispatch($body, $signed_body, $signature_time, $authorized) {
    [$namespace, $path, $route] = $GLOBALS['route'];
    $request = new WP_REST_Request($body, [
        'content-type' => 'application/json',
        'x-firestone-timestamp' => (string) $signature_time,
        'x-firestone-signature' => $authorized
            ? 'sha256=' . hash_hmac('sha256', $signature_time . '.' . $signed_body, 'fixture-signing-key')
            : '',
    ]);
    $permission = call_user_func($route['permission_callback'], $request);
    $res = $permission === true ? call_user_func($route['callback'], $request) : $permission;
    return $res instanceof WP_Error ? $res->data['status'] : $res->status;
}
require $argv[1];
$inbox = $argv[2];
putenv('MANACOST_FIRESTONE_INBOX_DIR=' . $inbox);
putenv('MANACOST_FIRESTONE_WEBHOOK_SECRET=fixture-signing-key');
$card = ['cardId' => 'CS2_029', 'turn' => 3, 'entityId' => 7, 'createdBy' => null];
$player = ['playerId' => 'fixture-hash', 'class' => 'MAGE', 'rank' => 5, 'legendRank' => 0,
    'deckcode' => null, 'cards' => [$card]];
$game = ['gameId' => 'fixture-standard', 'timestamp' => 1770000000000, 'gameDurationInSeconds' => 350,
    'gameDurationInTurns' => 12, 'patchNumber' => 238087, 'firestone_version' => '19.0.0', 'result' => 'won',
    'gameMeta' => ['buildNumber' => 238087, 'formatType' => 2, 'gameType' => 7, 'scenarioId' => 1, 'bnetRegion' => 2],
    'friendlyPlayer' => array_replace($player, ['deckcode' => 'fixture-deckcode', 'hasCoin' => false,
        'cardsInHandAfterMulligan' => [['cardId' => 'CS2_029', 'kept' => true]], 'cardsBeforeMulligan' => ['CS2_029']]),
    'opposing_player' => $player];
$now = time();
""" + scenario
        with tempfile.TemporaryDirectory() as inbox:
            result = subprocess.run(
                ["php", "/dev/stdin", str(PLUGIN), inbox],
                input=script, text=True, capture_output=True, cwd=ROOT, timeout=10,
            )
            self.assertEqual(result.returncode, 0, result.stderr)
            archive = Path(inbox) / "matches.sqlite3"
            archived = []
            if archive.is_file():
                with sqlite3.connect(archive) as database:
                    archived = [json.loads(row[0]) for row in database.execute("SELECT payload FROM matches")]
            return json.loads(result.stdout), archived

    def test_accepts_standard_and_wild_and_deduplicates(self):
        outcome, archived = self.exercise(r"""
[$namespace, $path, $config] = $GLOBALS['route'];
$standard = json_encode($game);
$game['gameId'] = 'fixture-wild';
$game['gameMeta']['formatType'] = 1;
$wild = json_encode($game);
$game['gameId'] = 'fixture-standard';
$game['result'] = 'lost';
$repeated = json_encode($game);
echo json_encode([$namespace, $path, $config['methods'], dispatch($standard, $standard, $now, true),
    dispatch($repeated, $repeated, $now, true), dispatch($wild, $wild, $now, true)]);
""")
        self.assertEqual(outcome, ["manacost/v1", "/game", "POST", 201, 200, 201])
        self.assertEqual({game["gameId"] for game in archived}, {"fixture-standard", "fixture-wild"})
        self.assertTrue(all(g["opposing_player"]["deckcode"] is None for g in archived))
        self.assertTrue(all(g["result"] == "won" for g in archived))

    def test_staging_does_not_use_production_configuration(self):
        outcome, archived = self.exercise(r"""
$GLOBALS['site_environment'] = 'staging';
$body = json_encode($game);
$disabled = dispatch($body, $body, $now, true);
putenv('MANACOST_FIRESTONE_WEBHOOK_SECRET_STAGING=another-fixture-key');
putenv('MANACOST_FIRESTONE_INBOX_DIR_STAGING=' . $inbox . '/absent');
echo json_encode([$disabled, dispatch($body, $body, $now, true)]);
""")
        self.assertEqual(outcome, [503, 401])
        self.assertEqual(archived, [])

    def test_archive_must_be_private_and_available(self):
        outcome, archived = self.exercise(r"""
$body = json_encode($game);
chmod($inbox, 0755);
$bad_permissions = dispatch($body, $body, $now, true);
chmod($inbox, 0700);
putenv('MANACOST_FIRESTONE_INBOX_DIR=' . $inbox . '/absent');
echo json_encode([$bad_permissions, dispatch($body, $body, $now, true)]);
""")
        self.assertEqual(outcome, [503, 503])
        self.assertEqual(archived, [])

    def test_rejects_unsigned_altered_stale_and_non_ranked_without_writes(self):
        outcome, archived = self.exercise(r"""
$body = json_encode($game);
$game['gameMeta']['gameType'] = 23;
$non_ranked = json_encode($game);
$game['gameMeta']['gameType'] = 7;
$game['gameMeta']['formatType'] = 3;
$unsupported = json_encode($game);
$game['gameMeta']['formatType'] = 2;
$game['friendlyPlayer']['hasCoin'] = 'false';
$invalid = json_encode($game);
$game['friendlyPlayer']['hasCoin'] = false;
$game['extra'] = 'must not be collected';
$extra = json_encode($game);
$huge = str_repeat(' ', 524289);
$checks = [dispatch($body, $body, $now, false), dispatch($body, $body . ' ', $now, true),
    dispatch($body, $body, $now - 301, true), dispatch($non_ranked, $non_ranked, $now, true),
    dispatch($unsupported, $unsupported, $now, true), dispatch($invalid, $invalid, $now, true),
    dispatch($extra, $extra, $now, true),
    dispatch($huge, $huge, $now, true)];
putenv('MANACOST_FIRESTONE_WEBHOOK_SECRET');
$checks[] = dispatch($body, $body, $now, true);
echo json_encode($checks);
""")
        self.assertEqual(outcome, [401, 401, 401, 422, 422, 400, 400, 413, 503])
        self.assertEqual(archived, [])


if __name__ == "__main__":
    unittest.main()
