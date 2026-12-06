"""VIP admin screens (koloda-vip-locker): «VIP» menu, kept slugs and contracts, masked bot secret."""

from __future__ import annotations

import json
import re
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
LOCKER = ROOT / "wordpress/plugins/koloda-vip-locker"
ADMIN = LOCKER / "admin"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"
EMOJI = re.compile("[\U0001F300-\U0001FAFF☀-➿⬀-⯿️]")


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8")


def function_body(source: str, name: str) -> str:
    start = source.index(f"function {name}(")
    following = source.find("\nfunction ", start + 1)
    return source[start:] if following == -1 else source[start:following]


class VipMenuTest(unittest.TestCase):
    def test_menu_is_called_vip_with_russian_labels_in_reading_order(self) -> None:
        admin = read(ADMIN / "admin.php")
        self.assertIn("add_menu_page( 'VIP', 'VIP', SVL_ADMIN_CAP, 'svl-stats', 'svl_stats_page_html', 'dashicons-lock', 90 );", admin)
        pages = function_body(admin, "svl_admin_pages")
        slugs = re.findall(r"'(svl-[a-z]+)'(?:\s*=>|\s*\]\s*=)\s*array\(", pages)
        labels = re.findall(r"'menu'\s*=> '([^']+)'", pages)
        self.assertEqual(slugs, ["svl-stats", "svl-magic", "svl-bot", "svl-settings", "svl-seo"])
        self.assertEqual(labels, ["Статистика", "Ссылки доступа", "Telegram-бот", "Настройки", "SEO"])
        self.assertIn("if ( function_exists( 'svl_seo_output_enabled' ) && svl_seo_output_enabled() ) {", pages)
        self.assertEqual(admin.count("const SVL_ADMIN_CAP = 'manage_options';"), 1)

    def test_one_place_registers_the_menu(self) -> None:
        for path in sorted(LOCKER.rglob("*.php")):
            source = read(path)
            for call in ("add_menu_page(", "add_submenu_page("):
                if path.name == "admin.php" and path.parent == ADMIN:
                    self.assertEqual(source.count(call), 1, f"{call} in admin/admin.php")
                else:
                    self.assertNotIn(call, source, f"{path.relative_to(ROOT)} registers its own menu item")
        main = read(LOCKER / "simple-vip-locker.php")
        self.assertIn("if (is_admin()) {\n    require_once __DIR__ . '/admin/admin.php';\n}", main)
        for gone in ("function svl_stats_page_html", "function svl_settings_page_html", "function svl_admin_shell_assets", "svl-hero"):
            self.assertNotIn(gone, main)
        for name in ("svl-magic.php", "svl-bot.php"):
            self.assertNotIn("admin_page", read(LOCKER / name), name)

    def test_page_renderers_keep_their_names(self) -> None:
        sources = "".join(read(path) for path in ADMIN.glob("*.php")) + read(LOCKER / "svl-seo.php")
        for name in ("svl_stats_page_html", "svl_magic_admin_page", "svl_bot_admin_page", "svl_settings_page_html", "svl_seo_settings_page"):
            self.assertIn(f"function {name}(", sources)

    def test_no_emoji_and_no_inline_scripts_in_the_admin(self) -> None:
        for path in [*ADMIN.glob("*.php"), LOCKER / "assets/css/admin.css", LOCKER / "assets/js/admin.js"]:
            source = read(path)
            self.assertIsNone(EMOJI.search(source), path.name)
            self.assertNotIn("<script", source, path.name)
            self.assertNotIn("<style", source, path.name)
        seo_page = function_body(read(LOCKER / "svl-seo.php"), "svl_seo_settings_page")
        self.assertIsNone(EMOJI.search(seo_page), "SEO screen")


