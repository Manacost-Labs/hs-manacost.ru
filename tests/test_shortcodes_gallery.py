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

    def test_preview_writes_no_post_meta_or_options(self) -> None:
        serve = self.source[self.source.index("public static function serve()") :]
        self.assertLess(serve.index("self::read_only();"), serve.index("self::render("))
        self.assertLess(serve.index("wp_verify_nonce"), serve.index("self::read_only();"))
        read_only = self.source[self.source.index("private static function read_only()") :]
        for hook in ("'add_post_metadata', 'update_post_metadata', 'delete_post_metadata'", "add_filter( $hook, '__return_false', PHP_INT_MAX );",
                     "add_filter( 'pre_update_option', array( self::class, 'keep_option' ), PHP_INT_MAX, 3 );"):
            self.assertIn(hook, read_only)
        self.assertIn("preg_match( '/^_(?:site_)?transient_/', (string) $option ) ? $value : $old_value", self.source)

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
        # Paid text starts at the VIP shortcode or at the VIP plugin's Gutenberg block.
        self.assertIn("private const LOCK_MARKERS = array( '[vip_locker', 'wp:svl/locker' );", fixtures)
        self.assertIn("$at = stripos( $text, $marker );", fixtures)
        # The first restricted wrapper ends the public part, closed or not (no pairing to get wrong).
        public_part = fixtures[fixtures.index("public static function public_part("):]
        public_part = public_part[:public_part.index("\n\t}")]
        self.assertIn("if ( preg_match( '/\\[(?:' . $openers . ')(?![\\w-])/i', $text, $match, PREG_OFFSET_CAPTURE ) ) {", public_part)
        self.assertNotIn("get_shortcode_regex", public_part)
        self.assertIn("private const CACHE_KEY   = 'fixtures_v3';", fixtures)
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


class FailClosedTests(unittest.TestCase):
    """Only reviewed shortcodes run; everything else is described without running."""

    catalog = read(GALLERY / "class-mcs-gallery-catalog.php")

    def test_unreviewed_tags_are_static_with_the_reason(self) -> None:
        self.assertIn("public const UNREVIEWED = 'Ещё не проверен — показан без запуска.", self.catalog)
        build = self.catalog[self.catalog.index("private static function build(") :]
        build = build[: build.index("\n\t}\n")]
        self.assertIn("$spec    = self::fail_closed( self::spec( $tag, $key ), ! empty( $source['reviewed'] ) );", build)
        # The decision comes before the card is built, so no later step can make it live again.
        self.assertLess(build.index("self::fail_closed("), build.index("$entry   = array("))
        closed = self.catalog[self.catalog.index("private static function fail_closed(") :]
        closed = closed[: closed.index("\n\t}\n")]
        self.assertIn("if ( ! $reviewed && ! $source_reviewed ) {", closed)
        self.assertIn("$spec['mode']   = self::MODE_STATIC;", closed)
        self.assertIn("$spec['reason'] = self::UNREVIEWED;", closed)

    def test_only_catalog_entries_su_generator_and_reviewed_patterns_count_as_reviewed(self) -> None:
        spec = self.catalog[self.catalog.index("private static function spec(") :]
        spec = spec[: spec.index("\n\t}\n")]
        self.assertIn("return array( $data['tags'][ $tag ], true );", spec)
        self.assertIn("return array( MCS_Gallery_Su::spec( $tag, $su, $override ), true );", spec)
        self.assertIn("$reviewed           = ! empty( $pattern['reviewed'] );", spec)
        self.assertIn("return array( array(), false );", spec)

    def test_broad_patterns_and_third_party_sources_are_not_reviewed(self) -> None:
        reviewed = [pattern["match"] for pattern in CATALOG["patterns"] if pattern.get("reviewed")]
        for match in reviewed:
            # A reviewed pattern names one numbered family, not a whole plugin prefix.
            self.assertTrue(match.startswith("^") and match.endswith("\\d+$"), match)
        for broad in ("^td_block_", "^tdm_block_", "^vc_", "^indexpilot_"):
            pattern = next(pattern for pattern in CATALOG["patterns"] if pattern["match"] == broad)
            self.assertFalse(pattern.get("reviewed"), broad)
        self.assertEqual(
            sorted(key for key, source in CATALOG["sources"].items() if source.get("reviewed")),
            ["manacost-shortcodes"],
        )

    def test_preview_endpoint_refuses_what_the_card_does_not_run(self) -> None:
        preview = read(GALLERY / "class-mcs-gallery-preview.php")
        serve = preview[preview.index("public static function serve()") :]
        self.assertIn("MCS_Gallery_Catalog::entry( $tag )", serve)
        self.assertIn("self::fail( 403, 'Предпросмотр отключён', $entry['reason'] );", serve)
        self.assertLess(serve.index("MODE_STATIC === $entry['mode']"), serve.index("self::render("))

    def test_sandbox_comment_does_not_claim_script_isolation(self) -> None:
        script = read(GALLERY / "assets/gallery.js")
        self.assertIn("It does not isolate", script)
        self.assertNotIn("a preview cannot submit,", script)


