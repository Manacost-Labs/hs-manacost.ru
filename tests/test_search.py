"""Site search: text rules and ranking, safe front-end rendering, scoped styles, wiring."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-manacost-search"
JS = (PLUGIN / "search.js").read_text(encoding="utf-8")
CSS = (PLUGIN / "search.css").read_text(encoding="utf-8")
SCOPES = (
    ".hss", ".td-header-wrap .td-drop-down-search", "#td-mobile-nav .hss-host", "#td-aj-search-mob .hss",
    ".td-search-opened .td-search-wrap-mob .td-drop-down-search", "body .td-search-background",
)


class SearchTest(unittest.TestCase):
    def test_text_rules_and_ranking(self):
        result = subprocess.run(["php", "tests/fixtures/search_text.php"], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_rebuild_recovers_from_database_failures(self):
        for fault in ('read', 'replace', 'delete', 'post', 'prune', 'terms', 'category', 'hs_search_ready',
                      'cursor_read', 'hs_search_cursor'):
            with self.subTest(fault=fault):
                self.run_fixture(fault)

    def test_cached_draft_and_protected_posts_are_removed_even_after_errors(self):
        self.run_fixture('cached')

    def test_term_renames_refresh_all_labels(self):
        for count in (300, 301, 3000):
            with self.subTest(count=count):
                self.run_fixture('rename', str(count))

    def test_vocabulary_refresh_keeps_the_last_successful_build(self):
        self.run_fixture('vocabulary')

    def run_fixture(self, *args):
        result = subprocess.run(['php', 'tests/fixtures/search-failures.php', *args], cwd=ROOT,
                                capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), 'PASS')
        self.assertEqual(result.stderr, '')

    def test_script_builds_markup_without_html_strings(self):
        self.assertNotRegex(JS, r"\.innerHTML\s*=|insertAdjacentHTML|outerHTML\s*=|document\.write")
        node = subprocess.run(["node", "--check", str(PLUGIN / "search.js")], capture_output=True, text=True, timeout=15)
        self.assertEqual(node.returncode, 0, node.stderr)

    def test_script_and_api_agree_on_the_endpoint(self):
        api = (PLUGIN / "api.php").read_text(encoding="utf-8")
        self.assertIn("public const PATH       = '/wp-json/hs-search/v1/suggest';", api)
        self.assertIn("'/wp-json/hs-search/v1/suggest'", JS)

    def test_every_rule_is_scoped(self):
        css = re.sub(r"/\*.*?\*/", "", CSS, flags=re.S)
        for selector in re.findall(r"([^{}]+)\{", css):
            selector = selector.strip()
            if not selector or selector.startswith("@") or selector in ("from", "to"):
                continue
            for part in selector.split(","):
                self.assertTrue(part.strip().startswith(SCOPES), f"Unscoped rule: {part.strip()}")
        self.assertEqual(CSS.count("{"), CSS.count("}"))

    def test_motion_and_storage_are_safe(self):
        self.assertIn("@media (prefers-reduced-motion: reduce)", CSS)
        # Private windows and blocked storage throw: every access sits inside try/catch.
        for match in re.finditer(r"window\.localStorage", JS):
            before, after = JS[max(0, match.start() - 250):match.start()], JS[match.end():match.end() + 250]
            self.assertIn("try {", before)
            self.assertIn("catch", after)

    def test_phone_search_sheet_hides_the_page_like_the_menu_does(self):
        # The theme paints this layer with see-through site colours, so the field lay on top of the page text.
        rule = r"body \.td-%s-background::before \{\s*background: (linear-gradient\(.+\))(?: !important)?;\s*opacity: 1(?: !important)?;"
        menu = (ROOT / "wordpress/mu-plugins/hs-manacost-nav-menu/legacy.css").read_text(encoding="utf-8")
        sheets = [re.search(rule % name, css) for name, css in (("menu", menu), ("search", CSS))]
        self.assertTrue(all(sheets), "Both phone sheets need an opaque backdrop")
        self.assertEqual(sheets[0].group(1), sheets[1].group(1), "One backdrop for the menu and the search")
        self.assertNotIn("rgba", sheets[1].group(1))

    def test_early_path_runs_before_other_plugins_and_admin_loads_no_ui(self):
        loader = (ROOT / "wordpress/mu-plugins/hs-manacost-search.php").read_text(encoding="utf-8")
        self.assertLess(loader.index("HS_Search_Api::maybe_serve_early();"), loader.index("results.php"))
        self.assertGreater(loader.index("ui.php"), loader.index("if ( ! is_admin() )"))

    def test_theme_live_search_is_retired_through_the_trim_filter(self):
        trim = (ROOT / "wordpress/mu-plugins/hs-manacost-newspaper-trim.php").read_text(encoding="utf-8")
        ui = (PLUGIN / "ui.php").read_text(encoding="utf-8")
        self.assertIn("apply_filters( 'hs_manacost_newspaper_trim_script_ids', array( 'tdToTop-js' ) )", trim)
        self.assertIn("'tdAjaxSearch-js'", ui)


if __name__ == "__main__":
    unittest.main()
