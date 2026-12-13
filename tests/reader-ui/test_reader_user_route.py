import hashlib
import json
import pathlib
import subprocess
import tempfile
import unittest

ROOT = pathlib.Path(__file__).parents[2]
PLUGIN = ROOT / 'wordpress/mu-plugins/hs-manacost-reader'
ROUTE = PLUGIN / 'user-route.php'

FIXTURE = r'''
define('ABSPATH', '/fixture/');
$GLOBALS['hooks'] = [];
function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][] = [$hook, $callback, $priority]; }
function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][] = [$hook, $callback, $priority]; }
function wp_unslash($value) { return $value; }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
class WP_Query {
    public $vars = [];
    public $is_404 = true;
    public function is_main_query() { return true; }
    public function get($key) { return $this->vars[$key] ?? ''; }
}
require $argv[1];
$cases = json_decode($argv[2], true);
$out = ['hooks' => [], 'paths' => [], 'robots' => [], 'title' => []];
hs_reader_user_route_register();
foreach ($GLOBALS['hooks'] as [$hook, $callback, $priority]) { $out['hooks'][$hook] = $priority; }
foreach ($cases as $path) {
    $_SERVER['REQUEST_URI'] = $path;
    $vars = hs_reader_user_route_request(['pagename' => 'x']);
    $out['paths'][$path] = $vars;
}
global $wp_query;
$wp_query = new WP_Query();
$out['robots']['other'] = hs_reader_user_route_robots(['index' => true]);
$wp_query->vars = [HS_READER_USER_QUERY_VAR => 12];
$out['robots']['profile'] = hs_reader_user_route_robots(['index' => true, 'max-image-preview' => 'large']);
$out['title'] = hs_reader_user_route_title(['title' => 'Главная', 'site' => 'Манакост']);
$out['handled'] = hs_reader_user_route_pre_404(false, $wp_query);
echo json_encode($out, JSON_UNESCAPED_UNICODE);
'''


class ReaderUserRouteTests(unittest.TestCase):
    def run_fixture(self, paths):
        with tempfile.NamedTemporaryFile('w', suffix='.php', delete=False) as handle:
            handle.write('<?php\n' + FIXTURE)
        try:
            result = subprocess.run(['php', handle.name, str(ROUTE), json.dumps(paths)], check=True, capture_output=True, text=True)
        finally:
            pathlib.Path(handle.name).unlink()
        return json.loads(result.stdout)

    def test_only_numbered_user_paths_become_profile_pages(self):
        paths = ['/user/1/', '/user/12', '/user/1234567890/?x=1', '/user/0/', '/user/01/', '/user/12345678901/',
                 '/user/abc/', '/user/12/extra/', '/users/12/', '/news/user/12/', '/user/']
        result = self.run_fixture(paths)['paths']
        self.assertEqual(result['/user/1/'], {'hs_reader_user': 1})
        self.assertEqual(result['/user/12'], {'hs_reader_user': 12})
        self.assertEqual(result['/user/1234567890/?x=1'], {'hs_reader_user': 1234567890})
        for path in paths[3:]:
            self.assertEqual(result[path], {'pagename': 'x'}, path)

    def test_profile_pages_beat_the_theme_404_and_stay_out_of_search(self):
        result = self.run_fixture([])
        # Newspaper's tagdiv_pre_handle_404 runs at 10 and would 404 a resolvable URL.
        self.assertGreater(result['hooks']['pre_handle_404'], 10)
        self.assertGreater(result['hooks']['template_include'], 99)
        self.assertTrue(result['handled'])
        self.assertEqual(result['robots']['other'], {'index': True})
        self.assertEqual(result['robots']['profile'], {'noindex': True, 'follow': True})
        self.assertEqual(result['title']['title'], 'Профиль читателя')

    def test_hero_portraits_ship_identically_to_the_service_and_the_picker(self):
        service = ROOT / 'services/reader/avatar-presets'
        picker = PLUGIN / 'avatars'
        names = sorted(path.name for path in service.glob('*.webp'))
        self.assertEqual(len(names), 11)
        self.assertEqual(names, sorted(path.name for path in picker.glob('*.webp')))
        for name in names:
            data = (service / name).read_bytes()
            self.assertEqual(data[8:12], b'WEBP', name)
            self.assertLessEqual(len(data), 128 * 1024, name)
            self.assertEqual(hashlib.sha256(data).digest(), hashlib.sha256((picker / name).read_bytes()).digest(), name)
        account = (PLUGIN / 'account.php').read_text()
        for name in names:
            self.assertIn(f"'{name[:-5]}'", account, name)


if __name__ == '__main__':
    unittest.main()
