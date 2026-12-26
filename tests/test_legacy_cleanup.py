"""Compatibility checks for public AJAX calls still used by cached pages."""
import json
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
GUARD = r"""
define('ABSPATH', '/fixture/');
define('OBJECT_K', 'OBJECT_K');
define('HOUR_IN_SECONDS', 3600);
$hooks = $cache = [];
$ajax = false;
function wp_doing_ajax() { return $GLOBALS['ajax']; }
function add_action($hook, $callback) { $GLOBALS['hooks'][$hook] = $callback; }
function sanitize_key($key) { return strtolower($key); }
function sanitize_text_field($text) { return trim($text); }
function wp_unslash($value) { return $value; }
function wp_json_encode($value) { return json_encode($value); }
function wp_get_referer() { return false; }
function esc_attr($value) { return htmlspecialchars($value); }
function wp_send_json_success($data = null) { exit(json_encode(['ok', $data])); }
function wp_send_json_error($data, $code) { exit(json_encode([$code, $data])); }
function wp_verify_nonce($value, $action) { return $value === 'valid' && $action === 'hs_decks_nonce'; }
function wp_cache_get($key, $group) { return $GLOBALS['cache'][$group][$key] ?? false; }
function wp_cache_incr() { return false; }
function wp_cache_add($key, $value, $group, $ttl) {
    if (wp_cache_get($key, $group)) return false;
    $GLOBALS['cache'][$group][$key] = $ttl;
    return true;
}
function absint($value) { return abs((int)$value); }
function get_post_status($id) { return 'publish'; }
function get_post_type($id) { return 'post'; }
function status_header($status) { if ($status !== 200) throw new Exception('status'); }
function nocache_headers() {}
function get_option($key) { return 'UTF-8'; }
// No metadata mutation API. A legacy request must only read the stored total.
$wpdb = new class {
    public $postmeta = 'fixture_postmeta';
    function prepare($sql, $args) {
        if ($args[0] !== 'post_views_count' || !str_starts_with($sql, 'SELECT ')) throw new Exception('query');
        return $sql;
    }
    function get_results() { return [7 => (object)['meta_value' => '41']]; }
};
require 'wordpress/mu-plugins/hs-admin-ajax-guard.php';
$ajax = true;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $_REQUEST = json_decode($argv[1], true);
for ($i = 0; $i < (int) $argv[2]; $i++) $hooks['admin_init']();
echo json_encode('forwarded');
"""


class LegacyAjaxTests(unittest.TestCase):
    def request(self, action, attempts=1, **data):
        body = json.dumps(dict(action=action, **data))
        return json.loads(subprocess.check_output(["php", "-r", GUARD, body, str(attempts)], cwd=ROOT, timeout=5))

    def test_newspaper_views_are_read_only_and_keep_the_same_payload(self):
        for action in ("td_ajax_update_views", "td_ajax_update_post_views", "td_ajax_get_views"):
            self.assertEqual({"7": 41}, self.request(action, post_id=7))
            self.assertEqual({"7": 41, "9": 0}, self.request(action, td_post_ids="[7,9,7]"))
            self.assertEqual([], self.request(action, td_post_ids="bad json"))
            self.assertEqual({"7": 41}, self.request(action, td_post_ids='[[1],true,"7",null,{}, "7bad"]'))
            self.assertEqual([], self.request(action, post_id=[7]))
            self.assertEqual(30, len(self.request(action, td_post_ids=json.dumps(list(range(1, 42))))))

    def test_monitoring_deduplication_and_deck_nonce_still_apply(self):
        hit = dict(post_id=7, uid="fixture-reader-123")
        self.assertEqual("forwarded", self.request("manacost_monitoring_hit", **hit))
        self.assertEqual(["ok", {"stored": 0}], self.request("manacost_monitoring_hit", attempts=2, **hit))
        for action in ("hs_decks_track_event", "hs_decks_ad_impression"):
            self.assertEqual([403, {"message": "bad_nonce"}], self.request(action, nonce="bad"))
            event = dict(nonce="valid", event_type="deck_view", post_id=7)
            self.assertEqual("forwarded", self.request(action, **event))
            self.assertEqual(["ok", None], self.request(action, attempts=2, **event))
        self.assertEqual("forwarded", self.request("unrelated"))
        self.assertEqual("forwarded", self.request("td_ajax_search", td_string="mage"))
        self.assertEqual(0, self.request("td_ajax_search", td_string="x")["td_total_results"])
        self.assertEqual(["ok", {"queued": 0}], self.request("as_async_request_queue_runner"))

    def test_polls_share_the_same_vote_state_and_reject_duplicates(self):
        probe = r"""
        define('ABSPATH', '/fixture/');
        define('KHSH_PLUGIN_DIR', __DIR__);
        define('KHSH_PLUGIN_URL', '/fixture/');
        define('YEAR_IN_SECONDS', 31536000);
        function add_shortcode(...$args) {}
        function add_action($name, $cb) { $GLOBALS['hooks'][$name] = $cb; }
        function check_ajax_referer($action, $field, $die) { return $action === 'khs_poll_nonce' && !empty($_POST[$field]); }
        function sanitize_text_field($text) { return $text; }
        function get_option($key, $fallback) { return $GLOBALS['options'][$key] ?? $fallback; }
        function update_option($key, $value, $autoload) { $GLOBALS['options'][$key] = $value; }
        function wp_send_json_error($data) { $GLOBALS['results'][] = false; }
        function wp_send_json_success($data) { $GLOBALS['results'][] = $data['results']['total']; }
        require 'wordpress/plugins/koloda-content-shortcodes/modules/polls/polls.php';
        $_POST = ['poll_id' => 'demo', 'option' => 'option1'];
        $vote = $hooks['wp_ajax_nopriv_khs_poll_vote'];
        $vote();
        $_POST['nonce'] = 'valid';
        $vote();
        $_COOKIE['khs_poll_voted_demo'] = 'option1';
        $results[] = khs_poll_check_user_voted('demo');
        $vote();
        $hooks['wp_ajax_nopriv_khs_poll_cancel_vote']();
        echo json_encode([$results, $options]);
        """
        actual = json.loads(subprocess.check_output(["php", "-r", probe], cwd=ROOT, timeout=5))
        self.assertEqual([[False, 1, True, False, 0], {"khs_poll_demo": {"total": 0, "option1": 0}}], actual)
