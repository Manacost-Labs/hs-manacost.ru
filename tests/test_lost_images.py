"""Where the script for lost pictures is printed. What it does in a browser: tests/lost-images/browser.mjs."""
from __future__ import annotations

import json
import re
import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PLUGINS = ROOT / "wordpress/mu-plugins"
PLUGIN = PLUGINS / "hs-lost-images.php"
SCRIPT = PLUGINS / "hs-lost-images/lost-images.js"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"
PLACES = ("is_admin", "is_feed", "is_preview", "is_robots", "is_trackback", "is_embed")


def run_plugin(place: str = "") -> dict[str, object]:
    pages = "".join(f"function {name}() {{ return {json.dumps(name == place)}; }}\n" for name in PLACES)
    code = f"""
    define('ABSPATH', '/');
    $actions = []; $filters = [];
    function add_action($hook, $callback, $priority = 10) {{ $GLOBALS['actions'][] = [$hook, $priority, $callback]; }}
    function add_filter($hook, $callback) {{ $GLOBALS['filters'][$hook] = $callback; }}
    function plugin_dir_url($file) {{ return 'https://fixture.invalid/wp-content/mu-plugins/'; }}
    function wp_make_link_relative($url) {{ return preg_replace('#^https?://[^/]+#', '', $url); }}
    function esc_url($url) {{ return $url; }}
    function wp_print_inline_script_tag($data, $attributes) {{ echo '<script id="' . $attributes['id'] . '">' . $data . '</script>'; }}
    {pages}
    require {json.dumps(str(PLUGIN))};
    ob_start();
    foreach ($actions as $action) {{ call_user_func($action[2]); }}
    echo json_encode([
        'html' => ob_get_clean(),
        'hooks' => array_map(fn($action) => [$action[0], $action[1]], $actions),
        'exclusions' => array_map(fn($callback) => [$callback(['kept']), $callback(false), $callback($callback([]))], $filters),
    ]);
    """
    completed = subprocess.run([PHP_BINARY, "-r", code], capture_output=True, text=True, check=True)
    return json.loads(completed.stdout)


class LostImagesTest(unittest.TestCase):
    def test_the_script_stands_before_every_picture_of_a_public_page(self) -> None:
        page = run_plugin()
        # A browser reports a failed picture once, so nothing may postpone or fetch the listener.
        self.assertEqual(page["hooks"], [["wp_head", 2]])
        self.assertIn(SCRIPT.read_text(encoding="utf-8"), page["html"])
        self.assertNotIn(" src=", page["html"].split("<script", 1)[1].split(">", 1)[0])
        self.assertLess(len(page["html"]), 6000, "the code is part of every page")

    def test_the_art_of_a_lost_cover_comes_from_the_same_host_and_exists(self) -> None:
        art = re.findall(r'url\("([^"]+)"\)', run_plugin()["html"])
        self.assertEqual(len(art), 2)
        for url in art:
            self.assertTrue(url.startswith("/wp-content/mu-plugins/"), url)
            self.assertTrue((PLUGINS / url.removeprefix("/wp-content/mu-plugins/")).is_file(), url)

    def test_an_editor_and_a_feed_get_the_article_as_it_is(self) -> None:
        for place in PLACES:
            with self.subTest(place=place):
                self.assertEqual(run_plugin(place)["html"], "")

    def test_optimizers_leave_the_script_where_it_is(self) -> None:
        exclusions = run_plugin()["exclusions"]
        self.assertEqual(set(exclusions), {
            "rocket_delay_js_exclusions", "rocket_excluded_inline_js_content", "rocket_exclude_defer_js",
            "perfmatters_delay_js_exclusions", "perfmatters_defer_js_exclusions", "perfmatters_minify_js_exclusions",
        })
        for hook, (added, broken, twice) in exclusions.items():
            with self.subTest(hook=hook):
                self.assertEqual(added, ["kept", "hs-lost-images"])
                self.assertEqual(broken, ["hs-lost-images"])
                self.assertEqual(twice, ["hs-lost-images"])
        self.assertIn("hs-lost-images", SCRIPT.read_text(encoding="utf-8").splitlines()[0], "optimizers look for the marker in the code")

    def test_the_script_is_valid(self) -> None:
        completed = subprocess.run(["node", "--check", str(SCRIPT)], capture_output=True, text=True)
        self.assertEqual(completed.returncode, 0, completed.stderr)


if __name__ == "__main__":
    unittest.main()
