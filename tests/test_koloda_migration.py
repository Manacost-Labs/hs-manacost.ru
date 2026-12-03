from __future__ import annotations

import json
import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
TRANSFORM = ROOT / "ops/koloda-migration/class-koloda-migration-transform.php"
LOCKER = ROOT / "wordpress/plugins/koloda-vip-locker"
SHORTCODES = ROOT / "wordpress/plugins/koloda-content-shortcodes"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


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


class KolodaPluginsTest(unittest.TestCase):
    def test_locker_drops_koloda_home_redesign_and_defers_seo_to_indexpilot(self) -> None:
        main = (LOCKER / "simple-vip-locker.php").read_text(encoding="utf-8")
        seo = (LOCKER / "svl-seo.php").read_text(encoding="utf-8")
        pro = (LOCKER / "svl-pro.php").read_text(encoding="utf-8")

        self.assertNotIn("svl-home-redesign.php", main)
        self.assertFalse((LOCKER / "svl-home-redesign.php").exists())
        self.assertIn("add_shortcode('vip_locker'", main)
        self.assertIn("assets/css/locker.css", main)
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

    def test_locker_icons_drop_theme_image_margin(self) -> None:
        css = (LOCKER / "assets/css/locker.css").read_text(encoding="utf-8")
        reset = css[css.index(".svl-wrapper .svl-paywall-heading-icon img,"):]
        for icon in ("svl-paywall-heading-icon", "svl-brand-icon", "svl-code-panel-icon", "svl-why-icon", "svl-social-proof-icon"):
            self.assertIn(f".svl-wrapper .{icon} img", reset)
        self.assertIn("margin: 0 !important;", reset)
        self.assertNotIn(".svl-wrapper img {", css)

    def test_locker_ui_assets_exist(self) -> None:
        main = (LOCKER / "simple-vip-locker.php").read_text(encoding="utf-8")
        for name in ("subscription-shield.svg", "telegram.svg", "subscribe-cta.png", "key-round.svg", "info.svg", "users-round.svg"):
            self.assertIn(name, main)
            self.assertTrue((LOCKER / "assets/img" / name).is_file(), name)
        css = (LOCKER / "assets/css/locker.css").read_text(encoding="utf-8")
        self.assertIn("--kh-wood-soft", css)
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