class VipAdminContractsTest(unittest.TestCase):
    def test_writes_keep_nonces_capability_and_redirect(self) -> None:
        expectations = {
            "stats.php": [("svl_rescan_action", "svl_rescan_nonce"), ("svl_reset_fails_action", "svl_reset_fails_nonce"), ("svl_reset_stats_action", "svl_reset_stats_nonce")],
            "links.php": [("svl_magic", "svl_magic_nonce"), ("svl_magic_revoke", "svl_magic_revoke_nonce"), ("svl_magic_purge", "svl_magic_purge_nonce")],
            "settings.php": [("svl_settings", "svl_settings_nonce")],
            "bot.php": [("svl_bot_disable", "svl_bot_disable_nonce")],
        }
        forms = "".join(read(path) for path in ADMIN.glob("*.php"))
        handlers = {"stats.php": "svl_stats_handle_post", "links.php": "svl_magic_handle_post", "settings.php": "svl_settings_handle_post", "bot.php": "svl_bot_handle_post"}
        for name, nonces in expectations.items():
            source = read(ADMIN / name)
            handler = function_body(source, handlers[name])
            self.assertIn("svl_admin_require_cap();", handler, name)
            self.assertLess(handler.index("svl_admin_require_cap();"), handler.index("check_admin_referer("), name)
            for action, field in nonces:
                self.assertIn(f"check_admin_referer( '{action}', '{field}' );", handler, name)
                self.assertIn(f"wp_nonce_field( '{action}', '{field}' );", forms, name)
            self.assertIn("svl_admin_redirect(", handler, name)
        for name, renderer in (("stats.php", "svl_stats_page_html"), ("links.php", "svl_magic_admin_page"), ("bot.php", "svl_bot_admin_page"), ("settings.php", "svl_settings_page_html")):
            self.assertIn("svl_admin_require_cap();", function_body(read(ADMIN / name), renderer), renderer)

    def test_settings_save_the_same_options_the_same_way(self) -> None:
        handler = function_body(read(ADMIN / "settings.php"), "svl_settings_handle_post")
        for line in (
            "update_option( 'svl_telegram_url', esc_url_raw( wp_unslash( $_POST['svl_telegram_url'] ?? '' ) ) );",
            "update_option( 'svl_boosty_url', esc_url_raw( wp_unslash( $_POST['svl_boosty_url'] ?? '' ) ) );",
            "update_option( 'svl_default_code', sanitize_text_field( wp_unslash( $_POST['svl_default_code'] ?? '' ) ) );",
            "update_option( 'svl_default_message', sanitize_textarea_field( wp_unslash( $_POST['svl_default_message'] ?? '' ) ) );",
            "update_option( 'svl_default_banner', esc_url_raw( wp_unslash( $_POST['svl_default_banner'] ?? '' ) ) );",
            "update_option( 'svl_cookie_days', max( 1, min( 365, intval( $_POST['svl_cookie_days'] ?? 7 ) ) ) );",
            "update_option( 'svl_geo_external', ! empty( $_POST['svl_geo_external'] ) ? 1 : 0 );",
        ):
            self.assertIn(line, handler)
        # The lock draws no garland since 4.1: the setting is gone and its stored value is left alone.
        self.assertNotIn("svl_garland_enabled", handler)
        self.assertEqual(len(re.findall(r"update_option\( '", handler)), 8)
        page = read(ADMIN / "settings.php")
        for field in ("svl_telegram_url", "svl_boosty_url", "svl_default_code", "svl_default_message", "svl_default_banner", "svl_cookie_days", "svl_theme", "svl_geo_external"):
            self.assertIn(f'name="{field}"', page, f"{field} is still submitted with every save")

    def test_links_create_with_the_same_token_rules(self) -> None:
        handler = function_body(read(ADMIN / "links.php"), "svl_magic_handle_post")
        self.assertIn("$exp    = max( 0, intval( $_POST['expires_days'] ?? 30 ) );", handler)
        self.assertIn("$count  = max( 1, min( 100, intval( $_POST['count'] ?? 1 ) ) );", handler)
        self.assertIn("svl_magic_create_token( $code, $exp, $note );", handler)
        self.assertIn("home_url( '/?vip_token=' . $token )", read(ADMIN / "links.php"))

    def test_new_admin_files_stay_small(self) -> None:
        for path in ADMIN.glob("*.php"):
            self.assertLessEqual(len(read(path).splitlines()), 500, path.name)

    def test_assets_load_only_on_vip_screens_and_are_versioned(self) -> None:
        assets = function_body(read(ADMIN / "admin.php"), "svl_admin_assets")
        self.assertIn("$on_home = 'index.php' === $hook_suffix && current_user_can( SVL_ADMIN_CAP );", assets)
        self.assertIn("if ( '' === $slug && ! $on_home ) {", assets)
        self.assertIn("filemtime( $root . 'assets/css/admin.css' )", assets)
        self.assertIn("filemtime( $root . 'assets/js/admin.js' )", assets)
        css = read(LOCKER / "assets/css/admin.css")
        for line in css.splitlines():
            if line.rstrip().endswith("{") and not line.startswith(("@", "\t", " ")):
                self.assertTrue(line.startswith((".svl-admin", "#svl_dashboard_widget")), line)
        self.assertIn("prefers-reduced-motion", css)


