from __future__ import annotations

import json
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
TRANSFORM = ROOT / "ops/koloda-migration/class-koloda-migration-transform.php"
LOCKER = ROOT / "wordpress/plugins/koloda-vip-locker"
SHORTCODES = ROOT / "wordpress/plugins/koloda-content-shortcodes"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


def rendered_shortcodes() -> dict:
    return json.loads(subprocess.check_output(
        [PHP_BINARY, "tests/fixtures/koloda-shortcodes.php"], cwd=ROOT, timeout=10,
    ))


def transform(content: str, decks: dict, attachments: dict, urls: dict, links: dict) -> dict:
    script = f"""
    require {json.dumps(str(TRANSFORM))};
    $in = json_decode(stream_get_contents(STDIN), true);
    $t = new Koloda_Migration_Transform(
        array_map('intval', $in['decks']), array_map('intval', $in['attachments']), $in['urls'], $in['links']
    );
    $out = $t->apply($in['content']);
    echo json_encode(['content' => $out, 'leftovers' => Koloda_Migration_Transform::leftovers($out)]);
    """
    payload = {
        "content": content,
        "decks": decks,
        "attachments": attachments,
        "urls": urls,
        "links": links,
    }
    completed = subprocess.run(
        [PHP_BINARY, "-r", script],
        input=json.dumps(payload),
        check=False,
        capture_output=True,
        text=True,
    )
    if completed.returncode != 0:
        raise AssertionError(completed.stderr)
    return json.loads(completed.stdout)


class KolodaTransformTest(unittest.TestCase):
    def test_maps_decks_images_galleries_and_upload_urls(self) -> None:
        old = "https://kolodahearthstone.com/wp-content/uploads/2026/11/deck-1024x576.png"
        content = (
            '[vip_locker code="1"][hs_deck id="4586"] [hs_deck id=4590]'
            '[hs_deck_link image_id="6312" code="AAE"]'
            f'<img class="wp-image-77 size-large" src="{old}">'
            '[caption id="attachment_77"]x[/caption][gallery ids="77, 78"][/vip_locker]'
        )
        result = transform(
            content,
            decks={"4586": 312920, "4590": 400001},
            attachments={"6312": 500, "77": 501, "78": 502},
            urls={old: "https://hs-manacost.ru/wp-content/uploads/2026/12/deck-1024x576.png"},
            links={},
        )
        out = result["content"]

        self.assertIn('[hs_deck id="312920"]', out)
        self.assertIn("[hs_deck id=400001]", out)
        self.assertIn('image_id="500"', out)
        self.assertIn("wp-image-501", out)
        self.assertIn('id="attachment_501"', out)
        self.assertIn('ids="501,502"', out)
        self.assertIn("https://hs-manacost.ru/wp-content/uploads/2026/12/deck-1024x576.png", out)
        self.assertEqual(result["leftovers"], [])
        self.assertTrue(out.startswith('[vip_locker code="1"]'))

    def test_rewrites_links_only_to_migrated_articles(self) -> None:
        content = (
            '<a href="https://kolodahearthstone.com/vicious-syndicate-meta-otchet-338/">a</a>'
            '<a href="https://www.kolodahearthstone.ru/vicious-syndicate-meta-otchet-338">b</a>'
            '<a href="https://kolodahearthstone.com/category/gajdy/">c</a>'
            '<a href="https://kolodahearthstone.com/unknown-article/">d</a>'
        )
        out = transform(
            content,
            decks={},
            attachments={},
            urls={},
            links={"vicious-syndicate-meta-otchet-338": "https://hs-manacost.ru/vs338/"},
        )["content"]

        self.assertEqual(out.count("https://hs-manacost.ru/vs338/"), 2)
        self.assertIn("https://kolodahearthstone.com/category/gajdy/", out)
        self.assertIn("https://kolodahearthstone.com/unknown-article/", out)

    def test_rewrites_links_to_percent_encoded_slugs(self) -> None:
        out = transform(
            '<a href="https://kolodahearthstone.com/meta-otchet-%E2%84%962/">x</a>',
            decks={},
            attachments={},
            urls={},
            links={"meta-otchet-%e2%84%962": "https://hs-manacost.ru/meta-otchet-2/"},
        )["content"]

        self.assertIn("https://hs-manacost.ru/meta-otchet-2/", out)

    def test_unmapped_references_stay_and_are_reported(self) -> None:
        old = "https://kolodahearthstone.com/wp-content/uploads/2026/05/a.png"
        result = transform(f'[hs_deck id="9"]<img src="{old}">', {}, {}, {}, {})

        self.assertIn('[hs_deck id="9"]', result["content"])
        self.assertEqual(result["leftovers"], [old])


