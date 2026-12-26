"""Card library: provider validation, chunked import, routing, markup, SEO and scoped assets."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-card-library"


class CardLibraryTest(unittest.TestCase):
    def test_class_snapshot_batch(self):
        result = subprocess.run(
            ["php", "tests/audit-snapshot.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "Snapshot batch OK")
        self.assertEqual(result.stderr, "")

    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/card-library.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=120,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_css_is_scoped(self):
        css = (PLUGIN / "library.css").read_text(encoding="utf-8")
        css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        css = css.removeprefix('@charset "UTF-8";')  # encoding declaration, not a rule
        # Animations are named in the library's namespace; their from/to blocks are not selectors.
        for name in re.findall(r"@keyframes\s+([\w-]+)", css):
            self.assertTrue(name.startswith("hscl-"), name)
        css = re.sub(r"@keyframes[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}", "", css)
        self.assertNotIn("@font-face", css)
        # The owner rejects gradients, pills and glossy fills.
        self.assertNotIn("gradient(", css)
        self.assertIsNone(re.search(r"border-radius:\s*(?:[5-9]|\d{2,})", css), "Corners stay at 4px or less")
        # The comparison overlay has its own 10px panel radius, separate from the grid.
        self.assertIn("--cp-radius: 10px;", css)
        for selector, rules in re.findall(r"([^{}]+)\{([^{}]*)\}", css):
            if "--cp-radius" in rules:
                self.assertTrue(selector.strip().startswith("#hs-card-library .hscl-compare"))
        self.assertNotIn("box-shadow", css)
        self.assertIn("motion: reduce", css)
        for block in re.findall(r"([^{}]+)\{", css):
            selector = block.strip()
            if selector.startswith(("@media", "@container", "@supports")):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                part = part.strip()
                self.assertTrue(
                    part.startswith(("#hs-card-library", 'html[data-hs-theme="dark"] #hs-card-library', ".hscl-js #hs-card-library",
                                     'html[data-hscl-busy="page"] #hs-card-library'))
                    or part in (".hscl-root", ".hscl-root > :first-child", ".hscl-root h1:focus", ".hscl-sr", ".hs-card-library-page #td-outer-wrap",
                                ".hs-card-library-page .hs-cat .hs-cat-head__stats li:nth-child(n+3)"),
                    f"Unscoped rule: {part[:80]}",
                )

    def test_script(self):
        script = PLUGIN / "library.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        for forbidden in ("innerHTML", "insertAdjacentHTML", "eval(", "XMLHttpRequest", "scrollRestoration"):
            self.assertNotIn(forbidden, source)
        self.assertIn("data-default", source)
        # Filters swap the list without a reload: only same-origin library pages are fetched, parsed inertly.
        self.assertEqual(source.count('localStorage'), 5)
        self.assertIn("var hintsKey = 'hscl-minion-hints'", source)
        self.assertIn("localStorage.getItem(hintsKey) !== 'off'", source)
        self.assertIn("localStorage.setItem(hintsKey, hints ? 'on' : 'off')", source)
        self.assertIn("localStorage.setItem('hscl-decks-view-v2', view)", source)
        self.assertIn("localStorage.getItem('hscl-decks-view-v2')", source)
        self.assertIn("localStorage.setItem('hscl-columns', columns)", source)
        self.assertIn("window.hsSoftNav.get(key, 'library', controller.signal, extract)", source)
        self.assertNotRegex(source, r"\bfetch\(")
        self.assertIn("url.origin === location.origin && /^\\/library\\//.test(url.pathname)", source)
        self.assertIn("credentials: 'same-origin'", (PLUGIN.parent / 'hs-soft-nav/soft-nav.js').read_text())
        self.assertIn("new DOMParser()", source)
        self.assertIn("prefers-reduced-motion", source)

    def test_page_never_calls_the_provider(self):
        for path in sorted(PLUGIN.glob("*.php")):
            source = path.read_text(encoding="utf-8")
            if path.name in ("art.php", "art-files.php"):
                continue
            self.assertNotIn("wp_remote_", source, path.name)
            if path.name != "sync.php":
                self.assertNotIn("Manacost_Koloda_API", source, path.name)
        self.assertIn("Manacost_Koloda_API::get", (PLUGIN / "sync.php").read_text(encoding="utf-8"))

    def test_art_downloads_only_in_the_background_job(self):
        source = (PLUGIN / "art.php").read_text(encoding="utf-8")
        files = (PLUGIN / "art-files.php").read_text(encoding="utf-8")
        # Pages only look up stored files and queue the rest; downloads happen in run(), from cron.
        self.assertEqual(source.count("HS_Card_Library_Art_Files::download("), 1)
        self.assertEqual(source.count("self::fetch("), 1)
        self.assertEqual(re.findall(r"self::run\(", source), ["self::run("])
        self.assertIn("add_action( self::HOOK, array( self::class, 'cron' ) )", source)
        self.assertIn("private const HOSTS = array( 'art.hearthstonejson.com', 'api.kolodahearthstone.com' );", source)
        self.assertIn("'follow_redirects' => false", files)
        self.assertIn("in_array( wp_parse_url( $url, PHP_URL_HOST ), $hosts, true )", files)
        self.assertIn("update_option( self::QUEUE_OPTION, $queue, false )", source)
        for name in ("render.php", "render-list.php", "render-card.php", "render-bg.php"):
            self.assertNotIn("art.hearthstonejson.com/v1/tiles/", (PLUGIN / name).read_text(encoding="utf-8"), name)

    def test_no_source_names(self):
        pattern = re.compile(r"hearth\s*pulse|hsreplay\.net|firestone|hsguru", re.I)
        for path in sorted(PLUGIN.iterdir()):
            if not path.is_file() or path.suffix not in (".php", ".js", ".css", ".md"):
                continue
            text = path.read_text(encoding="utf-8")
            # Dataset keys of the shared client are names of our own provider endpoints, not visible text.
            text = re.sub(r"hsreplay_cards_[a-z_]+", "", text)
            self.assertIsNone(pattern.search(text), path.name)

    def test_loader(self):
        loader = (ROOT / "wordpress/mu-plugins/hs-card-library.php").read_text(encoding="utf-8")
        for name in ("data", "store", "snapshot", "parse", "parse-bg", "filters", "build", "sync", "art", "render", "render-list", "render-card", "render-bg", "page", "seo-meta", "seo", "sitemap"):
            self.assertIn(f"hs-card-library/{name}.php", loader)
        self.assertIn("HS_Card_Library_Page::register()", loader)
        self.assertIn("HS_Card_Library_Sync::register()", loader)
        self.assertIn("HS_Card_Library_Art::register()", loader)


if __name__ == "__main__":
    unittest.main()
