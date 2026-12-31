"""Which pictures get a skeleton and what is printed on the page. What it does in a browser: tests/smooth-loading/browser.mjs."""
from __future__ import annotations

import json
import re
import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PLUGINS = ROOT / "wordpress/mu-plugins"
PLUGIN = PLUGINS / "hs-smooth-loading.php"
SCRIPT = PLUGINS / "hs-smooth-loading/smooth-loading.js"
THEME_ICONS = ROOT / "wordpress/themes/Newspaper_new/font-newspaper.css"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"
PLATE = "src=\"data:image/svg+xml,%3Csvg%20viewBox='0%200%20600%20400'%3E%3C/svg%3E\""


def run_php(expression: str) -> object:
    code = f"""
    define('ABSPATH', '/');
    $hooks = []; $printed = [];
    function add_filter($hook, $callback, $priority = 10) {{ $GLOBALS['hooks'][$hook] = [$callback, $priority]; }}
    function add_action($hook, $callback, $priority = 10) {{ add_filter($hook, $callback, $priority); }}
    function wp_register_style() {{}}
    function wp_enqueue_style() {{}}
    function wp_register_script($handle, $src, $deps, $version, $args) {{ $GLOBALS['printed']['footer'] = $args['in_footer']; }}
    function wp_enqueue_script() {{}}
    function wp_add_inline_style($handle, $css) {{ $GLOBALS['printed']['css'] = $css; }}
    function wp_add_inline_script($handle, $js) {{ $GLOBALS['printed']['js'] = $js; }}
    require {json.dumps(str(PLUGIN))};
    function call($hook, ...$values) {{ return $GLOBALS['hooks'][$hook][0](...$values); }}
    echo json_encode({expression});
    """
    completed = subprocess.run([PHP_BINARY, "-r", code], capture_output=True, text=True, check=True)
    return json.loads(completed.stdout)


def mark(html: object) -> object:
    return run_php(f"call('rocket_lazyload_html', json_decode({json.dumps(json.dumps(html))}))".replace("$", "\\$"))


class SmoothLoadingTest(unittest.TestCase):
    def test_a_lazy_picture_gets_the_mark_and_nothing_else_changes(self) -> None:
        for attributes in (
            'width="600" height="400"',
            "width='64' height='48'",
            'width="600" height="400" class="aligncenter size-full" style="border: 0; width: 100%"',
            'width="600" height="400" style="max-width:90px"',
        ):
            with self.subTest(attributes=attributes):
                html = f'<img {PLATE} {attributes} data-lazy-src="/wp-content/uploads/art.webp">'
                self.assertEqual(mark(html), html.replace("<img ", "<img data-hs-skeleton ", 1))

    def test_icons_and_pictures_of_unknown_size_appear_without_a_skeleton(self) -> None:
        for name, attributes in {
            "small": 'width="63" height="63"',
            "separator": 'width="600" height="20"',
            "no size": "",
            "size in per cent": 'width="100%" height="auto"',
            "icon stored large": 'width="256" height="256" class="menu-icon"',
            "emoji": 'width="128" height="128" class="wp emoji"',
            "shown small": 'width="256" height="256" style="height:24px; width:24px"',
        }.items():
            with self.subTest(name=name):
                html = f'<img {PLATE} {attributes} data-lazy-src="/wp-content/uploads/art.webp">'
                self.assertEqual(mark(html), html)

    def test_other_markup_passes_through(self) -> None:
        for html in (
            '<img src="/art.webp" width="600" height="400">',
            '<iframe data-lazy-src="/player" width="600" height="400"></iframe>',
            "",
            None,
        ):
            with self.subTest(html=html):
                self.assertEqual(mark(html), html)

    def test_pictures_start_a_screen_ahead_and_never_later_than_asked(self) -> None:
        self.assertEqual(
            run_php("array_map(fn($value) => call('rocket_lazyload_threshold', $value), [300, '300', null, 1500])"),
            [1000, 1000, 1000, 1500],
        )

    def test_the_rules_are_in_the_head_and_the_script_in_the_footer(self) -> None:
        page = run_php("[call('wp_enqueue_scripts'), $hooks['wp_enqueue_scripts'][1], $printed]")
        self.assertEqual(page[1], 2**63 - 1, "the icon font rule must come later than the theme's own")
        printed = page[2]
        self.assertTrue(printed["footer"])
        for kind in ("css", "js"):
            self.assertNotIn("/*", printed[kind], "readers do not need comments")
            self.assertNotIn("</", printed[kind], "the text stands inside a tag")
        self.assertLess(len(printed["css"]) + len(printed["js"]), 4000, "the code is part of every page")
        self.assertIn("[data-hs-skeleton]:not(.lazyloaded, .error)", printed["css"])

    def test_movement_is_only_for_those_who_did_not_ask_for_less(self) -> None:
        css = run_php("[call('wp_enqueue_scripts'), $printed['css']]")[1]
        outside = re.sub(r"@media \(prefers-reduced-motion: no-preference\) \{.*", "", css)
        self.assertIn("animation:", css)
        self.assertNotIn("animation:", outside)

    def test_icons_come_from_the_file_the_theme_uses(self) -> None:
        """A theme update that renames the icon font must reach the rule that keeps icons blank until it loads."""
        css = run_php("[call('wp_enqueue_scripts'), $printed['css']]")[1]
        address = re.search(r'url\("(/wp-content/themes/Newspaper_new/)(images/icons/newspaper\.woff\?\d+)"\)', css)
        self.assertIsNotNone(address)
        self.assertIn(f"url('{address[2]}')", THEME_ICONS.read_text(encoding="utf-8"))

    def test_the_script_is_valid(self) -> None:
        completed = subprocess.run(["node", "--check", str(SCRIPT)], capture_output=True, text=True)
        self.assertEqual(completed.returncode, 0, completed.stderr)


if __name__ == "__main__":
    unittest.main()