class ReadOnlyPreconditionTests(unittest.TestCase):
    def test_arena_feed_runs_only_when_it_already_holds_decks(self) -> None:
        for tag in ("hs_arena_decks", "manacost_arena_decks"):
            self.assertEqual(CATALOG["tags"][tag].get("requires"), ["arena_feed"], tag)
        self.assertIn("arena_feed", CATALOG["missing"])
        fixtures = read(GALLERY / "class-mcs-gallery-fixtures.php")
        self.assertIn("'arena_feed'      => self::arena_feed_filled() ? '1' : '',", fixtures)
        catalog = read(GALLERY / "class-mcs-gallery-catalog.php")
        resolve = catalog[catalog.index("private static function resolve_example(") :]
        # The precondition is checked before a real usage can return the card as live.
        self.assertLess(resolve.index("foreach ( $requires as $name )"), resolve.index("$fixtures->real( $entry['tag'] )"))

    def test_every_requirement_has_a_reason(self) -> None:
        for section in ("tags", "su"):
            for tag, spec in CATALOG[section].items():
                for name in spec.get("requires", []):
                    self.assertIn(name, CATALOG["missing"], tag)


class PublicDataOnlyTests(unittest.TestCase):
    """Examples use only what every visitor already sees."""

    fixtures = read(GALLERY / "class-mcs-gallery-fixtures.php")

    def test_media_come_from_public_parts_of_published_items_only(self) -> None:
        # No site-wide «newest attachments» query: that picked other users' draft files.
        self.assertNotIn("attachment_ids(", self.fixtures)
        self.assertNotRegex(self.fixtures, r"'post_mime_type'\s*=>\s*\$mime")
        media = self.fixtures[self.fixtures.index("private static function public_media(") :]
        media = media[: media.index("\n\t}\n")]
        for source in ("self::inserted_ids( $content )", "self::featured_ids(", "self::linked_ids( $content )"):
            self.assertIn(source, media)
        self.assertIn("'post__in'               => $ids,", media)
        linked = self.fixtures[self.fixtures.index("private static function linked_ids(") :]
        self.assertIn("'post_parent__in'  => array_keys( $content ),", linked)
        self.assertIn("strpos( $content[ $file->post_parent ] ?? '', $path )", linked)
        # $content holds only published, password-free items, cut at the VIP lock.
        recent = self.fixtures[self.fixtures.index("private static function recent_content(") :]
        self.assertIn("'post_status'            => 'publish',", recent)
        self.assertIn("'has_password'           => false,", recent)
        self.assertIn("self::public_part( (string) $post->post_content )", recent)

    def test_hidden_and_archived_decks_are_never_used(self) -> None:
        feed = self.fixtures[self.fixtures.index("private static function feed_decks(") :]
        self.assertIn("array( '_hide_from_feed', '_hs_deck_archived' )", feed)
        latest = self.fixtures[self.fixtures.index("private static function latest_ids(") :]
        self.assertIn("$query['meta_query'] = self::feed_decks();", latest)
        self.assertIn("$hidden  = self::hidden_decks( $posts );", self.fixtures)

    def test_menu_is_one_the_theme_shows(self) -> None:
        self.assertIn("array_intersect_key( get_nav_menu_locations(), get_registered_nav_menus() )", self.fixtures)
        self.assertNotIn("wp_get_nav_menus()", self.fixtures)

    def test_restricted_su_wrappers_follow_the_prefix_and_cache_is_per_host(self) -> None:
        self.assertNotIn("'su_private'", self.fixtures)
        self.assertIn("su_get_shortcode_prefix()", self.fixtures)
        self.assertIn("RESTRICTED_SU = array( 'private', 'members', 'guests', 'conditional' );", self.fixtures)
        self.assertIn("md5( home_url( '/' ) . '|' . implode( ',', $real_tags ) )", self.fixtures)


