import hashlib
import json
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/manacost-shared-theme-styles.php"
CRITICAL = ROOT / "wordpress/mu-plugins/manacost-shared-theme-styles"


class SharedThemeStylesTest(unittest.TestCase):
    def test_shared_styles_keep_one_url_and_existing_exclusions(self):
        script = r'''
        define('ABSPATH', '/');
        $filters = [];
        $GLOBALS['admin'] = false;
        function is_admin() { return $GLOBALS['admin']; }
        function add_filter($name, $callback) { $GLOBALS['filters'][$name] = $callback; }
        if (is_readable($argv[1])) { require $argv[1]; }
        $original = ['custom' => '/custom.css', 'font' => '/fonts.css'];
        $output = [];
        foreach (['rocket_exclude_css', 'perfmatters_minify_css_exclusions'] as $hook) {
            $callback = $filters[$hook] ?? fn($value) => $value;
            $GLOBALS['admin'] = false;
            $public = $callback($original);
            $repeat = $callback($public);
            $GLOBALS['admin'] = true;
            $output[$hook] = ['public' => $public, 'repeat' => $repeat, 'admin' => $callback($original)];
        }
        echo json_encode(['original' => $original, 'hooks' => $output]);
        '''
        result = subprocess.run(["php", "-r", script, str(PLUGIN)],
                                check=True, text=True, capture_output=True)
        data = json.loads(result.stdout)
        shared = [
            "/wp-content/themes/Newspaper_new/style.css",
            "/wp-content/plugins/td-composer/legacy/Newspaper/assets/css/td_legacy_main.css",
            "/wp-content/plugins/td-standard-pack/Newspaper/assets/css/td_standard_pack_main.css",
            "/wp-content/mu-plugins/hs-card-library/library.css",
            "/wp-content/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css",
        ]
        for hook, values in data["hooks"].items():
            with self.subTest(hook=hook):
                self.assertEqual(data["original"], values["admin"])
                self.assertEqual(values["public"], values["repeat"])
                self.assertEqual("/custom.css", values["public"]["custom"])
                self.assertEqual("/fonts.css", values["public"]["font"])
                self.assertEqual(shared, [v for k, v in values["public"].items() if k not in data["original"]])


    def test_guest_landing_pages_defer_only_matching_framework_sheets(self):
        script = r'''
        define('ABSPATH', '/');
        if ($argv[2] === 'off') { define('MANACOST_CRITICAL_THEME_CSS', false); }
        function add_filter(...$args) {}
        function is_admin() { return false; }
        function is_feed() { return false; }
        function is_preview() { return false; }
        function is_customize_preview() { return false; }
        function wp_doing_ajax() { return false; }
        function is_user_logged_in() { return $GLOBALS['logged']; }
        function wp_style_is($handle, $status) {
            return $GLOBALS['library'] && $handle === 'hs-card-library' && $status === 'enqueued';
        }
        function is_singular($type) {
            return $type === 'hs_deck' ? $GLOBALS['deck'] : ($type === 'post' && $GLOBALS['article']);
        }
        function is_embed() { return $GLOBALS['embed']; }
        function post_password_required() { return $GLOBALS['protected']; }
        function wp_parse_url($url, $part) { return parse_url($url, $part); }
        function esc_attr($v) { return $v; }
        function esc_url($v) { return $v; }
        function wp_styles() { return $GLOBALS['styles']; }
        require $argv[1];
        $sheets = json_decode(file_get_contents(dirname($argv[1]).'/manacost-shared-theme-styles/critical-manifest.json'), true)['sheets'];
        foreach ($sheets as $handle => $entry) {
            $href = 'https://hs-manacost.ru'.$entry['source'];
            $styles = (object) ['registered' => [$handle => (object) ['ver' => $entry['version']]]];
            $render = fn() => Manacost_Shared_Theme_Styles::inline_critical_rules('<link original>', $handle, $href, 'all');
            $logged = false;
            $protected = false;
            $article = false;
            $embed = false;
            $library = true;
            $permalink = '/deck/harold-warlock-19/';
            foreach (['/post/', '/?x=1', '/', '/battleground/games/', '/hearthstone-top-decks/',
                      '/library/', '/library/?q=dragon', '/library/battlegrounds/', '/library/ebyssian-122871/',
                      $permalink, $permalink.'?x=1', $permalink.'embed/', '/deck/'] as $path) {
                $_SERVER['REQUEST_URI'] = $path;
                $deck = str_starts_with($path, '/deck/');
                $out[$handle][$path] = $render();
            }
            $_SERVER['REQUEST_URI'] = '/library/';
            $library = false;
            $out[$handle]['library-disabled'] = $render();
            $library = true;
            $_SERVER['REQUEST_URI'] = $permalink;
            $deck = false;
            $out[$handle]['not-a-deck'] = $render();
            $deck = true;
            $protected = true;
            $out[$handle]['protected'] = $render();
            $protected = false;
            $deck = false;
            $article = true;
            $story = '/kolody-dikogo-zverya-37-2-2/';
            foreach ([$story, $story.'?preview=true', $story.'2/', $story.'feed/'] as $path) {
                $_SERVER['REQUEST_URI'] = $path;
                $out[$handle][$path] = $render();
            }
            $_SERVER['REQUEST_URI'] = $story;
            $protected = true;
            $out[$handle]['protected-post'] = $render();
            $protected = false;
            $embed = true;
            $out[$handle]['embed-post'] = $render();
            $embed = false;
            foreach (['/', '/hearthstone-top-decks/', '/battleground/games/', '/library/', $permalink, $story] as $path) {
                $_SERVER['REQUEST_URI'] = $path;
                $deck = $path === $permalink;
                $article = $path === $story;
                $logged = true;
                $out[$handle]['logged'.$path] = $render();
                $logged = false;
                $styles->registered[$handle]->ver = 'stale';
                $out[$handle]['changed'.$path] = $render();
                $styles->registered[$handle]->ver = $entry['version'];
            }
        }
        echo json_encode($out);
        '''
        for mode in ('default', 'off'):
            result = subprocess.run(['php', '-r', script, str(PLUGIN), mode], check=True, capture_output=True)
            for handle, renders in json.loads(result.stdout).items():
                for path, html in renders.items():
                    with self.subTest(mode=mode, handle=handle, path=path):
                        landing = handle != 'td-theme' and path in (
                            '/', '/battleground/games/', '/hearthstone-top-decks/', '/deck/harold-warlock-19/',
                            '/kolody-dikogo-zverya-37-2-2/'
                        )
                        library = path == '/library/' and handle == 'td-legacy-framework-front-style'
                        if mode == 'default' and (landing or library):
                            self.assertIn(f'<style id="{handle}-critical-css">', html)
                            if path.startswith('/deck/') and handle == 'td-standard-pack-framework-front-style':
                                self.assertIn('media="print, (min-width: 768px)"', html)
                                self.assertNotIn('fetchpriority="low"', html)
                            else:
                                self.assertIn('media="print"', html)
                                self.assertIn('fetchpriority="low"', html)
                            self.assertIn("this.media='all'", html)
                            self.assertIn('<noscript><link original></noscript>', html)
                        else:
                            self.assertEqual(html, '<link original>')

    def test_critical_subsets_match_the_committed_theme_sheets(self):
        sheets = json.loads((CRITICAL / "critical-manifest.json").read_text())["sheets"]
        self.assertEqual({"td-theme", "td-legacy-framework-front-style", "td-standard-pack-framework-front-style"}, set(sheets))
        for handle, entry in sheets.items():
            with self.subTest(handle=handle):
                source = ROOT / "wordpress" / entry["source"].removeprefix("/wp-content/")
                # A changed sheet needs: node ops/performance/build-critical-theme-css.mjs
                self.assertEqual(entry["source_sha256"], hashlib.sha256(source.read_bytes()).hexdigest())
                css = (CRITICAL / entry["critical"]).read_text()
                self.assertNotIn("</style", css.lower())
                self.assertNotRegex(css, r"url\(\s*['\"]?(?!['\"]|data:|https?:|/)")

    def test_public_pages_inline_the_subset_and_load_the_full_sheet_without_blocking(self):
        script = r'''
        define('ABSPATH', '/');
        if ($argv[3] === 'on') { define('MANACOST_CRITICAL_THEME_CSS', true); }
        $GLOBALS['filters'] = [];
        $GLOBALS['ver'] = $argv[2];
        function add_filter($name, $callback) { $GLOBALS['filters'][$name] = $callback; }
        function is_admin() { return false; } function is_feed() { return false; } function is_preview() { return false; }
        function is_customize_preview() { return false; } function wp_doing_ajax() { return false; }
        function wp_parse_url($url, $part) { return parse_url($url, $part); }
        function esc_attr($v) { return htmlspecialchars($v, ENT_QUOTES); } function esc_url($v) { return $v; }
        function wp_styles() { return (object) ['registered' => ['td-theme' => (object) ['ver' => $GLOBALS['ver']]]]; }
        require $argv[1];
        $href = 'https://hs-manacost.ru/wp-content/themes/Newspaper_new/style.css?ver=' . $GLOBALS['ver'];
        $tag = "<link rel='stylesheet' id='td-theme-css' href='$href' type='text/css' media='all' />\n";
        $filter = $GLOBALS['filters']['style_loader_tag'];
        $out = ['public' => $filter($tag, 'td-theme', $href, 'all'), 'print' => $filter($tag, 'td-theme', $href, 'print'), 'other' => $filter($tag, 'other', $href, 'all')];
        $_GET['td_action'] = 'tdc_edit';
        $out['composer'] = $filter($tag, 'td-theme', $href, 'all');
        echo json_encode($out);
        '''
        version = json.loads((CRITICAL / "critical-manifest.json").read_text())["sheets"]["td-theme"]["version"]
        run = lambda ver, switch="on": json.loads(subprocess.run(["php", "-r", script, str(PLUGIN), ver, switch], check=True, text=True, capture_output=True).stdout)
        current, stale = run(version), run("0.0.0")
        # Off unless explicitly enabled: it regressed LCP on Slow 4G.
        self.assertNotIn("critical-css", run(version, "off")["public"])
        public = current["public"]
        self.assertTrue(public.startswith('<style id="td-theme-critical-css">'))
        self.assertIn('<link rel="preload" as="style" id="td-theme-css"', public)
        self.assertIn("onload=\"this.onload=null;this.rel='stylesheet'\"", public)
        self.assertIn("<noscript><link rel='stylesheet' id='td-theme-css'", public)
        self.assertLess(public.find("</style>"), public.find('rel="preload"'))
        for key in ["print", "other", "composer"]:
            self.assertNotIn("critical-css", current[key], key)
        self.assertNotIn("critical-css", stale["public"], "a different sheet version keeps the blocking stylesheet")


if __name__ == "__main__":
    unittest.main()
