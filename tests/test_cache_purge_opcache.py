from __future__ import annotations

import json
import os
import re
import shutil
import subprocess
import tempfile
import unittest
import urllib.request
from pathlib import Path

from ops.ci.quality_plan import PAGE_ASSETS


ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/manacost-cache-purge.php"
FIXTURE = ROOT / "tests/fixtures/cache-purge-opcache.php"
DEPLOY_SCRIPT = ROOT / "ops/ci/hs-manacost-ci-deploy"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"

EXPECTED_NON_OPCACHE_STEPS = {
    "WP Rocket",
    "W3 Total Cache",
    "Autoptimize",
    "Perfmatters",
    "Known local cache folders",
    "WordPress object cache",
    "Reverse proxy cache",
    "Cloudflare",
}


class CachePurgeOpcacheTest(unittest.TestCase):
    def test_only_stable_deployments_with_unchanged_fpm_code_skip_the_window(self):
        source = DEPLOY_SCRIPT.read_text()
        # Exercise the real backup, sync and purge decision in disposable roots.
        sync = source[source.index("backup_path() {"):source.index("\nrun_wp() {")]
        purge = source[source.rindex('if [[ "$environment" == production ]]; then'):]
        script = r"""
set -euo pipefail
unset SECONDS
SECONDS=100
environment=production
commit_sha=fixture
code_owner=root
workspace_real=$PWD/workspace
target_root=$PWD/site
backup_root=$PWD/backup
mkdir "$backup_root"
skip_novosibirsk=false
exec 3>&1
sleep() { echo "delay $1"; }
run_wp() {
  if [[ "$2" == *::ci_assets* ]]; then echo assets; else echo purge; fi
}
python3() {
  case "$3" in
    collect) echo W10= ;;
    origin) echo origin >&3; SECONDS=$((SECONDS + 30)) ;;
    verify) echo verify >&3; echo 1 ;;
    *) exit 99 ;;
  esac
}
install() { cp "${@: -2:1}" "${@: -1}"; }
rsync() {
  local args=() arg
  for arg in "$@"; do
    [[ "$arg" == --chown=* ]] || args+=("$arg")
  done
  command rsync "${args[@]}"
}
""" + sync + "\n" + purge
        # Simulate the installed owner in the disposable, unprivileged checkout.
        script = script.replace('0, grp.getgrnam("koloda").gr_gid', 'os.getuid(), os.getgid()')
        skip_wait = ("stable", "static-assets", "patch-data")
        # FPM learns which files changed and drops its copies. Otherwise it needs a minute to notice.
        told = ("changed", "added", "deleted", "comparison-error", "asset-added", "asset-deleted", "asset-directory", "nested",
                "other-plugin", "unknown-css", "mixed", "executable", "php-tag", "untrusted-name", "patch-php")
        # Any doubt keeps the full wait, and the log names it. The number is that of the pools asked.
        doubts = {
            "a file was changed just before the release, is a link or has unsafe rights, or a folder is new.":
                dict.fromkeys(("recent", "edited-meanwhile", "symlink", "missing", "find-error", "asset-link", "hardlink", "unsafe-mode"), 0),
            "the release puts an unknown file into the root of the site.": {"public-script": 0},
            "there is no reliable list of the changed files.": {"asset-comparison-error": 0, "half-comparison": 0, "slow-comparison": 0},
            "the trees differ, but no file has new content.": {"mode-only": 0},
            "/hs-manacost-php84.sock did not confirm all 2 file(s), its answer: failed: dropped 2": {"fpm-fails": 1},
            "/hs-manacost-php84.sock did not confirm all 2 file(s), its answer: failed: ": {"fpm-hangs": 1},
            "/hs-manacost-php84.sock did not confirm all 2 file(s), its answer: dropped 0": {"fpm-wrong-count": 1},
            "/hs-manacost-php84.sock did not confirm all 2 file(s), its answer: ": {"fpm-noise": 1},
            "/6.sock did not confirm all 2 file(s), its answer: failed: ": {"second-fpm-down": 2},
        }
        kept = {scenario: (pools, reason) for reason, scenarios in doubts.items() for scenario, pools in scenarios.items()}
        # The release stops, so nothing may start the new code early.
        failed = {"collect-error": [], "origin-error": ["origin"]}
        for scenario in (*skip_wait, *told, *kept, *failed, "transfer-error"):
            with self.subTest(scenario=scenario), tempfile.TemporaryDirectory() as tmp:
                root = Path(tmp)
                workspace = root / "workspace"
                site = root / "site"
                for relative in ("mu-plugins", "plugins/example", "themes/Newspaper_new"):
                    for base in (workspace / "wordpress", site / "wp-content"):
                        folder = base / relative
                        folder.mkdir(parents=True)
                        (folder / "test.php").write_bytes(b"old")
                (workspace / "public/pwa-icons").mkdir(parents=True)
                (site / "pwa-icons").mkdir()
                (workspace / "public/service-worker.js").write_bytes(b"static")
                plugin = site / "wp-content/plugins/example/test.php"
                relative = "mu-plugins/hs-card-tile/tile.css"
                if scenario in ("patch-data", "patch-php"):
                    relative = "mu-plugins/hs-expansions/patches/37.2.2.json"
                elif scenario == "nested":
                    relative = "mu-plugins/hs-card-tile/nested/tile.css"
                elif scenario == "other-plugin":
                    relative = "plugins/example/hs-card-tile/tile.css"
                elif scenario == "unknown-css":
                    relative = "mu-plugins/hs-card-tile/other.css"
                paths = [relative]
                if scenario == "static-assets":
                    # Check all page assets alongside the shared tile in one deployment.
                    paths.extend(f"mu-plugins/hs-{page}/{name}"
                                 for page, files in PAGE_ASSETS.items() for name in files)
                for path in paths:
                    old = site / "wp-content" / path
                    new = workspace / "wordpress" / path
                    for asset in (old, new):
                        asset.parent.mkdir(parents=True, exist_ok=True)
                    old.write_bytes(b"old")
                    new.write_bytes(b"old" if scenario == "stable" else b"new")
                    os.utime(new, ns=(old.stat().st_atime_ns, old.stat().st_mtime_ns))
                # Model checkout modes independently of the test runner's umask.
                for path in root.rglob("*"):
                    path.chmod(0o755 if path.is_dir() else 0o644)
                if scenario in ("changed", "edited-meanwhile", "asset-comparison-error", "half-comparison", "slow-comparison",
                                "second-fpm-down", *failed) or scenario.startswith("fpm-"):
                    candidate = workspace / "wordpress/plugins/example/test.php"
                    candidate.write_bytes(b"new")
                    os.utime(candidate, ns=(plugin.stat().st_atime_ns, plugin.stat().st_mtime_ns))
                elif scenario == "added":
                    (workspace / "wordpress/mu-plugins/new.php").touch()
                elif scenario == "deleted":
                    (site / "wp-content/themes/Newspaper_new/stale.inc").touch()
                elif scenario == "symlink":
                    plugin.unlink()
                    plugin.symlink_to(site / "wp-content/mu-plugins/test.php")
                elif scenario == "missing":
                    shutil.rmtree(site / "wp-content/mu-plugins")
                elif scenario == "public-script":
                    (workspace / "public/test.php").write_bytes(b"new")
                elif scenario == "asset-added":
                    old.unlink()
                elif scenario == "asset-deleted":
                    new.unlink()
                elif scenario == "asset-link":
                    old.unlink()
                    old.symlink_to(plugin)
                elif scenario == "hardlink":
                    os.link(old, root / "outside.php")
                elif scenario == "asset-directory":
                    for asset in (old, new):
                        content = asset.read_bytes()
                        asset.unlink()
                        asset.mkdir()
                        (asset / "hidden.php").write_bytes(content)
                elif scenario == "mixed":
                    drift = old.parent / "runtime.inc"
                    drift.write_bytes(b"old")
                    replacement = new.parent / drift.name
                    replacement.write_bytes(b"new")
                    os.utime(replacement, ns=(drift.stat().st_atime_ns, drift.stat().st_mtime_ns))
                elif scenario in ("executable", "mode-only"):
                    new.chmod(0o755)
                    if scenario == "mode-only":
                        new.write_bytes(b"old")
                elif scenario == "php-tag":
                    new.write_bytes(b"/* <?= 1 ?> */")
                elif scenario == "patch-data":
                    old.write_bytes(b'[{"name":"old"}]')
                    new.write_bytes(b'[{"name":"new"}]')
                elif scenario == "patch-php":
                    new.write_bytes(b'["<?php"]')
                elif scenario == "unsafe-mode":
                    new.write_bytes(b"old")
                    plugin.chmod(0o666)
                elif scenario == "untrusted-name":
                    for base, content in ((site / "wp-content", b"before"), (workspace / "wordpress", b"after")):
                        (base / "mu-plugins/one\ntwo").write_bytes(content)
                untouched = site / "wp-content/mu-plugins/test.php"
                original_inode = untouched.stat().st_ino if untouched.exists() else None
                fcgi = root / "cgi-fcgi"
                fcgi.write_text(f'''#!/bin/sh
echo drop >&3
asked={root}/asked-$(basename "$3" .sock)
cat >"$asked"
[ "$REQUEST_METHOD $SCRIPT_FILENAME" = "POST /usr/local/lib/hs-manacost/drop-bytecode.php" ] || exit 1
[ "$CONTENT_LENGTH" = "$(wc -c <"$asked")" ] || exit 1
[ -z "$DEPLOY_SECRET" ] || exit 1
rm {root}/asks-as-nginx || exit 1
echo "PHP message: a trace with paths of the server" >&2
case "{scenario} $3" in
  "second-fpm-down "*/6.sock) exit 1 ;;
  "fpm-hangs "*) trap "" TERM; exec sleep 60 ;;
  "fpm-wrong-count "*) echo dropped 0; exit ;;
  "fpm-noise "*) head -c 400000 /dev/zero | tr '\\000' '\\033'; echo '##[error]100%'; exit ;;
esac
printf 'Content-type: text/html\\r\\n\\r\\ndropped %s' "$(tr -cd '\\000' <"$asked" | wc -c)"
[ "{scenario}" != fpm-fails ]
''')
                fcgi.chmod(0o700)
                # A release does not depend on the journal of the server.
                for name, commands in (("runuser", '[ "$1 $2 $3" = "-u www-data --" ] && touch asks-as-nginx || exit 1\nshift 3\nexec "$@"'),
                                       ("logger", "cat >journal\nexit 1")):
                    (root / name).write_text(f"#!/bin/sh\n{commands}\n")
                    (root / name).chmod(0o700)
                notes = root / "notes"
                notes.mkdir()
                # ctime cannot be backdated. Advance only the observation cutoff.
                probe = script if scenario == "recent" else script.replace("65 seconds ago", "tomorrow")
                if scenario in ("find-error", "comparison-error"):
                    failing_tool = root / ("find" if scenario == "find-error" else "diff")
                    failing_tool.write_text("#!/bin/sh\nexit 2\n")
                    failing_tool.chmod(0o700)
                elif scenario == "edited-meanwhile":
                    # Somebody changes a file after the backup has copied it.
                    copy = root / "cp"
                    copy.write_text('#!/bin/sh\n/bin/cp "$@" && sleep 0.02 && echo >>site/wp-content/mu-plugins/test.php\n')
                    copy.chmod(0o700)
                elif scenario == "half-comparison":
                    half = root / "half-list"
                    half.write_text("#!/bin/sh\nprintf 'site/wp-content/plugins/example/test.php\\0'\necho '##[error]PHP message' >&2\nexit 1\n")
                    half.chmod(0o700)
                    probe = probe.replace('/usr/bin/python3 -I - "$backup_root" ', f'{half} "$backup_root" ')
                elif scenario == "slow-comparison":
                    slow = root / "slow-list"
                    slow.write_text("#!/bin/sh\nexec sleep 60\n")
                    slow.chmod(0o700)
                    probe = probe.replace('timeout 15 /usr/bin/python3 -I - "$backup_root" ', f'timeout 0.2 {slow} "$backup_root" ')
                elif scenario == "fpm-hangs":
                    probe = probe.replace("--kill-after=1s 5s ", "--kill-after=1s 0.2s ")
                elif scenario == "collect-error":
                    probe = probe.replace("collect) echo W10= ;;", "collect) return 1 ;;")
                elif scenario == "origin-error":
                    probe = probe.replace("origin) echo origin >&3; ", "origin) echo origin >&3; return 1; ")
                elif scenario == "asset-comparison-error":
                    # Fail only the MU comparison. All other comparisons still succeed.
                    probe = probe.replace("/usr/bin/python3 -I - ", "/bin/false ")
                elif scenario == "transfer-error":
                    probe = probe.replace('command rsync ', 'if [[ "$*" == *--files-from=* ]]; then return 23; fi\n  command rsync ')
                result = subprocess.run(
                    ["bash", "-c", probe], cwd=root, text=True, capture_output=True, timeout=10,
                    env={"PATH": tmp + os.pathsep + os.defpath, "TMPDIR": str(notes), "DEPLOY_SECRET": "1"},
                )
                self.assertEqual([], list(notes.iterdir()))
                if scenario == "transfer-error":
                    self.assertEqual(result.returncode, 23, result.stderr)
                    self.assertNotIn("purge", result.stdout)
                    continue
                calls = [line for line in result.stdout.splitlines() if not line.startswith("Deployed ")]
                if scenario in failed:
                    self.assertEqual((1, failed[scenario]), (result.returncode, calls), result.stderr)
                    continue
                self.assertEqual(result.returncode, 0, result.stderr)
                # The origin took 30 of the 65 seconds. After a drop the rest does not matter.
                wait = [] if scenario in skip_wait else ["delay 6"] if scenario in told else ["delay 35"]
                pools, reason = kept.get(scenario, (2 * (scenario in told), None))
                self.assertEqual(calls, ["origin", *["drop"] * pools, "assets", "verify", *wait, "purge"])
                # The release log says which of the two it was, and why.
                self.assertEqual(scenario in told, "\nFPM dropped its copies of " in result.stderr, result.stderr)
                reasons = re.findall("^FPM wait kept: (.*)$", result.stderr, re.MULTILINE)
                self.assertEqual(reason is not None, len(reasons) == 1, result.stderr)
                if reason:
                    self.assertIn(reason, reasons[0])
                    # The log is public. What a pool prints stays short and harmless there, its errors stay on the server.
                    self.assertRegex(reasons[0], r"\A[\w .,:()/-]{1,320}\Z")
                self.assertNotIn("PHP message", result.stderr)
                journal = root / "journal"
                self.assertEqual(scenario in kept and (pools > 0 or scenario == "half-comparison"),
                                 journal.exists() and "PHP message" in journal.read_text())
                # The cleanup on the server keeps a backup for ever when it holds anything else.
                self.assertLessEqual({path.name for path in (root / "backup").iterdir()},
                                     {"wp-content", "pwa-icons", "edge38.json", "edge38.batches"})
                if scenario in told:
                    asked = [path.read_bytes() for path in sorted(root.glob("asked-*"))]
                    self.assertEqual([asked[0]] * 2, asked)
                    before, after = ({path.relative_to(top): path.read_bytes() for path in top.rglob("*") if path.is_file()}
                                     for top in (root / "backup/wp-content", site / "wp-content"))
                    changed = {path for path in {*before, *after} if before.get(path) != after.get(path)}
                    self.assertTrue(changed)
                    self.assertEqual(sorted(str(site / "wp-content" / path) + "\0" for path in changed),
                                     sorted(re.findall(r"[^\0]*\0", os.fsdecode(asked[0]))))
                if scenario in skip_wait:
                    self.assertEqual(untouched.stat().st_ino, original_inode)
                    snapshot = root / "backup/wp-content/mu-plugins/test.php"
                    self.assertFalse(untouched.samefile(snapshot))
                    self.assertEqual(snapshot.read_bytes(), b"old")
                if scenario == "unsafe-mode":
                    self.assertFalse(plugin.stat().st_mode & 0o022)
                if scenario == "untrusted-name":
                    self.assertEqual((untouched.parent / "one\ntwo").read_bytes(), b"after")
                if scenario == "hardlink":
                    self.assertFalse(old.samefile(root / "outside.php"))
                    self.assertEqual((root / "outside.php").read_bytes(), b"old")
                if scenario == "deleted":
                    self.assertFalse((site / "wp-content/themes/Newspaper_new/stale.inc").exists())
                if scenario == "patch-data":
                    self.assertEqual(old.read_bytes(), new.read_bytes())
                    self.assertEqual((root / "backup/wp-content" / relative).read_bytes(), b'[{"name":"old"}]')
                if scenario == "static-assets":
                    for path in paths:
                        self.assertEqual((site / "wp-content" / path).read_bytes(), b"new", path)
                        self.assertEqual((root / "backup/wp-content" / path).read_bytes(), b"old", path)
                if scenario == "changed":
                    self.assertEqual(plugin.read_bytes(), b"new")

    def test_php_runs_new_code_as_soon_as_it_drops_the_old(self):
        """The site's PHP looks at a file again only after a minute. PHP's own web server keeps compiled code the same way."""
        old, new = "page 1, part 1, old file", "page 2, part 2, no file"
        for setting, unaware, answer, after in (("opcache.enable=1", old, "dropped 4", new), ("opcache.enable=0", new, "dropped 4", new),
                                                # Here PHP may not drop anything, so it confirms nothing.
                                                ("opcache.restrict_api=/nonexistent", old, "dropped 0", old)):
            with self.subTest(setting=setting), tempfile.TemporaryDirectory() as directory:
                site = Path(directory).resolve()
                page, part, gone = (site / name for name in ("page.php", "part.php", "gone.php"))
                page.write_text("<?php require 'part.php'; echo 'page 1, ', PART, ', ', (@include 'gone.php') ?: 'no file';")
                part.write_text("<?php const PART = 'part 1';")
                gone.write_text("<?php return 'old file';")
                shutil.copy(ROOT / "ops/ci/drop-bytecode.php", site)
                settings = ("opcache.enable=1", "opcache.revalidate_freq=60", "opcache.file_update_protection=0", setting)
                server = subprocess.Popen(
                    [PHP_BINARY, *(part for setting in settings for part in ("-d", setting)), "-S", "127.0.0.1:0", "-t", str(site)],
                    stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, text=True)
                try:
                    address = re.search(r"\((http://\S+)\) started", server.stderr.readline())[1]

                    def ask(name, body=None):
                        with urllib.request.urlopen(f"{address}/{name}", body, timeout=10) as answer:
                            return answer.read().decode()

                    self.assertEqual(old, ask("page.php"))
                    for path in (page, part):
                        path.with_suffix(".new").write_text(path.read_text().replace(" 1", " 2"))
                        path.with_suffix(".new").replace(path)
                    gone.unlink()
                    self.assertEqual(unaware, ask("page.php"))
                    # A removed stylesheet was never compiled.
                    changed = b"".join(os.fsencode(path) + b"\0" for path in (page, part, gone, site / "gone.css"))
                    self.assertEqual(answer, ask("drop-bytecode.php", changed).splitlines()[-1])
                    self.assertEqual(after, ask("page.php"))
                finally:
                    server.kill()
                    server.communicate()

    def test_every_pool_that_runs_the_site_is_told(self):
        pools = {socket for folder in ("ops/nginx", "ops/reader") for path in (ROOT / folder).rglob("*.conf")
                 for socket in re.findall(r"^\s*fastcgi_pass unix:([^;]+);", path.read_text(), re.MULTILINE)}
        told = re.search(r"\n  for socket in (.+); do\n    answer=", DEPLOY_SCRIPT.read_text())[1].split()
        self.assertEqual(sorted(pools), sorted(told))

    def test_the_script_for_php_is_installed_and_compared_before_a_release(self):
        installed = "/usr/local/lib/hs-manacost/drop-bytecode.php"
        installer = (ROOT / "ops/ci/install-deploy-helper.sh").read_text()
        self.assertIn(f"bytecode_target='{installed}'\n", installer)
        self.assertIn('install -o root -g root -m 0644 "$bytecode_source" "$bytecode_target"\n', installer)
        self.assertIn(f"SCRIPT_FILENAME={installed} ", DEPLOY_SCRIPT.read_text())
        promotion = (ROOT / ".github/workflows/promote-production.yml").read_text()
        self.assertLess(promotion.index(f"cmp --silent ops/ci/drop-bytecode.php {installed}\n"),
                        promotion.index("sudo /usr/local/sbin/hs-manacost-ci-deploy"))
        step = re.search(r"- name: Verify installed WordPress and Reader deployment helpers\n +run: \|\n(.+?)\n\n", promotion, re.DOTALL)[1]
        with tempfile.TemporaryDirectory() as directory:
            server, release = Path(directory) / "server", Path(directory) / "release/ops/ci"
            for path in re.findall(r"/usr/local/\S+", step):
                copy, source = Path(f"{server}{path}"), release / Path(path).name
                for file in (copy, source):
                    file.parent.mkdir(parents=True, exist_ok=True)
                    file.write_text(path)
            verify = ["bash", "-ec", step.replace("/usr/local/", f"{server}/usr/local/")]
            script, copy = release / "drop-bytecode.php", Path(f"{server}{installed}")
            self.assertEqual(0, subprocess.run(verify, cwd=release.parents[1]).returncode)
            copy.write_text("another version")
            self.assertNotEqual(0, subprocess.run(verify, cwd=release.parents[1]).returncode)
            # A rollback names a release that did not have the script yet.
            script.unlink()
            self.assertEqual(0, subprocess.run(verify, cwd=release.parents[1]).returncode)

    def run_scenario(self, scenario: str) -> dict:
        with tempfile.TemporaryDirectory() as temporary_directory:
            completed = subprocess.run(
                [
                    PHP_BINARY,
                    "-d",
                    "disable_functions=opcache_reset",
                    str(FIXTURE),
                    str(PLUGIN),
                    scenario,
                    temporary_directory,
                ],
                check=False,
                capture_output=True,
                text=True,
            )
        self.assertEqual(completed.returncode, 0, completed.stderr)
        return json.loads(completed.stdout)

    def assert_full_purge_steps_remain(self, result: dict, preserve_min=False) -> None:
        self.assertEqual(result["min_marker_exists"], preserve_min)
        self.assertEqual(result["object_cache"], 0)
        steps = ["cache-busting", "used-css"]
        self.assertEqual(result["rocket"], steps if preserve_min else ["minify", *steps])
        self.assertEqual(result["actions"], ["perfmatters_clear_cache", "perfmatters_clear_used_css"])
        self.assertEqual(len(result["remote_posts"]), 2)
        self.assertFalse(result["local_cache_marker_exists"])
        self.assertTrue(EXPECTED_NON_OPCACHE_STEPS.issubset(result["result_names"]))
        self.assertEqual(result["failed"], 0)

    def test_deck_publication_and_updates_refresh_html_without_removing_shared_assets(self) -> None:
        for source in ("deck_publish", "deck_update"):
            with self.subTest(source=source):
                result = self.run_scenario(source)
                self.assertTrue(result["min_marker_exists"])
                self.assertEqual(result["rocket"], ["cache-busting", "used-css"])
                self.assertFalse(result["local_cache_marker_exists"])
                self.assertEqual(len(result["remote_posts"]), 2)
                self.assertEqual(result["failed"], 0)

    def test_purges_keep_tls_verification_and_target_only_the_canonical_home_url(self) -> None:
        result = self.run_scenario("manual")
        self.assertTrue(all(request.get("sslverify") is not False for request in result["remote_post_args"]))
        cloudflare_request = next(
            request
            for url, request in zip(result["remote_posts"], result["remote_post_args"])
            if "cloudflare.com" in url
        )
        self.assertEqual(json.loads(cloudflare_request["body"]), {"files": ["https://example.test/"]})

    def test_full_reverse_proxy_purge_sends_no_url_list(self) -> None:
        result = self.run_scenario("manual")
        proxy_bodies = [
            request["body"]
            for url, request in zip(result["remote_posts"], result["remote_post_args"])
            if "cloudflare.com" not in url
        ]
        self.assertEqual(proxy_bodies, [{"token": "fixture-token", "cluster": "1"}])

    def test_deployment_asset_purge_sends_only_the_changed_urls_to_each_edge(self) -> None:
        result = self.run_scenario("ci_assets")
        self.assertIsNone(result["ci_assets_error"])
        self.assertEqual(result["remote_posts"], ["https://edge.fixture/purge"])
        self.assertEqual(
            result["remote_post_args"][0]["body"],
            {
                "token": "fixture-token",
                "cluster": "0",
                "urls": "/wp-content/mu-plugins/hs-manacost-site-header/site-header.css?ver=0.2.0-a9596133\n"
                "/wp-content/themes/Newspaper_new/style.css",
            },
        )
        self.assertEqual(result["opcache"], 0)
        self.assertEqual(result["object_cache"], 0)

    def test_deployment_asset_purge_rejects_unsafe_paths_and_non_targeted_edges(self) -> None:
        for scenario, error in (
            ("ci_assets_invalid_path", "Invalid asset path"),
            ("ci_assets_outside_cli", "CLI only"),
            ("ci_assets_object_batch", "Invalid URL batch"),
            ("ci_assets_numeric_object_batch", "Invalid URL batch"),
            ("ci_assets_oversized_batch", "Invalid URL batch"),
            ("ci_assets_untargeted_edge", "Targeted edge purge failed"),
        ):
            with self.subTest(scenario=scenario):
                result = self.run_scenario(scenario)
                self.assertEqual(result["ci_assets_error"], error)
                if scenario != "ci_assets_untargeted_edge":
                    self.assertEqual(result["remote_posts"], [])

    def test_failed_scheduler_keeps_delayed_image_batch_or_reports_loss(self):
        for scenario in ("images_zero", "images_exception", "images_lost"):
            with self.subTest(scenario=scenario):
                result = self.run_scenario(scenario)
                self.assertIsNone(result["exception"])
                self.assertEqual(result["remote_posts"], [])
                self.assertEqual(result["scheduled_events"], [])
                if scenario == "images_lost":
                    self.assertEqual(result["failed"], 1)
                    self.assertNotIn("private", str(result["results"]))
                    continue
                self.assertEqual(len(result["cron"]), 1)
                delay, hook, args = result["cron"][0]
                self.assertGreater(delay, 120)
                self.assertEqual((hook, args), ("manacost_cache_purge_images", [["/wp-content/uploads/2027/a.jpg"], 0]))

    def test_partial_edge_failures_keep_the_middle_edge_and_report_failure(self):
        for scenario in ("partial_content", "partial_assets"):
            with self.subTest(scenario=scenario):
                result = self.run_scenario(scenario)
                self.assertEqual(result["remote_posts"][:3], [
                    "https://dead.fixture/purge", "https://edge.fixture/purge", "https://bad.fixture/purge",
                ])
                if scenario == "partial_assets":
                    self.assertIsNotNone(result["ci_assets_error"])
                else:
                    self.assertEqual(result["failed"], 1)
                    self.assertTrue(result["remote_posts"][-1].startswith("https://api.cloudflare.com/"))
                    self.assertNotIn("fixture-token", str(result["results"]))
                    self.assertEqual(len(result["scheduled_events"]), 1)

    def test_edge_retry_targets_only_failed_nodes_and_stops_after_two_retries(self):
        for scenario, retries, failed in (("partial_recovered", 1, 0), ("partial_exhausted", 2, 1)):
            with self.subTest(scenario=scenario):
                result = self.run_scenario(scenario)
                self.assertEqual(len(result["scheduled_events"]), retries)
                self.assertNotIn("https:", str(result["scheduled_events"]))
                self.assertEqual(result["remote_posts"][4:], [
                    "https://dead.fixture/purge", "https://bad.fixture/purge",
                ] * retries)
                self.assertEqual(result["failed"], failed)
                self.assertTrue(all(call["body"]["cluster"] == "0" for call in result["remote_post_args"][4:]))

    def test_pending_save_hooks_coalesce_and_both_edges_get_last_edit_at_window_end(self):
        for count in (2, 10):
            with self.subTest(count=count):
                result = self.run_scenario(f"edits_{count}")
                self.assertEqual(len(result["scheduled_events"]), 1)
                self.assertIn(result["scheduled_events"][0][0], (20, 21))
                self.assertEqual(result["updates"], {
                    "https://first.fixture/purge": [1, count],
                    "https://second.fixture/purge": [1, count],
                })

    def test_burst_after_first_purge_has_one_trailing_refresh_even_on_cron(self):
        for scenario in ("burst_posts", "burst_cron", "burst_menu", "burst_mixed"):
            with self.subTest(scenario=scenario):
                result = self.run_scenario(scenario)
                events = result["scheduled_events"] + result["cron"]
                self.assertEqual(len(events), 1)
                self.assertIn(events[0][0], range(28, 32))
                self.assertFalse(result["local_cache_marker_exists"])
                self.assertEqual(result["min_marker_exists"], scenario != "burst_mixed")
                self.assertEqual(result["remote_posts"].count("https://edge.fixture/purge"), 2)

    def test_ready_sidecars_schedule_a_purge_of_only_their_own_urls(self) -> None:
        result = self.run_scenario("images_ready")
        events = result["scheduled_events"]
        for hook in ("hs_local_image_optimizer_sidecars_ready", "manacost_cache_purge_images"):
            self.assertIn([hook, 10, 2], result["registered_actions"])

        # The origin remembers a missing sidecar for up to 120 s; purging earlier
        # would let an edge cache the original again.
        self.assertTrue(all(delay > 120 for delay, _, _ in events))
        self.assertEqual({hook for _, hook, _ in events}, {"manacost_cache_purge_images"})
        batches = [args[0] for _, _, args in events]
        self.assertTrue(all(len(batch) <= 10 for batch in batches))
        self.assertEqual(
            sum(batches, []),
            [f"/wp-content/uploads/2026/12/cover-{size}.jpg" for size in range(1, 11)]
            + ["/wp-content/uploads/2026/12/Квест-Воин.png"],
        )

    def test_image_purge_reaches_every_edge_without_other_purges(self) -> None:
        result = self.run_scenario("images_all_edges")

        self.assertEqual(result["remote_posts"], ["https://dead.fixture/purge", "https://edge.fixture/purge"])
        self.assertEqual(
            [request["body"] for request in result["remote_post_args"]],
            [{"token": "fixture-token", "cluster": "0", "urls": "/wp-content/uploads/2026/12/a.jpg"}] * 2,
        )
        self.assertEqual(result["scheduled_events"], [])
        self.assertTrue(result["local_cache_marker_exists"])

    def test_unreachable_edge_does_not_block_the_others_and_is_retried(self) -> None:
        result = self.run_scenario("images_dead_edge")

        # The second purge does not wait for the edge that has just failed.
        self.assertEqual(
            result["remote_posts"],
            ["https://dead.fixture/purge", "https://edge.fixture/purge", "https://edge.fixture/purge"],
        )
        self.assertEqual(
            [args for _, _, args in result["scheduled_events"]],
            [[["/wp-content/uploads/2026/12/a.jpg"], 1], [["/wp-content/uploads/2026/12/b.jpg"], 1]],
        )

    def test_rejected_batch_is_retried_without_skipping_the_edge_for_others(self) -> None:
        result = self.run_scenario("images_rejected")

        self.assertEqual(len(result["remote_posts"]), 4)
        self.assertEqual([args[1] for _, _, args in result["scheduled_events"]], [1, 1])

    def test_edge_that_does_not_confirm_a_targeted_purge_is_retried(self) -> None:
        self.assertEqual(len(self.run_scenario("images_untargeted")["scheduled_events"]), 1)

    def test_image_purge_retries_are_bounded(self) -> None:
        self.assertEqual(self.run_scenario("images_dead_edge_last_attempt")["scheduled_events"], [])

    def test_image_purge_never_sends_an_empty_or_unsafe_list(self) -> None:
        # A request without URLs would purge the whole edge cache.
        self.assertEqual(self.run_scenario("images_unsafe")["remote_posts"], [])

    def test_ip_proxy_endpoints_keep_hostname_verification_when_pinned_to_an_edge(self) -> None:
        runtime = (ROOT / "wordpress/mu-plugins/manacost-cache-purge/runtime.php").read_text(encoding="utf-8")

        self.assertIn("CURLOPT_RESOLVE", runtime)
        self.assertIn("CURLOPT_SSL_VERIFYPEER => true", runtime)
        self.assertIn("CURLOPT_SSL_VERIFYHOST => 2", runtime)
        self.assertNotIn("CURLOPT_SSL_VERIFYPEER => false", runtime)

    def test_automatic_post_lifecycle_purges_skip_opcache_but_keep_other_purge_steps(self) -> None:
        for source in (
            "content_post",
            "updated_post",
            "status_post_publish_to_draft",
            "after_update_post",
            "after_publish_post",
            "delete_post",
            "status_post",
            "content_page",
            "content_custom",
        ):
            with self.subTest(source=source):
                result = self.run_scenario(source)
                self.assertEqual(result["opcache"], 0)
                self.assertNotIn("PHP OPcache", result["result_names"])
                self.assert_full_purge_steps_remain(result, preserve_min=True)

    def test_non_post_automatic_sources_and_scheduled_and_manual_purges_keep_opcache_reset(self) -> None:
        for source in ("async_ci_deploy", "async_unknown", "async_default", "scheduled", "manual"):
            with self.subTest(source=source):
                result = self.run_scenario(source)
                self.assertEqual(result["opcache"], 1)
                self.assertIn("PHP OPcache", result["result_names"])
                self.assert_full_purge_steps_remain(result)

    def test_deployment_purge_reports_its_own_results_without_reading_shared_option_state(self) -> None:
        result = self.run_scenario("async_ci_deploy")
        deploy_script = DEPLOY_SCRIPT.read_text(encoding="utf-8")

        self.assertEqual(result["direct_failed"], 0)
        self.assertNotIn("option pluck manacost_cache_purge_last_results", deploy_script)

    def test_deployment_purge_returns_a_failure_to_its_caller(self) -> None:
        result = self.run_scenario("async_ci_deploy_reverse_failure")

        self.assertEqual(result["direct_failed"], 1)

    def test_novosibirsk_purge_is_skipped_only_for_the_explicit_maintenance_flag(self) -> None:
        strict = self.run_scenario("reverse_config_both_edges")
        maintenance = self.run_scenario("reverse_config_novosibirsk_maintenance")

        self.assertEqual(
            strict["reverse_endpoints"],
            ["https://57.129.183.118/purge", "https://186.246.28.244/purge"],
        )
        self.assertEqual(
            maintenance["reverse_endpoints"],
            ["https://57.129.183.118/purge"],
        )

    def test_automatic_post_purge_records_a_reverse_proxy_failure_and_runs_later_steps(self) -> None:
        result = self.run_scenario("content_post_reverse_failure")
        self.assertEqual(result["opcache"], 0)
        self.assertEqual(result["failed"], 1)
        self.assertEqual(len(result["remote_posts"]), 2)
        self.assertTrue(result["remote_posts"][-1].startswith("https://api.cloudflare.com/"))
        self.assertIn("Cloudflare", result["result_names"])

    def test_newspaper_theme_option_changes_invalidate_every_public_cache_layer(self) -> None:
        result = self.run_scenario("theme_options_changed")

        self.assertIn(["update_option_td_011", 200, 3], result["registered_actions"])
        self.assertEqual(result["opcache"], 0)
        self.assertNotIn("PHP OPcache", result["result_names"])
        self.assert_full_purge_steps_remain(result)

    def test_unchanged_newspaper_theme_options_do_not_purge(self) -> None:
        result = self.run_scenario("theme_options_unchanged")

        self.assertEqual(result["remote_posts"], [])
        self.assertEqual(result["result_names"], [])
        self.assertEqual(result["scheduled_events"], [])

    def test_throttled_theme_option_change_is_deferred_instead_of_dropped(self) -> None:
        result = self.run_scenario("theme_options_throttled")

        self.assertEqual(result["remote_posts"], [])
        self.assertEqual(len(result["scheduled_events"]), 1)
        self.assertEqual(result["scheduled_events"][0][1:], ["manacost_cache_async_purge", ["deferred_change"]])


    def test_saving_a_deck_clears_the_feed_page_on_the_mirror_too(self) -> None:
        # hs-manacost.com is a working mirror: its WP Rocket copy of the deck feed
        # must not stay stale for the whole cache lifespan after a new deck.
        result = self.run_scenario("decks_listing")
        self.assertEqual(result["page_cache_files"], ["hs-manacost.com/news/index-https-webp.html"])

    def test_deck_engagement_counters_do_not_purge_listing_cache(self) -> None:
        # Public copy/vote counter writes happen thousands of times a day and must not wipe
        # /hearthstone-top-decks/ WP Rocket cache files, while real deck edits still purge.
        counter = self.run_scenario("decks_meta_engagement_counter")
        self.assertEqual(counter["result_names"], [])
        self.assertEqual(counter["page_cache_files"], ["hs-manacost.ru/hearthstone-top-decks/index-https-webp.html"])

        # The archetype of the code names the deck in the list.
        for scenario in ("decks_meta_content_change", "decks_meta_archetype_change"):
            content = self.run_scenario(scenario)
            self.assertEqual(content["result_names"], ["Deck listing cache"])
            self.assertEqual(content["page_cache_files"], [])

    def test_deck_events_cache_schema_check_and_prime_post_cache_on_batch(self) -> None:
        events_php = ROOT / "wordpress/plugins/wp-manacost-decks_old/includes/class-deck-events.php"
        copy_php = ROOT / "wordpress/plugins/wp-manacost-decks_old/includes/class-deck-copy-events.php"
        front_js = (ROOT / "wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js").read_text(encoding="utf-8")
        self.assertIn("navigator.sendBeacon", front_js)
        self.assertIn("pagehide", front_js)

        script = f"""
        define('ABSPATH', '/');
        define('HOUR_IN_SECONDS', 3600);
        $GLOBALS['cache'] = [];
        $GLOBALS['primed'] = [];
        $GLOBALS['show_tables_queries'] = 0;
        $GLOBALS['inserts'] = 0;
        function wp_cache_get($k, $g = '') {{ return $GLOBALS['cache'][$g . ':' . $k] ?? false; }}
        function wp_cache_set($k, $v, $g = '', $ttl = 0) {{
            // Simulate php-redis without igbinary, which returns scalars as strings across requests.
            $GLOBALS['cache'][$g . ':' . $k] = is_scalar($v) ? (string) $v : $v;
            return true;
        }}
        function sanitize_key($v) {{ return strtolower(preg_replace('/[^a-z0-9_\\-]/', '', (string)$v)); }}
        function sanitize_text_field($v) {{ return trim((string)$v); }}
        function wp_unslash($v) {{ return $v; }}
        function absint($v) {{ return abs((int)$v); }}
        function current_time($t) {{ return '2026-12-06 18:00:00'; }}
        function wp_json_encode($v) {{ return json_encode($v); }}
        function _prime_post_caches($ids, $terms = false, $meta = false) {{ $GLOBALS['primed'][] = array_values($ids); }}
        function get_post_type($id) {{ return in_array((int)$id, [101, 102], true) ? 'hs_deck' : 'post'; }}
        $GLOBALS['wpdb'] = new class {{
            public $prefix = 'wp_ksoo_';
            public function prepare($sql, ...$args) {{ return $sql; }}
            public function get_var($sql) {{
                if (str_contains($sql, 'SHOW TABLES LIKE')) {{
                    ++$GLOBALS['show_tables_queries'];
                    return str_contains($sql, 'copy') ? 'wp_ksoo_manacost_deck_copy_events' : 'wp_ksoo_manacost_deck_events';
                }}
                return null;
            }}
            public function query($sql) {{ ++$GLOBALS['inserts']; return 2; }}
            public function insert($table, $data, $fmt) {{ ++$GLOBALS['inserts']; return 1; }}
        }};
        require {json.dumps(str(events_php))};
        require {json.dumps(str(copy_php))};
        // Pre-populate schema cache with string '1' (Redis return type) to simulate cross-request hit.
        wp_cache_set('table_exists_wp_ksoo_manacost_deck_events', '1', 'hs_decks_schema', HOUR_IN_SECONDS);
        wp_cache_set('table_exists_wp_ksoo_manacost_deck_copy_events', '1', 'hs_decks_schema', HOUR_IN_SECONDS);
        $count = Unified_HS_Deck_Events::record_batch([101, 102, 999], 'deck_view', [], 'feed');
        $copy_ok = Unified_HS_Deck_Copy_Events::record(101);
        echo json_encode([
            'count' => $count,
            'copy_ok' => $copy_ok,
            'show_tables_queries' => $GLOBALS['show_tables_queries'],
            'primed' => $GLOBALS['primed'],
            'inserts' => $GLOBALS['inserts'],
        ]);
        """
        done = subprocess.run([PHP_BINARY, "-r", script], capture_output=True, text=True, check=False)
        self.assertEqual(done.returncode, 0, done.stderr)
        payload = json.loads(done.stdout)
        self.assertEqual(payload["count"], 2)
        self.assertTrue(payload["copy_ok"])
        self.assertEqual(payload["show_tables_queries"], 0)
        self.assertEqual(payload["primed"], [[101, 102, 999]])
        self.assertEqual(payload["inserts"], 2)

        # Missing table must never populate hs_decks_schema cache.
        missing_script = f"""
        define('ABSPATH', '/');
        define('HOUR_IN_SECONDS', 3600);
        $GLOBALS['cache'] = [];
        function wp_cache_get($k, $g = '') {{ return $GLOBALS['cache'][$g . ':' . $k] ?? false; }}
        function wp_cache_set($k, $v, $g = '', $ttl = 0) {{ $GLOBALS['cache'][$g . ':' . $k] = (string) $v; return true; }}
        function sanitize_key($v) {{ return strtolower(preg_replace('/[^a-z0-9_\\-]/', '', (string)$v)); }}
        $GLOBALS['wpdb'] = new class {{
            public $prefix = 'wp_ksoo_';
            public function prepare($sql, ...$args) {{ return $sql; }}
            public function get_var($sql) {{ return null; }}
        }};
        require {json.dumps(str(events_php))};
        $res = Unified_HS_Deck_Events::record_batch([101], 'deck_view', [], 'feed');
        echo json_encode(['res' => $res, 'cache' => $GLOBALS['cache']]);
        """
        missing_done = subprocess.run([PHP_BINARY, "-r", missing_script], capture_output=True, text=True, check=False)
        self.assertEqual(missing_done.returncode, 0, missing_done.stderr)
        missing_payload = json.loads(missing_done.stdout)
        self.assertFalse(missing_payload["res"])
        self.assertEqual(missing_payload["cache"], [])

if __name__ == "__main__":
    unittest.main()