class IntegrationSuiteTests(unittest.TestCase):
    def test_suite_runs_in_ci_and_make_integration(self) -> None:
        workflow = read(ROOT / ".github/workflows/quality.yml")
        self.assertIn("shortcodes-gallery", re.search(r"suite: \[(.+)\]", workflow).group(1).split(", "))
        self.assertIn("if: matrix.suite == 'shortcodes-gallery'\n        run: bash ops/integration/shortcodes-gallery.sh", workflow)
        self.assertIn(".artifacts/shortcodes-gallery/report.json", workflow)
        self.assertIn("@bash ops/integration/shortcodes-gallery.sh", read(ROOT / "Makefile"))

    def test_suite_renders_every_live_preview_and_compares_the_database(self) -> None:
        browser = read(ROOT / "tests/shortcodes-gallery/browser.mjs")
        self.assertNotIn("live.slice(0, 2)", browser)
        self.assertIn("[...section.querySelectorAll('.mcs-card[data-mode=\"live\"]')]", browser)
        self.assertIn("assertNoSecrets(await frame.content()", browser)
        self.assertIn("Нет доступа", browser)
        self.assertIn("mcs_unreviewed_probe", browser)
        runner = read(ROOT / "ops/integration/shortcodes-gallery.sh")
        # Warm-up (first-request plugin set-up, previews aborted) < before < every preview < after.
        order = [
            runner.index("playwright tests/shortcodes-gallery/warmup.mjs"),
            runner.index("snapshot.php > \"$out/before.json\""),
            runner.index("playwright tests/shortcodes-gallery/browser.mjs"),
            runner.index("snapshot.php > \"$out/after.json\""),
        ]
        self.assertEqual(order, sorted(order))
        self.assertIn("route => route.abort()", read(ROOT / "tests/shortcodes-gallery/warmup.mjs"))
        # Every write statement of a preview request fails the suite; the «seen» count proves the log works.
        fixture = read(ROOT / "tests/shortcodes-gallery/fixture-plugin.php")
        self.assertIn("'query',", fixture)
        self.assertIn("(?:INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)", fixture)
        self.assertIn("MCS-PREVIEW-SEEN", fixture)
        self.assertIn('raise SystemExit("A preview wrote to the database:', runner)
        self.assertIn('if seen < len(report["previews"]):', runner)
        snapshot = read(ROOT / "tests/shortcodes-gallery/snapshot.php")
        self.assertIn("NOT LIKE '\\\\_transient\\\\_%'", snapshot)
        self.assertIn("COUNT(*) FROM {$wpdb->postmeta}", snapshot)
        self.assertIn("MAX(ID) FROM {$wpdb->posts}", snapshot)
        setup = read(ROOT / "tests/shortcodes-gallery/setup.php")
        for marker in ("'draft'", "'future'", "'private'", "mcs-embargo-paid", "'_hide_from_feed', '1'", "'role'       => 'subscriber'", "'role'       => 'author'"):
            self.assertIn(marker, setup)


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
