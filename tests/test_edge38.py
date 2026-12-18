"""Run the actual production block with no network, WordPress or real delay."""
import base64
import json
import os
from pathlib import Path
import runpy
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
DEPLOY_SCRIPT = ROOT / "ops/ci/hs-manacost-ci-deploy"
EDGE = "/usr/local/lib/hs-manacost/edge38.py"

CURL = """#!/bin/bash
echo verify >> calls
echo "$*" >> requests
case "$mode" in
    compressed) if [[ "$*" == *--compressed* ]]; then printf old200; else printf new200; fi ;;
    tls) exit 60 ;;
    hash|both) printf old200 ;;
    timeout) if [[ "$*" == *186.246.28.244* ]]; then exit 28; fi; printf new200 ;;
    *) printf new200 ;;
esac
"""

STUBS = r"""set -euo pipefail
environment=production
target_root=$PWD/root
backup_root=$PWD/backup
workspace_real=$PWD/workspace
sleep(){ test "$1" = 65; echo delay >> calls; }
run_wp(){
  case "$2" in
    *::ci_assets*)
      echo assets >> calls
      cat >/dev/null
      echo "$2" | cut -d"'" -f2 >> batches
      if [[ $mode == assets || $mode == both ]]; then return 42; fi ;;
    *::run_async_purge*)
      echo html >> calls
      if [[ $mode == html ]]; then return 43; fi ;;
    *) exit 99 ;;
  esac
}
"""


class EdgeDeployTest(unittest.TestCase):
    def scenario(self, mode, expected, count=2, skip=False):
        source = DEPLOY_SCRIPT.read_text()
        start = source.rindex('if [[ "$environment" == production ]]; then')
        block = source[start:source.index("\nrelease_staging_refresh", start)]
        self.assertIn(EDGE, block)
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp)
            (path / "workspace/wordpress/plugins").mkdir(parents=True)
            rel = "wp-content/mu-plugins"
            for folder in ("root", "backup"):
                (path / folder / rel).mkdir(parents=True)
            curl = path / "curl"
            curl.write_text(CURL)
            curl.chmod(0o700)
            for i in range(count):
                asset = f"{rel}/item{i}." + ("js" if i % 2 else "css")
                (path / "root" / asset).write_bytes(b"new")
                saved = b"new" if mode == "unchanged" else b"old"
                (path / "backup" / asset).write_bytes(saved)
            if mode == "collect":
                (path / "backup/edge38.json").touch()
            result = subprocess.run(
                ["bash", "-c", STUBS + block.replace(EDGE, '"$HELPER"')],
                env={"PATH": tmp + os.pathsep + os.defpath, "mode": mode,
                     "skip_novosibirsk": str(skip).lower(),
                     "HELPER": str(ROOT / "ops/ci/edge38.py")},
                cwd=path, capture_output=True, text=True, timeout=15,
                stdin=subprocess.DEVNULL,
            )
            self.assertEqual(result.returncode, expected, result.stderr)
            urls = 0 if mode in ("empty", "unchanged", "collect") else count * 3
            self.assertRegex(result.stderr, rf"urls={urls} verify_seconds=[0-9]+")
            if mode == "compressed":
                self.assertIn("browser: curl=0", result.stderr)
                self.assertIn("html=0 verify=1", result.stderr)
            calls = (path / "calls").read_text().splitlines()
            if mode in ("empty", "unchanged", "collect"):
                self.assertEqual(calls, ["delay", "html"])
                return
            batches = [json.loads(base64.b64decode(line)) for line in
                       (path / "batches").read_text().splitlines()]
            self.assertTrue(all(1 <= len(batch) <= 10 for batch in batches))
            self.assertEqual(len(set(sum(batches, []))), 3 * count)
            order = ["delay"] + ["assets"] * len(batches) + ["html"]
            self.assertEqual(calls[:len(order)], order)
            self.assertEqual(set(calls[len(order):]), {"verify"})
            if mode == "both":
                self.assertIn("assets=42 html=0 verify=1", result.stderr)
            if expected == 0:
                requests = (path / "requests").read_text().splitlines()
                if skip:
                    self.assertFalse(any("186.246.28.244" in r for r in requests))
                for ip in ("57.129.183.118", "91.198.220.213"):
                    self.assertTrue(any(ip in r for r in requests))
                variants = 3 * count * (2 if skip else 3)
                self.assertEqual(calls.count("verify"), 2 * variants)
                browser = [r for r in requests if "--compressed" in r]
                self.assertEqual(len(browser), variants)
                for r in browser:
                    self.assertIn("Accept-Encoding: gzip, deflate, br", r)

    def test_skip_novosibirsk(self):
        self.scenario("ok", 0, skip=True)

    def test_only_compressed_variant_stale(self):
        self.scenario("compressed", 1)

    def test_success(self):
        self.scenario("ok", 0)

    def test_unchanged(self):
        self.scenario("unchanged", 0)

    def test_empty(self):
        self.scenario("empty", 0, 0)

    def test_asset_failure(self):
        self.scenario("assets", 42, 8)

    def test_html_failure(self):
        self.scenario("html", 43)

    def test_hash_failure(self):
        self.scenario("hash", 1)

    def test_tls_failure(self):
        self.scenario("tls", 1)

    def test_timeout(self):
        self.scenario("timeout", 1)

    def test_multiple_failures(self):
        self.scenario("both", 42)

    def test_collection_failure(self):
        self.scenario("collect", 1)

    def test_wp_consumes_stdin(self):
        self.scenario("ok", 0, 8)

    def test_unchanged_legacy_svg_is_not_a_purge_url(self):
        collect = runpy.run_path(str(ROOT / "ops/ci/edge38.py"))["collect"]
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "workspace/wordpress/plugins/hs-tooltip").mkdir(parents=True)
            rel = "wp-content/plugins/hs-tooltip/set_icon"
            live = root / "live" / rel
            old = root / "backup" / rel
            live.mkdir(parents=True)
            old.mkdir(parents=True)
            name = "Journey_to_Un'Goro_-_SVG_logo.svg"
            for directory in (live, old):
                (directory / name).write_bytes(b"same")
            (live / "new.css").write_bytes(b"changed")
            args = root / "live", root / "backup", root / "workspace"
            urls = collect(*args)
            self.assertEqual(len(urls), 3)
            self.assertIn(f"/{rel}/new.css", urls)
            (live / name).write_bytes(b"changed")
            with self.assertRaisesRegex(ValueError, "unsafe path"):
                collect(*args)
            (live / name).unlink()
            (live / name).symlink_to(old / name)
            with self.assertRaisesRegex(ValueError, "unsafe path"):
                collect(*args)

    def test_home_version(self):
        versions = runpy.run_path(str(ROOT / "ops/ci/edge38.py"))["versions"]
        path = "/wp-content/mu-plugins/hs-page-feeds/home.css"
        urls = versions(path, b"new", DEPLOY_SCRIPT, ROOT)
        self.assertIn(path + "?ver=1.0.0", urls)

    def test_install_and_compare(self):
        installer = (ROOT / "ops/ci/install-deploy-helper.sh").read_text()
        self.assertIn(EDGE, installer)
        self.assertIn('install -o root -g root -m 0755 "$edge_source" "$edge_target"', installer)
        for name in ("deploy-staging", "promote-production"):
            flow = (ROOT / f".github/workflows/{name}.yml").read_text()
            self.assertLess(flow.index("cmp --silent ops/ci/edge38.py " + EDGE),
                            flow.index("sudo /usr/local/sbin/hs-manacost-ci-deploy"))
