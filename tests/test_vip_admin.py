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


class VipBotLockersTest(unittest.TestCase):
    def run_bot(self, body: str, host: str = "hs-manacost.ru", *, cache: dict | None = None) -> dict:
        script = f"""
        $_SERVER['HTTP_HOST'] = {json.dumps(host)};
        require 'tests/fixtures/vip-bot-lockers.php';
        $transients = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
        {body}
        $result['plans'] = $wpdb->plans;
        echo json_encode($result, JSON_THROW_ON_ERROR);
        """
        done = subprocess.run(
            [PHP_BINARY, "-r", script], cwd=ROOT, input=json.dumps(cache or {}), capture_output=True, text=True, timeout=10,
        )
        self.assertEqual(done.returncode, 0, done.stderr)
        self.assertEqual(done.stderr, "")
        return json.loads(done.stdout)

    def test_expiring_payload_refreshes_fields_without_rescanning_unchanged_posts(self) -> None:
        result = self.run_bot("""
            $first = svl_bot_collect_lockers();
            $result = ['first' => $first[0], 'count' => count($first), 'block' => $first[1]['code']];
            $title = 'Updated';
            $now = 899;
            $result['hit'] = svl_bot_collect_lockers() === $first;
            do_action('save_post', 1);
            $result['revision'] = svl_bot_collect_lockers() === $first;
            for ($i = 1; $i <= 5; ++$i) {
                $now = $i * 900;
                $title = 'Version ' . $i;
                $rows = svl_bot_collect_lockers();
                $result['titles'][] = $rows[0]['title'];
                $result['codes'][] = array_column($rows, 'code') === array_column($first, 'code');
            }
        """)
        self.assertEqual(result["count"], 81)
        self.assertEqual(result["first"], {
            "post_id": 10, "code": "ALPHA", "title": "VIP Post 10", "date": "2026-12-06 12:00:00",
            "url": "https://hs-manacost.ru/vip-10/", "type": "post", "excerpt": "Intro",
            "image": "https://hs-manacost.ru/wp-content/uploads/vip-10.jpg",
        })
        self.assertEqual(result["block"], "BLOCK")
        self.assertTrue(result["hit"] and result["revision"])
        self.assertEqual(result["titles"], [f"Version {i} 10" for i in range(1, 6)])
        self.assertEqual(result["codes"], [True] * 5)
        self.assertEqual(len(result["plans"]), 6)
        self.assertEqual(sum(plan.startswith("SCAN") for plan in result["plans"]), 1, result["plans"])

    def test_mirror_reuses_ids_without_reading_or_replacing_the_primary_response(self) -> None:
        primary = self.run_bot("""
            svl_bot_collect_lockers();
            $result = ['cache' => $transients];
        """)
        for seeded in (False, True):
            with self.subTest(seeded=seeded):
                result = self.run_bot("""
                    $cache_key = SVL_BOT_LOCKERS_CACHE_KEY . '_' . svl_bot_locker_generation();
                    $seed = get_transient($cache_key);
                    $result = [
                        'seeded' => $seed !== false,
                        'first' => svl_bot_collect_lockers()[0]['url'],
                        'second' => svl_bot_collect_lockers()[0]['image'],
                        'unchanged' => $seed === get_transient($cache_key),
                    ];
                """, "hs-manacost.com", cache=primary["cache"] if seeded else None)
                self.assertEqual(result["seeded"], seeded)
                self.assertEqual(result["first"], "https://hs-manacost.com/vip-10/")
                self.assertEqual(result["second"], "https://hs-manacost.com/wp-content/uploads/vip-10.jpg")
                self.assertTrue(result["unchanged"])
                self.assertEqual(len(result["plans"]), 2)
                self.assertTrue(result["plans"][0].startswith("SEARCH" if seeded else "SCAN"), result["plans"])
                self.assertTrue(result["plans"][1].startswith("SEARCH"), result["plans"])

    def test_article_and_default_code_hooks_refresh_immediately(self) -> None:
        result = self.run_bot("""
            $default = null;
            svl_bot_collect_lockers();
            $db->exec("UPDATE wp_posts SET post_content = '[vip_locker]', post_date = '2026-12-12' WHERE ID = 91");
            do_action('save_post', 91);
            $result = ['added' => svl_bot_collect_lockers()[0]['post_id']];
            foreach (['ADDED', 'UPDATED', null] as $value) {
                fixture_change_default_code($value);
                $result['defaults'][] = svl_bot_collect_lockers()[0]['code'];
            }
            $db->exec("UPDATE wp_posts SET post_status = 'trash' WHERE ID = 91");
            do_action('trashed_post', 91);
            $result['trashed'] = svl_bot_collect_lockers()[0]['post_id'];
            $db->exec("UPDATE wp_posts SET post_status = 'publish' WHERE ID = 91");
            do_action('untrashed_post', 91);
            $result['restored'] = svl_bot_collect_lockers()[0]['post_id'];
            $db->exec('DELETE FROM wp_posts WHERE ID = 91');
            do_action('deleted_post', 91);
            $result['deleted'] = svl_bot_collect_lockers()[0]['post_id'];
        """)
        self.assertEqual(result["added"], 91)
        self.assertEqual(result["defaults"], ["ADDED", "UPDATED", "12345"])
        self.assertEqual(result["trashed"], 10)
        self.assertEqual(result["restored"], 91)
        self.assertEqual(result["deleted"], 10)

    def test_default_code_change_during_render_cannot_restore_an_old_response(self) -> None:
        result = self.run_bot("""
            $default = null;
            foreach (['ADDED', 'UPDATED', null] as $value) {
                $on_title = static function () use ($value) {
                    fixture_change_default_code($value);
                };
                $result['during'][] = svl_bot_collect_lockers()[2]['code'];
                $rows = svl_bot_collect_lockers();
                $result['next'][] = $rows[2]['code'];
                $result['warm'][] = svl_bot_collect_lockers() === $rows;
                $result['keys'][] = array_keys($transients);
                $now += 900;
            }
        """)
        self.assertEqual(result["during"], ["12345", "ADDED", "UPDATED"])
        self.assertEqual(result["next"], ["ADDED", "UPDATED", "12345"])
        self.assertEqual(result["warm"], [True] * 3)
        self.assertEqual(len(result["plans"]), 6)
        self.assertEqual(sum(plan.startswith("SCAN") for plan in result["plans"]), 1, result["plans"])
        for keys in result["keys"]:
            for code in ("ADDED", "UPDATED", "12345"):
                self.assertNotIn(code, " ".join(keys))

    def test_late_writer_cannot_revive_a_stale_response_after_a_fresh_cache_fill(self) -> None:
        result = self.run_bot("""
            $on_title = static function () use (&$result) {
                fixture_change_default_code('CURRENT');
                $result['newer'] = svl_bot_collect_lockers()[2]['code'];
            };
            $result['older'] = svl_bot_collect_lockers()[2]['code'];
            $result['next'] = svl_bot_collect_lockers()[2]['code'];
            $result['warm'] = svl_bot_collect_lockers()[2]['code'];
        """)
        self.assertEqual(result["older"], "DEFAULT")
        self.assertEqual([result["newer"], result["next"], result["warm"]], ["CURRENT"] * 3)
        self.assertEqual(sum(plan.startswith("SCAN") for plan in result["plans"]), 1)

    def test_previous_release_payload_is_ignored_but_its_id_index_is_reused(self) -> None:
        result = self.run_bot("""
            $generation = svl_bot_locker_generation();
            set_transient('svl_bot_locker_ids_v1_' . $generation, range(10, 90), DAY_IN_SECONDS);
            set_transient('svl_bot_lockers_cache_v1_' . $generation, [['code' => 'OLD']], 900);
            $rows = svl_bot_collect_lockers();
            $result = ['first' => $rows[0]['code'], 'count' => count($rows), 'warm' => svl_bot_collect_lockers() === $rows];
        """)
        self.assertEqual((result["first"], result["count"], result["warm"]), ("ALPHA", 81, True))
        self.assertEqual(len(result["plans"]), 1)
        self.assertTrue(result["plans"][0].startswith("SEARCH"), result["plans"])

    def test_concurrent_publication_cannot_be_undone_by_an_older_query(self) -> None:
        result = self.run_bot("""
            $wpdb->after_read = static function () use ($db) {
                $db->exec("UPDATE wp_posts SET post_content = '[vip_locker]' WHERE ID = 93");
                do_action('save_post', 93, (object) $db->querySingle('SELECT * FROM wp_posts WHERE ID = 93', true));
            };
            $result = ['initial' => array_column(svl_bot_collect_lockers(), 'post_id')];
            foreach ([1, 900, 85500] as $now) {
                $result['visible'][] = in_array(93, array_column(svl_bot_collect_lockers(), 'post_id'), true);
            }
        """)
        self.assertNotIn(93, result["initial"])
        self.assertEqual(result["visible"], [True] * 3)
        self.assertEqual(sum(plan.startswith("SCAN") for plan in result["plans"]), 2)

    def test_database_failure_does_not_cache_an_empty_list(self) -> None:
        result = self.run_bot("""
            $wpdb->fail = true;
            $result = ['failed' => svl_bot_collect_lockers()];
            $wpdb->fail = false;
            $result['recovered'] = count(svl_bot_collect_lockers());
        """)
        self.assertEqual(result["failed"], [])
        self.assertEqual(result["recovered"], 81)

    def test_empty_index_expires_and_new_lockers_are_discovered(self) -> None:
        result = self.run_bot("""
            $db->exec("UPDATE wp_posts SET post_content = ''");
            $result = ['empty' => svl_bot_collect_lockers()];
            $now = 900;
            $result['still_empty'] = svl_bot_collect_lockers();
            $db->exec("UPDATE wp_posts SET post_content = '[vip_locker]' WHERE ID = 11");
            $now = DAY_IN_SECONDS;
            $result['after_expiry'] = array_column(svl_bot_collect_lockers(), 'post_id');
        """)
        self.assertEqual(result["empty"], [])
        self.assertEqual(result["still_empty"], [])
        self.assertEqual(result["after_expiry"], [11])
        self.assertEqual(len(result["plans"]), 2)

    def test_ordinary_save_does_not_force_scan_but_a_new_block_does(self) -> None:
        result = self.run_bot("""
            svl_bot_collect_lockers();
            $post = (object) $db->querySingle('SELECT * FROM wp_posts WHERE ID = 92', true);
            do_action('save_post', 92, $post);
            $result = ['ordinary' => count(svl_bot_collect_lockers())];
            $db->exec("UPDATE wp_posts SET post_content = '<!-- wp:svl/locker -->' WHERE ID = 92");
            $post = (object) $db->querySingle('SELECT * FROM wp_posts WHERE ID = 92', true);
            do_action('save_post', 92, $post);
            $result['added'] = in_array(92, array_column(svl_bot_collect_lockers(), 'post_id'), true);
        """)
        self.assertEqual(result["ordinary"], 81)
        self.assertTrue(result["added"])
        self.assertEqual(sum(plan.startswith("SCAN") for plan in result["plans"]), 2)

    def test_removing_a_locker_refills_the_500_post_window(self) -> None:
        result = self.run_bot("""
            $db->exec("UPDATE wp_posts SET post_content = '[vip_locker]' WHERE ID BETWEEN 91 AND 510");
            $result = ['before' => array_column(svl_bot_collect_lockers(), 'post_id')];
            $db->exec("UPDATE wp_posts SET post_content = 'Open article' WHERE ID = 10");
            $post = (object) $db->querySingle('SELECT * FROM wp_posts WHERE ID = 10', true);
            do_action('save_post', 10, $post);
            $result['after'] = array_column(svl_bot_collect_lockers(), 'post_id');
        """)
        self.assertEqual(result["before"], list(range(10, 510)))
        self.assertEqual(result["after"], list(range(11, 511)))

    def test_cached_ids_never_override_publication_status_or_current_content(self) -> None:
        result = self.run_bot("""
            svl_bot_collect_lockers();
            $db->exec("UPDATE wp_posts SET post_status = 'draft' WHERE ID = 10");
            $db->exec("UPDATE wp_posts SET post_content = '' WHERE ID = 11");
            $db->exec("UPDATE wp_posts SET post_type = 'attachment' WHERE ID = 12");
            $now = 900;
            $result = ['ids' => array_column(svl_bot_collect_lockers(), 'post_id')];
        """)
        self.assertEqual(result["ids"], list(range(13, 91)))

    def test_invalid_cached_ids_trigger_rediscovery(self) -> None:
        result = self.run_bot("""
            set_transient(SVL_BOT_LOCKER_IDS . '_' . svl_bot_locker_generation(), [-1, 0], DAY_IN_SECONDS);
            $result = ['recovered' => count(svl_bot_collect_lockers())];
        """)
        self.assertEqual(result["recovered"], 81)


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
