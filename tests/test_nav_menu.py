"""Header menu: item decoration, scoped stylesheet, motion safety and equal social icon sizing."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-manacost-nav-menu"
CSS = (PLUGIN / "nav-menu.css").read_text(encoding="utf-8")
SCOPES = (".td-header-wrap", "#td-mobile-nav", "body.td-", "body .td-menu-background", "body #td-mobile-nav", ".hs-nav-")


class NavMenuTest(unittest.TestCase):
    def test_decoration(self):
        result = subprocess.run(["php", "tests/fixtures/nav_menu.php"], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_every_rule_is_scoped_to_the_header_or_mobile_menu(self):
        css = re.sub(r"/\*.*?\*/", "", CSS, flags=re.S)
        for selector in re.findall(r"([^{}]+)\{", css):
            selector = selector.strip()
            if not selector or selector.startswith("@") or selector in ("from", "to"):
                continue
            for part in selector.split(","):
                part = part.strip()
                self.assertTrue(part.startswith(SCOPES), f"Unscoped rule: {part}")

    def test_braces_balance_and_assets_exist(self):
        self.assertEqual(CSS.count("{"), CSS.count("}"))
        self.assertIn('url("class-crests.webp")', CSS)
        self.assertTrue((PLUGIN / "class-crests.webp").stat().st_size < 30_000, "Crest sprite stays small")
        self.assertIn("MIT License", (PLUGIN / "icons-LICENSE.txt").read_text(encoding="utf-8"))

    def test_icon_allowlist_matches_the_stylesheet(self):
        php = (ROOT / "wordpress/mu-plugins/hs-manacost-nav-menu.php").read_text(encoding="utf-8")
        allowed = set(re.findall(r"^\t\t'([a-z0-9-]+)',$", php.split("public const ICONS = array(", 1)[1].split(");", 1)[0], flags=re.M))
        styled = set(re.findall(r"\.hs-nav-ico--([a-z0-9-]+)(?:::before)? \{", CSS))
        self.assertEqual(allowed, styled)

    def test_closed_sheet_state_does_not_wait_for_page_load(self):
        self.assertIn("body #td-mobile-nav {\n\t\topacity: 0;\n\t\tpointer-events: none;", CSS)
        self.assertIn("body.td-js-loaded:not(.td-menu-mob-open-menu) #td-mobile-nav {\n\t\tvisibility: hidden !important;", CSS)
        # A mouse/Ctrl-click leaves its link focused; :focus-within alone kept that panel stuck open. Every
        # :focus-within rule applies in keyboard mode only (hs-nav-kbd, cleared by any pointer press).
        css = re.sub(r"/\*.*?\*/", "", CSS, flags=re.S)
        within = [p.strip() for sel in re.findall(r"([^{}]+)\{", css) for p in sel.split(",") if ":focus-within" in p]
        self.assertTrue(within)
        for part in within:
            self.assertTrue(part.startswith(".hs-nav-kbd .td-header-wrap .td-header-menu-wrap .sf-menu "), part)

    def test_mobile_sheet_opens_fast_without_pinning_the_page(self):
        # Content must arrive with the sheet (no long stagger) and the page must not be re-laid out as fixed.
        self.assertIn("animation-delay: calc(var(--hsn-n, 0) * 0.016s);", CSS)
        self.assertNotIn("transition: max-height", CSS)
        pinned = CSS.split("body.td-menu-mob-open-menu #td-outer-wrap {", 1)[1].split("}", 1)[0]
        self.assertIn("position: static", pinned)
        self.assertIn("body.td-menu-mob-open-menu {\n\t\toverflow: hidden;", CSS)

    def test_latest_article_panel_is_wide_centred_and_calm(self):
        # «Свежая статья» dropdowns: two columns centred under the item (on screen at 1019px), not squeezed to 300px.
        panel = CSS.split(".sf-menu > li.hs-nav-latest > ul.sub-menu {", 1)[1].split("}", 1)[0]
        for rule in ("inline-size: 548px !important;", "left: 50% !important;", "transform: translateX(-50%);", "grid-template-rows: repeat(8, auto) 1fr;"):
            self.assertIn(rule, panel)
        self.assertIn("li:not(.hs-nav-mega):not(.hs-nav-latest):not(.hs-nav-pics):not(.td-mega-menu) > ul.sub-menu { inline-size: 300px !important; }", CSS)
        reduced = CSS.split("@media (prefers-reduced-motion: reduce)", 1)[1]
        self.assertIn("li.hs-nav-latest .hs-nav-latest-media img,\n\t.td-header-wrap .td-header-menu-wrap .sf-menu > li.hs-nav-pics .hs-nav-pic-art img {\n\t\ttransition: none;", reduced)
        # Every card style lives in the desktop block; tablets (768-1018px) keep the theme's plain dropdown without it.
        desktop = CSS.split("@media (min-width: 1019px) {", 1)[1].split("\n}\n", 1)[0]
        self.assertIn(".hs-nav-latest-media {", desktop)
        tablet = CSS.split("@media (max-width: 1018px) {", 1)[1].split("\n}\n", 1)[0]
        self.assertIn(".sf-menu li.hs-nav-latest-card {\n\t\tdisplay: none;", tablet)

    def test_picture_panel_places_links_left_and_picture_tiles_right(self):
        # «Поля сражений» (hs-nav-pics): links and their heading in the first column, the tools heading across the
        # other two, tiles pinned two per row (odd → column 2, even → column 3), each two links tall, equal rows.
        desktop = CSS.split("@media (min-width: 1019px) {", 1)[1].split("\n}\n", 1)[0]
        panel = desktop.split(".sf-menu > li.hs-nav-pics > ul.sub-menu {", 1)[1].split("}", 1)[0]
        for rule in ("inline-size: 760px !important;", "left: 50% !important;", "transform: translateX(-50%);", "grid-template-columns: 268px repeat(2, minmax(0, 1fr));", "grid-template-rows: auto;", "grid-auto-rows: 1fr;", "grid-auto-flow: row dense;"):
            self.assertIn(rule, panel)
        self.assertIn(".sf-menu > li.hs-nav-pics:hover > ul.sub-menu,\n\t.td-header-wrap .td-header-menu-wrap .sf-menu > li.hs-nav-pics:has(:focus-visible) > ul.sub-menu,\n\t.hs-nav-kbd .td-header-wrap .td-header-menu-wrap .sf-menu > li.hs-nav-pics:focus-within > ul.sub-menu {\n\t\tdisplay: grid !important;", desktop)
        self.assertRegex(desktop, r"li\.hs-nav-heading:has\(\+ li\.hs-nav-pic\) \{\s*grid-column: 2 / -1;\s*grid-row: 1;")
        self.assertRegex(desktop, r"> ul\.sub-menu > li\.hs-nav-pic \{\s*grid-column: 2;\s*grid-row: span 2;")
        self.assertRegex(desktop, r"li\.hs-nav-pic:nth-child\(even of \.hs-nav-pic\) \{\s*grid-column: 3;")
        # White text on a gradient that is dark in px from the bottom; one-line descriptions.
        self.assertIn("color: #fff !important;", desktop.split("li.hs-nav-pic > a {", 1)[1].split("}", 1)[0])
        self.assertIn("rgba(0, 20, 36, 0.86) 46px", desktop.split("li.hs-nav-pic > a::before {", 1)[1].split("}", 1)[0])
        desc = desktop.split("li.hs-nav-pic > a .hs-nav-desc {", 1)[1].split("}", 1)[0]
        self.assertIn("white-space: nowrap;", desc)
        self.assertIn("text-overflow: ellipsis;", desc)
        # The ring is an outline (a box-shadow would sit under the picture); hover and keyboard focus look alike.
        ring = desktop.split("li.hs-nav-pic > a:focus-visible {", 1)[1].split("}", 1)[0]
        self.assertIn("outline: 2px solid var(--hsn-gold);", ring)
        self.assertIn("outline-offset: -2px;", ring)
        self.assertNotIn("box-shadow", ring)
        self.assertIn("li:not(.hs-nav-pics) .hs-nav-pic-art {\n\t\tdisplay: none;", desktop)
        # Tablets list the links plainly; reduced motion keeps the picture still.
        tablet = CSS.split("@media (max-width: 1018px) {", 1)[1].split("\n}\n", 1)[0]
        self.assertIn(".sf-menu .hs-nav-pic-art {\n\t\tdisplay: none;", tablet)
        reduced = "".join(CSS.split("@media (prefers-reduced-motion: reduce)")[1:])
        self.assertIn("li.hs-nav-pics .hs-nav-pic-art img {\n\t\ttransition: none;", reduced)
        self.assertIn("li.hs-nav-pic > a:focus-visible .hs-nav-pic-art img {\n\t\ttransform: none;", reduced)
        # hs-nav-tile stays the mobile sheet's quick tile only.
        self.assertNotIn("hs-nav-tiles", CSS)

    def test_tile_pictures_match_the_allowlist_and_stay_small(self):
        php = (ROOT / "wordpress/mu-plugins/hs-manacost-nav-menu.php").read_text(encoding="utf-8")
        listed = dict(re.findall(r"^\t\t'([a-z0-9-]+)' +=> array\( (\d+, \d+) \),$", php.split("public const TILE_ARTS = array(", 1)[1].split(");", 1)[0], flags=re.M))
        files = {p.stem: p for p in (PLUGIN / "tiles").glob("*.webp")}
        self.assertEqual(set(listed), set(files))
        for name, path in files.items():
            head = path.read_bytes()[:30]
            self.assertEqual(head[:4], b"RIFF")
            self.assertEqual(head[8:12], b"WEBP")
            self.assertLess(path.stat().st_size, 30_000, f"{name} tile stays small")

    def test_tablet_bar_shows_the_desktop_item_style(self):
        # 768-1018px shows the same top bar as desktop: icon-only home, no icons on other items, gold VIP.
        bar = CSS.split("@media (min-width: 768px) {", 1)[1].split("\n}\n", 1)[0]
        self.assertIn(".sf-menu > li.hs-nav-home .hs-nav-text {", bar)
        self.assertIn(".sf-menu > li:not(.hs-nav-home) > a > .hs-nav-ico {\n\t\tdisplay: none;", bar)
        self.assertIn(".sf-menu > li.hs-nav-vip > a {\n\t\tcolor: var(--hsn-gold) !important;", bar)
        desktop = CSS.split("@media (min-width: 1019px) {", 1)[1].split("\n}\n", 1)[0]
        self.assertNotIn("li.hs-nav-home .hs-nav-text", desktop)

    def test_only_the_hovered_dropdown_shows_and_fades_once(self):
        # The theme keeps the previous item open (sfHover) for 400 ms; on the bar only the hovered panel may show.
        desktop = CSS.split("@media (min-width: 1019px) {", 1)[1].split("\n}\n", 1)[0]
        self.assertIn(".sf-menu:hover > li.sfHover:not(:hover) > ul.sub-menu {\n\t\tdisplay: none !important;", desktop)
        # The fade also runs on :hover (top level only), so sfHover arriving later does not replay it.
        self.assertIn(".sf-menu > li:hover > ul.sub-menu,\n\t.td-header-wrap .td-header-menu-wrap .sf-menu li.sfHover > ul.sub-menu,\n\t.td-header-wrap .td-header-menu-wrap .sf-menu li:has(:focus-visible) > ul.sub-menu,\n\t.hs-nav-kbd .td-header-wrap .td-header-menu-wrap .sf-menu li:focus-within > ul.sub-menu {\n\t\tanimation: hsn-drop 0.12s ease-out both;", desktop)

    def test_header_script_toggles_the_menu_and_the_phone_sticky_bar(self):
        # Fake-DOM behaviour test: early menu toggle, no jump to the top, whole-bar reveal on any scroll up.
        script = PLUGIN / "header.js"
        check = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
        self.assertEqual(check.returncode, 0, check.stderr)
        result = subprocess.run(["node", "tests/fixtures/nav_header.cjs"], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_keyboard_keeps_a_dropdown_open_while_focus_moves_inside_it(self):
        # :has(:focus-visible) is false for a moment while focus moves from the item into its panel (the old link is
        # blurred, the new one not yet focused), so the panel was display:none exactly when the browser checked the
        # next link, and Tab skipped every dropdown link. :focus-within stays on the common ancestor during the move;
        # it is gated by hs-nav-kbd (set by header.js on Tab) so a clicked link left focused does not hold a panel.
        css = re.sub(r"/\*.*?\*/", "", CSS, flags=re.S)
        # Every rule that opens, animates or stills a panel on :has(:focus-visible) carries its twin in the same rule.
        opening = 0
        for sel in re.findall(r"([^{}]+)\{", css):
            parts = [p.strip() for p in sel.split(",")]
            for part in parts:
                if part.startswith(".td-header-wrap .td-header-menu-wrap .sf-menu") and part.endswith(":has(:focus-visible) > ul.sub-menu"):
                    opening += 1
                    twin = ".hs-nav-kbd " + part.replace(":has(:focus-visible) > ul.sub-menu", ":focus-within > ul.sub-menu")
                    self.assertIn(twin, parts, "No keyboard-mode twin in the same rule as " + part)
        self.assertGreaterEqual(opening, 6)
        blocks = [b.split("}", 1)[0] for b in css.split(".hs-nav-kbd .td-header-wrap .td-header-menu-wrap .sf-menu li:focus-within > ul.sub-menu {")[1:]]
        self.assertTrue(any(all(r in b for r in ("display: block !important;", "visibility: visible;", "opacity: 1;")) for b in blocks), blocks)
        # The fade also stays on while focus moves inside, so it does not replay on every Tab.
        self.assertTrue(any("animation: hsn-drop" in b for b in blocks), blocks)
        js = (PLUGIN / "header.js").read_text(encoding="utf-8")
        self.assertIn("'Tab' === e.key", js)
        self.assertIn("classList.add('hs-nav-kbd')", js)
        self.assertIn("addEventListener('pointerdown'", js)

    def test_header_script_is_inlined_first_in_head(self):
        php = (ROOT / "wordpress/mu-plugins/hs-manacost-nav-menu.php").read_text(encoding="utf-8")
        self.assertIn("add_action( 'wp_head', array( self::class, 'head_script' ), 1 );", php)
        # After the theme enqueues td-site-min (priority 10) and before its script reads the sticky mode.
        self.assertIn("add_action( 'wp_enqueue_scripts', array( self::class, 'theme_snap' ), 1001 );", php)
        self.assertIn("wp_add_inline_script( 'td-site-min',", php)
        self.assertNotIn("wp_footer", php)
        self.assertNotIn("</script", (PLUGIN / "header.js").read_text(encoding="utf-8"))

    def test_tucked_bar_slides_and_respects_focus_and_reduced_motion(self):
        # On the bar itself: the theme's unpin-measure-repin on resize must not replay the slide.
        self.assertIn(".td-header-wrap .td-header-menu-wrap {\n\ttransition: translate 0.38s cubic-bezier(0.16, 1, 0.3, 1);", CSS)
        self.assertIn(".td-header-wrap .td-header-menu-wrap.td-affix.hs-hdr-away {\n\ttranslate: 0 calc(-100% - 8px);", CSS)
        self.assertIn(".hs-hdr-away:has(:focus-visible) {\n\ttranslate: none;", CSS)
        reduced = CSS.rsplit("@media (prefers-reduced-motion: reduce)", 1)[1]
        self.assertIn(".td-header-wrap .td-header-menu-wrap,\n\t.td-header-wrap .td-header-menu-wrap.td-affix.hs-hdr-away {\n\t\ttransition: none;", reduced)
        close = CSS.split("#td-mobile-nav .td-mobile-close span {", 1)[1].split("}", 1)[0]
        self.assertIn("cursor: pointer", close)

    def test_open_sheet_is_visible_before_the_theme_marks_the_page_loaded(self):
        opened = CSS.split("body.td-menu-mob-open-menu #td-mobile-nav {", 1)[1].split("}", 1)[0]
        self.assertIn("visibility: visible !important", opened)

    def test_sheet_opens_softly_but_is_readable_at_once(self):
        # A fade of the menu itself read as a delay on iPhone (a cold WebKit started it late): only the backdrop
        # fades in, the menu is opaque from the first frame and rises. Closing keeps the content while it fades.
        opened = CSS.split("body.td-menu-mob-open-menu #td-mobile-nav {\n\t\ttransition:", 1)[1].split(";", 1)[0]
        self.assertEqual(opened.strip(), "transform 0.5s cubic-bezier(0.16, 1, 0.3, 1)", "no fade, no delay on the way in")
        backdrop = CSS.split("body.td-menu-mob-open-menu .td-menu-background {\n\t\ttransition:", 1)[1].split(";", 1)[0]
        self.assertIn("opacity 0.22s", backdrop)
        closing = CSS.split("body.td-js-loaded #td-mobile-nav {", 1)[1].split("}", 1)[0]
        self.assertIn("visibility 0s linear 0.3s", closing)
        closed = CSS.split("body #td-mobile-nav {\n\t\tleft: 0;\n\t\tblock-size: 100%;", 1)
        self.assertEqual(len(closed), 2, "the closed sheet keeps its height, so the close fade shows the content")
        settle = CSS.split("@keyframes hsn-settle {", 1)[1].split("}\n}", 1)[0]
        self.assertNotIn("opacity", settle, "items are visible from the first frame")
        # The theme's `.td-menu-mob-open-menu .td-mobile-container { transition: 0.5s 0.5s }` hid the links for 0.5-1s.
        content = CSS.split("body.td-menu-mob-open-menu #td-mobile-nav .td-mobile-container {", 1)[1].split("}", 1)[0]
        self.assertIn("transition: none;", content)

    def test_sections_open_by_animating_their_height(self):
        # The stylesheet holds the two end states (no max-height jump); header.js animates between them.
        closed = CSS.split("#td-mobile-nav .td-mobile-main-menu > li.menu-item-has-children > .sub-menu {", 1)[1].split("}", 1)[0]
        self.assertIn("block-size: 0;", closed)
        self.assertIn("max-height: none !important", closed)
        opened = CSS.split("#td-mobile-nav .td-mobile-main-menu > li.menu-item-has-children.td-sub-menu-open > .sub-menu {", 1)[1].split("}", 1)[0]
        self.assertIn("block-size: auto;", opened)
        rise = CSS.split("@keyframes hsn-rise {", 1)[1].split("}\n}", 1)[0]
        self.assertNotIn("opacity", rise, "links only rise; the section itself fades in as it opens")
        js = (PLUGIN / "header.js").read_text(encoding="utf-8")
        self.assertIn("prefers-reduced-motion: reduce", js)
        reduced = "".join(CSS.split("@media (prefers-reduced-motion: reduce)")[1:])
        self.assertIn("body.td-menu-mob-open-menu #td-mobile-nav", reduced)

    def test_motion_respects_reduced_motion(self):
        self.assertIn("@keyframes hsn-rise", CSS)
        reduced = CSS.split("@media (prefers-reduced-motion: reduce)")
        self.assertGreaterEqual(len(reduced), 2)
        tail = "".join(reduced[1:])
        self.assertIn("animation: none !important", tail)
        self.assertIn("transition: none !important", tail)

    def test_closed_mobile_sheet_does_not_capture_taps(self):
        closed = CSS.split("body #td-mobile-nav {", 1)[1].split("}", 1)[0]
        self.assertIn("pointer-events: none", closed)
        self.assertIn("opacity: 0", closed)

    def test_boosty_mark_scales_with_the_social_icon_font(self):
        php = (ROOT / "wordpress/mu-plugins/manacost-boosty-icon.php").read_text(encoding="utf-8")
        rule = php.split('.td-icon-boosty::before {', 1)[1].split("}", 1)[0]
        self.assertIn("width: 0.84em", rule)
        self.assertIn("height: 1.04em", rule)
        self.assertIn("mask:", rule)
        self.assertIn("background: currentColor", rule)
        self.assertNotIn("font-size: 0", php.split('<style id="manacost-boosty-social-icon">', 1)[1])


    def test_sticky_bar_fits_windows_narrower_than_the_boxed_layout(self):
        # Newspaper fixes the sticky boxed bar at 1164px; between 1141px and 1164px the search button left the screen.
        block = re.search(r"@media \(min-width: 1141px\) \{\s*\.td-header-wrap \.td-header-menu-wrap\.td-affix \{([^}]*)\}", CSS)
        self.assertIsNotNone(block, "sticky bar width rule not found")
        for declaration in ("max-width: 100%", "left: 0", "right: 0"):
            self.assertIn(declaration, block.group(1))

    def test_desktop_items_share_the_strip_instead_of_fixed_padding(self):
        # Fixed padding sized for Roboto let the wider Mac system font run «Кабинет» under the search button.
        css = re.sub(r"/\*.*?\*/", "", CSS, flags=re.S)
        desktop = css.split("@media (min-width: 1019px) {", 1)[1].split("@media (max-width: 1018px)", 1)[0]
        self.assertRegex(desktop, r"#td-header-menu \.sf-menu \{[^}]*width: 100% !important")
        self.assertRegex(desktop, r"#td-header-menu \.sf-menu > li:not\(\.hs-nav-home\) \{[^}]*flex: 1 1 auto")
        self.assertRegex(desktop, r"li\.menu-item-has-children > a > i\.td-icon-menu-down \{[^}]*position: static !important")

if __name__ == "__main__":
    unittest.main()
