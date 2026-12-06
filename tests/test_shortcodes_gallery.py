"""Static contract of «Шорткоды → Все шорткоды» (manacost-shortcodes gallery).

The browser suite (ops/integration/shortcodes-gallery.sh) proves the behaviour in WordPress;
these checks keep the safety rules from being edited away unnoticed.
"""

import json
import re
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/plugins/manacost-shortcodes"
GALLERY = PLUGIN / "gallery"
CATALOG = json.loads((GALLERY / "catalog.json").read_text(encoding="utf-8"))


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8")


class PreviewEndpointTests(unittest.TestCase):
    source = read(GALLERY / "class-mcs-gallery-preview.php")

    def test_preview_requires_edit_posts_and_a_nonce(self) -> None:
        self.assertIn("public const CAPABILITY   = 'edit_posts';", self.source)
        self.assertIn("current_user_can( self::CAPABILITY )", self.source)
        self.assertIn("is_user_logged_in()", self.source)
        self.assertIn("wp_verify_nonce( $nonce, self::NONCE_ACTION )", self.source)
        # Capability first, nonce second, rendering only after both.
        serve = self.source[self.source.index("public static function serve()") :]
        self.assertLess(serve.index("current_user_can"), serve.index("wp_verify_nonce"))
        self.assertLess(serve.index("wp_verify_nonce"), serve.index("self::render("))

    def test_preview_is_never_cached_or_indexed(self) -> None:
        for marker in (
            "nocache_headers()",
            "Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private",
            "X-Robots-Tag: noindex, nofollow",
            "'wp_robots', 'wp_robots_no_robots'",
            "'DONOTCACHEPAGE', 'DONOTROCKETOPTIMIZE', 'DONOTMINIFY', 'DONOTCDN'",
            "'perfmatters_allow_buffer', '__return_false'",
            "'show_admin_bar', '__return_false'",
            "'wp_speculation_rules_configuration', '__return_null'",
            "frame-ancestors 'self'",
            "form-action 'none'",
        ):
            self.assertIn(marker, self.source)
        # Headers go out for denied requests too: send_headers() runs before every check.
        serve = self.source[self.source.index("public static function serve()") :]
        self.assertLess(serve.index("self::send_headers()"), serve.index("current_user_can"))

    def test_preview_route_is_front_end_only_and_first(self) -> None:
        self.assertRegex(self.source, r"if \( is_admin\(\) \|\| wp_doing_ajax\(\) \|\| ! isset\( \$_GET\[ self::QUERY_VAR \] \) \)")
        self.assertIn("add_action( 'template_redirect', array( self::class, 'serve' ), PHP_INT_MIN );", self.source)

    def test_static_cards_are_refused_and_trackers_muted(self) -> None:
        self.assertIn("MCS_Gallery_Catalog::MODE_STATIC === $entry['mode']", self.source)
        for callback in ("Manacost_Plausible_Analytics", "manacost_render_umami_tracker", "Manacost_Web_Vitals", "Manacost_Rsya_Inline_Banner", "ai_\\w+", "hs_manacost_pwa_", "td_header_analytics_code"):
            self.assertIn(callback, self.source)
        self.assertIn("ob_start( array( self::class, 'strip_trackers' ) )", self.source)

    def test_guard_stops_writing_requests_before_other_scripts(self) -> None:
        document = self.source[self.source.index("private static function document(") :]
        self.assertLess(document.index("mcs-preview-guard"), document.index("wp_head()"))
        guard = self.source[self.source.index("private static function guard_script()") :]
        self.assertIn("GET|HEAD|OPTIONS", guard)
        self.assertIn("sendBeacon", guard)
        self.assertIn("XMLHttpRequest", guard)

    def test_virtual_page_has_no_real_post_id(self) -> None:
        self.assertIn("'ID'                    => 0,", self.source)
        self.assertIn("$wp_query->queried_object_id = 0;", self.source)

    def test_errors_stay_inside_one_preview(self) -> None:
        self.assertIn("catch ( Throwable $error )", self.source)
        gallery = read(GALLERY / "assets/gallery.js")
        self.assertIn("LOAD_GRACE", gallery)
        self.assertIn("READY_TIMEOUT", gallery)
        self.assertIn("showError", gallery)


