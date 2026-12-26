from __future__ import annotations

import json
import shutil
import subprocess
import tempfile
import time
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

    def test_legacy_data_guard_covers_all_normalized_filename_characters(self) -> None:
        rule = next(line for line in NGINX_HARDENING.read_text().splitlines() if "imagify-backup" in line)
        self.assertIn("(?s:.*)", rule)

    def test_runtime_directory_guards_precede_nested_php_and_static_handlers(self) -> None:
        nginx = shutil.which("nginx") or "/usr/sbin/nginx"
        if not Path(nginx).is_file():
            self.skipTest("local nginx unavailable")
        directories = (
            "blogs", "cgi-bin", "conf", "imagify-backup",
            "wp-content/ai1wm-backups", "wp-content/hs-editor-assets", "wp-content/smush-webp",
            "wp-content/upgrade", "wp-content/upgrade-temp-backup", "wp-content/w3tc-config",
        )
        cases = [(f"/{directory}/sub/probe.php", 403) for directory in directories]
        cases += [
            ("/cgi-bin/probe.PHTML", 403), ("/conf/probe.php8/path", 403),
            ("/wp-config.php.bak-20261206-sec", 404), ("/wp-config.php~", 404),
            ("/wp-content/hs-editor-assets/editor.css", 200), ("/imagify-backup/banner.png", 200),
            ("/wp-admin/edit.php", 201), ("/blogs-editorial/article/", 200),
        ]
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            sock = root / "nginx.sock"
            config = root / "nginx.conf"
            config.write_text(rf"""daemon off; master_process off;
                pid {root}/pid; error_log {root}/error.log;
                events {{ worker_connections 32; }}
                http {{ access_log off; client_body_temp_path {root}/body;
                    server {{ listen unix:{sock}; server_name hs-manacost.ru hs-manacost.com;
                        include {NGINX_HARDENING};
                        location / {{ location ~ \.php$ {{ return 201; }} return 200; }}
                    }}
                }}""")
            args = [nginx, "-p", tmp, "-c", str(config)]
            subprocess.run([*args, "-t"], check=True, capture_output=True)
            server = subprocess.Popen(args, stderr=subprocess.DEVNULL)
            try:
                for _ in range(100):
                    if sock.exists() or server.poll() is not None:
                        break
                    time.sleep(0.02)
                for host in ("hs-manacost.ru", "hs-manacost.com"):
                    for target, objects in (("/", "'none'"), ("/post/?q=1", "'none'"),
                                            ("/wp-admin/edit.php", "'self'"), ("/wp-admin-other/", "'none'")):
                        with self.subTest(host=host, page=target):
                            headers = subprocess.check_output([
                                "curl", "--noproxy", "*", "--unix-socket", str(sock), "--max-time", "2",
                                "-sS", "-o", "/dev/null", "-D", "-", f"http://{host}{target}",
                            ], text=True).splitlines()
                            policies = [line.partition(":")[2].strip() for line in headers
                                        if line.lower().startswith("content-security-policy:")]
                            self.assertEqual(len(policies), 1)
                            directives = {parts[0]: parts[1:] for raw in policies[0].split(";")
                                          if (parts := raw.split())}
                            self.assertEqual(directives, {
                                "frame-ancestors": ["'self'", "https://views.manacost.app"],
                                "base-uri": ["'self'"], "object-src": [objects],
                            })
                            self.assertIn("X-Content-Type-Options: nosniff", headers)
                            self.assertIn("X-Frame-Options: SAMEORIGIN", headers)
                    for path, status in cases:
                        with self.subTest(host=host, path=path):
                            result = subprocess.check_output([
                                "curl", "--noproxy", "*", "--unix-socket", str(sock), "--max-time", "2",
                                "-sS", "-o", "/dev/null", "-w", "%{http_code}", f"http://{host}{path}",
                            ], text=True)
                            self.assertEqual(int(result), status)
            finally:
                server.terminate()
                server.wait(timeout=5)

    def test_production_deploy_keeps_code_owned_by_root(self) -> None:
        ci = CI_DEPLOY.read_text(encoding="utf-8")
        manual = MANUAL_DEPLOY.read_text(encoding="utf-8")
        production_setup = ci.split("target_root=", 1)[1].split("git -C", 1)[0]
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
        self.assertNotIn('if [[ "$environment" == test ]]', manual)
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
