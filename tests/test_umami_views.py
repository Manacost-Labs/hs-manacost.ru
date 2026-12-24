import json
import os
from pathlib import Path
import re
import subprocess
import unittest
from html.parser import HTMLParser

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/umami-views.php"
TRACKER = "https://hs-manacost.ru/mcv/script.js"
WEBSITE = "abffad81-3558-4aa0-b264-3e605c7c1465"
RENDER = """
define('ABSPATH', '/');
$hooks = [];
function add_action($name, $handler, $priority = 10) { $GLOBALS['hooks'][$name][] = $handler; }
function add_filter($name, $handler, $priority = 10) { add_action($name, $handler, $priority); }
function wp_get_environment_type() { return $GLOBALS['argv'][2]; }
function home_url() { return 'https://' . $GLOBALS['argv'][3]; }
function is_admin() { return $GLOBALS['argv'][4] === 'admin'; }
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES); }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES); }
if (is_file($argv[1])) { require $argv[1]; }
foreach ($hooks['wp_head'] ?? [] as $handler) { $handler(); }
if (isset($argv[5])) {
    $rules = [];
    foreach ($hooks[$argv[5]] ?? [] as $handler) { $rules = $handler($rules); }
    echo json_encode($rules);
}
"""


def render(plugin=PLUGIN, environment="production", domain="hs-manacost.ru", context="public"):
    return subprocess.check_output(
        ["php", "-r", RENDER, str(plugin), environment, domain, context], text=True
    )


class Scripts(HTMLParser):
    def __init__(self):
        super().__init__()
        self.tags = []

    def handle_starttag(self, tag, attrs):
        if tag == "script":
            self.tags.append(dict(attrs))


class UmamiViewsTest(unittest.TestCase):
    def test_primary_frontend_loads_only_one_pageview_tracker(self):
        plugin = Path(os.environ.get("UMAMI_VIEWS_TEST_PLUGIN", PLUGIN))
        scripts = Scripts()
        scripts.feed(render(plugin))
        external = [tag for tag in scripts.tags if "src" in tag]
        self.assertEqual(len(external), 1, "expected exactly one tracker in wp_head")
        tag = external[0]
        self.assertEqual(tag["src"], TRACKER)
        self.assertEqual(tag["data-website-id"], WEBSITE)
        self.assertEqual(tag["data-domains"], "hs-manacost.ru")
        self.assertEqual(tag["data-auto-track"], "false")
        self.assertEqual(tag["data-exclude-search"], "true")
        self.assertEqual(tag["data-exclude-hash"], "true")

    def test_page_opened_in_place_is_one_view_with_its_own_address(self):
        inline = re.search(r'<script id="manacost-umami-pageview"[^>]*>(.*?)</script>', render(), re.S)[1]
        result = subprocess.check_output(["node", "-e", """
            const document = new EventTarget(), sent = [];
            const window = { umami: { track: change => sent.push(change
                ? change({ website: 'id', title: 'Card', url: 'https://hs-manacost.ru/library/', referrer: '' }) : 'document') } };
            eval(process.argv[1]);
            document.dispatchEvent(new Event('DOMContentLoaded'));
            document.dispatchEvent(new CustomEvent('hs:pageview', { detail: {
                url: 'https://hs-manacost.ru/library/card/?from=x#a', referrer: 'https://hs-manacost.ru/library/?q=1' } }));
            console.log(JSON.stringify(sent));
        """, inline], text=True)
        self.assertEqual(json.loads(result), ["document", {
            "website": "id", "title": "Card",
            "url": "https://hs-manacost.ru/library/card/", "referrer": "/library/",
        }])

    def test_stage_mirror_and_admin_do_not_send_production_views(self):
        plugin = Path(os.environ.get("UMAMI_VIEWS_TEST_PLUGIN", PLUGIN))
        for scenario in (
            ("staging", "hs-manacost.ru", "public"),
            ("production", "test.hs-manacost.ru", "public"),
            ("production", "hs-manacost.com", "public"),
            ("production", "hs-manacost.ru", "admin"),
        ):
            with self.subTest(scenario=scenario):
                self.assertEqual(render(plugin, *scenario), "")

    def test_optimizers_do_not_delay_tracker_until_interaction(self):
        plugin = Path(os.environ.get("UMAMI_VIEWS_TEST_PLUGIN", PLUGIN))
        for hook, matches in (
            ("rocket_delay_js_exclusions", re.search),
            ("perfmatters_delay_js_exclusions", lambda rule, target: rule in target),
        ):
            with self.subTest(hook=hook):
                rules = subprocess.check_output(
                    ["php", "-r", RENDER, str(plugin), "staging", "hs-manacost.ru", "public", hook],
                    text=True,
                )
                for target in (TRACKER, "manacost-umami-pageview"):
                    self.assertTrue(any(matches(rule, target) for rule in json.loads(rules)), target)

    def test_rocket_keeps_the_inline_activation_hook_in_the_head(self):
        plugin = Path(os.environ.get("UMAMI_VIEWS_TEST_PLUGIN", PLUGIN))
        inline = re.search(r'<script id="manacost-umami-pageview"[^>]*>(.*?)</script>', render(plugin), re.S)
        self.assertIsNotNone(inline)
        for hook in ("rocket_excluded_inline_js_content", "rocket_defer_inline_exclusions"):
            with self.subTest(hook=hook):
                rules = subprocess.check_output(
                    ["php", "-r", RENDER, str(plugin), "staging", "hs-manacost.ru", "public", hook],
                    text=True,
                )
                self.assertTrue(any(rule in inline[1] for rule in json.loads(rules)))
                if hook == "rocket_defer_inline_exclusions":
                    # The vendored DeferJS consumer quotes '#' but matches with '/'.
                    result = subprocess.run(
                        ["php", "-r", """
                            $rules = json_decode($argv[1], true);
                            $pattern = implode('|', array_map(static fn($rule) => preg_quote($rule, '#'), $rules));
                            exit(preg_match("/({$pattern})/msi", $argv[2]) === 1 ? 0 : 1);
                        """, rules, inline[1]],
                        capture_output=True,
                        text=True,
                    )
                    self.assertEqual(result.returncode, 0, result.stderr)


if __name__ == "__main__":
    unittest.main()