class CatalogSafetyTests(unittest.TestCase):
    # Shortcodes that show ads, record events, fetch external URLs or include files.
    MUST_BE_STATIC_TAGS = {
        "hs_ad", "manacost_rsya", "adinserter", "ADINSERTER", "td_block_ad_box", "hs_deck_archetype",
        "embed", "vc_widget_sidebar", "td_block_weather", "td_block_exchange", "td_block_instagram",
        "td_block_video_youtube", "dlm_no_access", "indexpilot_author_summary",
    }
    MUST_BE_STATIC_SU = {"feed", "csv_table", "template", "meta"}

    def test_unsafe_shortcodes_are_static_with_a_reason(self) -> None:
        for tag in self.MUST_BE_STATIC_TAGS:
            spec = CATALOG["tags"][tag]
            self.assertEqual(spec.get("mode"), "static", tag)
        for shortcode in self.MUST_BE_STATIC_SU:
            self.assertEqual(CATALOG["su"][shortcode].get("mode"), "static", shortcode)
        for section in ("tags", "su"):
            for tag, spec in CATALOG[section].items():
                if spec.get("mode") == "static":
                    self.assertGreater(len(spec.get("reason", "")), 20, f"{tag}: static without a reason")
                self.assertIn(spec.get("mode", "live"), ("live", "static"), tag)

    def test_vip_and_feed_examples_carry_no_paid_content_or_ads(self) -> None:
        vip = CATALOG["tags"]["vip_locker"]["example"]
        self.assertIn('code="demo-preview"', vip)
        self.assertIn("Демонстрационный текст", vip)
        self.assertIn('ads="0"', CATALOG["tags"]["hs_decks"]["example"])
        fixtures = read(GALLERY / "class-mcs-gallery-fixtures.php")
        self.assertIn("stripos( $text, '[vip_locker' )", fixtures)
        self.assertIn("'has_password'           => false", fixtures)

    def test_every_placeholder_has_a_missing_text(self) -> None:
        texts = json.dumps(CATALOG, ensure_ascii=False)
        used = set(re.findall(r"\{([a-z_]+)\}", texts)) - {"tag"}
        self.assertTrue(used, "no placeholders found")
        self.assertEqual(sorted(used - set(CATALOG["missing"])), [])

    def test_groups_sources_and_patterns_are_consistent(self) -> None:
        groups = set(CATALOG["groups"])
        self.assertIn("other", groups)
        for key, source in CATALOG["sources"].items():
            self.assertIn(source["group"], groups, key)
        for pattern in CATALOG["patterns"]:
            re.compile(pattern["match"])
        for tag, spec in CATALOG["tags"].items():
            self.assertTrue(spec.get("desc"), f"{tag}: no description")
            self.assertIn("[", spec.get("example", "["), tag)

    def test_unknown_shortcodes_appear_automatically(self) -> None:
        catalog = read(GALLERY / "class-mcs-gallery-catalog.php")
        self.assertIn("foreach ( array_keys( (array) $shortcode_tags ) as $index => $tag )", catalog)
        self.assertIn("Описания пока нет", catalog)


class AdminScreenTests(unittest.TestCase):
    def test_gallery_is_for_writers_and_settings_for_administrators(self) -> None:
        gallery = read(PLUGIN / "admin/class-shortcodes-ultimate-admin-gallery.php")
        top = read(PLUGIN / "admin/class-shortcodes-ultimate-admin-top-level.php")
        settings = read(PLUGIN / "admin/class-shortcodes-ultimate-admin-settings.php")
        self.assertIn("return MCS_Gallery_Preview::CAPABILITY;", gallery)
        self.assertIn("Shortcodes_Ultimate_Admin_Gallery::capability()", top)
        self.assertIn("rtrim( $this->plugin_prefix, '-_' )", top)
        self.assertIn("$this->get_capability()", settings)
        self.assertIn("$this->capability            = 'manage_options';", read(PLUGIN / "admin/class-shortcodes-ultimate-admin.php"))
        self.assertIn("is_component_page()", gallery)

    def test_page_renders_no_shortcode_and_previews_load_lazily(self) -> None:
        template = read(PLUGIN / "admin/partials/pages/gallery.php")
        self.assertNotIn("do_shortcode", template)
        self.assertIn("data-src=", template)
        self.assertNotIn("<iframe", template)
        script = read(GALLERY / "assets/gallery.js")
        self.assertIn("IntersectionObserver", script)
        self.assertIn("concurrency", script)
        sandbox = re.search(r"setAttribute\('sandbox', '([^']*)'\)", script)
        self.assertIsNotNone(sandbox)
        self.assertEqual(sandbox.group(1), "allow-scripts allow-same-origin")
        self.assertNotIn("innerHTML", script)
        self.assertIn("event.origin", script)

    def test_ui_is_russian_and_accessible(self) -> None:
        template = read(PLUGIN / "admin/partials/pages/gallery.php")
        for text in ("Шорткоды сайта", "Поиск", "Группа", "Сбросить", "Копировать", "Повторить анимацию", "Открыть отдельно", "Без предпросмотра"):
            self.assertIn(text, template)
        self.assertIn('aria-live="polite"', template)
        self.assertIn('<label for="mcs-search">', template)
        css = read(GALLERY / "assets/gallery.css")
        self.assertIn(":focus-visible", css)
        self.assertIn("@media (max-width: 782px)", css)
        self.assertIn("#e9c46a", css)
        self.assertIn("#072035", css)
        self.assertNotRegex(css, r"border-radius:\s*(?:999|[1-9]\d)px", "no pill shapes")
        self.assertNotIn("gradient", css)
        self.assertNotIn("box-shadow", css)


class VersionTests(unittest.TestCase):
    def test_plugin_version_is_bumped_everywhere(self) -> None:
        main = read(PLUGIN / "manacost-shortcodes.php")
        version = re.search(r"^ \* Version: (\S+)$", main, re.M).group(1)
        self.assertEqual(version, "1.2.0")
        self.assertIn(f"define( 'MCS_VERSION', '{version}' );", main)
        inventory = json.loads(read(ROOT / "config/wordpress-plugins.json"))
        entries = inventory["plugins"] if isinstance(inventory, dict) else inventory
        self.assertIn({"slug": "manacost-shortcodes", "status": "active", "version": version, "origin": "custom"}, entries)
        self.assertIn(f'"slug": "manacost-shortcodes", "version": "{version}"', read(ROOT / "config/plugins.json"))


if __name__ == "__main__":
    unittest.main()
