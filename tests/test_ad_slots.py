"""Advertising slots: model, markup, counters, routes, scoped assets and integrations."""
import base64
import os
import re
import tempfile
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-manacost-ad-slots"
DECKS = ROOT / "wordpress/plugins/wp-manacost-decks_old"


def selectors(css: str):
    css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
    for selector in re.findall(r"([^{}]+)\{", css):
        selector = selector.strip()
        if not selector or selector.startswith("@"):
            continue
        for part in selector.split(","):
            yield part.strip()


class AdSlotsTest(unittest.TestCase):
    def test_model_markup_counters_and_routes(self):
        result = subprocess.run(
            ["php", "tests/fixtures/ad_slots.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=30,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_mobile_partner_asset_and_original_fallback(self):
        png = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAFUlEQVR4nGP8//8/AzbAhFV00EoAAFbUAw037MyjAAAAAElFTkSuQmCC")
        webp = base64.b64decode("UklGRh4AAABXRUJQVlA4TBEAAAAvB8ABAAfQ//73v/+BiOh/AAA=")
        other_size = base64.b64decode("UklGRh4AAABXRUJQVlA4TBEAAAAvBsABAAfQ//73v/+BiOh/AAA=")
        with tempfile.TemporaryDirectory() as tmp:
            image = Path(tmp, "banner.png")
            sidecar = Path(tmp, "banner.png.webp")
            image.write_bytes(png)

            def request(mode):
                result = subprocess.run(
                    ["php", "tests/fixtures/ad_slots.php", str(image), mode],
                    cwd=ROOT, capture_output=True, timeout=10, check=True,
                )
                self.assertEqual(result.stderr, b"")
                return result.stdout

            self.assertEqual(request("item"), b"")
            sidecar.write_bytes(webp)
            first = request("item")
            opening = request("opening")
            self.assertRegex(opening, rb"^https://hs-manacost[.]ru/site-media/mark/[0-9]+/webp/[?]v=")
            self.assertNotEqual(opening.split(b"?")[0], first.split(b"?")[0])
            self.assertRegex(first, rb"^https://hs-manacost[.]ru/site-media/mark/[0-9]+/webp/[?]v=")
            self.assertEqual(request("other"), b"")
            self.assertEqual(request("card"), b"")
            for route in ("home", "games", "article", "single_deck", "category", "library", "meta"):
                # The fixture creates a new campaign each time with a live timestamp.
                variant = request(route)
                self.assertEqual(variant.split(b"?v=")[0], first.split(b"?v=")[0])
                self.assertEqual(variant.split(b"-")[-3:], first.split(b"-")[-3:])
            self.assertEqual(request("webp"), webp)
            self.assertEqual(request("original"), png)
            newer = image.stat().st_mtime + 60
            os.utime(sidecar, (newer, newer))
            self.assertNotEqual(first, request("item"))
            os.utime(sidecar, (1, 1))
            self.assertEqual(request("webp"), png)
            for data in (other_size, b"not an image", webp + bytes(100)):
                sidecar.write_bytes(data)
                self.assertEqual(request("item"), b"")
                self.assertEqual(request("opening"), b"")
                self.assertEqual(request("webp"), png)
            sidecar.unlink()
            target = Path(tmp, "other.webp")
            target.write_bytes(webp)
            sidecar.symlink_to(target)
            self.assertEqual(request("item"), b"")
            self.assertEqual(request("webp"), png)

    def test_stylesheets_are_scoped(self):
        scopes = {
            "admin.css": (".hs-ad-slots-admin",),
            "showcase.css": ("body.hs-ad-showcase-page", ".hs-ad-showcase-page", ".hs-ad-sc"),
            "public.css": (
                ".hs-ad", 'html[data-hs-theme="dark"] .hs-ad', ".hs-ad-has-sticky",
                ".td-ss-main-sidebar > .hs-ad", ".site-partnership__item.hs-ad-header", ".hs-ad-menu", ".hs-ad-trial", "html[data-hs-theme=\"dark\"] .hs-ad-trial",
            ),
        }
        for name, prefixes in scopes.items():
            for part in selectors((PLUGIN / name).read_text(encoding="utf-8")):
                self.assertTrue(part.startswith(prefixes), f"{name}: unscoped rule {part}")

    def test_writes_check_capability_then_nonce(self):
        admin = (PLUGIN / "admin.php").read_text(encoding="utf-8")
        save = admin.split("public static function save()", 1)[1].split("public static function remove()", 1)[0]
        self.assertLess(save.index("current_user_can"), save.index("check_admin_referer"))
        self.assertLess(save.index("check_admin_referer"), save.index("HS_Ad_Slots_Model::save"))
        self.assertLess(save.index("HS_Ad_Slots_Model::save"), save.index("HS_Ad_Slots_Cache::refresh"))
        remove = admin.split("public static function remove()", 1)[1].split("public static function page()", 1)[0]
        self.assertLess(remove.index("current_user_can"), remove.index("check_admin_referer"))
        self.assertLess(remove.index("check_admin_referer"), remove.index("HS_Ad_Slots_Model::remove"))
        self.assertIn("in_array( $hook, self::$hooks, true )", admin)

    def test_frontend_loads_no_admin_code(self):
        loader = (ROOT / "wordpress/mu-plugins/hs-manacost-ad-slots.php").read_text(encoding="utf-8")
        self.assertGreater(loader.index("admin.php"), loader.index("if ( is_admin() )"))
        self.assertGreater(loader.index("admin-view.php"), loader.index("if ( is_admin() )"))

    def test_click_route_is_never_cached(self):
        route = (PLUGIN / "route.php").read_text(encoding="utf-8")
        self.assertIn("define( 'DONOTCACHEPAGE', true )", route)
        click = route.split("private static function click(", 1)[1].split("private static function showcase()", 1)[0]
        self.assertLess(click.index("self::no_store()"), click.index("wp_redirect( $creative['link']"))
        self.assertIn("HS_Ad_Slots_Model::live( $creative['slot'] )['id']", click)

    def test_integrations_keep_existing_behaviour_without_a_creative(self):
        # Exercise the real manager. The integration suite also rotates the
        # creative in already cached server, AJAX and archive responses.
        result = subprocess.run(["php", "-r", """
            define('ABSPATH', '/');
            function absint($n) { return abs((int) $n); }
            function apply_filters($hook, $value, $slot = null) {
                if (!$GLOBALS['creative']) return $value;
                return match ($hook) {
                    'hs_decks_feed_ad_card_html' => 'Card ' . $slot,
                    'hs_decks_feed_ad_cache_salt' => $GLOBALS['creative'],
                    default => $value,
                };
            }
            require 'wordpress/plugins/wp-manacost-decks_old/hs-deck-manager/hs-decks-manager.php';
            $manager = (new ReflectionClass(HS_Decks_Manager::class))->newInstanceWithoutConstructor();
            $render = new ReflectionMethod($manager, 'render_feed_ad_card');
            $cache = new ReflectionMethod($manager, 'with_feed_ad_salt');
            $parts = ['query' => 'original'];
            foreach (['', 'first', 'second', ''] as $creative) {
                $key = $cache->invoke($manager, $parts);
                if (($key['query'] ?? '') !== 'original' || (!$creative && $key !== $parts)) exit(2);
                echo $render->invoke($manager, -2), '/', $key['ad'] ?? '', PHP_EOL;
            }
        """], cwd=ROOT, capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.splitlines(), ['/', 'Card 2/first', 'Card 2/second', '/'])
        front = (DECKS / "assets/js/hs-decks-front.js").read_text(encoding="utf-8")
        self.assertIn("$(feedAdSelector).not('.hs-ad-deck-card')", front)
        partners = (ROOT / "wordpress/mu-plugins/manacost-partner-placements.php").read_text(encoding="utf-8")
        self.assertIn("apply_filters( 'manacost_partner_header_extra_items', '' )", partners)

    def test_view_script_sends_bounded_beacons(self):
        script = (PLUGIN / "public.js").read_text(encoding="utf-8")
        self.assertIn("navigator.sendBeacon", script)
        self.assertIn("intersectionRatio < 0.5", script)
        self.assertIn("localStorage", script)


if __name__ == "__main__":
    unittest.main()
