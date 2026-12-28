import hashlib
import json
import pathlib
import re
import shutil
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
    $out['urls'][$path] = hs_reader_user_route_url(hs_reader_user_route_number_from_path(strtok($path, '?')));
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
$plugin_head = "<title>Манакост</title>\n<meta name=\"description\" content=\"Главная\">\n<meta property=\"og:type\" content=\"website\">\n<meta property=\"og:title\" content=\"Манакост\">\n<meta property=\"og:url\" content=\"https://hs-manacost.ru/account/id12/\">\n<meta property=\"og:image\" content=\"https://hs-manacost.ru/home.jpg\">\n<meta content='1' property='og:image:width'>\n<meta name=\"twitter:card\" content=\"summary\">\n<meta name=\"twitter:image\" content=\"https://hs-manacost.ru/home.jpg\">\n<link rel=\"stylesheet\" href=\"/x.css\">\n<meta data-name=\"og:image\" content=\"keep\">\n";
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

    def test_only_numbered_paths_become_profile_pages(self):
        paths = ['/account/id1/', '/account/id12', '/user/1/', '/user/12', '/user/1234567890/?x=1', '/account/ID12/',
                 '/account/', '/account/id/', '/account/id0/', '/account/id01/', '/account/1/', '/account/id12/extra/', '/user/0/', '/user/01/', '/user/12345678901/',
                 '/user/abc/', '/user/12/extra/', '/users/12/', '/news/user/12/', '/user/']
        fixture = self.run_fixture(paths)
        result = fixture['paths']
        self.assertEqual(result['/account/id1/'], {'hs_reader_user': 1})
        self.assertEqual(result['/account/id12'], {'hs_reader_user': 12})
        self.assertEqual(result['/user/1/'], {'hs_reader_user': 1})
        self.assertEqual(result['/user/12'], {'hs_reader_user': 12})
        self.assertEqual(result['/user/1234567890/?x=1'], {'hs_reader_user': 1234567890})
        # The former address, the one without a slash and "ID 12" typed as the page shows it lead to a single page.
        for path in ('/account/id12', '/user/12', '/account/ID12/'):
            self.assertEqual(fixture['urls'][path], '/account/id12/')
        for path in paths[6:]:
            self.assertEqual(result[path], {'pagename': 'x'}, path)

    def test_former_addresses_answer_one_short_lived_301(self):
        code = r"""define('ABSPATH','/'); class WP_Query{function is_main_query(){return true;} function get($n){return 12;}} $wp_query=new WP_Query(); function wp_unslash($v){return $v;} function sanitize_url($v){return $v;} function esc_url_raw($v){return $v;}
            function wp_parse_url($u,$c=-1){return parse_url($u,$c);} function add_filter(...$a){} function status_header($c){echo $c;}
            function wp_safe_redirect($u,$c){echo $c.' '.$u;} $_SERVER['REQUEST_URI']=$argv[2]; require $argv[1]; hs_reader_user_route_prepare();"""
        for path, answer in (('/user/12/', '301 /account/id12/'), ('/account/id12', '301 /account/id12/'), ('/account/ID12/', '301 /account/id12/'), ('/account/id12/?from=x', '200')):
            result = subprocess.run(['php', '-r', code, str(ROUTE), path], check=True, capture_output=True, text=True)
            self.assertEqual(result.stdout, answer, path)
        self.assertIn("header( 'Cache-Control: max-age=3600' );", ROUTE.read_text(encoding='utf-8'))

    def test_a_half_copied_release_prints_an_empty_page_not_an_error(self):
        code = r"""define('ABSPATH','/'); function esc_attr($v){return $v;} function get_header(){} function get_footer(){} function hs_reader_user_route_number(){return 12;}
            foreach (array_slice($argv, 1) as $file) { require $file; } echo 'done';"""
        page = ROUTE.with_name('reader-user-page.php')
        with tempfile.TemporaryDirectory() as folder:
            for name in ('public-profile.php', 'platform-icons.php'):
                shutil.copy(ROUTE.with_name(name), folder)
            for files in ([page], [pathlib.Path(folder) / 'public-profile.php', page], [ROUTE.with_name('public-profile.php'), page]):
                result = subprocess.run(['php', '-r', code, *map(str, files)], check=True, capture_output=True, text=True)
                self.assertTrue(result.stdout.endswith('done'))
                self.assertNotIn('data-profile-page', result.stdout)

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
        self.assertEqual(canonical, 'https://hs-manacost.ru/account/id12/')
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
                    '<meta property="og:url" content="https://hs-manacost.ru/account/id12/">', '<link rel="stylesheet" href="/x.css">',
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


    def test_role_marks_ship_as_files_and_change_their_address_with_the_drawing(self):
        files = sorted((PLUGIN / 'roles').iterdir())
        self.assertEqual([path.name for path in files], ['administrator.svg', 'author.svg', 'vip.svg'])
        version = hashlib.sha256(b''.join(path.read_bytes() for path in files)).hexdigest()[:8]
        for name in ('comments.css', 'profile.css'):
            styles = (PLUGIN / name).read_text()
            for path in files:
                self.assertEqual(styles.count(f'url(roles/{path.name}?v={version})'), 1, name)
        for path in files:
            drawing = path.read_text()
            self.assertLessEqual(len(drawing), 8_000)
            self.assertNotRegex(drawing, r'(?i)<script|<foreignObject|\bon[a-z]+=|https?://(?!www\.w3\.org/2000/svg")')

    def test_covers_and_frames_match_the_service_and_ship_as_files(self):
        lists = subprocess.run(
            ['php', '-r', "define('ABSPATH', '/'); require $argv[1]; echo json_encode([...array_map(static fn($list) => array_keys($list()), ['hs_reader_profile_covers', 'hs_reader_profile_frames', 'hs_reader_profile_nicks', 'hs_reader_profile_titles', 'hs_reader_profile_phrases', 'hs_reader_profile_tones', 'hs_reader_profile_effects']), hs_reader_profile_subscriber_nicks()]);", str(PLUGIN / 'profile-look.php')],
            check=True, capture_output=True, text=True)
        covers, frames, *words = json.loads(lists.stdout)
        service = subprocess.run(
            ['node', '--input-type=module', '-e', "const look = await import(process.argv[1]); console.log(JSON.stringify([look.PROFILE_COVERS, look.PROFILE_FRAMES, look.PROFILE_NICKS, look.PROFILE_TITLES, look.PROFILE_PHRASES, look.PROFILE_TONES, look.PROFILE_EFFECTS, look.SUBSCRIBER_NICKS].map(list => [...list])));", (ROOT / 'services/reader/profile-look.js').as_uri()],
            check=True, capture_output=True, text=True)
        self.assertEqual([covers, frames, *words], json.loads(service.stdout))
        nicks, _titles, _phrases, tones, effects, _subscriber = words
        styles = (PLUGIN / 'ui.css').read_text()
        header = (PLUGIN / 'profile.css').read_text()
        for key in nicks:
            self.assertIn(f'.mc-reader-ui [data-nick="{key}"]', styles)
        for key in tones:
            self.assertIn(f'[data-tone="{key}"]{{--mc-p-tone:', header)
        for key in effects:
            self.assertIn(f'.mc-profile [data-effect="{key}"] i{{', header)
        self.assertEqual(sorted(path.name for path in (PLUGIN / 'covers').iterdir()),
                         sorted(name for key in covers for name in (f'{key}.webp', f'{key}-thumb.webp')))
        self.assertEqual(sorted(path.name for path in (PLUGIN / 'frames').iterdir()), sorted(f'{key}.svg' for key in frames))
        # A drawing is cached for long: its address changes with the drawings, in all three places.
        drawings = b''.join(path.read_bytes() for path in sorted((PLUGIN / 'frames').iterdir()))
        version = hashlib.sha256(drawings).hexdigest()[:8]
        self.assertIn(f"HS_READER_FRAMES_VERSION = '{version}'", (PLUGIN / 'profile-look.php').read_text())
        self.assertIn(f"framesVersion = '{version}'", (PLUGIN / 'profile-look.js').read_text())
        comments = (PLUGIN / 'comments.js').read_text()
        self.assertIn(f'.svg?v={version}`', comments)
        self.assertIn('subscriberNicks = [' + ', '.join(f"'{key}'" for key in words[-1]) + ']', comments)
        for path in (PLUGIN / 'covers').iterdir():
            self.assertEqual(path.read_bytes()[8:12], b'WEBP', path.name)
            self.assertLessEqual(path.stat().st_size, 16_000 if '-thumb' in path.name else 48_000, path.name)
        for path in (PLUGIN / 'frames').iterdir():
            drawing = path.read_text()
            self.assertIn('viewBox="-10 -10 220 220"', drawing, path.name)
            self.assertNotRegex(drawing, r'<script|<image|<foreignObject|\son\w+=|https?://(?!www\.w3\.org/2000/svg)', path.name)
            self.assertLessEqual(path.stat().st_size, 24_000, path.name)

    def test_every_name_style_is_readable_where_it_is_shown(self):
        def light(value):
            value = value.lstrip('#')
            value = ''.join(char * 2 for char in value) if len(value) == 3 else value
            parts = [int(value[at:at + 2], 16) / 255 for at in (0, 2, 4)]
            parts = [part / 12.92 if part <= .04045 else ((part + .055) / 1.055) ** 2.4 for part in parts]
            return .2126 * parts[0] + .7152 * parts[1] + .0722 * parts[2]

        def contrast(one, two):
            high, low = sorted((light(one), light(two)), reverse=True)
            return (high + .05) / (low + .05)

        styles = (PLUGIN / 'ui.css').read_text()
        header = (PLUGIN / 'profile.css').read_text()
        tones = re.findall(r'--mc-p-tone:(#[0-9a-f]{6});', header) + ['#072035']
        self.assertEqual(len(tones), 8)
        dark = tones + re.findall(r'--hs-dark-surface(?:-[23])?: (#[0-9a-f]{6});', (ROOT / 'wordpress/mu-plugins/manacost-color-scheme/dark.css').read_text())
        rules = dict(re.findall(r'^\.mc-reader-ui \[data-nick="(\w+)"\] \{(.*)\}$', styles, re.M))
        light_rules = dict(re.findall(r'^html:not\(\[data-hs-theme="dark"\]\) \.mc-comments \[data-nick="(\w+)"\] \{(.*)\}$', styles, re.M))
        self.assertEqual(len(rules), 18)
        # The outlined name carries its own dark edge.
        self.assertEqual(set(rules) - set(light_rules), {'card'})
        for found, surfaces in ((rules, dark), (light_rules, ['#ffffff', '#fbf1dc'])):
            for key, rule in found.items():
                colours = re.findall(r'(?:--mc-n[123]: |[(,] ?)(#[0-9a-f]{3,6})\b', rule)
                self.assertTrue(colours, key)
                for colour in colours if key != 'golden' or found is light_rules else colours[:3]:
                    for surface in surfaces:
                        if key != 'card':
                            self.assertGreaterEqual(contrast(colour, surface), 4.5, (key, colour, surface))
        for tone in tones:
            for colour in ('#e2ac40', '#9fb3c4', '#dce6ef', '#ffffff'):
                self.assertGreaterEqual(contrast(colour, tone), 4.5, (colour, tone))

    def test_favourite_cards_answer_only_with_library_cards(self):
        fixture = pathlib.Path(__file__).with_name('favorite-cards-fixture.php')

        def ask(query, *mode):
            result = subprocess.run(['php', str(fixture), json.dumps(query), *mode], check=True, capture_output=True, text=True)
            return json.loads(result.stdout)

        def names(answer):
            return [card['id'] for card in answer['items']]

        chosen = ask({'ids': 'LOE_011,EX1_298,NO_PICTURE'})
        self.assertEqual(names(chosen), ['LOE_011', 'EX1_298'], 'the order of the reader, without a card that has no picture')
        self.assertEqual(chosen['headers'], {'Cache-Control': 'public, max-age=600'})
        for card in chosen['items']:
            self.assertRegex(card['image'], r'^https://api\.hs-manacost\.ru/v1/renders/\w+/normal_256\.webp\?v=[a-f0-9]{12}(#frame404)?$')
            self.assertRegex(card['full'], r'/normal_512\.webp\?v=')
        # Russian and English names, ё as е, one row for a card printed twice.
        self.assertEqual(names(ask({'q': 'рено'})), ['LOE_011'])
        self.assertEqual(names(ask({'q': 'Fireball'})), ['CS2_029'])
        self.assertEqual(names(ask({'q': 'еж'})), ['EX1_tk9'])
        self.assertEqual(len(names(ask({'q': 'рагнарос'}))), 1)
        self.assertIn('EX1_298', names(ask({})))
        # Nothing found, a one-letter search and a switched-off library are empty answers that nobody keeps.
        for answer in (ask({'q': 'нет такой карты'}), ask({'q': 'о'}), ask({}, 'disabled')):
            self.assertEqual((answer['status'], answer['items'], answer['headers']), (200, [], {'Cache-Control': 'no-store'}))
        for query in ({'ids': ''}, {'ids': 'A1,B2,C3,D4'}, {'ids': '../x'}, {'ids': ['EX1_298']}, {'q': ['x']}, {'q': 'я' * 121}):
            self.assertEqual(ask(query), {'status': 400, 'error': 'invalid_input'}, query)


if __name__ == '__main__':
    unittest.main()
