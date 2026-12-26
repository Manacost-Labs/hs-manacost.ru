from __future__ import annotations

import json
import re
import shutil
import zlib
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/manacost-color-scheme.php"
ASSETS = ROOT / "wordpress/mu-plugins/manacost-color-scheme"
DARK_CSS = ASSETS / "dark.css"
TOGGLE_JS = ASSETS / "toggle.js"
BOX_SKINS = ROOT / "wordpress/plugins/manacost-shortcodes/addons/skins/includes/css/shortcodes.css"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"
DARK_ROOT = 'html[data-hs-theme="dark"]'


class ColorSchemePluginTest(unittest.TestCase):
    def run_plugin(self, *, admin: bool = False, feed: bool = False) -> dict[str, object]:
        script = f"""
        define('ABSPATH', '/');
        $actions = [];
        $filters = [];
        $scripts = [];
        $admin = {json.dumps(admin)};
        $feed = {json.dumps(feed)};

        function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {{
            $GLOBALS['actions'][$hook][] = [$callback, $priority];
        }}
        function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) {{
            $GLOBALS['filters'][$hook][] = $callback;
        }}
        function is_admin() {{ return $GLOBALS['admin']; }}
        function is_feed() {{ return $GLOBALS['feed']; }}
        function is_preview() {{ return false; }}
        function is_robots() {{ return false; }}
        function is_trackback() {{ return false; }}
        function is_embed() {{ return false; }}
        function plugin_dir_url($file) {{ return 'https://fixture.invalid/wp-content/mu-plugins/'; }}
        function wp_make_link_relative($url) {{ return preg_replace('#^https?://[^/]+#', '', $url); }}
        function wp_json_encode($value, $flags = 0) {{ return json_encode($value, $flags); }}
        function esc_attr($value) {{ return htmlspecialchars((string) $value, ENT_QUOTES); }}
        function wp_print_inline_script_tag($data, $attributes = []) {{
            $html = '<script';
            foreach ($attributes as $name => $value) {{
                $html .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
            }}
            echo $html . '>' . $data . '</script>';
        }}
        function wp_enqueue_script($handle, $src, $deps = [], $ver = false, $args = []) {{
            $GLOBALS['scripts'][$handle] = [$src, $ver, $args];
        }}

        require {json.dumps(str(PLUGIN))};
        foreach ($actions['wp_enqueue_scripts'] ?? [] as $entry) {{
            call_user_func($entry[0]);
        }}
        $head = [];
        foreach ($actions['wp_head'] ?? [] as $entry) {{
            ob_start();
            call_user_func($entry[0]);
            $head[] = ['priority' => $entry[1], 'html' => ob_get_clean()];
        }}
        $exclusions = [];
        foreach ($filters as $hook => $callbacks) {{
            $value = [];
            foreach ($callbacks as $callback) {{
                $value = call_user_func($callback, $value);
            }}
            $exclusions[$hook] = $value;
        }}

        echo json_encode([
            'head' => $head,
            'scripts' => $scripts,
            'exclusions' => $exclusions,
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

    def boot_html(self, result: dict[str, object]) -> str:
        return "".join(entry["html"] for entry in result["head"] if "manacost-color-scheme-boot" in entry["html"])

    def test_boot_script_applies_saved_dark_choice_before_theme_styles(self) -> None:
        result = self.run_plugin()
        boot = [entry for entry in result["head"] if "manacost-color-scheme-boot" in entry["html"]]

        self.assertEqual(1, len(boot))
        self.assertLessEqual(boot[0]["priority"], 2)
        html = boot[0]["html"]
        self.assertIn("localStorage.getItem('hs-color-scheme')", html)
        self.assertIn("currentScript", html)
        self.assertIn("data-hs-theme", html)
        # Root-relative so the hs-manacost.com mirror loads its own copy.
        self.assertIn('data-manacost-dark-css="/wp-content/mu-plugins/manacost-color-scheme/dark.css?ver=', html)
        self.assertIn("d.write(", html)
        self.assertNotIn("hs-manacost.ru", html)
        # The opt-in toggle never follows the OS preference at launch.
        self.assertNotIn("prefers-color-scheme", html)

    def test_asset_versions_follow_file_content(self) -> None:
        # Static files are served immutable for a year: a changed file must get a new URL.
        result = self.run_plugin()
        html = self.boot_html(result)
        dark_hash = format(zlib.crc32(DARK_CSS.read_bytes()), "08x")
        toggle_hash = format(zlib.crc32(TOGGLE_JS.read_bytes()), "08x")
        self.assertIn(f"dark.css?ver=1.0.0-{dark_hash}", html)
        self.assertEqual(f"1.0.0-{toggle_hash}", result["scripts"]["manacost-color-scheme"][1])

    def test_toggle_styles_are_printed_for_every_reader(self) -> None:
        html = "".join(entry["html"] for entry in self.run_plugin()["head"])

        self.assertIn('<style id="manacost-color-scheme-toggle">', html)
        self.assertIn(".hs-scheme-toggle", html)

    def test_toggle_script_is_deferred_in_footer(self) -> None:
        scripts = self.run_plugin()["scripts"]

        self.assertIn("manacost-color-scheme", scripts)
        src, version, args = scripts["manacost-color-scheme"]
        self.assertTrue(src.endswith("/manacost-color-scheme/toggle.js"))
        self.assertTrue(version)
        self.assertEqual({"in_footer": True, "strategy": "defer"}, args)

    def test_scripts_are_kept_out_of_optimizer_delay(self) -> None:
        exclusions = self.run_plugin()["exclusions"]

        for hook in (
            "rocket_delay_js_exclusions",
            "perfmatters_delay_js_exclusions",
            "rocket_excluded_inline_js_content",
        ):
            self.assertIn(hook, exclusions)
            self.assertIn("manacost-color-scheme", "".join(exclusions[hook]))

    def test_nothing_is_printed_outside_public_pages(self) -> None:
        for kwargs in ({"admin": True}, {"feed": True}):
            result = self.run_plugin(**kwargs)
            self.assertEqual("", "".join(entry["html"] for entry in result["head"]))
            self.assertEqual([], result["scripts"])


class DarkStylesheetContractTest(unittest.TestCase):
    def setUp(self) -> None:
        self.css = re.sub(r"/\*.*?\*/", "", DARK_CSS.read_text(encoding="utf-8"), flags=re.S)

    def rules(self) -> list[tuple[str, str]]:
        return [(m.group(1).strip(), m.group(2)) for m in re.finditer(r"([^{}]+)\{([^{}]*)\}", self.css)]

    @staticmethod
    def top_level_selectors(selector_list: str) -> list[str]:
        selectors, depth, current = [], 0, ""
        for char in selector_list:
            depth += {"(": 1, ")": -1}.get(char, 0)
            if char == "," and depth == 0:
                selectors.append(current)
                current = ""
            else:
                current += char
        return selectors + [current]

    def test_every_rule_is_scoped_to_the_dark_scheme(self) -> None:
        for selector_list, _ in self.rules():
            for selector in self.top_level_selectors(selector_list):
                self.assertTrue(
                    selector.strip().startswith(DARK_ROOT),
                    f"unscoped dark selector: {selector.strip()}",
                )

    def test_raw_colours_live_only_in_the_token_block(self) -> None:
        rules = self.rules()
        self.assertEqual(DARK_ROOT, rules[0][0])
        self.assertIn("--hs-dark-surface", rules[0][1])
        raw = re.compile(r"#[0-9a-fA-F]{3,8}\b|rgba?\(")
        for selector, body in rules[1:]:
            self.assertIsNone(raw.search(body), f"raw colour outside tokens in {selector}")

    def test_ads_and_images_are_not_restyled(self) -> None:
        for selector_list, body in self.rules():
            self.assertNotRegex(selector_list, r"\bimg\b|iframe|filter:")
            self.assertNotIn("filter:", body)


    def test_no_stylesheet_follows_the_device_theme(self) -> None:
        # The page stays light for a reader whose device is dark: a device query would repaint only a part of it.
        plugins = ("hs-tooltip", "koloda-content-shortcodes", "manacost-arena-feed", "wp-manacost-decks_old")
        folders = [ROOT / "wordpress/mu-plugins", *(ROOT / "wordpress/plugins" / name for name in plugins)]
        sheets = [sheet for folder in folders for sheet in folder.rglob("*.css")]
        self.assertGreater(len(sheets), 50)
        following = [str(sheet.relative_to(ROOT)) for sheet in sheets if "prefers-color-scheme" in sheet.read_text(encoding="utf-8")]
        self.assertEqual(following, [])

    def test_layout_rows_keep_the_light_theme_transparency(self) -> None:
        # Block titles overflow their Newspaper row (home «Поля сражений»); an opaque dark row painted over them.
        for selector_list, body in self.rules():
            if "background" in body:
                self.assertNotRegex(selector_list, r"\.(tdc-row|td-pb-row|td-ss-row|vc_row)\b", selector_list)


class ArticleBoxSkinsContractTest(unittest.TestCase):
    def test_dark_boxes_keep_their_text_colour_in_paragraphs_captions_and_headings(self) -> None:
        # The theme paints `.td-post-content p` #333, captions #444 and headings #111: all were invisible in a #333 quote of the light theme.
        css = re.sub(r"/\*.*?\*/", "", BOX_SKINS.read_text(encoding="utf-8"), flags=re.S)
        rules = [(selectors.strip(), body) for selectors, body in re.findall(r"([^{}]+)\{([^{}]*)\}", css)]
        text_box = r"\.su-(?:quote|tabs|spoiler)-style-[\w-]+(?: \.su-tabs-pane|>\.su-spoiler-content)?"
        dark = {selector for selector, body in rules if re.fullmatch(text_box, selector) and re.search(r"(?:^|;)color:#eee\b", body)}
        self.assertEqual(len(dark), 8, sorted(dark))
        readable = [selectors for selectors, body in rules if selectors.startswith(".td-post-content :is(") and body == "color:inherit"]
        self.assertEqual(len(readable), 1)
        boxes, _, texts = readable[0].removeprefix(".td-post-content :is(").partition(") ")
        self.assertEqual(texts, ":is(p,figcaption,h1,h2,h3,h4,h5,h6)")
        self.assertEqual(set(boxes.split(",")), dark)


class ToggleScriptContractTest(unittest.TestCase):
    def test_toggle_is_an_accessible_button_with_persisted_choice(self) -> None:
        source = TOGGLE_JS.read_text(encoding="utf-8")

        self.assertIn("'hs-color-scheme'", source)
        self.assertIn("aria-pressed", source)
        self.assertIn("type = 'button'", source)
        # Top-right strip on tablets/desktop, next to search on phones.
        self.assertIn(".td-header-sp-top-widget", source)
        self.assertIn(".td-search-btns-wrap", source)
        # Every recolouring is reverted verbatim and ads/media are never touched.
        self.assertIn("data-hs-light-style", source)
        self.assertIn(".manacost-rsya-inline", source)
        completed = subprocess.run(["node", "--check", str(TOGGLE_JS)], capture_output=True, text=True)
        self.assertEqual(0, completed.returncode, completed.stderr)


if __name__ == "__main__":
    unittest.main()
