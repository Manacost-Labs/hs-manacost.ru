from __future__ import annotations

import json
import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
POSTHOG_PLUGIN = ROOT / "wordpress/mu-plugins/manacost-posthog.php"
PLAUSIBLE_PLUGIN = ROOT / "wordpress/mu-plugins/plausible-analytics.php"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"
KEY = "phc_testtoken0123456789abcdef"


class PostHogBridgeTest(unittest.TestCase):
    def render(
        self,
        *,
        defines: dict[str, object] | None = None,
        path: str = "/",
        logged_in: bool = False,
        singular: bool = False,
        front: bool = False,
        with_plausible: bool = False,
    ) -> str:
        defines = {"MANACOST_POSTHOG_CONFIG_FILE": "/nonexistent/posthog.json", **(defines or {})}
        constants = "".join(
            f"define({json.dumps(name)}, {json.dumps(value)});" for name, value in defines.items()
        )
        call = (
            "Manacost_Plausible_Analytics::render_tracker();"
            if with_plausible
            else "Manacost_PostHog::render();"
        )
        script = f"""
        define('ABSPATH', '/');
        {constants}
        $_SERVER['REQUEST_URI'] = {json.dumps(path)};
        function add_action(...$args) {{}}
        function add_filter(...$args) {{}}
        function wp_unslash($value) {{ return $value; }}
        function wp_parse_url($url, $component = -1) {{ return parse_url($url, $component); }}
        function wp_json_encode($value, $flags = 0) {{ return json_encode($value, $flags); }}
        function is_user_logged_in() {{ return {json.dumps(logged_in)}; }}
        function is_admin() {{ return false; }}
        function is_front_page() {{ return {json.dumps(front)}; }}
        function is_home() {{ return false; }}
        function is_singular($type = '') {{ return {json.dumps(singular)}; }}
        function is_page() {{ return false; }}
        function is_search() {{ return false; }}
        function is_404() {{ return false; }}
        function is_category() {{ return false; }}
        function is_tag() {{ return false; }}
        function is_archive() {{ return false; }}
        function get_post_type() {{ return 'post'; }}
        function get_queried_object_id() {{ return 0; }}
        function esc_attr($value) {{ return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }}
        function plugins_url($path, $file) {{ return '/' . $path; }}
        function wp_enqueue_script(...$args) {{}}
        require {json.dumps(str(POSTHOG_PLUGIN))};
        require {json.dumps(str(PLAUSIBLE_PLUGIN))};
        ob_start();
        {call}
        echo ob_get_clean();
        """
        result = subprocess.run(
            [PHP_BINARY, "-r", script], check=True, capture_output=True, text=True, timeout=30
        )
        return result.stdout

    @staticmethod
    def enabled(**extra: object) -> dict[str, object]:
        return {
            "MANACOST_POSTHOG_ENABLED": True,
            "MANACOST_POSTHOG_KEY": KEY,
            "MANACOST_POSTHOG_HOST": "https://hs-manacost.ru/ph",
            **extra,
        }

    def config_of(self, html: str) -> dict[str, str]:
        start = html.index("window.hsPostHogConfig=") + len("window.hsPostHogConfig=")
        return json.loads(html[start : html.index(";</script>", start)])

    def test_off_by_default_and_without_full_config(self) -> None:
        self.assertEqual(self.render(), "")
        self.assertEqual(self.render(defines={"MANACOST_POSTHOG_KEY": KEY, "MANACOST_POSTHOG_HOST": "https://eu.i.posthog.com"}), "")
        self.assertEqual(self.render(defines=self.enabled(MANACOST_POSTHOG_ENABLED="1")), "")
        self.assertEqual(self.render(defines=self.enabled(MANACOST_POSTHOG_KEY="phx_personal_api_key_000000000000")), "")
        self.assertEqual(self.render(defines=self.enabled(MANACOST_POSTHOG_HOST="http://eu.i.posthog.com")), "")
        self.assertEqual(self.render(defines=self.enabled(MANACOST_POSTHOG_HOST="https://x.test/\"><script>")), "")

    def test_server_file_config_defaults_to_eu_cloud(self) -> None:
        import tempfile

        with tempfile.TemporaryDirectory() as tmp:
            file = Path(tmp) / "production.json"
            file.write_text(json.dumps({"enabled": True, "key": KEY}))
            config = self.config_of(self.render(defines={"MANACOST_POSTHOG_CONFIG_FILE": str(file)}, front=True))
            self.assertEqual(config, {"key": KEY, "host": "https://eu.i.posthog.com", "section": "home"})
            # Constants win over the file, so wp-config can switch it off.
            self.assertEqual(self.render(defines={"MANACOST_POSTHOG_CONFIG_FILE": str(file), "MANACOST_POSTHOG_ENABLED": False}), "")
            for broken in ({"enabled": False, "key": KEY}, {"enabled": "true", "key": KEY}, {"enabled": True, "key": "phx_personal_000000000000000000"}, "not json"):
                with self.subTest(broken=broken):
                    file.write_text(broken if isinstance(broken, str) else json.dumps(broken))
                    self.assertEqual(self.render(defines={"MANACOST_POSTHOG_CONFIG_FILE": str(file)}), "")

    def test_disabled_plausible_output_is_unchanged(self) -> None:
        html = self.render(with_plausible=True, front=True)
        self.assertNotIn("hsPostHogConfig", html)
        self.assertNotIn("hs-analytics-consent", html)
        self.assertIn('data-domain="hs-manacost.ru"', html)

    def test_logged_in_readers_are_not_tracked(self) -> None:
        self.assertEqual(self.render(defines=self.enabled(), logged_in=True), "")

    def test_enabled_prints_config_and_bridge_before_plausible(self) -> None:
        html = self.render(defines=self.enabled(), with_plausible=True, path="/meta/wild/?q=secret")
        config = self.config_of(html)
        self.assertEqual(config, {"key": KEY, "host": "https://hs-manacost.ru/ph", "section": "meta"})
        self.assertNotIn("secret", html)
        self.assertLess(html.index("hsPostHogConfig"), html.index('src="https://hs-manacost.ru/mca/script.js"'))
        self.assertIn("Object.defineProperty(window, 'plausible'", html)
        # Optimizer exclusions match this marker, which must be inside both inline scripts.
        self.assertEqual(html.count("hsPostHogConfig"), 2)
        # No PostHog SDK: no autocapture, session recording, surveys or remote config can be switched on.
        self.assertNotIn("posthog.init", html)
        self.assertNotIn("array.js", html)

    def test_sections(self) -> None:
        cases = {
            "/battleground/strategies/mehanizmy.html": "bg_strategies",
            "/battleground/heroes/": "bg",
            "/meta/": "meta",
            "/standard/meta/wild/mag/": "meta",
            "/vs-radar/": "meta",
            "/archetypes/wild/mag/": "archetypes",
            "/hearthstone-top-decks/mag/": "decks",
            "/deck/blood-dk/": "decks",
            "/arena-decks/": "arena",
            "/library/": "cards",
            "/viprazdel/": "vip",
            "/category/novosti/page/2/": "feed",
        }
        for path, section in cases.items():
            with self.subTest(path=path):
                self.assertEqual(self.config_of(self.render(defines=self.enabled(), path=path))["section"], section)
        self.assertEqual(self.config_of(self.render(defines=self.enabled(), front=True))["section"], "home")
        self.assertEqual(self.config_of(self.render(defines=self.enabled(), singular=True, path="/some-article/"))["section"], "article")

    def test_bridge_script(self) -> None:
        node = shutil.which("node")
        if not node:
            self.skipTest("node is not installed")
        subprocess.run([node, "--check", "wordpress/mu-plugins/manacost-posthog/bridge.js"], cwd=ROOT, check=True)
        subprocess.run([node, "--test", "tests/posthog/bridge.test.js"], cwd=ROOT, check=True, timeout=60)


if __name__ == "__main__":
    unittest.main()
