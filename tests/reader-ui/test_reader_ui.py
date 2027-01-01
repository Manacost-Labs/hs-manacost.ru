import pathlib
import gzip
import hashlib
import json
import re
import subprocess
import unittest
from urllib.parse import urlparse

ROOT = pathlib.Path(__file__).parents[2]
PHP = ROOT / 'wordpress/mu-plugins/hs-manacost-reader/account.php'
JS = ROOT / 'wordpress/mu-plugins/hs-manacost-reader/reader.js'
PROFILE_JS = ROOT / 'wordpress/mu-plugins/hs-manacost-reader/profile-editor.js'
CSS = ROOT / 'wordpress/mu-plugins/hs-manacost-reader/reader.css'
ASSETS_PHP = ROOT / 'wordpress/mu-plugins/hs-manacost-reader/assets.php'

class ReaderUiContractTests(unittest.TestCase):
    def test_account_bootstrap_is_deferred_in_head_not_behind_footer_editor(self):
        fixture = r'''define('ABSPATH', '/fixture/');
function hs_manacost_reader_page() { return (object) array('ID' => 22); }
function is_page($id) { return !in_array($GLOBALS['argv'][2] ?? '', array('article', 'profile'), true); }
function hs_reader_user_route_number() { return ($GLOBALS['argv'][2] ?? '') === 'profile' ? 12 : 0; }
function hs_reader_public_profile_request() { return ($GLOBALS['argv'][2] ?? '') === 'public'; }
function content_url($path) { return '/wp-content/' . $path; }
function add_filter(...$args) {}
function wp_enqueue_style(...$args) {}
function wp_enqueue_script($handle, $src, $deps, $version, $args) {
    $GLOBALS['scripts'][$handle] = array('args' => $args, 'deps' => $deps);
}
function wp_script_add_data($handle, $key, $value) {
    $GLOBALS['scripts'][$handle][$key] = $value;
}
$GLOBALS['scripts'] = array();
require $argv[1]; hs_manacost_reader_assets();
echo json_encode($GLOBALS['scripts']);'''
        result = subprocess.run(['php', '-r', fixture, str(ASSETS_PHP)],
                                capture_output=True, text=True, check=True)
        scripts = json.loads(result.stdout)
        bootstrap = scripts['hs-manacost-reader-bootstrap']
        self.assertEqual(bootstrap.get('group'), 0)
        self.assertEqual(bootstrap['args']['strategy'], 'defer')
        self.assertEqual(bootstrap['deps'], [])
        self.assertEqual(scripts['hs-manacost-reader'].get('group'), 0)
        self.assertEqual(scripts['hs-manacost-reader-profile-editor'].get('group'), 0)
        self.assertIn('hs-manacost-reader-bootstrap', scripts['hs-manacost-reader']['deps'])
        self.assertIn('hs-manacost-reader-email', scripts['hs-manacost-reader']['deps'])
        self.assertEqual(scripts['hs-manacost-reader-email'].get('group'), 0)
        self.assertEqual(scripts['hs-manacost-reader-profile-look'].get('group'), 0)
        self.assertEqual(scripts['hs-manacost-reader-profile-picker'].get('group'), 0)
        self.assertEqual(scripts['hs-manacost-reader-profile-editor']['deps'], ['hs-manacost-reader-profile-look', 'hs-manacost-reader-profile-picker', 'hs-manacost-reader-image-fit'])
        self.assertEqual(scripts['hs-manacost-reader-image-fit'].get('group'), 0)
        profile = subprocess.run(['php', '-r', fixture, str(ASSETS_PHP), 'profile'],
                                 capture_output=True, text=True, check=True)
        self.assertEqual(json.loads(profile.stdout), scripts, 'the owner opens the same account at /account/id12/')
        for route in ('article', 'public'):
            other = subprocess.run(['php', '-r', fixture, str(ASSETS_PHP), route],
                                   capture_output=True, text=True, check=True)
            self.assertEqual(json.loads(other.stdout), [], route)

    def test_early_account_identity_emits_only_static_shared_code_on_private_account(self):
        fixture = r'''define('ABSPATH', '/fixture/');
function hs_manacost_reader_page() { return (object) array('ID' => 22); }
function is_page($id) { return !in_array($GLOBALS['argv'][2] ?? '', array('article', 'profile'), true); }
function hs_reader_user_route_number() { return ($GLOBALS['argv'][2] ?? '') === 'profile' ? 12 : 0; }
function hs_reader_public_profile_request() { return ($GLOBALS['argv'][2] ?? '') === 'public'; }
function wp_print_inline_script_tag($code, $attributes) { echo json_encode(array($code, $attributes)); }
require $argv[1]; hs_manacost_reader_early_bootstrap();'''
        output = subprocess.run(['php', '-r', fixture, str(ASSETS_PHP)], capture_output=True, text=True, check=True)
        code, attributes = json.loads(output.stdout)
        self.assertIn((PHP.parent / 'bootstrap.js').read_text(), code)
        self.assertIn('window.hsManacostReaderBootstrap().catch', code)
        self.assertEqual(attributes['id'], 'hs-manacost-reader-early-bootstrap')
        profile = subprocess.run(['php', '-r', fixture, str(ASSETS_PHP), 'profile'], capture_output=True, text=True, check=True)
        self.assertEqual(profile.stdout, output.stdout)
        for route in ('article', 'public'):
            other = subprocess.run(['php', '-r', fixture, str(ASSETS_PHP), route], capture_output=True, text=True, check=True)
            self.assertEqual(other.stdout, '', route)

    def test_invalid_public_profile_keeps_shared_styles_without_private_editor(self):
        fixture = "define('ABSPATH','/fixture/'); function hs_manacost_reader_is_account_request(){return true;} function hs_reader_public_profile_request(){return true;} function hs_reader_public_profile_id(){return '';} require $argv[1]; echo hs_manacost_reader_account_shell();"
        html = subprocess.run(['php', '-r', fixture, str(PHP)], capture_output=True, text=True, check=True).stdout
        self.assertIn('class="mc-reader-ui mc-profile"', html)
        self.assertIn('Профиль недоступен', html)
        self.assertNotIn('data-reader-profile-editor', html)
        self.assertNotIn('data-mc-reader-root', html)

    def test_shared_ui_is_an_explicit_dependency_and_single_token_owner(self):
        registry = ASSETS_PHP.read_text()
        for asset in ('ui.css', 'reader.css', 'comments.css', 'profile.css'):
            self.assertIn(asset, registry)
        self.assertIn("'dependencies' => array( 'hs-manacost-reader-ui' )", registry)
        self.assertIn("hs_manacost_reader_enqueue_style( 'ui' )", (PHP.parent / 'comments-loader.php').read_text())
        shared = (PHP.parent / 'ui.css').read_text()
        self.assertNotIn('--mc-ui-surface:', CSS.read_text())
        comments = (PHP.parent / 'comments.css').read_text()
        self.assertIn('.mc-reader-ui.mc-comments {', comments)
        self.assertNotIn('--mc-ui-surface:', comments)
        self.assertNotIn('--mc-ui-text:', comments)
        self.assertNotIn('--mc-ui-accent:', comments)
        self.assertNotIn('--mc-ui-on-accent:', comments)
        self.assertNotIn('--mc-ui-border:', comments)
        self.assertIn('background: transparent;', comments)
        self.assertIn('--mc-ui-surface:', shared)
        self.assertIn('--mc-ui-on-accent:', shared)
        self.assertIn('.mc-ui-control', shared)
        self.assertIn('.mc-ui-button:disabled', shared)

    def test_tailwind_is_a_scoped_zero_runtime_build_asset(self):
        package = json.loads((ROOT / 'package.json').read_text())
        config = (ROOT / 'tailwind.config.js').read_text()
        source = (PHP.parent / 'tailwind.input.css').read_text()
        built = PHP.parent / 'tailwind.css'
        self.assertEqual(package['devDependencies']['tailwindcss'], '3.4.19')
        self.assertIn('build:reader-css', package['scripts'])
        self.assertIn("prefix: 'mc-tw-'", config)
        self.assertIn('preflight: false', config)
        self.assertIn('.mc-reader-ui', source)
        self.assertIn('mc-tw-rounded-md', source)
        self.assertIn('mc-tw-rounded-lg', source)
        self.assertNotIn('mc-tw-shadow', source)
        self.assertNotIn('mc-tw-rounded-xl', source)
        self.assertNotIn('mc-tw-rounded-full', source)
        self.assertNotIn('.mc-reader__class-mark', source)
        self.assertTrue(built.exists())
        self.assertLessEqual(built.stat().st_size, 12_000)

    def test_reader_assets_use_their_content_version_to_invalidate_stale_browser_bundles(self):
        loader = ROOT / 'wordpress/mu-plugins/hs-manacost-reader.php'
        fixture = r'''define('ABSPATH', '/fixture/');
define('HS_MANACOST_READER_ENABLED', true);
define('HS_MANACOST_READER_COMMENTS_ENABLED', true);
define('HS_MANACOST_READER_COMMENT_POSTS', array(17));
define('HS_MANACOST_READER_EDITORIAL_KEY', str_repeat('x', 43));
$_SERVER['HTTP_HOST'] = 'test.hs-manacost.ru';
$_SERVER['REQUEST_URI'] = '/account/';
function add_action(...$args) {} function add_filter(...$args) {} function add_shortcode(...$args) {}
function wp_get_environment_type() { return 'staging'; }
function home_url($path = '') { return 'https://test.hs-manacost.ru' . $path; }
function get_page_by_path($path) { $page = new WP_Post(); $page->ID = 22; $page->post_status = 'publish'; $page->post_content = '[hs_manacost_reader_account]'; return $page; }
function has_shortcode(...$args) { return true; }
function is_page($id) { return $GLOBALS['account']; }
function is_singular($type) { return ! $GLOBALS['account']; }
function get_the_ID() { return 17; }
function content_url($path) { return '/wp-content/' . $path; }
function wp_enqueue_style($handle, $source = '', $dependencies = array(), $version = false) { if (empty($GLOBALS['styles'][$handle])) { $GLOBALS['styles'][$handle] = true; $GLOBALS['assets'][] = array($source, $version); } }
function wp_style_is($handle, $state = 'enqueued') { return !empty($GLOBALS['styles'][$handle]); }
function wp_enqueue_script($handle, $source = '', $dependencies = array(), $version = false) { if (empty($GLOBALS['scripts'][$handle])) { $GLOBALS['scripts'][$handle] = true; $GLOBALS['assets'][] = array($source, $version); } }
function wp_script_add_data(...$args) {}
class WP_Post { public $ID; public $post_status; public $post_content; public $post_type = 'post'; public $post_password = ''; public $post_title = 'Тест'; }
function get_post($id) { $post = new WP_Post(); $post->ID = $id; $post->post_status = 'publish'; $post->post_content = 'Открытая статья'; return $post; }
function get_permalink($post) { return 'https://test.hs-manacost.ru/test-article/'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_strip_all_tags($text) { return strip_tags($text); }
function __($text, $domain = '') { return $text; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return strip_tags($value); }
$GLOBALS['assets'] = array(); $GLOBALS['styles'] = array(); $GLOBALS['scripts'] = array(); $GLOBALS['account'] = true;
require $argv[1]; hs_manacost_reader_bootstrap();
hs_manacost_reader_assets();
$GLOBALS['account'] = false; hs_reader_comments_assets();
$GLOBALS['account'] = true; $_GET['reader'] = '1bb4a73d-5c20-4dd3-9e9d-6cab7dc9468c'; hs_reader_comments_assets();
hs_manacost_reader_tailwind_assets();
echo json_encode($GLOBALS['assets']);'''
        result = subprocess.run(
            ['php', '-r', fixture, str(loader)],
            capture_output=True,
            text=True,
            check=True,
        )
        assets = json.loads(result.stdout)
        expected = {
            file.name: hashlib.sha256(file.read_bytes()).hexdigest()[:12]
            for file in (PHP.parent / name for name in (
                'ui.css', 'reader.css', 'tailwind.css', 'comments.css', 'profile.css', 'bootstrap.js', 'profile-look.js', 'profile-picker.js', 'profile-editor.js',
                'reader.js', 'reader-email.js', 'reader-email.css', 'community-ui.js', 'comments.js', 'image-fit.js', 'public-profile.js',
                'reactions.css', 'reactions.js', 'article-favorite.css', 'article-favorite.js',
            ))
        }
        self.assertEqual(len(assets), len(expected))
        self.assertEqual({pathlib.Path(urlparse(source).path).name for source, _ in assets}, set(expected))
        for source, version in assets:
            filename = pathlib.Path(urlparse(source).path).name
            self.assertEqual(version, expected[filename], filename)

    def test_community_bundle_is_ordered_and_has_no_client_role_claim(self):
        loader = (PHP.parent / 'comments-loader.php').read_text()
        registry = ASSETS_PHP.read_text()
        community = (PHP.parent / 'community-ui.js').read_text()
        self.assertIn("hs_manacost_reader_enqueue_script( 'community' )", loader)
        self.assertIn("hs_manacost_reader_enqueue_script( $public ? 'public-profile' : 'comments' )", loader)
        self.assertIn("'dependencies' => array( 'hs-manacost-reader-community-ui', 'hs-manacost-reader-bootstrap', 'hs-manacost-reader-image-fit' )", registry)
        self.assertLess(loader.index("hs_manacost_reader_enqueue_script( 'community' )"), loader.index("hs_manacost_reader_enqueue_script( $public ? 'public-profile' : 'comments' )"))
        self.assertIn("'/reader-api/v1/community/me'", community)
        self.assertIn('/reaction', community)
        self.assertIn("'X-Reader-CSRF'", (PHP.parent / 'comments.js').read_text())
        self.assertNotIn('actor:', community)
        self.assertNotIn('role:', community)
        for label in ('Другая реакция', 'Удалить комментарий', 'Запретить комментировать'):
            self.assertIn(label, community)
        self.assertIn('Администратор', (PHP.parent / 'comments.js').read_text())

    def test_reactions_have_the_same_keys_and_names_everywhere(self):
        plugin = PHP.parent
        php = subprocess.run(['php', '-r', "define('ABSPATH', '/'); require $argv[1]; echo json_encode(hs_reader_reaction_kinds());", str(plugin / 'article-reactions.php')], check=True, capture_output=True, text=True)
        kinds = json.loads(php.stdout)
        script = (plugin / 'reactions.js').read_text()
        listed = re.search(r'const kinds = Object\.freeze\(\[(.+?)\]\);', script, re.S).group(1)
        self.assertEqual(re.findall(r"\['(\w+)', '([^']+)'\]", listed), list(kinds.items()))
        service = (ROOT / 'services/reader/comment-reactions.js').read_text()
        self.assertEqual(re.findall(r"'(\w+)'", re.search(r'export const KINDS = \[(.+)\];', service).group(1)), list(kinds))
        styles = (plugin / 'reactions.css').read_text()
        self.assertEqual(re.findall(r'\.mc-emoji--(\w+)\{--n:(\d);\}', styles), [(kind, str(index)) for index, kind in enumerate(kinds) if index])
        # The edges keep a picture for a year under its path and ignore the query (2026-12-28).
        picture, = plugin.glob('emoji*.webp')
        self.assertEqual(picture.name, f'emoji-{hashlib.sha256(picture.read_bytes()).hexdigest()[:8]}.webp', 'a new picture needs a new name')
        self.assertEqual(re.findall(r'url\((.+?)\)', styles), [picture.name])

    def test_reactions_follow_the_text_of_open_articles_only(self):
        code = '''define('ABSPATH', '/');
function esc_attr($v) { return htmlspecialchars($v, ENT_QUOTES); }
function is_admin() { return $GLOBALS['at'] === 'admin'; }
function is_feed() { return $GLOBALS['at'] === 'feed'; }
function is_singular($type) { return $type === 'post' && $GLOBALS['at'] !== 'list'; }
function in_the_loop() { return $GLOBALS['at'] !== 'head'; }
function is_main_query() { return $GLOBALS['at'] !== 'block'; }
function get_the_ID() { return $GLOBALS['at'] === 'closed' ? 8 : 7; }
function hs_reader_comment_article($id) { return array('allowed' => $id === 7); }
require $argv[1];
foreach (array('article', 'admin', 'feed', 'list', 'head', 'block', 'closed', 'pdf') as $at) {
	if ($at === 'pdf') { define('MANACOST_GUIDE_PDF_RENDERING', true); }
	$out[$at] = hs_reader_article_reactions_content('<p>Текст</p>');
}
echo json_encode($out);'''
        answer = json.loads(subprocess.run(['php', '-r', code, str(PHP.parent / 'article-reactions.php')], check=True, capture_output=True, text=True).stdout)
        article = answer.pop('article')
        self.assertTrue(article.startswith('<p>Текст</p><aside class="mc-reader-ui mc-article-reactions" data-article-reactions data-post-id="7"'))
        self.assertEqual(article.count('<button type="button"'), 8)
        self.assertNotIn('<img', article, 'the optimizers of pictures have nothing to rewrite here')
        self.assertEqual(set(answer.values()), {'<p>Текст</p>'})

    def test_deleted_comments_are_not_rendered_in_a_thread(self):
        comments = (PHP.parent / 'comments.js').read_text()
        visible_row = comments[comments.index('function visibleRow('):comments.index('function showThreadStatus(')]
        self.assertIn("item.status !== 'deleted'", visible_row)
        # The keyed renderer draws only visible rows and drops cached nodes for any row that stopped being visible;
        # comments-flows.mjs flow 10 exercises deleted and private-reset rows in a browser.
        self.assertIn('const next = rows.filter(visibleRow), ids = new Set(next.map(item => item.id));', comments)
        self.assertIn('if (!ids.has(id)) { entry.node.remove(); rendered.delete(id); }', comments)

    def test_comment_composer_uses_a_compact_named_image_attachment_action(self):
        shell = (PHP.parent / 'comments.php').read_text()
        comments_css = (PHP.parent / 'comments.css').read_text()

        self.assertNotIn("Публикуется сразу", shell)
        self.assertIn('data-comments-attachment-picker aria-label="', shell)
        self.assertIn('title="', shell)
        self.assertIn('mc-comments__attachment-picker-label', shell)
        self.assertIn('M5 5h14v14H5z', shell)
        self.assertIn('.mc-comments .mc-comments__attachment-picker{width:44px;', comments_css)
        self.assertIn('.mc-comments .mc-comments__attachment-picker-label{', comments_css)
        self.assertNotIn('.mc-comments .mc-comments__attachment-picker{width:100%;}', comments_css)
        self.assertIn('.mc-comments .mc-comments__field-meta{grid-area:meta;display:flex;justify-content:flex-end;', comments_css)

    def test_reader_frontend_stays_inside_its_dependency_free_size_budget(self):
        assets = tuple(
            PHP.parent / name
            for name in (
                'ui.css', 'reader.css', 'tailwind.css', 'reader.js', 'profile-editor.js',
                'comments.css', 'profile.css', 'profile-look.js', 'profile-picker.js', 'comments.js', 'community-ui.js', 'public-profile.js',
                'image-fit.js', 'reactions.css', 'reactions.js', 'article-favorite.css', 'article-favorite.js',
            )
        )
        # Privacy controls now live only in the account bundle instead of every
        # article. The guard grew by 8 KB for the comment send/reaction motion
        # and in-place reaction updates, then by 8 KB for the account guest
        # invitation, account menu icons and the cover save chip. The deck-feed
        # account (covers, search, comment activity) and the write-first comment
        # invitation added about 18 KB at the owner's request; then about 7 KB
        # for one-click comment sign-in, hero portraits and numbered public
        # profiles (owner request, 2026-12), then about 5 KB for the comment feed
        # on the public profile page (loaded only on profile pages), then about
        # 2.5 KB for the cabinet in the site's own look with a quiet sign-in
        # placeholder (owner request, 2026-12-14). The one-page profile (covers,
        # frames and settings tab, 2026-12-28) replaced more code than it added.
        # The private reading history of the same day took about 2.5 KB.
        # Name styles, titles, phrases, effects, colours and favourite cards of a
        # profile (owner request, 2026-12-28) took about 36 KB, 5 KB of it on articles.
        # The marks of an administrator and a site author (same day) took about 1.5 KB.
        # The kinds of reactions and the row at the end of an article (same day) took about 9 KB, all on articles.
        # Two negative kinds and the one-line empty comment field (same day) took about 2.5 KB, 1.6 KB of it pictures.
        # The strip with the look over the pinned settings tabs (same day) took about 5 KB, all in the account.
        # The header from edge to edge and its own phone layout (same day) took about 0.5 KB, all on profile pages.
        # The repair of profile faults (same day) took about 3 KB: photos made small before the upload, pasted
        # channel links, a repeat button, the question about unsaved text and marks that stay during a check.
        # Text that survives an expired session and small pictures in comments (same day) took about 5 KB,
        # 2.7 KB of it the shared image-fit.js.
        # The private history tab, save action and search across bookmark pages add 6 KB to the account only.
        # Account-only interest report, owner checks, pending state and retry need another 2.9 KB of budget.
        # The article sends two bounded active-reading milestones only after a history response with reporting enabled (+0.9 KB).
        self.assertLessEqual(sum(path.stat().st_size for path in assets), 272_000)
        self.assertLessEqual(next(PHP.parent.glob('emoji-*.webp')).stat().st_size, 12_500)
        # Email forms, focus states, visibility control and motion are account-only.
        entry = [(PHP.parent / name).read_bytes() for name in ('reader-email.js', 'reader-email.css')]
        self.assertLessEqual(sum(map(len, entry)), 18_000)
        self.assertLessEqual(sum(len(gzip.compress(asset)) for asset in entry), 6_500)
        self.assertLessEqual(sum((PHP.parent / 'art' / f'golos-{lang}.woff2').stat().st_size
                                 for lang in ('cyrillic', 'latin')), 60_000)
        self.assertLessEqual((PHP.parent / 'bootstrap.js').stat().st_size, 2_500)
        # Loaded on every public page, so it keeps its own small guard.
        # +0.2 KB: the cabinet's session check starts on hover/tap (owner request, 2026-12-14).
        # +0.3 KB: the reader's own number, so that other profiles open at once (owner request, 2026-12-28).
        # Time sampling loads only for signed-in accounts with reporting enabled.
        self.assertLessEqual((PHP.parent / 'active-time.js').stat().st_size, 4_000)
        self.assertLessEqual((PHP.parent / 'header-session.js').stat().st_size, 3_250)
        # +2.6 KB: one-click comment sign-in (owner request, 2026-12).
        # +1.5 KB: frame, name style and title of an author (owner request, 2026-12-28).
        # +1.8 KB: the text of an expired session and small pictures (owner request, 2026-12-28).
        self.assertLessEqual((PHP.parent / 'comments.js').stat().st_size, 45_600)
        self.assertLessEqual((PHP.parent / 'comments.css').stat().st_size, 19_400)

    @classmethod
    def setUpClass(cls):
        cls.php, cls.js, cls.css = PHP.read_text(), JS.read_text(), ''.join((PHP.parent / name).read_text() for name in ('reader.css', 'profile.css', 'ui.css'))
        cls.look = (PHP.parent / 'profile-look.php').read_text()
        cls.profile_js = PROFILE_JS.read_text() if PROFILE_JS.exists() else ''
    def test_shell_is_cache_safe_and_escaped(self):
        self.assertIn('hs_manacost_reader_account_shell', self.php); self.assertIn('esc_attr( $public[', self.php)
        for native_api in ('wp_get_current_user', 'get_current_user_id', 'wp_insert_comment', 'wp_list_comments', 'comment_form'):
            self.assertNotIn(native_api, self.php)

    def test_local_methods_prevent_legacy_redirects_and_shortcode_overrides(self):
        # Like WP esc_attr(), preserve existing HTML entities when rendering the shortcode.
        fixture = """
        define('ABSPATH','/fixture/');
        function hs_manacost_reader_is_account_request(){return true;}
        function esc_attr($s){return htmlspecialchars($s, ENT_QUOTES, 'UTF-8', false);}
        function esc_html($s){return esc_attr($s);}
        function esc_html__($s,$domain=''){return esc_html($s);}
        function wp_json_encode($v,$f=0){return json_encode($v,$f);}
        require $argv[1];
        echo hs_manacost_reader_account_shell(array('login_endpoint' => $argv[2]));
        """
        for override in ('/other/', '/&#47;example.invalid/'):
            html = subprocess.run(['php', '-r', fixture, str(PHP), override], capture_output=True, text=True, check=True).stdout
            self.assertNotIn('/reader-auth/start', html)
            self.assertNotIn('/other/', html)
            self.assertNotIn('example.invalid', html)
            self.assertIn('до 30 дней', html)
            self.assertIn('data-reader-register', html)
            self.assertIn('autocomplete="one-time-code"', html)
            for method in ('telegram', 'google', 'discord', 'yandex'):
                self.assertIn(f'data-provider="{method}"', html)

    def test_account_omits_secondary_panels_and_repeated_copy(self):
        fixture = "define('ABSPATH','/fixture/'); function wp_json_encode($v,$f=0){return json_encode($v,$f);} function hs_manacost_reader_is_account_request(){return true;} function esc_attr($s){return htmlspecialchars($s,ENT_QUOTES,'UTF-8');} function esc_html($s){return htmlspecialchars($s,ENT_QUOTES,'UTF-8');} function esc_html__($s,$domain=''){return esc_html($s);} "
        for enabled in (False, True):
            setup = fixture + 'function hs_reader_comments_enabled(){return ' + ('true' if enabled else 'false') + ';} require $argv[1]; echo hs_manacost_reader_account_shell();'
            html = subprocess.run(['php', '-r', setup, str(PHP)], capture_output=True, text=True, check=True).stdout
            history = html.split('data-reader-panel="history"', 1)[1].split('data-reader-panel="comments"', 1)[0]
            self.assertIn('Отчёт об интересах', history)
            self.assertNotIn('Учитывать мои интересы', html)
            self.assertNotIn('data-reading-interests', html.split('data-reader-panel="settings"', 1)[1])
            for removed in ('Данные обсуждений', 'Профиль в комментариях', 'Профиль Манакоста не изменяет',
                            'Личная подборка', 'data-reader-publish-profile', 'data-reader-community-data',
                            'data-reader-comments-export', 'data-reader-comments-erase'):
                self.assertNotIn(removed, html)
            for retained in ('Личный кабинет', 'Закладки', 'data-reader-save-profile', 'data-reader-avatar-input'):
                self.assertIn(retained, html)
    def test_account_headings_and_live_status_are_semantic(self):
        self.assertNotIn('mc-reader__masthead-kicker', self.php)
        self.assertIn('<h1 class="mc-profile__sr">Личный кабинет</h1>', self.php)
        self.assertNotIn('Ваш профиль</p>', self.php)
        self.assertIn("hs_reader_profile_hero(\n\t\t\t'reader'", self.php)
        self.assertIn('aria-label="\' . esc_attr( \'Канал на \' . $label )', self.look)
        self.assertIn('mc-reader__social-label', self.php)
        self.assertIn('data-reader-logout type="button"', self.php)
        self.assertNotIn('<details', self.php)
        self.assertNotIn('Публичный профиль', self.php + self.look)
        self.assertNotIn('mc-reader-saved-title', self.php)
        self.assertIn('data-reader-status role="status" aria-live="polite"', self.php)

    def test_saved_articles_follow_the_profile_and_only_switch_with_comments(self):
        # The profile is never a tab: the sections stay under it. The owner asked for
        # exactly three (2026-12-28): bookmarks, comments and settings.
        self.assertIn('data-reader-profile-overview', self.php)
        self.assertIn('data-reader-favorites', self.php)
        self.assertIn('data-reader-favorites-sentinel', self.php)
        self.assertLess(self.php.index('data-reader-profile-overview'), self.php.index('data-reader-favorites'))
        for obsolete_tab_markup in ('data-reader-tabs', 'data-reader-tab-profile', 'data-reader-tab-favorites'):
            self.assertNotIn(obsolete_tab_markup, self.php)
        self.assertIn("hs_manacost_reader_account_tab( 'favorites'", self.php)
        self.assertIn("hs_manacost_reader_account_tab( 'comments'", self.php)
        self.assertIn("hs_manacost_reader_account_tab( 'settings'", self.php)
        self.assertIn('/reader-api/v1/community/activity', self.js)
        self.assertIn('/wp-json/manacost-reader/v1/cards', self.js)

    def test_comment_data_controls_do_not_clutter_composer(self):
        comments_php = (PHP.parent / 'comments.php').read_text()
        self.assertNotIn('data-comments-data', comments_php)
        self.assertNotIn('Мои данные в комментариях', comments_php)

    def test_auth_contract_and_no_private_html_injection(self):
        for value in ("credentials: 'same-origin'", "cache: 'no-store'", 'response.status === 200', 'response.status === 401', 'response.status === 503', 'response.status !== 204', 'X-Reader-CSRF', 'textContent'):
            self.assertIn(value, self.js)
        scripts = self.js + self.profile_js
        self.assertNotIn('innerHTML', scripts); self.assertNotIn('localStorage', scripts)

    def test_article_favorite_bootstrap_starts_without_an_idle_delay(self):
        favorite = (PHP.parent / 'article-favorite.js').read_text()
        self.assertIn('void load(false);', favorite)
        self.assertNotIn('requestIdleCallback', favorite)

    def test_profile_editor_contract_is_explicit_and_same_origin(self):
        for value in ('data-profile-endpoint', 'data-avatar-endpoint', 'data-reader-profile-editor',
                      'data-reader-display-name', 'data-reader-bio', 'data-reader-favorite-class',
                      'data-reader-avatar-input', 'data-reader-remove-avatar', 'data-reader-twitch',
                      'data-reader-youtube', 'hs_reader_profile_look_pickers()'):
            self.assertIn(value, self.php)
        self.assertNotIn('data-reader-socials', self.php)
        for value in ("method: 'PATCH'", "method: 'PUT'", "method: 'DELETE'",
                      "'X-Reader-CSRF'", "'X-Reader-Profile-Version'", "credentials: 'same-origin'",
                      "cache: 'no-store'", "'/reader-api/v1/profile'", "'/reader-api/v1/profile/avatar'"):
            self.assertIn(value, self.js + self.profile_js)
    def test_profile_editor_has_client_limits_and_safe_avatar_lifecycle(self):
        self.assertNotIn('maxlength=', self.php.split('data-reader-profile-editor', 1)[1].split('</form>', 1)[0])
        self.assertIn('codepointLength( value.displayName ) > 40', self.profile_js)
        self.assertIn('codepointLength( value.bio ) > 280', self.profile_js)
        self.assertIn('aria-describedby="mc-reader-avatar-help"', self.php)
        for value in ('image/jpeg', 'image/png', 'image/webp', '4 * 1024 * 1024',
                      'URL.createObjectURL', 'URL.revokeObjectURL', 'overflow-wrap'):
            self.assertIn(value, self.profile_js + self.css + (PHP.parent / 'image-fit.js').read_text())
        self.assertNotIn('data:', self.profile_js)
        self.assertNotIn('http://', self.profile_js)
    def test_session_refresh_and_mutation_races_preserve_safe_state(self):
        for value in ('currentCsrfToken', 'profile.version < knownVersion', 'options.onMutationStart()',
                      'profileEditor.isBusy()', 'setBusy( false )',
                      'logoutGeneration', 'actions.replaceChildren()'):
            self.assertIn(value, self.js + self.profile_js)
        self.assertIn("error.message === 'invalid_profile'", self.js)
        self.assertIn("options.onRefresh( { preserveDraft: true, acceptVersion: true } )", self.profile_js)
        self.assertIn('editorStatus.textContent === message', self.profile_js)
    def test_profile_editor_keeps_fields_without_explanatory_panels(self):
        self.assertNotIn('Профиль Манакоста не изменяет профиль HearthPulse.', self.php)
        self.assertNotIn('Комментарии сейчас недоступны.', self.php)
        self.assertIn('Изменить профиль', self.php)
        self.assertIn('Сохранить изменения', self.php)
        self.assertNotIn('data-reader-public-consent', self.php)
        self.assertNotIn('Twitch / YouTube', self.php)
        self.assertIn('data-reader-favorites', self.php)
        self.assertNotIn('data-reader-tab-favorites', self.php)
        self.assertIn('/reader-api/v1/favorites', self.js)
        self.assertNotIn('Личная подборка', self.php)
        self.assertIn('IntersectionObserver', self.js)
    def test_profile_link_expiry_and_private_state(self):
        for value in ("url.origin === 'https://hearthpulse.net'", '! url.username', '! url.password', 'data.profileUrl', 'identity.replaceChildren()', 'actions.replaceChildren()', "window.addEventListener( 'pageshow'", "window.addEventListener( 'focus'"):
            self.assertIn(value, self.js)
    def test_native_actions_and_stale_request_guards(self):
        self.assertIn("node.type = 'button'", self.js)
        self.assertNotIn("role = 'button'", self.js)
        for value in ('const requestController = new AbortController()', 'const requestGeneration = ++generation', 'current( requestController, requestGeneration )', 'logoutInFlight = true'):
            self.assertIn(value, self.js)
    def test_copy_is_public_and_honest(self):
        self.assertNotIn('Профиль Манакоста', self.php)
        self.assertIn('Личный кабинет', self.php)
        self.assertNotIn('Закладки пока недоступны.', self.php)
        self.assertNotIn('reader API', self.php)
    def test_responsive_accessible_geometry(self):
        self.assertRegex(self.css, r'--mc-reader-(?:ink|muted|ember|line|interactive-line)\s*:')
        for selector in ('.mc-profile__hero', '.mc-profile__frame', '.mc-profile__tab', '.mc-reader__choice', '.mc-reader__gate'):
            self.assertIn(selector, self.css)
        self.assertRegex(self.css, r'min-(?:height|block-size)\s*:\s*44px')
        self.assertRegex(self.css, r'overflow-wrap\s*:\s*anywhere')
        self.assertIn('focus-visible', self.css); self.assertIn('prefers-reduced-motion', self.css)
        self.assertNotIn('@import', self.css); self.assertNotIn('url(http', self.css)

    def test_account_controls_use_self_contained_icons_without_new_dependencies(self):
        self.assertIn('function hs_manacost_reader_account_icon', self.php)
        self.assertIn('aria-hidden="true"', self.php)
        for icon in ('edit', 'camera', 'trash', 'check', 'retry', 'youtube', 'twitch', 'exit', 'search'):
            self.assertIn("'" + icon + "'", self.php)
        self.assertIn('.mc-reader__icon', self.css)
        self.assertNotIn('url(http', self.php)

    def test_public_article_eligibility_is_memoized_only_within_the_request(self):
        editorial = PHP.parent / 'comments-editorial.php'
        fixture = r'''define('ABSPATH', '/fixture/');
define('HS_MANACOST_READER_COMMENTS_ENABLED', true);
define('HS_MANACOST_READER_COMMENT_POSTS', array(17));
function wp_get_environment_type() { return 'staging'; }
function home_url($path = '') { return 'https://test.hs-manacost.ru' . $path; }
class WP_Post { public $ID; public $post_type = 'post'; public $post_status = 'publish'; public $post_password = ''; public $post_content = 'Открытая статья'; public $post_title = 'Тест'; }
$GLOBALS['get_post_calls'] = 0;
function get_post($id) { $GLOBALS['get_post_calls']++; $post = new WP_Post(); $post->ID = $id; return $post; }
function get_permalink($post) { return 'https://test.hs-manacost.ru/test-article/'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_strip_all_tags($value) { return strip_tags($value); }
require $argv[1];
$thread = hs_reader_comment_article(17);
$favorite = hs_reader_favorite_article(17);
echo json_encode(array('calls' => $GLOBALS['get_post_calls'], 'thread' => $thread['allowed'], 'favorite' => $favorite['allowed']));'''
        result = subprocess.run(['php', '-r', fixture, str(editorial)], capture_output=True, text=True, check=True)
        response = json.loads(result.stdout)
        self.assertEqual(response, {'calls': 1, 'thread': True, 'favorite': True})
