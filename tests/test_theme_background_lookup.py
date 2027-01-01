import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / 'wordpress/mu-plugins/manacost-shared-theme-styles/background.php'


class ThemeBackgroundLookupTest(unittest.TestCase):
    def test_other_local_header_images_reuse_only_verified_positive_results(self):
        script = r'''
        define('ABSPATH', '/');
        define('HOUR_IN_SECONDS', 3600);
        $url = 'https://hs-manacost.ru/wp-content/uploads/2026/12/card.png';
        $active = 72;
        $calls = 0;
        $cache = $filters = [];
        function wp_get_upload_dir() { return ['baseurl' => 'https://hs-manacost.ru/wp-content/uploads']; }
        function add_filter($hook, $callback, ...$args) { $GLOBALS['filters'][$hook] = $callback; }
        function apply_filters($hook, $id, $url) { return ($GLOBALS['filters'][$hook])($id, $url); }
        function doing_action($name) { return $name === 'wp_head'; }
        function is_admin() { return false; }
        function wp_cache_delete($key, $group) { unset($GLOBALS['cache'][$group][$key]); }
        function wp_cache_get($key, $group) { return $GLOBALS['cache'][$group][$key] ?? false; }
        function wp_cache_add($key, $id, $group, $ttl) { $GLOBALS['cache'][$group][$key] ??= $id; }
        function wp_get_attachment_url($id) { return $id === $GLOBALS['active'] ? $GLOBALS['url'] : false; }
        function get_option($key) { return ['tds_site_background_image' => 'https://example.test/other.jpg']; }
        require $argv[1];
        function resolve($url, $found) {
            $id = $GLOBALS['filters']['pre_attachment_url_to_postid'](null, $url);
            if ($id !== null) return $id;
            $GLOBALS['calls']++;
            return $GLOBALS['filters']['attachment_url_to_postid']($found, $url);
        }
        resolve($url, null);
        resolve($url, '72');
        $hit = resolve($url, '72');
        $active = 73;
        $replacement = resolve($url, '73');
        $reused = resolve($url, '73');
        $again = resolve($url, '73');
        $active = false;
        $moved = resolve($url, null);
        resolve('https://unrelated.test/img', null);
        resolve('https://unrelated.test/img', null);
        echo json_encode([$calls, $hit, $replacement, $reused, $again, $moved]);
        '''
        result = subprocess.run(['php', '-r', script, str(PLUGIN)], capture_output=True, text=True, check=True)
        self.assertEqual(result.stdout, '[6,72,"73",73,73,null]')

    def test_only_the_current_theme_image_is_reused_and_only_while_attached(self):
        script = r'''
        define('ABSPATH', '/');
        define('HOUR_IN_SECONDS', 3600);
        $url = 'https://hs-manacost.ru/wp-content/uploads/2026/07/bg.jpg';
        $head = true;
        $admin = false;
        $cache = $filters = [];
        $file = '2026/07/bg.jpg';
        $base = 'https://hs-manacost.ru/wp-content/uploads';
        function wp_get_upload_dir() { return ['baseurl' => $GLOBALS['base']]; }
        function add_filter($hook, $callback, ...$args) { $GLOBALS['filters'][$hook] = $callback; }
        function apply_filters($hook, $id, $url) { return ($GLOBALS['filters'][$hook])($id, $url); }
        function doing_action($name) { return $name === 'wp_head' && $GLOBALS['head']; }
        function is_admin() { return $GLOBALS['admin']; }
        function wp_cache_delete($key, $group) { unset($GLOBALS['cache'][$group][$key]); }
        function wp_cache_get($key, $group) { return $GLOBALS['cache'][$group][$key] ?? false; }
        function wp_cache_add($key, $id, $group, $ttl) {
            if ($ttl < 1 || $ttl > 3600) { throw new Exception('cache must expire'); }
            // The site's Redis drop-in returns non-serialized numbers as strings.
            $GLOBALS['cache'][$group][$key] ??= is_int($id) ? (string) $id : $id;
        }
        function wp_get_attachment_url($id) {
            return $id === 72 && $GLOBALS['file'] ? 'https://hs-manacost.ru/wp-content/uploads/'.$GLOBALS['file'] : false;
        }
        function get_option($key) {
            return $key === 'td_011' ? ['tds_site_background_image' => $GLOBALS['url']] : false;
        }
        require $argv[1];
        $pre = $filters['pre_attachment_url_to_postid'];
        $save = $filters['attachment_url_to_postid'];
        $out = [$pre(null, $url), $save(null, $url), $pre(null, $url), $save('72', $url)];
        $out[] = $pre(null, $url);
        $out[] = $pre(null, $url.'?preview=1');
        $out[] = $pre(0, $url);
        $out[] = $pre(19, $url);
        $head = false;
        $out[] = $pre(null, $url);
        $head = true;
        $admin = true;
        $out[] = $pre(null, $url);
        $admin = false;
        $file = '2026/07/moved.jpg';
        $out[] = $pre(null, $url);
        $file = '';
        $out[] = $pre(null, $url);
        $file = '2026/07/bg.jpg';
        $save('72', $url);
        $url = str_replace('.ru/', '.com/', $url);
        $out[] = $pre(null, $url);
        $url = str_replace('.com/', '.ru/', $url);
        $base = 'https://hs-manacost.com/wp-content/uploads';
        $out[] = $pre(null, $url);
        $save(null, $url);
        $out[] = $pre(null, $url);
        $base = 'https://hs-manacost.ru/wp-content/uploads';
        $out[] = $pre(null, $url);
        echo json_encode($out);
        '''
        result = subprocess.run(['php', '-r', script, str(PLUGIN)], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr, '')
        self.assertEqual(result.stdout, '[null,null,null,"72",72,null,0,19,null,null,null,null,null,null,0,72]')
