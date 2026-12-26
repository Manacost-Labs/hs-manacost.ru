"""Battlegrounds games feed: replay parsing, game records, markup, routing, import job and scoped assets."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-bg-games"
SCOPE = ":is(#hs-bg-games, .hs-bgg-embed)"


class BattlegroundsGamesTest(unittest.TestCase):
    def test_preview_falls_back_with_only_the_render_index_loaded(self):
        result = subprocess.run(["php", "-r", """
            define('ABSPATH', __DIR__);
            function esc_url($url) { return htmlspecialchars($url); }
            function esc_attr($value) { return htmlspecialchars($value); }
            class HS_BG_Games_Catalog {
                public static function preview_id($id) { return $id; }
            }
            require 'common-card-data/renders.php';
            require 'hs-bg-games/render.php';
            echo HS_BG_Games_Render::source('BG21_025', 256), "\\n";
            echo HS_BG_Games_Render::source('BG21_025', 512), "\\n";
            echo HS_BG_Games_Render::source('SYNTHETIC_999', 256);
        """], cwd=PLUGIN.parent, capture_output=True, text=True, timeout=10)
        self.assertEqual(0, result.returncode, result.stderr)
        thumb, zoom, missing = result.stdout.splitlines()
        for html, size, fallback in ((thumb, 256, "data-fallback"), (zoom, 512, "data-zoom-legacy")):
            self.assertIn(f"/BG21_025/normal_{size}.webp?v=", html)
            self.assertIn(f'{fallback}="https://art.hearthstonejson.com/v1/bgs/latest/ruRU/{size}x/BG21_025.png"', html)
        self.assertIn("is-broken", thumb)
        self.assertEqual('src="https://art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/SYNTHETIC_999.png"', missing)

    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/bg-games.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=30,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_css_is_scoped(self):
        css = (PLUGIN / "games.css").read_text(encoding="utf-8")
        css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
        css = re.sub(r"@font-face\s*\{[^}]*\}", "", css)
        # Keyframe names are global: they must carry the plugin prefix; their from/to blocks are not selectors.
        for name in re.findall(r"@keyframes\s+([\w-]+)", css):
            self.assertTrue(name.startswith("hs-bgg-"), f"Unprefixed keyframes: {name}")
        css = re.sub(r"@keyframes[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}", "", css)
        for block in re.findall(r"([^{}]+)\{", css):
            selector = block.strip()
            if selector.startswith(("@media", "@container")):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                part = part.strip()
                self.assertTrue(
                    part.startswith((SCOPE, f'html[data-hs-theme="dark"] {SCOPE}', ".hs-bgg-preview", ".hs-bgg-tip")),
                    f"Unscoped rule: {part[:80]}",
                )
        self.assertNotRegex(css, r"(?<!:is\()#hs-bg-games(?!, \.hs-bgg-embed\)|\))", "Every rule covers article embeds too")

    def test_assets_exist_and_stay_small(self):
        css = (PLUGIN / "games.css").read_text(encoding="utf-8")
        referenced = set(re.findall(r'url\("assets/([^"]+)"\)', css))
        render = (PLUGIN / "render.php").read_text(encoding="utf-8")
        self.assertIn("HS_BG_Games_Page::asset( 'tier' . $tier . '.webp' )", render)
        referenced |= {f"tier{tier}.webp" for tier in range(1, 8)}
        self.assertIn("HS_BG_Games_Page::asset( 'masthead-820.webp' )", render)
        referenced |= {"masthead-820.webp", "masthead-1640.webp"}
        share = (PLUGIN / "share-image.php").read_text(encoding="utf-8")
        for sprite in re.findall(r"'([a-z0-9-]+\.webp)'", share):
            self.assertIn(sprite, referenced | {"masthead-1640.webp"}, sprite)
        self.assertIn("__DIR__ . '/assets/fonts/roboto-'", share)
        fonts = {path.name for path in (PLUGIN / "assets/fonts").iterdir()}
        self.assertEqual(fonts, {"roboto-bold.ttf", "roboto-medium.ttf", "belwe-digits.ttf", "roboto-OFL.txt"})
        for font in fonts:
            self.assertLess((PLUGIN / "assets/fonts" / font).stat().st_size, 48 * 1024, font)
        referenced.add("fonts")
        self.assertTrue(referenced)
        for name in referenced - {"fonts"}:
            asset = PLUGIN / "assets" / name
            self.assertTrue(asset.is_file(), name)
            self.assertLess(asset.stat().st_size, (80 if name.startswith("masthead") else 32) * 1024, name)
        self.assertEqual(referenced, {path.name for path in (PLUGIN / "assets").iterdir()})

    def test_preview_script(self):
        script = PLUGIN / "games.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertNotIn("fetch(", source)
        self.assertNotIn("innerHTML", source)
        self.assertIn("/^[A-Za-z0-9_]{1,64}$/", source)
        self.assertIn("https:\\/\\/art\\.hearthstonejson\\.com\\/", source)

    def test_page_never_calls_the_provider(self):
        for name in ("page.php", "render.php", "path.php", "token.php", "charts.php", "figures.php", "meta.php", "filters.php", "seo.php", "sitemap.php", "embed.php", "share-image.php"):
            source = (PLUGIN / name).read_text(encoding="utf-8")
            self.assertNotIn("Manacost_Koloda_API", source, name)
            self.assertNotIn("wp_remote_", source, name)
            self.assertNotIn("wp_safe_remote_", source, name)

    def test_native_lazyload_mode_is_registered(self):
        page = (PLUGIN / "page.php").read_text(encoding="utf-8")
        self.assertIn("add_filter( 'rocket_use_native_lazyload_images', array( self::class, 'native_lazyload' ) );", page)

    def test_share_picture_fetches_only_card_art(self):
        source = (PLUGIN / "share.php").read_text(encoding="utf-8")
        self.assertNotIn("Manacost_Koloda_API", source)
        self.assertEqual(re.findall(r"https?://[^'\s]+", source.split("final class", 1)[1]), ["https://art.hearthstonejson.com/v1/"])
        self.assertIn("wp_safe_remote_get", source)
        self.assertIn("'redirection'         => 0", source)
        self.assertIn("'limit_response_size' => self::MAX_ART", source)
        self.assertIn("HS_BG_Games_Replay::valid_id( $card )", source)

    def test_filters_script(self):
        script = PLUGIN / "filters.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertNotIn("innerHTML", source)
        self.assertIn("url.origin === window.location.origin && FEED.test(url.pathname)", source)
        self.assertIn("const FEED = /^\\/battleground\\/games\\/(?:page\\/[1-9][0-9]?\\/)?$/;", source)
        self.assertIn("window.location.assign(url.href)", source)
        self.assertIn("history.pushState", source)
        page = (PLUGIN / "page.php").read_text(encoding="utf-8")
        self.assertIn("if ( self::current() > 0 && ! self::is_game_request() ) {", page)

    def test_editor_script(self):
        script = PLUGIN / "editor.js"
        result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)
        source = script.read_text(encoding="utf-8")
        self.assertNotIn("innerHTML", source)
        self.assertEqual(re.findall(r"fetch\(", source), ["fetch("])
        self.assertIn("new URL('/wp-admin/admin-ajax.php', window.location.origin)", source)
        self.assertIn("credentials: 'same-origin'", source)
        self.assertIn("classList.contains('logged-in')", source)
        embed = (PLUGIN / "embed.php").read_text(encoding="utf-8")
        self.assertIn("add_action( 'wp_ajax_hs_bg_games_editor'", embed)
        self.assertNotIn("wp_ajax_nopriv_hs_bg_games_editor", embed)
        self.assertIn("current_user_can( 'edit_posts' )", embed)


if __name__ == "__main__":
    unittest.main()