class KolodaImportGuardsTest(unittest.TestCase):
    def svg_is_inert(self, svg: str) -> bool:
        script = f"""
        define('ABSPATH', '/');
        define('WP_CLI', true);
        class WP_CLI {{ public static function error($m) {{}} public static function warning($m) {{}} public static function success($m) {{}} }}
        function wp_upload_dir() {{ return ['basedir' => '/tmp']; }}
        $src = file_get_contents({json.dumps(str(ROOT / "ops/koloda-migration/import.php"))});
        $src = substr($src, 0, strpos($src, '$koloda_opt = array();'));
        $src = preg_replace('/^<\\?php/', '', $src);
        $src = preg_replace('/^require_once .*$/m', '', $src);
        eval($src);
        echo Koloda_Migration_Import::svg_is_inert(stream_get_contents(STDIN)) ? 'yes' : 'no';
        """
        done = subprocess.run([PHP_BINARY, "-r", script], input=svg, capture_output=True, text=True, check=False)
        self.assertEqual(done.returncode, 0, done.stderr)
        return done.stdout.strip() == "yes"

    def test_svg_upload_allows_drawings_and_refuses_script(self) -> None:
        self.assertTrue(self.svg_is_inert('<svg xmlns="http://www.w3.org/2000/svg"><rect width="4" height="4"/></svg>'))
        self.assertFalse(self.svg_is_inert('<svg><script>alert(1)</script></svg>'))
        self.assertFalse(self.svg_is_inert('<svg onload="alert(1)"></svg>'))
        self.assertFalse(self.svg_is_inert('<svg><a href="javascript:alert(1)">x</a></svg>'))
        self.assertFalse(self.svg_is_inert('<svg><foreignObject></foreignObject></svg>'))

    def test_articles_get_parchment_frame_and_right_sidebar(self) -> None:
        source = (ROOT / "ops/koloda-migration/import.php").read_text(encoding="utf-8")
        self.assertIn("NOTE_OPEN  = '[su_note note_color=\"#f6eddc\" radius=\"10\"]'", source)
        self.assertIn("$new       = self::frame( $transform->apply( $content ) );", source)
        self.assertIn("str_starts_with( $content, self::NOTE_OPEN ) && str_ends_with( $content, self::NOTE_CLOSE )", source)
        self.assertEqual(source.count("$this->right_sidebar("), 2)
        self.assertIn("$settings['td_sidebar_position'] = 'sidebar_right';", source)

    def test_import_stops_on_low_disk(self) -> None:
        source = (ROOT / "ops/koloda-migration/import.php").read_text(encoding="utf-8")
        self.assertIn("disk_free_space( wp_upload_dir()['basedir'] )", source)
        self.assertIn("stopped_low_disk", source)


