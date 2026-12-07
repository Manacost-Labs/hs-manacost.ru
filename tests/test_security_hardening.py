from __future__ import annotations

import json
import shutil
import subprocess
import tempfile
import textwrap
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PLAUSIBLE = ROOT / "wordpress/mu-plugins/plausible-analytics.php"
DECKS_MANAGER = ROOT / "wordpress/plugins/wp-manacost-decks_old/hs-deck-manager/hs-decks-manager.php"
DECKS_FRONT_JS = ROOT / "wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js"
AD_SLOTS_PUBLIC_JS = ROOT / "wordpress/mu-plugins/hs-manacost-ad-slots/public.js"
NGINX_HARDENING = ROOT / "ops/nginx/resources/00-security-hardening.conf"
CI_DEPLOY = ROOT / "ops/ci/hs-manacost-ci-deploy"
MANUAL_DEPLOY = ROOT / "ops/deploy.sh"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


class SecurityHardeningTest(unittest.TestCase):
    def test_plausible_clean_prop_strips_entity_encoded_script_tags(self) -> None:
        script = f"""
        define('ABSPATH', '/fixture/');
        function add_action($h, $cb, $p = 10, $a = 1) {{}}
        function add_filter($h, $cb, $p = 10, $a = 1) {{}}
        function get_bloginfo($show = '') {{ return 'UTF-8'; }}
        function wp_strip_all_tags($text, $remove_breaks = false) {{
            $text = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text);
            return trim(strip_tags($text));
        }}
        require {json.dumps(str(PLAUSIBLE))};
        $ref = new ReflectionMethod('Manacost_Plausible_Analytics', 'clean_prop');
        $ref->setAccessible(true);
        $raw = 'Author &lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt; Name';
        echo json_encode(['cleaned' => $ref->invoke(null, $raw, 120)]);
        """
        completed = subprocess.run(
            [PHP_BINARY, "-r", textwrap.dedent(script)],
            check=False,
            capture_output=True,
            text=True,
        )
        self.assertEqual(completed.returncode, 0, completed.stderr)
        cleaned = json.loads(completed.stdout)["cleaned"]
        self.assertNotIn("<script", cleaned.lower())
        self.assertNotIn("</script", cleaned.lower())
        self.assertEqual(cleaned, "Author Name")

    def test_decks_manager_sanitizes_feed_shortcode_without_unfiltered_html(self) -> None:
        source = DECKS_MANAGER.read_text(encoding="utf-8")
        self.assertIn("if (!current_user_can('unfiltered_html')) {", source)
        self.assertIn("$shortcode_content = wp_kses_post($shortcode_content);", source)

    def test_nginx_hardening_blocks_php_execution_in_uploads_and_cache(self) -> None:
        conf = NGINX_HARDENING.read_text(encoding="utf-8")
        self.assertIn(
            'if ($uri ~* "^/wp-content/(?:[^/]+|(?:uploads|uploads-webpc|cache|wp-rocket-config|wp-content)/.+)'
            '\\.(?:ph(?:p\\d*|tml)|pht)$")',
            conf,
        )
        self.assertIn("return 403;", conf)

    def test_nginx_blocks_php_in_writable_tooltip_and_firewall_directories(self) -> None:
        conf = NGINX_HARDENING.read_text(encoding="utf-8")
        self.assertIn(
            'if ($uri ~* "^/wp-content/(?:plugins/hs-tooltip|wflogs)/.+'
            '\\.(?:ph(?:p\\d*|tml)|pht)$") {\n    return 403;\n}',
            conf,
        )

    def test_production_deploy_keeps_code_owned_by_root(self) -> None:
        ci = CI_DEPLOY.read_text(encoding="utf-8")
        manual = MANUAL_DEPLOY.read_text(encoding="utf-8")
        production_setup = ci.split("\n  production)", 1)[1].split(";;", 1)[0]
        self.assertIn("code_owner=root", production_setup)
        start = ci.index("sync_owned_tree() {")
        method = ci[start:ci.index("\n}\n", start) + 3]
        completed = subprocess.run(
            [
                "bash", "-eu", "-c",
                "mkdir() { :; }; rsync() { printf '%s\\n' \"$@\"; }; "
                + method + "\ncode_owner=root; sync_owned_tree /test/source /test/target",
            ],
            capture_output=True,
            text=True,
            check=True,
        )
        self.assertIn("--chown=root:koloda", completed.stdout.splitlines())
        for flag in ("--chmod=go-w,ug-s", "--ignore-times", "--no-links", "--no-devices", "--no-specials"):
            self.assertIn(flag, completed.stdout.splitlines())
            self.assertIn(flag, manual)
        self.assertIn("--chown=root:koloda", manual)
        self.assertIn('if [[ "$environment" == test ]]', manual)
        for script in (ci, manual):
            self.assertLess(script.index("chmod +t"), script.index("setfacl -m"))
            self.assertIn('test -w "$target_root/wp-content"', script)

    def test_production_preflight_rejects_untrusted_paths_and_data_owners(self) -> None:
        ci = CI_DEPLOY.read_text(encoding="utf-8")
        files_start = ci.index("hs_tooltip_runtime_files=(")
        files_end = ci.index("\n)\n", files_start) + 3
        start = ci.index("  protected_directories=(")
        guard = ci[start:ci.index("  command -v setfacl", start)]
        mocks = """
workspace_real=workspace
target_root=site
id() { printf '1011\n'; }
runuser() { return 1; }
stat() {
  case "$3" in
    *.json) printf '%s\n' "$json_owner" ;;
    *) printf '0\n' ;;
  esac
}
"""
        with tempfile.TemporaryDirectory() as directory:
            fixture = Path(directory)
            (fixture / "workspace/wordpress/plugins/hs-tooltip").mkdir(parents=True)
            tooltip = fixture / "site/wp-content/plugins/hs-tooltip"
            tooltip.mkdir(parents=True)
            (tooltip / "hs_dictionary.json").write_text("{}", encoding="utf-8")
            for owner, expected in ((1011, True), (0, False)):
                completed = subprocess.run(
                    ["bash", "-eu", "-c", mocks + f"json_owner={owner}\n" + ci[files_start:files_end] + "\n" + guard],
                    cwd=fixture, capture_output=True, text=True, check=False,
                )
                self.assertEqual(completed.returncode == 0, expected, completed.stderr)
            (tooltip / "assets").symlink_to(fixture / "workspace", target_is_directory=True)
            completed = subprocess.run(
                ["bash", "-eu", "-c", mocks + "json_owner=1011\n" + ci[files_start:files_end] + "\n" + guard],
                cwd=fixture, capture_output=True, text=True, check=False,
            )
            self.assertNotEqual(completed.returncode, 0)
            self.assertIn("unprotected production destination", completed.stderr)

    def test_public_ajax_beacons_use_client_side_dedupe_and_batching(self) -> None:
        ad_js = AD_SLOTS_PUBLIC_JS.read_text(encoding="utf-8")
        self.assertIn("VIEW_DEDUPE_MS = 120 * 1000", ad_js)
        self.assertIn("window.sessionStorage.getItem('hs-ad-v:' + id)", ad_js)

        decks_js = DECKS_FRONT_JS.read_text(encoding="utf-8")
        self.assertIn("const deckViewFlushDelay = 20000;", decks_js)
        self.assertIn("navigator.sendBeacon", decks_js)


if __name__ == "__main__":
    unittest.main()
