"""Static checks for the «Колоды» and «Настройки» menu cleanup and the deck list table.

The browser scenario is tests/admin-menus/browser.mjs (ops/integration/admin-menus.sh).
"""

import re
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
DECKS = ROOT / "wordpress/plugins/wp-manacost-decks_old"
DASHBOARD = DECKS / "includes/class-admin-dashboard.php"
TITLE_MONITOR = DECKS / "includes/class-english-title-monitor.php"
MANAGER = DECKS / "hs-deck-manager/hs-decks-manager.php"
LIST_TABLE = DECKS / "includes/class-deck-list-table.php"
LIST_JS = DECKS / "assets/js/hs-decks-list.js"
LIST_CSS = DECKS / "assets/css/hs-decks-admin.css"
HUB_LOADER = ROOT / "wordpress/mu-plugins/hs-admin-settings-hub.php"
HUB_DIR = ROOT / "wordpress/mu-plugins/hs-admin-settings-hub"

HIDDEN_DECK_SLUGS = (
    "unified-hs-settings",
    "unified-hs-stats",
    "unified-hs-archetypes",
    "unified-hs-logs",
    "unified-hs-stats-import",
    "unified-hs-activity",
    "hs-decks-english-titles",
    "hs-decks-help",
    "hs-decks-about",
    "hs-decks-announcement",
    "hs-decks-layout",
    "hs-decks-tags",
)


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8")


def css_selectors(css: str) -> list[str]:
    """Every selector of every rule, at-rule preludes excluded."""
    css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
    selectors = []
    for prelude in re.findall(r"(?:^|[{};])\s*([^{};]+?)\s*\{", css):
        if not prelude.startswith("@"):
            selectors.extend(part.strip() for part in prelude.split(",") if part.strip())
    return selectors


class DeckMenuTests(unittest.TestCase):
    def test_menu_keeps_four_items_with_stable_slugs(self) -> None:
        dashboard = read(DASHBOARD)
        source = dashboard[dashboard.index("public function add_admin_menu()") : dashboard.index("public static function service_pages()")]
        self.assertIn("'Список колод',\n            'Список колод',", source)
        self.assertNotIn("Колоды HS", source)
        for slug in ("unified-hs-plugins", "edit.php?post_type=hs_deck", "post-new.php?post_type=hs_deck", "unified-hs-shortcodes"):
            self.assertIn(f"'{slug}'", source)

    def test_hidden_pages_stay_registered_and_are_only_removed_from_the_printed_menu(self) -> None:
        source = read(DASHBOARD) + read(TITLE_MONITOR) + read(MANAGER)
        registered = set(re.findall(r"add_submenu_page\(\s*'[^']+',\s*'[^']*',\s*'[^']*',\s*[^,]+,\s*'([^']+)'", source))
        for slug in HIDDEN_DECK_SLUGS:
            self.assertIn(slug, registered, f"{slug} must stay registered so its URL, capability and handlers keep working")

        dashboard = read(DASHBOARD)
        service = dashboard[dashboard.index("public static function service_pages()") : dashboard.index("private static function is_service_page()")]
        self.assertEqual(sorted(re.findall(r"\$page\('([^']+)'", service)), sorted(HIDDEN_DECK_SLUGS))
        # Removal at admin_head: after the access check and page title, before the menu is printed.
        self.assertIn("add_action('admin_head', array($this, 'hide_service_pages_from_menu'))", dashboard)
        # Only users who can open «Главная» (and its «Служебные страницы») lose the entries from the menu.
        hide = dashboard[dashboard.index("public function hide_service_pages_from_menu()"):]
        hide = hide[:hide.index("remove_submenu_page")]
        self.assertIn("if (!current_user_can(Unified_HS_Capabilities::CAP_MANAGE_DECKS)) {", hide)
        self.assertNotRegex(dashboard, r"add_action\('admin_menu',[^;]*hide_service_pages")
        self.assertIn("add_filter('parent_file'", dashboard)
        self.assertIn("add_filter('submenu_file'", dashboard)
        # The «Служебные страницы» block shows only pages the user can open.
        self.assertIn("current_user_can($page['capability'])", dashboard)

    def test_cron_and_handlers_of_hidden_pages_are_untouched(self) -> None:
        monitor = read(TITLE_MONITOR)
        self.assertIn("add_action(self::CRON_HOOK, array(__CLASS__, 'run_hourly_check'))", monitor)
        self.assertIn("admin_post_unified_hs_scan_english_titles", monitor)
        self.assertIn("admin_post_unified_hs_stats_template", read(DASHBOARD))


