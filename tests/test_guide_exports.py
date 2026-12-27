"""Old download URLs must stay closed even after the retired exporter is gone."""
import json
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PROBE = r"""
define('ABSPATH', '/fixture/');
[$_GET, $article, $admin] = json_decode($argv[1], true);
$status = 200;
$nocache = false;
$hooks = [];
function add_action($name, $cb, $priority = 10) { $GLOBALS['hooks'][$name][$priority][] = $cb; }
function add_filter(...$args) { add_action(...$args); }
function run_hooks($name) {
    $slots = $GLOBALS['hooks'][$name] ?? [];
    ksort($slots);
    foreach ($slots as $callbacks) {
        foreach ($callbacks as $callback) { $callback(); }
    }
}
function is_singular($type) { return $type === 'post' && $GLOBALS['article']; }
function current_user_can($permission) { return $GLOBALS['admin']; }
function status_header($value) { $GLOBALS['status'] = $value; }
function nocache_headers() { $GLOBALS['nocache'] = true; }
function wp_unslash($value) { return $value; }
function esc_html__($value, $domain) { return $value; }
function wp_die($message, $title, $args) { throw new RuntimeException($message, $args['response']); }
require 'wordpress/mu-plugins/hs-guide-export-policy.php';
$buttons = array_filter($hooks['the_content'] ?? []);
$terminal = 0;
try { run_hooks('template_redirect'); } catch (RuntimeException $error) { $terminal = $error->getCode(); }
echo json_encode([$status, $terminal, $nocache, (bool) $buttons]);
"""


class GuideExportsDisabledTest(unittest.TestCase):
    def request(self, query, article=True, admin=False):
        result = subprocess.check_output(
            ["php", "-r", PROBE, json.dumps([query, article, admin])], cwd=ROOT, timeout=10,
        )
        return json.loads(result)

    def test_old_urls_are_gone_for_guests_and_administrators(self):
        for key in ("manacost_guide_pdf", "manacost_guide_txt"):
            for value in ("1", ["1"], "0"):
                for admin in (False, True):
                    with self.subTest(key=key, value=value, admin=admin):
                        self.assertEqual([410, 410, True, False], self.request({key: value}, admin=admin))

    def test_articles_keep_their_content_and_unrelated_pages_are_not_blocked(self):
        for query in ({}, {"other": "1"}, {"manacost_guide_pdf": ""}, {"manacost_guide_txt": []}):
            self.assertEqual([200, 0, False, False], self.request(query))
        self.assertEqual([200, 0, False, False], self.request({"manacost_guide_pdf": "1"}, article=False))


if __name__ == "__main__":
    unittest.main()
