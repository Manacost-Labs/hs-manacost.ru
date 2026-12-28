import os
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / "wordpress/mu-plugins/hs-morph"
OPS = ROOT / "ops/morph"


def php(*arguments):
    return subprocess.run(["php", *arguments], cwd=ROOT, capture_output=True, text=True, timeout=30)


class MorphModuleTest(unittest.TestCase):
    def test_client_names_and_catalogue(self):
        result = php("tests/morph/verify.php")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("PASS", result.stdout)

    def test_only_loopback_addresses_are_accepted(self):
        code = """
            define('ABSPATH', '/'); define('HS_MORPH_URL', $argv[1]);
            function get_option() { return false; }
            function wp_doing_cron() { return true; }
            require $argv[2];
            echo HS_Morph_Client::allowed() ? 'yes' : 'no';
        """
        allowed = {
            "http://127.0.0.1:18096": "yes",
            "http://127.0.0.1:18096/": "yes",
            "http://localhost:18097": "yes",
            "http://[::1]:18096": "yes",
            "https://example.org": "no",
            "http://example.org:18096": "no",
            "http://127.0.0.1.example.org:18096": "no",
            "http://127.0.0.1@example.org:18096": "no",
            "http://127.0.0.1:18096/detect?x=1": "no",
            "http://127.0.0.1:99999": "no",
            "http://10.0.0.1:18096": "no",
            "": "no",
        }
        for url, expected in allowed.items():
            with self.subTest(url=url):
                result = php("-r", code, "--", url, str(MODULE / "client.php"))
                self.assertEqual(result.stdout, expected, result.stderr)

    def test_loader_waits_for_the_whole_folder(self):
        # A release puts the loader in place seconds before its folder.
        code = """
            define('ABSPATH', '/');
            $dir = sys_get_temp_dir() . '/hs-morph-' . getmypid(); mkdir($dir . '/hs-morph', 0700, true);
            copy($argv[1], $dir . '/hs-morph.php'); copy($argv[2], $dir . '/hs-morph/client.php');
            require $dir . '/hs-morph.php';
            echo class_exists('HS_Morph_Client', false) ? 'loaded' : 'waits';
            unlink($dir . '/hs-morph.php'); unlink($dir . '/hs-morph/client.php'); rmdir($dir . '/hs-morph'); rmdir($dir);
        """
        result = php("-r", code, "--", str(ROOT / "wordpress/mu-plugins/hs-morph.php"), str(MODULE / "client.php"))
        self.assertEqual(result.stdout, "waits", result.stderr)

    def test_every_request_goes_through_the_gated_client(self):
        for path in MODULE.glob("*.php"):
            source = path.read_text(encoding="utf-8")
            with self.subTest(path=path.name):
                self.assertEqual(len(re.findall(r"wp_(?:safe_)?remote_|curl_|file_get_contents|fsockopen", source)),
                                 source.count("wp_remote_post(\n") + source.count("wp_safe_remote_post()")
                                 + source.count("wp_remote_retrieve_"))
                self.assertEqual("wp_remote_post(\n" in source, path.name == "client.php")

    def test_titles_do_not_ask_when_all_decks_are_processed(self):
        detector = (ROOT / "wordpress/plugins/wp-manacost-decks_old/includes/class-archetype-detector.php").read_text(
            encoding="utf-8")
        self.assertIn("self::assign_deck($post_id, false)", detector)
        self.assertLess(detector.index("self::match_by_code("), detector.index("self::normalize_title($post->post_title)"))


# The smallest program that looks like Morph to the installer.
SERVER = """
import json, sys
from http.server import BaseHTTPRequestHandler, HTTPServer

class Handler(BaseHTTPRequestHandler):
    def reply(self, value):
        body = json.dumps(value).encode()
        self.send_response(200); self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body)
    def do_GET(self): self.reply({"ok": True, "version": "VERSION"})
    def do_POST(self): self.reply({"results": [{"hero_class": "DRUID", "archetype": "Chef Druid", "confidence": "high"}]})
    def log_message(self, *args): pass

HTTPServer(("127.0.0.1", int(sys.argv[sys.argv.index("--port") + 1])), Handler).serve_forever()
"""


class MorphInstallTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        # Releases are closed to writing, also for the cleanup.
        self.addCleanup(subprocess.run, ["chmod", "-R", "u+w", folder.name], check=True)
        self.base = Path(folder.name)
        self.ops = self.base / "ops"
        shutil.copytree(OPS, self.ops)
        self.prefix = self.base / "root"
        self.prefix.mkdir()
        self.app = self.prefix / "srv/manacost-morph"
        self.unit = self.prefix / "etc/systemd/system/manacost-morph.service"
        self.source = self.base / "source"
        (self.source / "archetype_engine").mkdir(parents=True)
        (self.source / "data").mkdir()
        (self.source / "data/cards.json").write_text("{}")
        (self.source / "tests").mkdir()
        (self.source / "tests/junk.py").write_text("")
        self.git("init", "-q")
        self.first, self.second = self.commit("one"), self.commit("two")
        self.broken = self.commit("bad", "raise SystemExit('does not start')")

    def git(self, *arguments):
        return subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@example.org", "-c", "commit.gpgsign=false",
                               "-C", str(self.source), *arguments], check=True, capture_output=True, text=True).stdout.strip()

    def commit(self, version, code=SERVER):
        (self.source / "archetype_engine/__main__.py").write_text(code.replace("VERSION", version))
        self.git("add", ".")
        self.git("commit", "-qm", version)
        return self.git("rev-parse", "HEAD")

    def install(self, *arguments, sha=None):
        if sha:
            (self.ops / "REVISION").write_text(sha + "\n")
        return subprocess.run([str(self.ops / "install.sh"), "--prefix", str(self.prefix), "--source", str(self.source), *arguments],
                              capture_output=True, text=True, timeout=60)

    def link(self, name):
        path = self.app / name
        return os.readlink(path) if path.is_symlink() else None

    def test_dry_run_changes_nothing(self):
        result = self.install(sha=self.first)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("dry run: no changes", result.stdout)
        self.assertEqual(list(self.prefix.iterdir()), [])

    def test_install_update_repeat_and_way_back(self):
        result = self.install("--apply", sha=self.first)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("healthy, knowledge one", result.stdout)
        release = self.app / "releases" / self.first
        self.assertEqual(sorted(path.name for path in release.iterdir()), ["archetype_engine", "data"])
        self.assertEqual([path for path in [release, *release.rglob("*")] if path.stat().st_mode & 0o222], [])
        self.assertEqual(self.unit.read_bytes(), (OPS / "manacost-morph.service").read_bytes())
        self.assertEqual((self.link("current"), self.link("previous")), (f"releases/{self.first}", None))
        self.assertIn("nothing to do", self.install("--apply").stdout)

        self.assertEqual(self.install("--apply", sha=self.second).returncode, 0)
        self.assertEqual((self.link("current"), self.link("previous")), (f"releases/{self.second}", f"releases/{self.first}"))
        self.assertIn("dry run", self.install("--rollback").stdout)
        self.assertEqual(self.link("current"), f"releases/{self.second}")
        self.assertEqual(self.install("--rollback", "--apply").returncode, 0)
        self.assertEqual((self.link("current"), self.link("previous")), (f"releases/{self.first}", f"releases/{self.second}"))
        self.assertEqual([path.name for path in self.app.iterdir() if path.name.startswith(".")], [])

    def test_a_foreign_clone_runs_nothing(self):
        # The installer works as root, the clone belongs to somebody else: its settings must stay settings.
        marker = self.base / "ran"
        self.git("config", "filter.trap.smudge", f"touch {marker}; cat")
        self.git("config", "uploadpack.packObjectsHook", f"touch {marker}; exec \"$@\"")
        (self.source / ".git/info").mkdir(exist_ok=True)
        (self.source / ".git/info/attributes").write_text("* filter=trap\n")
        hook = self.source / ".git/hooks/post-checkout"
        hook.parent.mkdir(exist_ok=True)
        hook.write_text(f"#!/bin/sh\ntouch {marker}\n")
        hook.chmod(0o755)
        result = self.install("--apply", sha=self.first)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.link("current"), f"releases/{self.first}")
        self.assertFalse(marker.exists(), "a program from the settings of the source clone was run")

    def test_a_clone_is_never_trusted_for_everybody(self):
        script = (OPS / "install.sh").read_text(encoding="utf-8")
        self.assertNotIn("safe.directory", script)

    def test_every_restart_forgets_earlier_failures(self):
        # Five starts in five minutes are the limit of the unit, and going back is one more of them.
        script = (OPS / "install.sh").read_text(encoding="utf-8")
        self.assertEqual(script.count("systemctl restart"), 1)
        self.assertRegex(script, r'systemctl reset-failed "\$name\.service" [^\n]*\n\s*systemctl restart')

    def test_a_broken_release_is_never_switched_on(self):
        self.install("--apply", sha=self.first)
        result = self.install("--apply", sha=self.broken)
        self.assertEqual(result.returncode, 1)
        self.assertIn("nothing was switched", result.stderr)
        self.assertEqual(self.link("current"), f"releases/{self.first}")
        self.assertEqual([path.name for path in (self.app / "releases").iterdir()], [self.first])
        self.assertEqual([path.name for path in self.app.iterdir() if path.name.startswith(".")], [])

    def test_unexpected_input_is_refused(self):
        for sha in ("main", self.first[:12], self.first + "\n" + self.first, "../../etc"):
            with self.subTest(sha=sha):
                self.assertEqual(self.install("--apply", sha=sha).returncode, 1)
        self.assertEqual(self.install("--apply", sha="0" * 40).returncode, 1)
        self.assertEqual(self.install("--rollback", "--apply", sha=self.first).returncode, 1)
        self.app.mkdir(parents=True, exist_ok=True)
        (self.app / "current").symlink_to("/etc")
        self.assertIn("unexpected place", self.install("--apply", sha=self.first).stderr)
        self.assertEqual(self.link("current"), "/etc")
        self.assertEqual(self.install("--unknown").returncode, 2)

    def test_the_unit_is_closed_and_agrees_with_the_client(self):
        unit = (OPS / "manacost-morph.service").read_text()
        for line in ("DynamicUser=true", "StateDirectory=manacost-morph", "IPAddressDeny=any", "IPAddressAllow=localhost",
                     "SocketBindDeny=any", "ProtectSystem=strict", "NoNewPrivileges=true", "Restart=on-failure"):
            self.assertIn(line + "\n", unit)
        self.assertRegex(unit, r"(?m)^MemoryMax=\d+M$")
        self.assertRegex(unit, r"(?m)^CPUQuota=\d+%$")
        port = re.search(r"--host 127\.0\.0\.1 --port (\d+)", unit)[1]
        self.assertIn(f"SocketBindAllow=ipv4:tcp:{port}\n", unit)
        self.assertIn(f"live_port={port}\n", (OPS / "install.sh").read_text())
        self.assertIn(f"http://127.0.0.1:{port}", (MODULE / "client.php").read_text())
        self.assertRegex((OPS / "REVISION").read_text(), r"\A[0-9a-f]{40}\n\Z")


if __name__ == "__main__":
    unittest.main()
