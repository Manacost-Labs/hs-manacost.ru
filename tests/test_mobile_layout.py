from __future__ import annotations

import json
import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/manacost-mobile-layout.php"
STYLESHEET = ROOT / "wordpress/mu-plugins/manacost-mobile-layout/mobile-layout.css"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


class MobileLayoutTest(unittest.TestCase):
    def run_plugin(
        self, *, admin: bool = False, feed: bool = False, singular: bool = True, content: str = ""
    ) -> dict[str, object]:
        script = f"""
        define('ABSPATH', '/');
        $actions = [];
        $styles = [];
        $admin = {json.dumps(admin)};
        $feed = {json.dumps(feed)};
        $singular = {json.dumps(singular)};
        $filters = [];

        function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {{
            $GLOBALS['actions'][$hook][] = [$callback, $priority, $accepted_args];
        }}
        function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) {{
            $GLOBALS['filters'][$hook][] = [$callback, $priority, $accepted_args];
        }}
        function is_admin() {{ return $GLOBALS['admin']; }}
        function is_singular() {{ return $GLOBALS['singular']; }}
        function is_feed() {{ return $GLOBALS['feed']; }}
        function is_preview() {{ return false; }}
        function is_robots() {{ return false; }}
        function is_trackback() {{ return false; }}
        function plugin_dir_url($file) {{ return '/wp-content/mu-plugins/'; }}
        function wp_enqueue_style($handle, $src, $dependencies = [], $version = false) {{
            $GLOBALS['styles'][$handle] = [$src, $dependencies, $version];
        }}

        require {json.dumps(str(PLUGIN))};
        foreach ($actions['wp_enqueue_scripts'] ?? [] as $entry) {{
            call_user_func($entry[0]);
        }}
        ob_start();
        foreach ($actions['wp_head'] ?? [] as $entry) {{
            call_user_func($entry[0]);
        }}
        $head = ob_get_clean();
        $content = {json.dumps(content, ensure_ascii=False)};
        foreach ($filters['the_content'] ?? [] as $entry) {{
            $content = call_user_func($entry[0], $content);
        }}

        echo json_encode([
            'content' => $content,
            'content_priority' => $filters['the_content'][0][1] ?? null,
            'actions' => array_keys($actions),
            'styles' => $styles,
            'head' => $head,
        ], JSON_UNESCAPED_SLASHES);
        """
        completed = subprocess.run(
            [PHP_BINARY, "-r", script],
            check=False,
            capture_output=True,
            text=True,
        )
        self.assertEqual(completed.returncode, 0, completed.stderr)
        return json.loads(completed.stdout)

    def test_enqueues_scoped_public_mobile_layout(self) -> None:
        result = self.run_plugin()

        self.assertIn("wp_enqueue_scripts", result["actions"])
        self.assertIn("manacost-mobile-layout", result["styles"])
        self.assertEqual(
            "/wp-content/mu-plugins/manacost-mobile-layout/mobile-layout.css",
            result["styles"]["manacost-mobile-layout"][0],
        )
        self.assertEqual("1.1.0", result["styles"]["manacost-mobile-layout"][2])

        self.assertEqual([], self.run_plugin(admin=True)["styles"])
        self.assertEqual([], self.run_plugin(feed=True)["styles"])

    def test_article_tables_scroll_inside_their_own_frame(self) -> None:
        # A table wider than the phone ran under the hidden edge of the page: its right columns could not be reached.
        table = '<table border="1"><tr><td>1<table><tr><td>2</td></tr></table></td></tr></table>'
        framed = f'<div class="hs-table-scroll">{table}</div>'
        result = self.run_plugin(content=f"<p>До</p>{table}[su_spoiler]{table}[/su_spoiler]<p>После</p>")

        self.assertEqual(f"<p>До</p>{framed}[su_spoiler]{framed}[/su_spoiler]<p>После</p>", result["content"])
        # Between wpautop (10, core registers first) and shortcodes (11): tables printed by site sections stay as they are.
        self.assertEqual(10, result["content_priority"])
        for broken in ("<table><tr><td>1</td></tr>", "<p>1</p></table>", "<p>&lt;table&gt;</p>", "<!-- <table></table> -->"):
            self.assertEqual(broken, self.run_plugin(content=broken)["content"])
        self.assertEqual(table, self.run_plugin(content=table, singular=False)["content"])
        self.assertEqual(table, self.run_plugin(content=table, feed=True)["content"])
        css = STYLESHEET.read_text(encoding="utf-8")
        self.assertRegex(css, r"(?m)^\.hs-table-scroll \{\n\tmargin-block-end: 21px;\n\toverflow: auto hidden;\n\}")
        # Inside the frame the margin of the table no longer merges with the one of the next block.
        self.assertRegex(css, r"(?m)^div\.hs-table-scroll > table \{\n\tmargin-block-end: 0;\n\}")

    def test_a_table_with_text_beside_it_keeps_its_place(self) -> None:
        # A frame is as wide as the page: the text would move under the table.
        plain = "<table><tr><td>1</td></tr></table>"
        for floated in ('<table align="left">', "<table ALIGN = 'right' border=0>", "<table align=left>",
                        '<table class="wide alignright">', '<table style="width:40%;float:left">'):
            with self.subTest(floated=floated):
                beside = f"{floated}<tr><td>{plain}</td></tr></table>"
                self.assertEqual(
                    f'{beside}<p>Рядом</p><div class="hs-table-scroll">{plain}</div>',
                    self.run_plugin(content=f"{beside}<p>Рядом</p>{plain}")["content"],
                )
        for own_line in ('<table align="center">', '<table class="aligncenter">', '<table style="text-align: left">',
                         '<table style="float: none">', '<table data-align="left">'):
            with self.subTest(own_line=own_line):
                self.assertIn(f'<div class="hs-table-scroll">{own_line}', self.run_plugin(content=f"{own_line}</table>")["content"])

    def test_the_code_of_a_deck_wraps_and_the_words_of_a_gallery_do_not_break(self) -> None:
        # A tile of a gallery is about 90 px wide on a phone: «Подозрительный» would lose its last letters to the next line.
        css = STYLESHEET.read_text(encoding="utf-8")
        self.assertRegex(css, r"(?m)^\.td-post-content \.wp-caption-text:not\(\.gallery-caption\) \{\n\toverflow-wrap: break-word;\n\}")

    def test_composer_rows_inside_an_article_stay_in_its_column(self) -> None:
        # The theme makes every row as wide as the page: in 200 old articles the text ran under the sidebar.
        css = STYLESHEET.read_text(encoding="utf-8")
        wide = css[css.index("@media (min-width: 768px) {"):]
        wide = wide[:wide.index("\n}\n")]
        self.assertRegex(wide, r"\.td-post-content \.tdc-row \{\n\t\tinline-size: auto;\n\t\}")
        # Beside an empty third the text takes its place, beside a filled one it does not.
        self.assertRegex(wide, r"\.td-post-content \.td-pb-span8:has\(\+ \.td-pb-span4 > \.wpb_wrapper:empty\) \{\n\t\tinline-size: 100%;\n\t\}")

    def test_prints_critical_mobile_overrides_after_theme_styles(self) -> None:
        result = self.run_plugin()

        self.assertIn("wp_head", result["actions"])
        self.assertIn('id="manacost-mobile-layout-critical"', result["head"])
        self.assertIn("letter-spacing: 0 !important", result["head"])
        self.assertIn("word-spacing: 0 !important", result["head"])
        self.assertIn("block-size: 62px !important", result["head"])
        self.assertEqual("", self.run_plugin(admin=True)["head"])

    def test_mobile_css_uses_the_article_cover_as_a_readable_text_background(self) -> None:
        css = STYLESHEET.read_text(encoding="utf-8")

        self.assertIn("@media (max-width: 767px)", css)
        self.assertIn(".td-post-header-holder.td-image-gradient", css)
        self.assertIn("background: #111820", css)
        self.assertIn("min-block-size: 280px", css)
        self.assertIn(".td-post-header-holder.td-image-gradient::before", css)
        self.assertIn("linear-gradient", css)
        self.assertIn("object-fit: cover", css)
        self.assertIn(".td-post-title", css)
        self.assertIn("position: relative", css)
        self.assertIn("justify-content: flex-end", css)
        self.assertIn("font-size: clamp(22px, 6.15vw, 24px)", css)
        self.assertIn("font-weight: 600", css)
        self.assertIn("text-align: start", css)
        self.assertIn("text-wrap: balance", css)
        self.assertIn("text-shadow", css)
        self.assertIn("font-size: 15px", css)
        self.assertIn("justify-content: flex-start", css)
        self.assertIn("column-gap: 20px", css)
        self.assertIn("color: #fff", css)
        self.assertIn(".td-post-content > .su-note", css)
        self.assertIn("inline-size: 100vw", css)
        self.assertIn("margin-inline: calc(50% - 50vw)", css)
        self.assertIn("border-radius: 0 !important", css)
        self.assertNotIn("body.home .td-big-grid-flex-post", css)
        self.assertIn("body .td-header-wrap .td-header-menu-wrap-full", css)
        self.assertIn(".td-mobile-logo img", css)
        self.assertIn("block-size: 62px !important", css)
        self.assertIn("block-size: 56px !important", css)
        self.assertIn("max-block-size: 56px !important", css)

    def test_mobile_article_heading_wraps_at_word_boundaries(self) -> None:
        css = STYLESHEET.read_text(encoding="utf-8")

        self.assertIn("overflow-wrap: break-word", css)
        self.assertIn("hyphens: none", css)
        self.assertIn("letter-spacing: normal !important", css)
        self.assertIn("word-spacing: normal !important", css)
        self.assertNotIn("overflow-wrap: anywhere", css)
        self.assertNotIn("hyphens: auto", css)

    def test_mobile_css_preserves_focus_and_zoom_contracts(self) -> None:
        css = STYLESHEET.read_text(encoding="utf-8")

        self.assertIn(":focus-visible", css)
        self.assertNotIn("user-scalable=no", css)
        self.assertNotIn("overflow-x: hidden", css)

    def test_tablet_article_keeps_white_inside_the_grid_without_white_outer_gutters(self) -> None:
        css = STYLESHEET.read_text(encoding="utf-8")

        self.assertIn("@media (min-width: 768px) and (max-width: 1140px)", css)
        self.assertIn("body.single-post .td-post-template-3 {", css)
        self.assertIn("background-color: transparent", css)
        self.assertIn("body.single-post .td-post-template-3 > .td-container", css)
        self.assertIn("background-color: #fff", css)


if __name__ == "__main__":
    unittest.main()