class LockerServerUnlockTest(unittest.TestCase):
    """The locked text and the code must never reach the page; grants are signed."""

    def run_php(self, body: str) -> str:
        script = f"""
        define('ABSPATH', '/');
        define('DAY_IN_SECONDS', 86400);
        function wp_salt($s = '') {{ return 'unit-test-salt'; }}
        function wp_unslash($v) {{ return $v; }}
        function wp_json_encode($v) {{ return json_encode($v); }}
        function is_ssl() {{ return true; }}
        function svl_opt($k) {{ return 7; }}
        function add_action(...$a) {{}}
        require {json.dumps(str(LOCKER / "svl-unlock.php"))};
        {body}
        """
        done = subprocess.run([PHP_BINARY, "-r", script], capture_output=True, text=True, check=False)
        self.assertEqual(done.returncode, 0, done.stderr)
        return done.stdout.strip()

    def test_grant_round_trip_and_forgery(self) -> None:
        out = self.run_php("""
        svl_unlock_grant('AbC123');
        echo (int) svl_unlock_has_grant(' abc123 '), (int) svl_unlock_has_grant('other');
        $good = $_COOKIE['svl_access'];
        $_COOKIE['svl_access'] = substr($good, 0, -1) . (substr($good, -1) === 'a' ? 'b' : 'a');
        echo (int) svl_unlock_has_grant('AbC123');
        [$payload] = explode('.', $good);
        $_COOKIE['svl_access'] = $payload . '.' . hash('sha256', $payload);
        echo (int) svl_unlock_has_grant('AbC123');
        $_COOKIE = ['vip_access_abc123' => 'true'];
        echo (int) svl_unlock_has_grant('AbC123');
        echo strpos($good, 'abc123') === false && stripos(base64_decode(strtr(explode('.', $good)[0], '-_', '+/')), 'abc123') === false ? 'H' : 'L';
        """)
        self.assertEqual(out, "1000" + "0" + "H")

    def test_page_markup_carries_neither_code_nor_text(self) -> None:
        main = (LOCKER / "simple-vip-locker.php").read_text(encoding="utf-8")
        self.assertNotIn("svl-encoded-content", main)
        self.assertNotIn("$encoded_content", main)
        self.assertNotIn('data-code="<?php echo esc_attr($correct_code); ?>"', main)
        self.assertNotIn("correctCode", main)
        self.assertNotIn("vip_access_' + ", main)
        self.assertIn("data-index=", main)
        self.assertIn("rest_url('svl/v1/unlock')", main)
        self.assertIn("require_once __DIR__ . '/svl-unlock.php';", main)

    def test_unlock_route_checks_on_the_server(self) -> None:
        src = (LOCKER / "svl-unlock.php").read_text(encoding="utf-8")
        self.assertIn("register_rest_route('svl/v1', '/unlock'", src)
        self.assertIn("'methods'             => 'POST'", src)
        self.assertIn("hash_equals(svl_unlock_normalize_code($locker['code'])", src)
        self.assertIn("post_password_required($post)", src)
        self.assertIn("'httponly' => true", src)
        self.assertIn("'no-store, private, max-age=0'", src)
        self.assertIn("wp_cache_incr($key, 1, 'svl_rate')", src)
        self.assertLess(src.index("svl_unlock_count('try', $ip) > SVL_RATE_TRIES"), src.index("hash_equals(svl_unlock_normalize_code"))
        self.assertIn("svl_unlock_peek('post', $post->ID) >= SVL_RATE_POST", src)
        self.assertIn("floor(time() / SVL_RATE_WINDOW)", src)
        self.assertNotIn("svl_default_code", src)
        self.assertIn("$locker['code'] !== '' && hash_equals(", src)
        self.assertIn("get_param('vip_check')", src)

    def test_public_stat_handlers_and_buffers(self) -> None:
        rendered = rendered_shortcodes()
        for hook in ("wp_ajax_nopriv_svl_track_stat", "wp_ajax_svl_track_stat", "wp_ajax_nopriv_svl_track_fail", "wp_ajax_svl_track_fail"):
            self.assertNotIn(hook, rendered["actions"])
        self.assertEqual("POST", rendered["routes"]["svl/v1/unlock"])
        self.assertIn("/wp-json/svl/v1/unlock", rendered["script"])
        for index, lock in enumerate(rendered["locks"]):
            self.assertIn('data-post-id="73"', lock)
            self.assertIn(f'data-index="{index}"', lock)
            for private in ("nested-output", "hidden-fixture-body", "hidden-fixture-code"):
                self.assertNotIn(private, lock + rendered["script"])
        self.assertIn('data-index="0"', rendered["rerender"])
        self.assertNotIn("obsolete-value", "".join(rendered["locks"]))
        self.assertNotIn("admin-ajax.php", rendered["script"])

    def test_listings_never_show_locked_text(self) -> None:
        script = """
        require 'tests/fixtures/site-feed.php';
        $post = new WP_Post( 23, 'Заметка', [], $day0 );
        foreach ( ['[vip_locker]Секрет[/vip_locker]', '[vip_locker id="2"]Секрет', '[panelVIP]Секрет[/panelVIP]'] as $locked ) {
            $post->post_content = 'Открытый текст ' . $locked;
            foreach ( [HS_Category_Archive_Data::excerpt( $post ), HS_Site_Feed_Render::rows( [$post] )] as $listing ) {
                check( str_contains( $listing, 'Открытый текст' ), 'Keep the introduction' );
                check( ! str_contains( $listing, 'Секрет' ), 'Protect paid text in both listings' );
            }
        }
        """
        run = subprocess.run([PHP_BINARY, "-r", script], cwd=ROOT, capture_output=True, text=True)
        self.assertEqual(run.returncode, 0, run.stderr)

    def test_bot_and_magic_links_issue_signed_grants(self) -> None:
        for name in ("svl-bot.php", "svl-magic.php"):
            src = (LOCKER / name).read_text(encoding="utf-8")
            self.assertIn("svl_unlock_grant($code)", src, name)
            self.assertNotIn("($cookie_name, 'true'", src, name)