class DeckListTableTests(unittest.TestCase):
    def test_columns_moved_out_of_the_legacy_manager(self) -> None:
        manager = read(MANAGER)
        self.assertNotIn("function add_shortcode_column", manager)
        self.assertNotIn("function render_shortcode_column", manager)
        self.assertNotIn("manage_hs_deck_posts_columns", manager)
        loader = read(DECKS / "unified-hs-plugins.php")
        # Loaded for admin-ajax too: Quick Edit re-renders the saved row.
        self.assertRegex(loader, r"if \(is_admin\(\)\) \{\s*//[^\n]*\n\s*require_once UNIFIED_HS_PLUGINS_DIR \. 'includes/class-deck-list-table.php';")

    def test_one_column_per_question_and_merged_duplicates(self) -> None:
        source = read(LIST_TABLE)
        for label in ("'Статус'", "'Класс и архетип'", "'Стример'", "'Статистика'", "'Шорткод'"):
            self.assertEqual(source.count(label), 1, label)
        self.assertIn("array('deck_class', 'deck_mode', 'deck_archetype', 'deck_streamer')", source)
        for legacy in ("'deck_author'", "'engagement'", "'last_updated'"):
            self.assertIn(legacy, source[source.index("$legacy = array(") : source.index("$result = array();")])
        self.assertIn("post_date_column_time", source)

    def test_row_actions_keep_everyday_ones_and_fold_the_rest(self) -> None:
        source = read(LIST_TABLE)
        primary = source[source.index("const PRIMARY_ACTIONS") : source.index(");", source.index("const PRIMARY_ACTIONS"))]
        for key in ("'edit'", "'inline hide-if-no-js'", "'trash'", "'view'", "'hs_archive_deck'", "'hs_restore_deck'"):
            self.assertIn(key, primary)
        self.assertIn("add_filter('post_row_actions', array(__CLASS__, 'compact_row_actions'), 1000, 2)", source)
        self.assertIn('aria-expanded="false" aria-controls=', source)
        self.assertIn("$post->post_type !== self::POST_TYPE", source)

    def test_no_per_row_queries(self) -> None:
        source = read(LIST_TABLE)
        for forbidden in ("$wpdb", "new WP_Query", "get_posts(", "get_terms(", "new WP_Term_Query"):
            self.assertNotIn(forbidden, source)

    def test_script_is_delegated_and_accessible(self) -> None:
        script = read(LIST_JS)
        self.assertIn("document.addEventListener('click'", script)
        self.assertIn("'Escape'", script)
        self.assertIn("aria-live", script)
        self.assertNotIn("innerHTML", script)

    def test_widths_are_scoped_and_template_badges_are_gone(self) -> None:
        css = read(LIST_CSS)
        self.assertIn("@media screen and (min-width: 783px)", css)
        self.assertIn("@media screen and (min-width: 1280px)", css)
        self.assertIn(":where(thead th.manage-column:not(.column-title):not(.check-column))", css)
        self.assertNotIn("hs-admin-badge", css)
        self.assertNotIn("border-radius: 999px", css)
        for selector in css_selectors(css):
            self.assertTrue(
                selector.startswith((".post-type-hs_deck", ".hs-deck", ".js .hs-deck", ".no-js .hs-deck", ".no-js .row-actions .hs-deck", ".row-actions .hs-deck", "tr.hs-deck")),
                f"unscoped selector {selector!r}",
            )


class SettingsHubTests(unittest.TestCase):
    def test_hub_is_built_late_from_the_registered_submenu(self) -> None:
        source = read(HUB_DIR / "class-hs-admin-settings-hub.php")
        self.assertIn("add_action( 'admin_menu', array( self::class, 'collect' ), PHP_INT_MAX )", source)
        self.assertIn("$submenu[ self::PARENT ]", source)
        self.assertIn("current_user_can( (string) $item[1] )", source)
        self.assertIn("add_action( 'admin_head', array( self::class, 'hide_moved_items' ) )", source)
        self.assertIn("remove_submenu_page( self::PARENT, $card['slug'] )", source)
        self.assertIn("add_filter( 'submenu_file'", source)
        self.assertIn("'hs-site-services'", source)
        # The plugin pages keep their own registration and URL.
        self.assertNotIn("add_options_page( $", source)
        self.assertIn("self::PARENT . '?page=' . rawurlencode( $slug )", source)
        for core in ("options-general.php", "options-writing.php", "options-reading.php", "options-discussion.php", "options-media.php", "options-permalink.php", "options-privacy.php"):
            self.assertIn(f"'{core}'", source)

    def test_catalog_explains_every_production_settings_page(self) -> None:
        catalog = read(HUB_DIR / "class-hs-admin-settings-hub-catalog.php")
        for slug in ("wprocket", "perfmatters", "redis-cache", "cloudflare", "ad-inserter.php", "adstxt-settings", "app-adstxt-settings", "tinymce-advanced", "cyr-to-lat", "hs-smart-tooltip", "manacost-arena-feed"):
            self.assertRegex(catalog, rf"'{re.escape(slug)}'\s*=> array\( '(speed|ads|editor|site)', '[^']{{20,}}' \)")
        for group in ("Скорость и кеш", "Реклама", "Редактор и тексты", "Сайт", "Другие настройки"):
            self.assertIn(group, catalog)
        self.assertIn("Настройки плагина «%s».", catalog)

    def test_hub_is_admin_only_and_screen_scoped(self) -> None:
        loader = read(HUB_LOADER)
        self.assertIn("if ( is_admin() )", loader)
        source = read(HUB_DIR / "class-hs-admin-settings-hub.php")
        self.assertIn("self::$hook_suffix !== $hook_suffix", source)
        self.assertNotIn("wp_enqueue_scripts", source)
        css = read(HUB_DIR / "hub.css")
        self.assertNotIn("box-shadow: 0 ", css)
        self.assertNotIn("999px", css)
        self.assertIn(":focus-within", css)
        for selector in css_selectors(css):
            self.assertTrue(selector.startswith(".hs-settings-hub"), selector)

    def test_impact_map_owns_the_new_paths(self) -> None:
        impact = read(ROOT / "config/change-impact-map.json")
        for pattern in ("wordpress/mu-plugins/hs-admin-settings-hub.php", "wordpress/mu-plugins/hs-admin-settings-hub/**", "tests/admin-menus/**", "ops/integration/admin-menus.sh"):
            self.assertIn(f'"{pattern}"', impact)


if __name__ == "__main__":
    unittest.main()