class VipBotSecretTest(unittest.TestCase):
    def test_secret_is_never_printed(self) -> None:
        source = read(ADMIN / "bot.php")
        page = function_body(source, "svl_bot_admin_page")
        self.assertIn('value="" class="regular-text code" autocomplete="new-password"', page)
        self.assertIn('type="password" id="svl_bot_secret"', page)
        self.assertNotRegex(page, r"echo[^;]*get_option\(\s*SVL_BOT_OPT_SECRET")
        self.assertNotRegex(page, r"esc_(attr|html)\(\s*\$secret")
        self.assertNotIn("svl_bot_regen", source)
        self.assertIn("register_setting( 'svl_bot_opts', SVL_BOT_OPT_SECRET, array( 'sanitize_callback' => 'svl_bot_sanitize_secret' ) );", source)
        self.assertIn("register_setting( 'svl_bot_opts', SVL_BOT_OPT_TTL );", source)
        self.assertIn("delete_option( SVL_BOT_OPT_SECRET );", function_body(source, "svl_bot_handle_post"))
        js = read(LOCKER / "assets/js/admin.js")
        self.assertIn("window.crypto.getRandomValues( bytes );", js)
        self.assertIn("new Uint8Array( 32 )", js)

    def run_php(self, body: str) -> str:
        script = f"""
        define('ABSPATH', '/');
        define('SVL_BOT_OPT_SECRET', 'svl_bot_secret');
        define('SVL_BOT_OPT_TTL', 'svl_bot_token_ttl');
        define('MINUTE_IN_SECONDS', 60);
        define('HOUR_IN_SECONDS', 3600);
        $GLOBALS['opts'] = ['svl_bot_secret' => 'stored-secret'];
        function add_action(...$a) {{}}
        function get_option($k, $d = false) {{ return $GLOBALS['opts'][$k] ?? $d; }}
        require {json.dumps(str(ADMIN / "admin.php"))};
        {body}
        """
        done = subprocess.run([PHP_BINARY, "-r", script], capture_output=True, text=True, check=False)
        self.assertEqual(done.returncode, 0, done.stderr)
        return done.stdout

    def test_empty_submit_keeps_the_stored_secret(self) -> None:
        out = self.run_php(
            """
            echo json_encode([
                svl_bot_sanitize_secret(''),
                svl_bot_sanitize_secret('   '),
                svl_bot_sanitize_secret(null),
                svl_bot_sanitize_secret('  new-secret '),
            ]);
            $GLOBALS['opts'] = [];
            echo json_encode(svl_bot_sanitize_secret(''));
            """
        )
        self.assertEqual(out, '["stored-secret","stored-secret","stored-secret","new-secret"]""')

    def test_russian_numbers_read_naturally(self) -> None:
        out = self.run_php(
            """
            $f = ['ссылка', 'ссылки', 'ссылок'];
            foreach ([1, 2, 5, 11, 12, 21, 22, 25, 111] as $n) echo $n, ' ', svl_admin_plural($n, $f), '|';
            echo svl_bot_duration(900), '|', svl_bot_duration(5400), '|', svl_bot_duration(61), '|', svl_bot_duration(0);
            """
        )
        self.assertEqual(
            out,
            "1 ссылка|2 ссылки|5 ссылок|11 ссылок|12 ссылок|21 ссылка|22 ссылки|25 ссылок|111 ссылок|"
            "15 минут|1 час 30 минут|1 минута 1 секунда|0 секунд",
        )

    def test_lockers_cache_hits_invalidates_and_isolates_mirror_host(self) -> None:
        bootstrap = ROOT / "wordpress/mu-plugins/manacost-domain-bootstrap.php"
        svl_bot = LOCKER / "svl-bot.php"

        def run_for_host(host: str, preseed_transient: bool = False) -> dict[str, object]:
            script = f"""
            $_SERVER['HTTP_HOST'] = {json.dumps(host)};
            define('ABSPATH', '/');
            define('MINUTE_IN_SECONDS', 60);
            require {json.dumps(str(bootstrap))};
            $GLOBALS['transients'] = [];
            $GLOBALS['actions'] = [];
            $GLOBALS['query_count'] = 0;
            if ({'true' if preseed_transient else 'false'}) {{
                $GLOBALS['transients']['svl_bot_lockers_cache_v1'] = [['post_id' => 999, 'code' => 'CACHED', 'url' => 'https://hs-manacost.ru/cached/']];
            }}
            function add_action($hook, $cb, $prio = 10, $args = 1) {{ $GLOBALS['actions'][$hook][] = $cb; }}
            function home_url($path = '') {{ return (defined('WP_HOME') ? WP_HOME : 'https://hs-manacost.ru') . $path; }}
            function wp_parse_url($url, $comp = -1) {{ return parse_url($url, $comp); }}
            function wp_unslash($v) {{ return $v; }}
            function sanitize_text_field($v) {{ return trim((string)$v); }}
            function get_transient($k) {{ return $GLOBALS['transients'][$k] ?? false; }}
            function set_transient($k, $v, $ttl = 0) {{ $GLOBALS['transients'][$k] = $v; return true; }}
            function delete_transient($k) {{ unset($GLOBALS['transients'][$k]); return true; }}
            function get_the_title($id) {{ return 'VIP Post ' . $id; }}
            function get_permalink($id) {{ return home_url('/vip-' . $id . '/'); }}
            function get_the_post_thumbnail_url($id, $size = 'large') {{ return home_url('/wp-content/uploads/vip-' . $id . '.jpg'); }}
            function wp_strip_all_tags($s) {{ return strip_tags((string)$s); }}
            function strip_shortcodes($s) {{ return (string)$s; }}
            function get_post_type($id) {{ return $id === 10 ? 'post' : ($id === 20 ? 'revision' : false); }}
            function wp_is_post_revision($id) {{ return $id === 20; }}
            function wp_is_post_autosave($id) {{ return false; }}
            $GLOBALS['wpdb'] = new class {{
                public $posts = 'wp_posts';
                public function get_results($sql) {{
                    ++$GLOBALS['query_count'];
                    return [(object)[
                        'ID' => 10,
                        'post_title' => 'VIP Post 10',
                        'post_content' => '[vip_locker code="ALPHA"]Secret[/vip_locker]',
                        'post_date' => '2026-12-06 12:00:00',
                        'post_type' => 'post',
                    ]];
                }}
            }};
            require {json.dumps(str(svl_bot))};
            $first = svl_bot_collect_lockers();
            $after_first_queries = $GLOBALS['query_count'];
            $second = svl_bot_collect_lockers();
            $after_second_queries = $GLOBALS['query_count'];
            $transient_after_reads = array_key_exists('svl_bot_lockers_cache_v1', $GLOBALS['transients']) ? $GLOBALS['transients']['svl_bot_lockers_cache_v1'] : null;
            svl_bot_flush_lockers_cache(20);
            $kept_on_revision = array_key_exists('svl_bot_lockers_cache_v1', $GLOBALS['transients']);
            svl_bot_flush_lockers_cache(10);
            $cleared_on_post = !array_key_exists('svl_bot_lockers_cache_v1', $GLOBALS['transients']);
            echo json_encode([
                'first_url' => $first[0]['url'] ?? null,
                'second_url' => $second[0]['url'] ?? null,
                'after_first_queries' => $after_first_queries,
                'after_second_queries' => $after_second_queries,
                'transient_after_reads' => $transient_after_reads,
                'kept_on_revision' => $kept_on_revision,
                'cleared_on_post' => $cleared_on_post,
                'hooks' => array_keys($GLOBALS['actions']),
            ]);
            """
            done = subprocess.run([PHP_BINARY, "-r", script], capture_output=True, text=True, check=False)
            self.assertEqual(done.returncode, 0, done.stderr)
            return json.loads(done.stdout)

        # Primary .ru host caches on first read, hits transient on second read, ignores revisions, flushes on post change.
        primary = run_for_host("hs-manacost.ru")
        self.assertEqual(primary["first_url"], "https://hs-manacost.ru/vip-10/")
        self.assertEqual(primary["after_first_queries"], 1)
        self.assertEqual(primary["after_second_queries"], 1)
        self.assertIsNotNone(primary["transient_after_reads"])
        self.assertTrue(primary["kept_on_revision"])
        self.assertTrue(primary["cleared_on_post"])
        for hook in ("save_post", "deleted_post", "trashed_post", "untrashed_post", "add_option_svl_default_code", "update_option_svl_default_code", "delete_option_svl_default_code"):
            self.assertIn(hook, primary["hooks"])

        # Mirror .com host NEVER populates the shared transient on cold cache...
        mirror_cold = run_for_host("hs-manacost.com", preseed_transient=False)
        self.assertEqual(mirror_cold["first_url"], "https://hs-manacost.com/vip-10/")
        self.assertEqual(mirror_cold["after_first_queries"], 1)
        self.assertEqual(mirror_cold["after_second_queries"], 2)
        self.assertIsNone(mirror_cold["transient_after_reads"])

        # ...and NEVER returns a primary .ru cached payload when warm cache exists.
        mirror_warm = run_for_host("hs-manacost.com", preseed_transient=True)
        self.assertEqual(mirror_warm["first_url"], "https://hs-manacost.com/vip-10/")
        self.assertEqual(mirror_warm["after_first_queries"], 1)


class VipAdminIntegrationSuiteTest(unittest.TestCase):
    def test_suite_runs_on_its_own_port_and_checks_the_round_trip(self) -> None:
        script = read(ROOT / "ops/integration/vip-admin.sh")
        self.assertIn("node tests/vip-admin/browser.mjs", script)
        self.assertIn("vip-admin-verify.php", script)
        self.assertIn("plugins/$plugin/", script)
        browser = read(ROOT / "tests/vip-admin/browser.mjs")
        for needle in ("never prints the bot secret", "Empty secret field keeps the stored secret", "Settings save round-trip", "no horizontal page scroll", "Focus returns to the code after closing"):
            self.assertIn(needle, browser)


if __name__ == "__main__":
    unittest.main()
