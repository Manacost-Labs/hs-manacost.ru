import json
import os
import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / 'wordpress/mu-plugins/manacost-smart-sidebar.php'


class SmartSidebarTest(unittest.TestCase):
    def test_sidebar_uses_the_public_rubric_name_without_renaming_stored_terms(self):
        script = f'''
        define('ABSPATH', '/');
        define('HOUR_IN_SECONDS', 3600);
        define('MINUTE_IN_SECONDS', 60);
        define('DAY_IN_SECONDS', 86400);
        function add_action($hook, $callback) {{ $GLOBALS['actions'][$hook] = $callback; }}
        function add_filter($hook, $callback) {{ $GLOBALS['filters'][$hook] = $callback; }}
        function remove_filter($hook) {{ unset($GLOBALS['filters'][$hook]); }}
        function is_admin() {{ return false; }}
        function get_template() {{ return 'Newspaper_new'; }}
        function is_front_page() {{ return $GLOBALS['home'] ?? false; }}
        class WP_Term {{
            public $taxonomy = 'category';
            public $slug = 'vip';
            public $name = 'Vip Раздел';
        }}
        require {json.dumps(str(PLUGIN.parent / 'hs-manacost-category-archive/data.php'))};
        require {json.dumps(str(PLUGIN))};
        $term = new WP_Term();
        class WP_Widget {{ public $id_base = 'td_block_popular_categories_widget'; }}
        $widget = new WP_Widget();
        $render = $GLOBALS['filters']['widget_display_callback'] ?? static fn($value) => $value;
        $home = true;
        $render([], $widget);
        $changed_home = isset($GLOBALS['filters']['get_terms']);
        $home = false;
        $render([], $widget);
        $terms = $GLOBALS['filters']['get_terms'] ?? static fn($value) => $value;
        $listed = $terms([$term], ['category'], ['show_count' => true, 'orderby' => 'count']);
        echo json_encode([$listed[0]->name, $term->name, isset($GLOBALS['filters']['get_terms']), $changed_home]);
        '''
        self.assertEqual(json.loads(subprocess.check_output(['php', '-r', script])),
                         ['VIP-раздел', 'Vip Раздел', False, False])

    def test_public_newspaper_heading_preserves_editor_changes_and_disabled_widgets(self):
        script = f'''
        define('ABSPATH', '/');
        function add_action() {{}}
        function add_filter($hook, $callback) {{ $GLOBALS['filters'][$hook] = $callback; }}
        function is_admin() {{ return false; }}
        function get_template() {{ return 'Newspaper_new'; }}
        function is_front_page() {{ return $GLOBALS['home'] ?? false; }}
        require {json.dumps(str(PLUGIN))};
        $filter = $GLOBALS['filters']['widget_display_callback'] ?? static fn($value) => $value;
        class WP_Widget {{ public function __construct(public $id_base) {{}} }}
        $widget = new WP_Widget('td_block_8_widget');
        $original = ['custom_title' => 'Последнии статьи', 'category_id' => 26];
        echo json_encode([$filter($original, $widget), $filter(['custom_title' => 'Обзоры'], $widget),
                          $filter(false, $widget), $filter($original, new WP_Widget('text'))]);
        '''
        title, other, disabled, unrelated = json.loads(subprocess.check_output(['php', '-r', script]))
        self.assertEqual(title, {'custom_title': 'Последние статьи', 'category_id': 26})
        self.assertEqual(other, {'custom_title': 'Обзоры'})
        self.assertFalse(disabled)
        self.assertEqual(unrelated['custom_title'], 'Последнии статьи')

    def settings(self, value, *, admin=False, theme='Newspaper_new'):
        script = f'''
        define('ABSPATH', '/');
        $filters = [];
        $actions = [];
        $styles = [];
        $scripts = [];
        function add_filter($hook, $callback) {{ $GLOBALS['filters'][$hook] = $callback; }}
        function add_action($hook, $callback) {{ $GLOBALS['actions'][$hook] = $callback; }}
        function plugin_dir_url($file) {{ return '/wp-content/mu-plugins/'; }}
        function wp_enqueue_style($handle, $src, $deps, $version) {{ $GLOBALS['styles'][$handle] = $src; }}
        function wp_enqueue_script($handle, $src, $deps, $version, $footer) {{ $GLOBALS['scripts'][$handle] = ['src' => $src, 'deps' => $deps, 'footer' => $footer]; }}
        function is_admin() {{ return {json.dumps(admin)}; }}
        function get_template() {{ return {json.dumps(theme)}; }}
        require {json.dumps(str(PLUGIN))};
        $original = json_decode({json.dumps(json.dumps(value))}, true);
        $result = call_user_func($filters['option_td_011'], $original);
        call_user_func($actions['wp_enqueue_scripts']);
        echo json_encode(['result' => $result, 'original' => $original, 'styles' => $styles, 'scripts' => $scripts]);
        '''
        completed = subprocess.run([shutil.which('php'), '-r', script], capture_output=True, text=True)
        self.assertEqual(completed.returncode, 0, completed.stderr)
        return json.loads(completed.stdout)

    def test_enables_native_following_without_mutating_stored_settings(self):
        stored = {'tds_smart_sidebar': '', 'tds_snap_menu': 'smart_snap_always'}
        result = self.settings(stored)
        self.assertEqual(result['result'], {**stored, 'tds_smart_sidebar': 'enabled'})
        self.assertEqual(result['original'], stored)

    def test_admin_and_other_themes_keep_their_settings(self):
        stored = {'tds_smart_sidebar': ''}
        self.assertEqual(self.settings(stored, admin=True)['result'], stored)
        self.assertEqual(self.settings(stored, theme='twentytwentysix')['result'], stored)

    def test_malformed_settings_are_preserved(self):
        for value in (False, None, 'invalid'):
            with self.subTest(value=value):
                self.assertEqual(self.settings(value)['result'], value)

    def test_keyboard_styles_only_load_for_public_newspaper(self):
        self.assertEqual(self.settings({})['styles'], {
            'manacost-smart-sidebar': '/wp-content/mu-plugins/manacost-smart-sidebar.css'
        })
        self.assertEqual(self.settings({}, admin=True)['styles'], [])
        self.assertEqual(self.settings({}, theme='twentytwentysix')['styles'], [])

    def test_stable_controller_depends_on_the_native_library_and_is_public_only(self):
        self.assertEqual(self.settings({})['scripts'], {
            'manacost-smart-sidebar': {
                'src': '/wp-content/mu-plugins/manacost-smart-sidebar.js',
                'deps': ['tdSmartSidebar'], 'footer': True
            }
        })
        self.assertEqual(self.settings({}, admin=True)['scripts'], [])
        self.assertEqual(self.settings({}, theme='twentytwentysix')['scripts'], [])

    def test_article_html_trim_keeps_the_native_sidebar_script(self):
        sidebar = '<script src="/tdSmartSidebar.js" id="tdSmartSidebar-js"></script>'
        unused = '<script src="/tdToTop.js" id="tdToTop-js"></script>'
        counter = '<script src="/tdAjaxCount.js" id="tdAjaxCount-js"></script>'
        search = '<script src="/tdAjaxSearch.js" id="tdAjaxSearch-js"></script>'
        trim = ROOT / 'wordpress/mu-plugins/hs-manacost-newspaper-trim.php'
        script = f'''
        define('ABSPATH', '/');
        function add_filter(...$args) {{}}
        function add_action(...$args) {{}}
        function apply_filters($hook, $value) {{ return 'hs_manacost_newspaper_trim_script_ids' === $hook && getenv('HS_EXTRA_ID') ? array_merge($value, array(getenv('HS_EXTRA_ID'))) : $value; }}
        function is_admin() {{ return false; }}
        function is_feed() {{ return false; }}
        function is_preview() {{ return false; }}
        function is_single() {{ return true; }}
        require {json.dumps(str(trim))};
        echo hs_manacost_newspaper_trim_front_html({json.dumps(sidebar + unused + counter + search)});
        '''
        completed = subprocess.run([shutil.which('php'), '-r', script], capture_output=True, text=True)
        self.assertEqual(completed.returncode, 0, completed.stderr)
        self.assertEqual(completed.stdout, sidebar + search)

        # Modules that replace a theme script add its ID through the filter (site search retires tdAjaxSearch).
        retired = subprocess.run([shutil.which('php'), '-r', script], capture_output=True, text=True, env={**os.environ, 'HS_EXTRA_ID': 'tdAjaxSearch-js'})
        self.assertEqual(retired.returncode, 0, retired.stderr)
        self.assertEqual(retired.stdout, sidebar)
