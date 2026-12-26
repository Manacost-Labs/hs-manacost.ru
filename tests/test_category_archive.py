"""Category pages plugin: data rules, escaped markup, assets and template hook."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-manacost-category-archive"
CLASSES = ("deathknight", "demonhunter", "druid", "hunter", "mage", "paladin", "priest", "rogue", "shaman", "warlock", "warrior")


class CategoryArchiveTest(unittest.TestCase):
    def test_data_and_markup(self):
        result = subprocess.run(
            ["php", "tests/fixtures/category-archive.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_top_decks_pages(self):
        result = subprocess.run(
            ["php", "tests/fixtures/top-decks.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        for name in CLASSES:
            self.assertTrue((PLUGIN / "art" / f"card-{name}.webp").is_file(), name)

    def test_script_parses_and_stays_on_site(self):
        script = PLUGIN / "category-archive.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertEqual(source.count("fetch("), 1)
        self.assertIn("credentials: 'same-origin'", source)
        for forbidden in ("innerHTML", "eval(", "localStorage", "http://", "https://"):
            self.assertNotIn(forbidden, source)

    def test_prefetch_requires_intent_and_shares_click_request(self):
        script = PLUGIN / "category-archive.js"
        harness = r"""
const assert = require('node:assert/strict');
const requests = [];
const events = {};
const button = {
    hidden: true,
    closest: selector => selector === '.hs-cat-more__btn' ? button : null,
    getAttribute: name => name === 'data-next' ? '/category/news/page/2/' : null,
};
global.document = {
    readyState: 'complete',
    documentElement: {classList: {remove() {}}},
    querySelector: selector => selector === '[data-hs-cat-list]' ? {} : button,
    addEventListener: (type, handler) => events[type] = handler,
};
global.window = {
    location: {href: 'https://example.test/category/news/', origin: 'https://example.test'},
    history: {pushState() {}, replaceState() {}},
    URL, Promise, DOMParser: class {},
    requestIdleCallback: fn => fn(),
    addEventListener() {},
    fetch(url) { requests.push(url); return new Promise(() => {}); },
};
Object.defineProperty(global, 'navigator', {value: {connection: {}}});
require(process.argv[1]);
assert.equal(button.hidden, false);
assert.deepEqual(requests, []);
events.focusin({target: button});
assert.deepEqual(requests, ['https://example.test/category/news/page/2/']);
events.click({target: button});
assert.equal(requests.length, 1);
"""
        subprocess.run(["node", "-e", harness, str(script)], check=True, timeout=10)

    def test_styles_are_scoped(self):
        css = (PLUGIN / "category-archive.css").read_text(encoding="utf-8")
        body = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        body = re.sub(r"@[^{]+\{", "", body)
        for selector in re.findall(r"([^{}@]+)\{", body):
            for part in selector.split(","):
                part = part.strip()
                if not part or part.startswith(("from", "to")) or re.match(r"^\d", part):
                    continue
                self.assertTrue(part.startswith((".hs-cat", ".hs-cat-body")), f"Unscoped rule: {part}")

    def test_template_runs_after_tagdiv_and_has_kill_switch(self):
        source = (PLUGIN / "archive.php").read_text(encoding="utf-8")
        self.assertIn("add_filter( 'template_include', array( self::class, 'template' ), 100 )", source)
        self.assertIn("HS_CATEGORY_ARCHIVE_DISABLED", source)
        self.assertIn("if ( ! self::is_request() && ! HS_Category_Archive_Hubs::is_request() && ! HS_Category_Archive_Top_Decks::is_request() )", source)
        hubs = (PLUGIN / "hubs.php").read_text(encoding="utf-8")
        self.assertIn("add_filter( 'template_include', array( self::class, 'template' ), 100 )", hubs)
        self.assertIn("DISABLE_OPTION", hubs)
        self.assertIn("set_404()", hubs)
        hub_template = (PLUGIN / "hub-template.php").read_text(encoding="utf-8")
        for call in ("get_header();", "get_sidebar();", "get_footer();"):
            self.assertIn(call, hub_template)
        top = (PLUGIN / "top-decks.php").read_text(encoding="utf-8")
        self.assertIn("add_filter( 'template_include', array( self::class, 'template' ), 100 )", top)
        # Rating redirects run before redirect_canonical guesses a random post for the removed pages.
        self.assertIn("add_action( 'template_redirect', array( self::class, 'redirect_rating' ), 1 )", top)
        self.assertIn("DISABLE_OPTION = 'hs_top_decks_disabled'", top)
        top_template = (PLUGIN / "top-decks-template.php").read_text(encoding="utf-8")
        for call in ("get_header();", "get_footer();", "do_shortcode(", "td-pb-span12"):
            self.assertIn(call, top_template)
        # Owner decision 2026-12-02: the top-decks pages have no sidebar.
        self.assertNotIn("get_sidebar", top_template)
        template = (PLUGIN / "template.php").read_text(encoding="utf-8")
        for call in ("get_header();", "get_sidebar();", "get_footer();"):
            self.assertIn(call, template)
        # Tag pages share the template without bottom SEO link blocks.
        self.assertIn("( is_category() || is_tag() ) && ! is_feed()", source)
        self.assertIn("add_action( 'set_object_terms', array( self::class, 'forget_terms' ), 10, 6 )", source)
        self.assertIn("add_action( 'deleted_term_relationships', array( self::class, 'forget_removed_terms' ), 10, 3 )", source)
        self.assertNotIn("hs-cat-beginner", template)
        self.assertNotIn("battlegrounds_links", template)

    def test_tag_search_meta_hooks(self):
        loader = (ROOT / "wordpress/mu-plugins/hs-manacost-category-archive.php").read_text(encoding="utf-8")
        self.assertIn("require_once __DIR__ . '/hs-manacost-category-archive/seo.php';", loader)
        # Search meta does not depend on the template kill switch, which only HS_Category_Archive::register() checks.
        self.assertIn("\nHS_Category_Archive_Seo::register();\n", loader)
        seo = (PLUGIN / "seo.php").read_text(encoding="utf-8")
        self.assertIn("add_action( 'indexpilot_register_variables', array( self::class, 'variables' ) );", seo)
        # IndexPilot calls the robots filter with the page context for the robots meta and for every sitemap entry.
        self.assertIn("add_filter( 'indexpilot_robots', array( self::class, 'robots' ), 20, 2 );", seo)
        self.assertNotIn("HS_CATEGORY_ARCHIVE_DISABLED", seo)
        # The tag templates in IndexPilot refer to these variable names (docs/runbooks/tag-pages-seo.md).
        runbook = (ROOT / "docs/runbooks/tag-pages-seo.md").read_text(encoding="utf-8")
        for name in ("hs_tag_topics", "hs_tag_summary"):
            self.assertIn(f"'{name}'", seo)
            self.assertIn(f"%{name}%", runbook)

    def test_bundled_assets(self):
        for name in CLASSES:
            self.assertTrue((PLUGIN / "art" / f"class-{name}.webp").is_file(), name)
            self.assertTrue((PLUGIN / "crests" / f"{name}.webp").is_file(), name)
        for name in ("heroes-838", "heroes-1676", "battlegrounds-820", "battlegrounds-1640"):
            self.assertTrue((PLUGIN / "art" / f"{name}.webp").is_file(), name)
        archive = (PLUGIN / "archive.php").read_text(encoding="utf-8")
        block = archive[archive.index("public const ARTS"):archive.index(");", archive.index("public const ARTS"))]
        keys = re.findall(r"'([a-z-]+)'\s*=>\s*array", block)
        self.assertGreaterEqual(len(keys), 20)
        for key in keys:
            for size in ("700", "1400"):
                self.assertTrue((PLUGIN / "art" / f"{key}-{size}.webp").is_file(), f"{key}-{size}")
        total = sum(p.stat().st_size for p in (PLUGIN / "art").iterdir())
        self.assertLess(total, 2_600_000)


if __name__ == "__main__":
    unittest.main()
