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
function home_url($path = '') { return 'https://hs-manacost.ru' . $path; }
function get_bloginfo($key) { return 'Манакост Hearthstone'; }
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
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
$out['seo']['other'] = [hs_reader_user_route_canonical('https://hs-manacost.ru/a/'), hs_reader_user_route_seo_title('A'), hs_reader_user_route_seo_description('D')];
$wp_query->vars = [HS_READER_USER_QUERY_VAR => 12];
$out['robots']['profile'] = hs_reader_user_route_robots(['index' => true, 'max-image-preview' => 'large']);
$out['title'] = hs_reader_user_route_title(['title' => 'Главная', 'site' => 'Манакост']);
$out['seo']['profile'] = [hs_reader_user_route_canonical('https://hs-manacost.ru/'), hs_reader_user_route_seo_title('Главная'), hs_reader_user_route_seo_description('D')];
$out['handled'] = hs_reader_user_route_pre_404(false, $wp_query);
$plugin_head = "<title>Манакост</title>\n<meta name=\"description\" content=\"Главная\">\n<meta property=\"og:type\" content=\"website\">\n<meta property=\"og:title\" content=\"Манакост\">\n<meta property=\"og:url\" content=\"https://hs-manacost.ru/user/12/\">\n<meta property=\"og:image\" content=\"https://hs-manacost.ru/home.jpg\">\n<meta content='1' property='og:image:width'>\n<meta name=\"twitter:card\" content=\"summary\">\n<meta name=\"twitter:image\" content=\"https://hs-manacost.ru/home.jpg\">\n<link rel=\"stylesheet\" href=\"/x.css\">\n<meta data-name=\"og:image\" content=\"keep\">\n";
ob_start();
hs_reader_user_route_head_open();
echo $plugin_head;
hs_reader_user_route_head_close();
$out['head']['profile'] = ob_get_clean();
$wp_query->vars = [];
ob_start();
hs_reader_user_route_head_open();
echo $plugin_head;
hs_reader_user_route_head_close();
$out['head']['other'] = ob_get_clean();
$out['head']['plain'] = $plugin_head;
$wp_query->vars = [HS_READER_USER_QUERY_VAR => 12];
// IndexPilot's HeadDedupe wraps wp_head too, opening after us and closing after our close.
ob_start();
hs_reader_user_route_head_open();
ob_start();
echo $plugin_head;
hs_reader_user_route_head_close();
$dedupe = ob_get_clean();
echo $dedupe;
$levels_before_flush = ob_get_level();
echo "</head><body>page</body>";
ob_end_flush();
$out['head']['nested'] = [ob_get_clean(), $levels_before_flush];
while (ob_get_level() > 0) { ob_end_clean(); }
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

    def test_seo_plugins_point_the_profile_at_itself_not_the_home_page(self):
        result = self.run_fixture([])
        for hook in ('indexpilot_title', 'indexpilot_description', 'indexpilot_canonical', 'aioseo_title', 'aioseo_description'):
            self.assertIn(hook, result['hooks'])
        # The AIOSEO mirror filter at 1000 must still see our canonical.
        self.assertLess(result['hooks']['aioseo_canonical_url'], 1000)
        self.assertEqual(result['seo']['other'], ['https://hs-manacost.ru/a/', 'A', 'D'])
        canonical, title, description = result['seo']['profile']
        self.assertEqual(canonical, 'https://hs-manacost.ru/user/12/')
        self.assertEqual(title, 'Профиль читателя ID 12 — Манакост Hearthstone')
        self.assertNotEqual(description, 'D')

    def test_profile_pages_share_their_own_card_instead_of_the_home_page(self):
        result = self.run_fixture([])
        self.assertEqual(result['hooks']['wp_head'], -9223372036854775808)
        head = result['head']['profile']
        self.assertNotIn('home.jpg', head)
        self.assertNotIn('content="website"', head)
        self.assertNotIn("content='1' property='og:image:width'", head)
        for tag in ('<title>Манакост</title>', '<meta name="description" content="Главная">',
                    '<meta property="og:url" content="https://hs-manacost.ru/user/12/">', '<link rel="stylesheet" href="/x.css">',
                    '<meta property="og:type" content="profile">', '<meta data-name="og:image" content="keep">', '<meta property="og:title" content="Профиль читателя ID 12">',
                    '<meta property="og:image" content="https://hs-manacost.ru/reader-api/v1/readers/12/card.jpg">',
                    '<meta property="og:image:width" content="1200">', '<meta property="og:image:height" content="630">',
                    '<meta name="twitter:card" content="summary_large_image">',
                    '<meta name="twitter:image" content="https://hs-manacost.ru/reader-api/v1/readers/12/card.jpg">'):
            self.assertEqual(head.count(tag), 1, tag)
        self.assertEqual(head.count('property="og:image"'), 1)
        # A plugin wrapping wp_head the same way (IndexPilot) closes after us: the
        # buffer still rewrites itself on flush and keeps the tags inside <head>.
        nested = result['head']['nested'][0]
        self.assertNotIn('home.jpg', nested)
        self.assertEqual(nested.count('<meta property="og:image" content="https://hs-manacost.ru/reader-api/v1/readers/12/card.jpg">'), 1)
        self.assertLess(nested.index('card.jpg'), nested.index('</head>'))
        self.assertTrue(nested.endswith('</head><body>page</body>'))
        # Other pages keep whatever the SEO plugin printed.
        self.assertEqual(result['head']['other'], result['head']['plain'])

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