class VsRadarPagesTest(unittest.TestCase):
    """The Vicious Syndicate radar moves to /vs-radar/<class>/ on hs-manacost."""

    SCRIPT = ROOT / "ops/koloda-migration/vs-radar-pages.php"
    PLUGIN = ROOT / "wordpress/plugins/hs-parses-graphs-wp"

    def test_partial_plugin_copy_keeps_the_theme_and_shortcodes(self) -> None:
        # A request can see the new active plugin before rsync has installed both new files.
        boot = """
        define('ABSPATH', '/');
        function plugin_dir_url($file) { return '/plugins/'; }
        function plugin_dir_path($file) { return dirname($file) . '/'; }
        function add_action($name, $cb) { $GLOBALS['hooks'][$name][] = $cb; }
        function add_filter($name, $cb) { $GLOBALS['hooks'][$name][] = $cb; }
        function add_shortcode($name, $cb) { $GLOBALS['shortcodes'][$name] = is_callable($cb); }
        function wp_register_style($name, $url) { $GLOBALS['assets'][$name] = $url; }
        function wp_register_script($name, $url) { $GLOBALS['assets'][$name] = $url; }
        require 'hs-parses-graphs-wp.php';
        foreach ($hooks['init'] as $callback) $callback();
        foreach ($hooks['wp_enqueue_scripts'] ?? [] as $callback) $callback();
        echo json_encode([$shortcodes, isset($hooks['template_include']), $assets ?? []]);
        """
        for extra in (None, "radar-page.php", "radar-frontend.php"):
            with self.subTest(extra=extra), tempfile.TemporaryDirectory() as temp:
                shutil.copyfile(self.PLUGIN / "hs-parses-graphs-wp.php", Path(temp) / "hs-parses-graphs-wp.php")
                shutil.copytree(self.PLUGIN / "assets", Path(temp) / "assets")
                if extra:
                    shutil.copyfile(self.PLUGIN / extra, Path(temp) / extra)
                result = subprocess.run([PHP_BINARY, "-r", boot], cwd=temp, capture_output=True, text=True, timeout=10)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(json.loads(result.stdout), [
                    {"hs_vs_radar_chart": True, "hs_vs_radar_index": True}, False,
                    {"hs-parses-graphs-style": "/plugins/assets/css/graphs.css",
                     "hs-parses-vs-radar": "/plugins/assets/js/vs-radar.js"},
                ])

    def test_plugin_is_shipped_and_registered(self) -> None:
        main = (self.PLUGIN / "hs-parses-graphs-wp.php").read_text(encoding="utf-8")
        self.assertIn("add_shortcode( 'hs_vs_radar_chart', 'hs_parses_render_vs_radar' );", main)
        self.assertIn("define( 'HS_PARSES_GRAPHS_VERSION', '1.4.1' );", main)
        for rel in ("assets/js/vs-radar.js", "assets/css/graphs.css"):
            self.assertTrue((self.PLUGIN / rel).is_file(), rel)
        for cfg in ("config/plugins.json", "config/wordpress-plugins.json"):
            entries = json.loads((ROOT / cfg).read_text(encoding="utf-8"))
            text = json.dumps(entries)
            self.assertIn('"hs-parses-graphs-wp"', text, cfg)
            self.assertIn('"1.4.1"', text, cfg)

    def test_section_and_class_page_navigation(self) -> None:
        result = subprocess.run(
            ["php", "tests/fixtures/radar-page.php"], cwd=ROOT, timeout=15, text=True, capture_output=True,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_radar_ux_class_nav_legend_and_phone_layout(self) -> None:
        main = (self.PLUGIN / "hs-parses-graphs-wp.php").read_text(encoding="utf-8")
        js = (self.PLUGIN / "assets/js/vs-radar.js").read_text(encoding="utf-8")
        css = (self.PLUGIN / "assets/css/graphs.css").read_text(encoding="utf-8")
        self.assertTrue((self.PLUGIN / "assets/img/class-crests.webp").is_file())
        # Class switcher: crawlable links to the class pages, current one marked.
        self.assertIn("function hs_parses_graphs_class_nav( $current )", main)
        self.assertIn("home_url( '/vs-radar/' . $slug . '/' )", main)
        self.assertIn('aria-current="page"', main)
        self.assertIn("'yes' === $lock_class ? hs_parses_graphs_class_nav( $class ) : ''", main)
        self.assertIn('class="hs-vs-legend"', main)
        # Physics and circles scale with the canvas instead of assuming 750px.
        self.assertIn("Math.min(canvasWidth, canvasHeight) / 620", js)
        self.assertIn("48 * layoutScale", js)
        self.assertIn("* layoutScale;", js)
        self.assertIn("return canvasWidth > 520 || rank <= 6;", js)
        self.assertIn("strongestPartners(selectedNode).indexOf(nodeObj.name) !== -1", js)
        # Self-loops in Vicious data are not «connections».
        self.assertEqual(js.count("e.source !== e.target"), 3)
        self.assertIn("'Все колоды класса'", js)
        self.assertIn("к отчёту #", js)
        self.assertIn(".hs-vs-selected-card-details strong", css)
        self.assertNotIn("aspect-ratio: 4 / 5", css)

    def test_radar_index_cards_and_archetype_names(self) -> None:
        main = (self.PLUGIN / "hs-parses-graphs-wp.php").read_text(encoding="utf-8")
        js = (self.PLUGIN / "assets/js/vs-radar.js").read_text(encoding="utf-8")
        script = self.SCRIPT.read_text(encoding="utf-8")
        self.assertIn("add_shortcode( 'hs_vs_radar_index', 'hs_parses_render_vs_radar_index' );", main)
        self.assertIn("'content'         => '[hs_vs_radar_index]',", script)
        self.assertNotIn("$radar_intro", script)
        # Landing uses the deck-feed look at full width, not the dark board.
        css = (self.PLUGIN / "assets/css/graphs.css").read_text(encoding="utf-8")
        self.assertIn("update_post_meta( $radar_index, 'td_page', array( 'td_sidebar_position' => 'no_sidebar' ) );", script)
        self.assertIn("--hs-vi-stripe: linear-gradient(90deg, var(--hs-vi-gold) 0, var(--hs-vi-gold) 56px", css)
        self.assertIn('html[data-hs-theme="dark"] .hs-vs-index {', css)
        self.assertNotIn("hs-vs-index-steps", main)
        self.assertNotIn("hs-vs-index-steps", css)
        self.assertIn('class="hs-vs-index-open"', main)
        # Cards link to the class pages and list archetypes from the live dataset.
        self.assertIn("get_page_by_path( 'vs-radar/' . $slug, OBJECT, 'page' )", main)
        self.assertIn("hs_parses_graphs_radar_payload()", main)
        # Fallback names stay identical in PHP and JS.
        php_map = dict(re.findall(r"\t\t'([^']+(?:\\'[^']+)?)' => '([^']+(?:\\'[^']+)?)',", main))
        js_map = dict(re.findall(r"    '([^']+(?:\\'[^']+)?)': '([^']+(?:\\'[^']+)?)'", js))
        self.assertGreaterEqual(len(php_map), 8)
        for key in ("blood death knight", "zoo warlock", "pirate warrior"):
            self.assertIn(key, php_map)
            self.assertEqual(php_map[key], js_map[key])

    def test_every_class_gets_its_own_locked_page(self) -> None:
        src = self.SCRIPT.read_text(encoding="utf-8")
        slugs = re.findall(r"array\( '([a-z-]+)', '([A-Za-z]+)', '[^']+', '2025/12/[a-z_-]+\.jpg' \)", src)
        self.assertEqual(
            [s for s, _ in slugs],
            ["death-knight", "demon-hunter", "druid", "hunter", "mage", "paladin", "priest", "rogue", "shaman", "warlock", "warrior"],
        )
        self.assertIn('[hs_vs_radar_chart class="%s" lock_class="yes"]', src)
        self.assertIn('"vs-radar/$slug"', src)
        self.assertIn("'slug' => 'vicious-syndicate-radar'", src)

    def test_reruns_and_undo_touch_only_marked_pages(self) -> None:
        src = self.SCRIPT.read_text(encoding="utf-8")
        self.assertIn("$radar_marker = '_koloda_radar_page';", src)
        self.assertIn("was not created by this script", src)
        self.assertIn("'meta_key'    => $radar_marker", src)
        self.assertIn("meta_key = '_koloda_source_url'", src)

    def test_guides_submenu_is_added_once_and_undone(self) -> None:
        src = self.SCRIPT.read_text(encoding="utf-8")
        self.assertIn("$radar_menu_marker = '_koloda_radar_menu';", src)
        self.assertIn("Menu items already added; left as is.", src)
        self.assertIn("'menu-item-title'       => 'VS Радар',", src)
        self.assertIn("'menu-item-classes'     => 'hs-ico-grid',", src)
        self.assertNotIn("$add(", src)
        self.assertIn("array_merge( $radar_items, $radar_ids )", src)

    def test_footer_links_the_radar(self) -> None:
        footer = (ROOT / "wordpress/mu-plugins/hs-manacost-footer.php").read_text(encoding="utf-8")
        guides = footer[footer.index("'Мета-отчёт недели'"):footer.index("'Поля сражений'")]
        self.assertIn("array( 'VS Радар', '/vs-radar/' ),", guides)


class KolodaPluginsTest(unittest.TestCase):
    def test_both_table_syntaxes_keep_escaped_cells(self) -> None:
        for html in rendered_shortcodes()["tables"]:
            self.assertEqual([("Класс", "Маг"), ("Режим", "A &amp; B")],
                             re.findall(r'<th scope="row">(.*?)</th><td>(.*?)</td>', html))

    def test_locker_drops_koloda_home_redesign_and_defers_seo_to_indexpilot(self) -> None:
        main = (LOCKER / "simple-vip-locker.php").read_text(encoding="utf-8")
        seo = (LOCKER / "svl-seo.php").read_text(encoding="utf-8")
        pro = (LOCKER / "svl-pro.php").read_text(encoding="utf-8")

        self.assertNotIn("svl-home-redesign.php", main)
        self.assertFalse((LOCKER / "svl-home-redesign.php").exists())
        self.assertIn("add_shortcode('vip_locker'", main)
        self.assertIn("define('SVL_LOCK_CSS', 'assets/css/vip-lock.css');", main)
        for hook in ("svl_seo_emit_main", "svl_seo_filter_title", "svl_seo_filter_canonical", "svl_seo_register_image_sizes"):
            line = next(line for line in seo.splitlines() if f"'{hook}'" in line and "add_" in line)
            self.assertTrue(line.startswith("if (svl_seo_output_enabled())"), line)
        self.assertIn("if (svl_seo_output_enabled()) add_action('template_redirect', 'svl_pro_serve_sitemap');", pro)

    def test_locker_opens_shortcodes_ultimate_tabs_after_unlock(self) -> None:
        main = (LOCKER / "simple-vip-locker.php").read_text(encoding="utf-8")
        hook = main[main.index("function notifyThirdPartyPlugins(container)"):]
        self.assertIn("container.querySelectorAll('.su-tabs')", hook)
        self.assertIn("classList.add('su-tabs-pane-open')", hook)
        self.assertIn("classList.add('su-tabs-current')", hook)

    def test_locker_script_prints_only_where_a_locker_rendered(self) -> None:
        main = (LOCKER / "simple-vip-locker.php").read_text(encoding="utf-8")
        footer = main[main.index("function svl_footer_scripts()"):]
        self.assertLess(footer.index("empty($GLOBALS['svl_locker_rendered'])"), footer.index("<script"))
        render = main[main.index("function svl_render_locker("):main.index("function svl_footer_scripts()")]
        self.assertIn("$GLOBALS['svl_locker_rendered'] = true;", render)

    def test_untitled_decks_get_a_title(self) -> None:
        source = (ROOT / "ops/koloda-migration/import.php").read_text(encoding="utf-8")
        self.assertIn("? $deck['title'] : 'Колода'", source)

    def test_locker_icons_are_inline_and_sized(self) -> None:
        # Newspaper gives article images a 21px margin and the 4.0 shield had no size; 4.1 draws its
        # icons inline with width/height attributes and keeps the article's images untouched.
        main = (LOCKER / "simple-vip-locker.php").read_text(encoding="utf-8")
        render = main[main.index("function svl_render_locker("):main.index("function svl_footer_scripts()")]
        self.assertNotIn("<img", render)
        self.assertIn('width="%2$d" height="%2$d" viewBox="0 0 24 24"', main)
        css = (LOCKER / "assets/css/vip-lock.css").read_text(encoding="utf-8")
        self.assertNotIn(".svl-wrapper img", css)
        self.assertNotIn(".hero-section", css)

    def test_content_shortcodes_load_only_tables_and_polls(self) -> None:
        main = (SHORTCODES / "koloda-content-shortcodes.php").read_text(encoding="utf-8")
        tables = (SHORTCODES / "modules/tables/tables.php").read_text(encoding="utf-8")

        self.assertIn("modules/tables/tables.php", main)
        self.assertIn("modules/polls/polls.php", main)
        self.assertNotIn("banner", main.split("*/", 1)[1])
        self.assertIn("KHSH_PLUGIN_URL . '/font/2318-font.otf'", tables)
        self.assertTrue((SHORTCODES / "font/2318-font.otf").is_file())


if __name__ == "__main__":
    unittest.main()
