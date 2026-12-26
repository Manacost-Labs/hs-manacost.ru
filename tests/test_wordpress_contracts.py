"""Compare the static inventory with registrations in disposable WordPress stubs."""

import json
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
LEGACY = "wordpress/mu-plugins/hs-manacost-seo-audit/class-legacy-shortcodes.php"


class WordPressContractsTests(unittest.TestCase):
    def scan(self, source: str) -> dict:
        with tempfile.TemporaryDirectory() as work:
            root = Path(work)
            shutil.copytree(ROOT / "ops/contracts", root / "ops/contracts")
            (root / "config").mkdir()
            (root / "config/wordpress-plugins.json").write_text(json.dumps({"plugins": [
                {"slug": "active", "origin": "custom", "status": "active"},
                {"slug": "third", "origin": "wordpress.org", "status": "active"},
                {"slug": "retired", "origin": "legacy", "status": "inactive"},
            ]}))
            (root / "wordpress/mu-plugins").mkdir(parents=True)
            for plugin in ("active", "third", "retired", "active/vendor", "active/tests"):
                base = root / "wordpress/plugins" / plugin
                base.mkdir(parents=True)
                (base / "test.php").write_text(
                    source if plugin == "active" else "<?php add_shortcode('ignored', 'callback');"
                )
            subprocess.run(["python3", "-B", "ops/contracts/scan-wordpress-contracts.py", "--write"],
                           cwd=root, check=True, timeout=10)
            return json.loads((root / "config/wordpress-contracts.json").read_text())["contracts"]

    def test_scans_calls_without_running_plugins_or_counting_text_and_method_names(self):
        found = self.scan(r"""<?php
            exit('never execute plugin code');
            // add_shortcode('not_a_shortcode', 'callback');
            $example = "get_option('fake')";
            $obj->get_option('method');
            A::get_option('static');
            function get_option($param) {}
            get_option( /* comment */ 'real', get_option('nested') );
            \add_shortcode('known', 'callback');
            add_shortcode($prefix . $id, $callback);
            get_post_meta(fn_call(1, 2), "meta_{$id}");
            current_user_can('term' === $kind ? 'edit_term' : 'edit_post', $id);
            add_action('wp_ajax_' . $variable, 'callback');
            add_action('init', 'callback');
            register_rest_route('demo/v1', '/items/' . $key, []);
            wp_schedule_event(time(), 'daily', $hook);
        """)
        for kind, names in {"capabilities": {"edit_post", "edit_term"}, "options": {"real", "nested"},
                            "shortcodes": {"known"}}.items():
            self.assertEqual(names, {row["name"] for row in found[kind] if row["resolved"]}, kind)
        for kind in ("post_meta", "shortcodes", "ajax_actions", "rest_routes", "cron_hooks"):
            self.assertEqual(1, len([row for row in found[kind] if not row["resolved"]]), kind)

    def test_constant_and_loop_values_are_scoped_to_their_own_class_and_body(self):
        found = self.scan("""<?php
            class First {
                const NAME = 'alpha';
                const TAGS = ['first', 'second'];
                function load() {
                    get_option(self::NAME);
                    foreach (self::TAGS as $tag) { add_shortcode($tag, 'cb'); }
                    add_shortcode($tag, 'cb');
                    add_action('wp_ajax_' . self::NAME, 'cb');
                }
            }
            class Second {
                const NAME = 'beta';
                function load() { get_option(self::NAME); }
            }
        """)
        self.assertEqual(["alpha", "beta"], sorted(row["name"] for row in found["options"]))
        self.assertEqual(["wp_ajax_alpha"], [row["name"] for row in found["ajax_actions"]])
        self.assertEqual(["first", "second"], sorted(row["name"] for row in found["shortcodes"] if row["resolved"]))
        self.assertEqual(1, sum(not row["resolved"] for row in found["shortcodes"]))

    def test_nested_callbacks_cannot_inherit_a_loop_value_for_their_parameter(self):
        for callback in ("function ($tag) { add_shortcode($tag, 'cb'); }",
                         "static fn(string $tag) => add_shortcode($tag, 'cb')"):
            with self.subTest(callback=callback):
                found = self.scan("""<?php
                    class Component {
                        const TAGS = ['article', 'deck'];
                        function register() {
                            foreach (self::TAGS as $tag) {
                                get_option($tag);
                                $register = %s;
                                $register('component_' . $tag);
                            }
                            foreach (self::TAGS as $tag) { current_user_can($tag); }
                        }
                    }
                """ % callback)
                self.assertEqual([False], [row["resolved"] for row in found["shortcodes"]])
                for kind in ("options", "capabilities"):
                    self.assertEqual(["article", "deck"], [row["name"] for row in found[kind] if row["resolved"]])

    def test_nested_loop_cannot_restore_an_outer_value_changed_inside_it(self):
        for change in ("$tag = 'renamed';", "(function () use (&$tag) { $tag = 'renamed'; })();"):
            with self.subTest(change=change):
                found = self.scan("""<?php
                    class Plugin {
                        const TAGS = ['article', 'deck'];
                        function load() {
                            foreach (self::TAGS as $tag) {
                                foreach (self::TAGS as $other) { get_option($other); }
                                current_user_can($tag);
                                foreach (self::TAGS as $other) { %s }
                                add_shortcode($tag, 'cb');
                            }
                        }
                    }
                """ % change)
                self.assertEqual([False], [row["resolved"] for row in found["shortcodes"]])
                for kind in ("options", "capabilities"):
                    self.assertEqual(["article", "deck"], [row["name"] for row in found[kind] if row["resolved"]])

    def test_ambiguous_values_stay_dynamic_and_named_parameters_do_not_swap_arguments(self):
        found = self.scan(r"""<?php
            get_post_meta(key: 'article_code', post_id: $id);
            get_option(option: 'feature');
            get_option(...);
            add_action(callback: 'run', hook_name: 'wp_ajax_details');
            class Plugin {
                const TAGS = ['article', 'deck'];
                function load() {
                    foreach (self::TAGS as $tag) {
                        $tag = apply_filters('prefix', $tag);
                        add_shortcode($tag, 'cb');
                    }
                }
            }
        """)
        for kind, name in (("post_meta", "article_code"), ("options", "feature"), ("ajax_actions", "wp_ajax_details")):
            self.assertEqual([name], [row["name"] for row in found[kind] if row["resolved"]])
        self.assertEqual([False], [row["resolved"] for row in found["shortcodes"]])

    def test_archived_shortcode_fallbacks_match_runtime_and_respect_existing_handlers(self):
        probe = r"""
        define('ABSPATH', '/fixture/');
        function shortcode_exists($tag) { return isset($GLOBALS['handlers'][$tag]); }
        function add_shortcode($tag, $handler) { $GLOBALS['handlers'][$tag] = $handler; }
        require $argv[1];
        HS_Manacost_SEO_Legacy_Shortcodes::register_fallbacks();
        $tags = array_keys($handlers);
        $handlers = array_fill_keys($tags, 'existing');
        HS_Manacost_SEO_Legacy_Shortcodes::register_fallbacks();
        echo json_encode([$tags, array_unique(array_values($handlers))]);
        """
        tags, kept = json.loads(subprocess.check_output(["php", "-r", probe, LEGACY], cwd=ROOT, timeout=10))
        found = self.scan((ROOT / LEGACY).read_text())
        self.assertIn("vc_row", tags)
        self.assertEqual(["existing"], kept)
        self.assertEqual(sorted(tags), sorted(row["name"] for row in found["shortcodes"] if row["resolved"]))
