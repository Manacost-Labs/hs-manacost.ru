from __future__ import annotations

import json
import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/manacost-boosty-icon.php"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


class BoostyIconTest(unittest.TestCase):
    def test_renders_a_centered_white_boosty_mark(self) -> None:
        script = f"""
        define('ABSPATH', '/');
        $actions = [];
        function add_action($hook, $callback, $priority = 10) {{
            $GLOBALS['actions'][$hook][] = [$callback, $priority];
        }}
        function is_admin() {{ return false; }}
        function get_option($name, $default = false) {{ return $default; }}
		function is_front_page() {{ return false; }}
        require {json.dumps(str(PLUGIN))};
        ob_start();
        foreach ($actions['wp_head'] ?? [] as $entry) {{
            call_user_func($entry[0]);
        }}
        echo ob_get_clean();
        """
        completed = subprocess.run(
            [PHP_BINARY, "-r", script], check=False, capture_output=True, text=True
        )

        self.assertEqual(completed.returncode, 0, completed.stderr)
        self.assertIn("background: url(\"data:image/svg+xml", completed.stdout)
        self.assertIn("fill='%23fff'", completed.stdout)
        self.assertIn("display: inline-flex", completed.stdout)
        self.assertIn("align-items: center", completed.stdout)
        self.assertIn("justify-content: center", completed.stdout)
        self.assertIn("#f15f2c", completed.stdout)

    def test_injects_the_telegram_news_link_after_the_header_when_partner_block_precedes_it(self) -> None:
        script = f"""
        define('ABSPATH', '/');
        $actions = [];
        function add_action($hook, $callback, $priority = 10) {{
            $GLOBALS['actions'][$hook][] = [$callback, $priority];
        }}
        function is_admin() {{ return false; }}
        function get_option($name, $default = false) {{ return $default; }}
        function is_feed() {{ return false; }}
        function is_preview() {{ return false; }}
        function is_front_page() {{ return false; }}
        require {json.dumps(str(PLUGIN))};
        $markup = manacost_telegram_news_strip_markup();
        echo manacost_inject_telegram_news_strip(
            '<aside class="site-partnership"></aside><div class="td-header-wrap"></div><div class="td-main-content-wrap"></div>'
        );
        echo "\nMARKUP:\n" . $markup;
        """
        completed = subprocess.run(
            [PHP_BINARY, "-r", script], check=False, capture_output=True, text=True
        )

        self.assertEqual(completed.returncode, 0, completed.stderr)
        self.assertIn('href="https://t.me/manacost_ru"', completed.stdout)
        self.assertIn('class="manacost-telegram-news td-container-wrap"', completed.stdout)
        self.assertNotIn('manacost-telegram-news td-container"', completed.stdout)
        self.assertIn("Актуальные и быстрые новости в Telegram", completed.stdout)
        self.assertIn('aria-label="Открыть канал Manacost в Telegram"', completed.stdout)
        self.assertIn('rel="noopener noreferrer"', completed.stdout)
        self.assertLess(
            completed.stdout.index("td-header-wrap"),
            completed.stdout.index("manacost-telegram-news"),
        )
        self.assertLess(
            completed.stdout.index("manacost-telegram-news"),
            completed.stdout.index("td-main-content-wrap"),
        )

    def test_starts_the_telegram_strip_on_non_homepage_public_pages(self) -> None:
        script = f"""
        define('ABSPATH', '/');
        $actions = [];
        function add_action($hook, $callback, $priority = 10) {{
            $GLOBALS['actions'][$hook][] = [$callback, $priority];
        }}
        function is_admin() {{ return false; }}
        function get_option($name, $default = false) {{ return $default; }}
        function is_feed() {{ return false; }}
        function is_preview() {{ return false; }}
        function is_front_page() {{ return false; }}
        require {json.dumps(str(PLUGIN))};
        manacost_start_telegram_news_strip_buffer();
        $started = ob_get_level() > 0;
        ob_end_clean();
        echo $started ? 'started' : 'not-started';
        """
        completed = subprocess.run(
            [PHP_BINARY, "-r", script], check=False, capture_output=True, text=True
        )

        self.assertEqual(completed.returncode, 0, completed.stderr)
        self.assertEqual("started", completed.stdout)

    def test_injects_the_telegram_news_link_between_header_and_partner_block(self) -> None:
        script = f"""
        define('ABSPATH', '/');
        $actions = [];
        function add_action($hook, $callback, $priority = 10) {{
            $GLOBALS['actions'][$hook][] = [$callback, $priority];
        }}
        function is_admin() {{ return false; }}
        function get_option($name, $default = false) {{ return $default; }}
        function is_feed() {{ return false; }}
        function is_preview() {{ return false; }}
        require {json.dumps(str(PLUGIN))};
        echo manacost_inject_telegram_news_strip(
            '<div class="td-header-wrap"><nav></nav></div><aside class="site-partnership"></aside><div class="td-main-content-wrap"></div>'
        );
        """
        completed = subprocess.run(
            [PHP_BINARY, "-r", script], check=False, capture_output=True, text=True
        )

        self.assertEqual(completed.returncode, 0, completed.stderr)
        self.assertLess(
            completed.stdout.index("td-header-wrap"),
            completed.stdout.index("manacost-telegram-news"),
        )
        self.assertLess(
            completed.stdout.index("manacost-telegram-news"),
            completed.stdout.index("site-partnership"),
        )

    def test_keeps_the_telegram_strip_above_the_lifted_deck_feed_banner(self) -> None:
        script = f"""
        define('ABSPATH', '/');
        $actions = [];
        function add_action($hook, $callback, $priority = 10) {{
            $GLOBALS['actions'][$hook][] = [$callback, $priority];
        }}
        function is_admin() {{ return false; }}
        function get_option($name, $default = false) {{ return $default; }}
        function is_feed() {{ return false; }}
        function is_preview() {{ return false; }}
        require {json.dumps(str(PLUGIN))};
        echo manacost_inject_telegram_news_strip(
            '<div class="td-header-wrap"><nav></nav></div><section class="hs-decks-top td-container-wrap"></section>'
            . '<aside class="site-partnership"></aside><div class="td-main-content-wrap"></div>'
        );
        """
        completed = subprocess.run(
            [PHP_BINARY, "-r", script], check=False, capture_output=True, text=True
        )

        self.assertEqual(completed.returncode, 0, completed.stderr)
        self.assertEqual(completed.stdout.count('<aside class="manacost-telegram-news'), 1, completed.stdout)
        self.assertLess(
            completed.stdout.index("manacost-telegram-news"),
            completed.stdout.index("hs-decks-top"),
        )

    def test_injects_a_boosty_strip_before_the_padded_footer(self) -> None:
        script = f"""
        define('ABSPATH', '/');
        $actions = [];
        function add_action($hook, $callback, $priority = 10) {{
            $GLOBALS['actions'][$hook][] = [$callback, $priority];
        }}
        function is_admin() {{ return false; }}
        function get_option($name, $default = false) {{ return $default; }}
        function is_feed() {{ return false; }}
        function is_preview() {{ return false; }}
        require {json.dumps(str(PLUGIN))};
        echo manacost_inject_telegram_news_strip(
            '<div class="td-header-wrap"></div><aside class="site-partnership"></aside><div class="td-main-content-wrap"></div><div class="td-footer-wrapper"></div>'
        );
        """
        completed = subprocess.run(
            [PHP_BINARY, "-r", script], check=False, capture_output=True, text=True
        )

        self.assertEqual(completed.returncode, 0, completed.stderr)
        self.assertIn('class="manacost-boosty-footer td-container-wrap"', completed.stdout)
        self.assertIn('href="https://boosty.to/kolodahearthstone"', completed.stdout)
        self.assertIn("Поддержите Manacost на Boosty", completed.stdout)
        self.assertLess(
            completed.stdout.index("manacost-boosty-footer"),
            completed.stdout.index("td-footer-wrapper"),
        )
        self.assertIn('</aside><div class="td-footer-wrapper">', completed.stdout)

    def run_php(self, body: str) -> subprocess.CompletedProcess[str]:
        script = f"""
        define('ABSPATH', '/');
        $actions = [];
        $options = [];
        $settings = [];
        $fields = [];
        $purges = [];
        function add_action($hook, $callback, $priority = 10, $args = 1) {{
            $GLOBALS['actions'][$hook][] = [$callback, $priority];
        }}
        function is_admin() {{ return false; }}
        function is_feed() {{ return false; }}
        function is_preview() {{ return false; }}
        function get_option($name, $default = false) {{
            return array_key_exists($name, $GLOBALS['options']) ? $GLOBALS['options'][$name] : $default;
        }}
        function register_setting($group, $name, $args = []) {{ $GLOBALS['settings'][] = [$group, $name, $args]; }}
        function add_settings_field($id, $title, $callback, $page, $section = 'default', $args = []) {{
            $GLOBALS['fields'][] = [$id, $title, $callback, $page, $section];
        }}
        function checked($checked, $current = true, $echo = true) {{
            return (string) $checked === (string) $current ? " checked='checked'" : '';
        }}
        function esc_html($text) {{ return htmlspecialchars((string) $text, ENT_QUOTES); }}
        class Manacost_Cache_Purge {{
            public static function purge_after_newspaper_options_change($old, $new, $option = 'td_011') {{
                $GLOBALS['purges'][] = [$old, $new];
            }}
        }}
        require {json.dumps(str(PLUGIN))};
        {body}
        """
        return subprocess.run([PHP_BINARY, "-r", script], check=False, capture_output=True, text=True)

    def test_news_strip_follows_the_menu_before_any_page_banner(self) -> None:
        header = ('<div class="td-header-wrap td-header-style-1"><div class="menu">'
                  '<script>const text = "</div>";</script><!-- </div> --><div></div></div></div>')
        content = '<main id="hs-expansions"><header>Патч</header><div class="td-main-content-wrap"></div></main>'
        completed = self.run_php(f"""
            $once = manacost_insert_telegram_news_strip({json.dumps(header + content, ensure_ascii=False)});
            echo manacost_insert_telegram_news_strip($once);
        """)
        self.assertEqual(completed.returncode, 0, completed.stderr)
        self.assertTrue(completed.stdout.startswith(header + '<aside class="manacost-telegram-news '))
        self.assertTrue(completed.stdout.endswith('</aside>' + content))
        self.assertEqual(completed.stdout.count('<aside class="manacost-telegram-news '), 1)

    def test_hidden_option_drops_the_telegram_strip_and_keeps_the_boosty_footer(self) -> None:
        page = "'<div class=\"td-header-wrap\"></div><aside class=\"site-partnership\"></aside><div class=\"td-main-content-wrap\"></div><div class=\"td-footer-wrapper\"></div>'"
        completed = self.run_php(
            f"""
            echo manacost_inject_telegram_news_strip({page});
            echo "\\nSAVED-ZERO\\n";
            $options['manacost_telegram_strip_hidden'] = '0';
            echo manacost_inject_telegram_news_strip({page});
            echo "\\nHIDDEN\\n";
            $options['manacost_telegram_strip_hidden'] = '1';
            echo manacost_inject_telegram_news_strip({page});
            """
        )

        self.assertEqual(completed.returncode, 0, completed.stderr)
        shown, rest = completed.stdout.split("SAVED-ZERO", 1)
        saved_zero, hidden = rest.split("HIDDEN", 1)
        self.assertIn("manacost-telegram-news", shown)
        self.assertIn("manacost-telegram-news", saved_zero)
        self.assertNotIn("manacost-telegram-news", hidden)
        self.assertNotIn("t.me/manacost_ru", hidden)
        self.assertIn('class="manacost-boosty-footer td-container-wrap"', hidden)
        self.assertIn('<div class="td-header-wrap"></div><aside class="site-partnership"></aside>', hidden)

    def test_general_settings_offer_a_hide_checkbox(self) -> None:
        completed = self.run_php(
            """
            foreach ($actions['admin_init'] ?? [] as $entry) { call_user_func($entry[0]); }
            echo json_encode(['settings' => $settings, 'fields' => array_map(fn($f) => [$f[0], $f[1], $f[3], $f[4]], $fields)], JSON_UNESCAPED_UNICODE), "\\n";
            $render = $fields[0][2];
            ob_start(); call_user_func($render); $html = ob_get_clean(); echo "OFF:", $html, "\\n";
            $options['manacost_telegram_strip_hidden'] = '1';
            ob_start(); call_user_func($render); $html = ob_get_clean(); echo "ON:", $html, "\\n";
            $sanitize = $settings[0][2]['sanitize_callback'];
            echo "SANITIZE:", json_encode([call_user_func($sanitize, null), call_user_func($sanitize, ''), call_user_func($sanitize, '0'), call_user_func($sanitize, '1'), call_user_func($sanitize, 'yes')]), "\\n";
            """
        )

        self.assertEqual(completed.returncode, 0, completed.stderr)
        lines = completed.stdout.splitlines()
        registered = json.loads(lines[0])
        self.assertEqual("general", registered["settings"][0][0])
        self.assertEqual("manacost_telegram_strip_hidden", registered["settings"][0][1])
        self.assertFalse(registered["settings"][0][2]["show_in_rest"])
        self.assertEqual(["manacost_telegram_strip_hidden", "Полоска Telegram", "general", "default"], registered["fields"][0])
        off = next(line for line in lines if line.startswith("OFF:"))
        on = next(line for line in lines if line.startswith("ON:"))
        self.assertIn('type="checkbox"', off)
        self.assertIn('name="manacost_telegram_strip_hidden"', off)
        self.assertIn('value="1"', off)
        self.assertIn("Скрыть полоску", off)
        self.assertIn("<legend", off)
        self.assertNotIn("checked", off)
        self.assertIn("checked='checked'", on)
        sanitized = json.loads(next(line for line in lines if line.startswith("SANITIZE:"))[len("SANITIZE:"):])
        self.assertEqual(["0", "0", "0", "1", "1"], sanitized)

    def test_changing_the_option_purges_the_page_cache_once_per_real_change(self) -> None:
        completed = self.run_php(
            """
            $call = function ($hook, ...$args) use (&$actions) { foreach ($actions[$hook] ?? [] as $entry) { call_user_func_array($entry[0], $args); } };
            $call('add_option_manacost_telegram_strip_hidden', 'manacost_telegram_strip_hidden', '1');
            $call('add_option_manacost_telegram_strip_hidden', 'manacost_telegram_strip_hidden', '0');
            $call('update_option_manacost_telegram_strip_hidden', '1', '0', 'manacost_telegram_strip_hidden');
            $call('update_option_manacost_telegram_strip_hidden', '0', '0', 'manacost_telegram_strip_hidden');
            $call('update_option_manacost_telegram_strip_hidden', '', '0', 'manacost_telegram_strip_hidden');
            echo json_encode($purges);
            """
        )

        self.assertEqual(completed.returncode, 0, completed.stderr)
        self.assertEqual([[False, True], [True, False]], json.loads(completed.stdout))


if __name__ == "__main__":
    unittest.main()
