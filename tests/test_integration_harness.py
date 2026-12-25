import hashlib
import json
import os
import re
import subprocess
import tarfile
import tempfile
import time
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


class HarnessTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.directory = Path(tmp.name)
        self.env = dict(PATH=f"{tmp.name}:/usr/bin:/bin", RUNNER_TEMP=tmp.name, WP_CLI_VERSION="2.12.0",
                        WP_CLI_SHA256=hashlib.sha256(b"verified").hexdigest())
        self.fake("sleep", "exit 0")

    def fake(self, name, script):
        tool = self.directory / name
        tool.write_text("#!/bin/sh\n" + script + "\n")
        tool.chmod(0o755)

    def invoke(self, script, *args):
        return subprocess.run(["bash", str(ROOT / script), *args], env=self.env, cwd=self.directory,
                              text=True, capture_output=True)

    def test_wp_cli_cache_and_one_fallback_both_require_a_valid_checksum(self):
        script = "ops/ci/prepare-wp-cli.sh"
        cache = self.directory / "wp-cli.phar"
        cache.write_bytes(b"verified")
        self.fake("curl", "echo call >>calls; exit 56")
        self.assertEqual(0, self.invoke(script).returncode)
        self.assertFalse((self.directory / "calls").exists())
        cache.write_bytes(b"corrupt")
        self.fake("curl", """echo call >>calls
case "$*" in *api.github.com*) printf verified;; *) exit 56;; esac""")
        self.assertEqual(0, self.invoke(script).returncode)
        self.assertEqual(b"verified", cache.read_bytes())
        self.assertEqual(2, len((self.directory / "calls").read_text().splitlines()))
        cache.unlink()
        self.fake("curl", "printf corrupt")
        self.assertNotEqual(0, self.invoke(script).returncode)
        self.assertFalse(cache.exists())

    def test_pull_retries_network_errors_once_only(self):
        for message, expected in [("connection reset by peer", 2), ("TLS handshake timeout", 2),
                                  ("denied: access forbidden", 1), ("manifest unknown", 1)]:
            self.fake("docker", f'echo call >>calls; echo "{message}" >&2; exit 11')
            result = self.invoke("ops/integration/pull-images.sh", "docker", "pull")
            self.assertEqual(11, result.returncode, result.stderr)
            calls = self.directory / "calls"
            self.assertEqual(expected, len(calls.read_text().splitlines()))
            calls.unlink()

    def test_seed_build_rejects_unverified_cli_and_unexpected_core_before_publish(self):
        script = "ops/integration/wp-seed.sh"
        image = self.directory / "wp-seed.tar"
        phar = self.directory / "wp-cli.phar"
        self.fake("php", '''touch invoked
mkdir -p "$(dirname "$1")/wordpress"
touch "$(dirname "$1")/wordpress/wp-config.php"''')
        for contents, invoked in [(b"corrupt", False), (b"verified", True)]:
            phar.write_bytes(contents)
            self.assertNotEqual(0, self.invoke(script, "build").returncode)
            self.assertEqual(invoked, (self.directory / "invoked").exists())
            self.assertFalse(image.exists())

    def test_ci_core_is_the_production_core_and_is_pinned_once(self):
        version = self.invoke("ops/integration/wp-seed.sh", "version").stdout.strip()
        self.assertRegex(version, r"^\d+\.\d+(\.\d+)?$")
        configs = {name: json.loads((ROOT / "config" / name).read_text()) for name in
                   ("site-host.json", "site.json", "ai-skills.json")}
        self.assertEqual(version, configs["site-host.json"]["wordpress"])  # Read from the production host.
        self.assertEqual(version, configs["site.json"]["runtime"]["wordpress"])
        self.assertEqual(version, configs["ai-skills.json"]["compatibility"]["wordpress_core"])
        copies = [path for folder in ("ops", ".github", ".agents/skills") for path in (ROOT / folder).rglob("*")
                  if path.suffix in {".sh", ".yml", ".mjs", ".md"} and path.name not in {"wp-seed.sh", "upstream.md"}
                  and re.search(rf"(?<![\d.]){re.escape(version)}(?![\d.]*\d)", path.read_text(encoding="utf-8"))]
        self.assertEqual([], copies)

    def test_seed_restores_only_pinned_core_and_cli_and_rejects_replaced_images(self):
        image = self.directory / "wp-seed.tar"
        site = self.directory / "site"
        site.mkdir()
        phar = self.directory / "wp-cli.phar"
        phar.write_bytes(b"verified")
        core = self.directory / "wp-load.php"
        core.write_text("clean")
        os.utime(core, (0, 0))  # Seed tar uses --mtime=@0.
        with tarfile.open(image, "w") as archive:
            archive.add(core, "wordpress/wp-load.php")
            archive.add(phar, "wp-cli.phar")
        phar.unlink()
        # Pin the small fixture in a private script copy. No runtime override exists.
        script = self.directory / "seed.sh"
        source = (ROOT / "ops/integration/wp-seed.sh").read_text()
        script.write_text(re.sub(r"image_sha256=[0-9a-f]{64}",
                                 "image_sha256=" + hashlib.sha256(image.read_bytes()).hexdigest(), source))
        self.fake("wp", 'echo "$*" >>downloads')
        self.assertEqual(0, self.invoke(script, "cli").returncode)
        self.assertEqual(b"verified", phar.read_bytes())
        phar.unlink()
        version = self.invoke(script, "version").stdout.strip()
        for _ in range(2):
            result = self.invoke(script, "site", version, site)
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertEqual("clean", (site / "wp-load.php").read_text())
            self.assertGreater((site / "wp-load.php").stat().st_mtime, 0)
            (site / "wp-load.php").unlink()
            self.assertFalse((site / "wp-cli.phar").exists())
        self.assertFalse((self.directory / "downloads").exists())

        with tarfile.open(image, "a") as archive:
            archive.add(core, "wordpress/wp-config.php")
        for state in ("replaced", "missing"):
            if state == "missing":
                image.unlink()
            self.assertEqual(0, self.invoke(script, "cli").returncode)
            self.assertFalse(phar.exists())
            self.assertEqual(0, self.invoke(script, "site", version, site).returncode)
            self.assertEqual([], list(site.iterdir()))
        self.assertEqual([f"core download --version={version} --skip-content --path={site} --quiet"] * 2,
                         (self.directory / "downloads").read_text().splitlines())

    def test_frame_budget_uses_three_serial_worst_case_samples(self):
        subprocess.run(["node", "--input-type=module", "-e", """
            import assert from 'node:assert/strict';
            import { frameBudget } from './tests/support/frame-budget.mjs';
            const test = values => frameBudget(async () => ({script: values.shift()}), {script: 50});
            await test([50, 90, 49]);
            await assert.rejects(test([50, 51, 52]), /script/);
            await assert.rejects(test([50, NaN, 50]));
            let calls = 0;
            await assert.rejects(frameBudget(async () => { calls++; throw Error('control'); }, {script: 50}), /control/);
            assert.equal(calls, 1);

            // Pull requests record one round. Broken measurements and page checks still fail.
            process.env.HS_TIME_BUDGETS = 'report';
            calls = 0;
            await frameBudget(async () => { calls++; return {script: 900}; }, {script: 50}, 11);
            assert.equal(calls, 1);
            await assert.rejects(test([NaN]), /Invalid script/);
            await assert.rejects(frameBudget(async () => { throw Error('control'); }, {script: 50}), /control/);
            process.env.HS_TIME_BUDGETS = 'enforce';
            await assert.rejects(test([51, 51, 51]), /script median 51/);
        """], cwd=ROOT, check=True)

    def test_only_login_navigation_timeout_is_retried(self):
        subprocess.run(["node", "--input-type=module", "-e", """
            import assert from 'node:assert/strict';
            import { waitForAdmin } from './tests/support/integration-login.mjs';
            const base = 'http://127.0.0.1:8888';
            for (const [name, denied, attempts] of [['TimeoutError', 0, 2], ['Error', 0, 1], ['TimeoutError', 1, 1]]) {
                let waits = 0;
                const page = {
                    waitForURL: async predicate => {
                        waits++;
                        assert(!predicate(new URL(base + '/wp-login.php?redirect_to=/wp-admin/')));
                        assert(predicate(new URL(base + '/wp-admin/')));
                        throw Object.assign(new Error('redirect'), {name});
                    },
                    goto: async url => assert.equal(url, base + '/wp-admin/'),
                    locator: () => ({count: async () => denied}),
                };
                await assert.rejects(waitForAdmin(page, base), /redirect/);
                assert.equal(waits, attempts);
            }
            let attempts = 0;
            await waitForAdmin({
                waitForURL: async () => {
                    if (++attempts === 1) throw Object.assign(Error('stalled'), {name: 'TimeoutError'});
                },
                goto: async url => assert.equal(url, base + '/wp-admin/'),
                locator: () => ({count: async () => 0}),
            }, base);
            assert.equal(attempts, 2);
        """], cwd=ROOT, check=True)

    def test_one_setup_container_stops_at_first_error_and_keeps_rewrite_output_clean(self):
        source = (ROOT / "ops/integration/start.sh").read_text()
        setup = source.split(
            'find "$SITE_DIR/wp-content/mu-plugins" -type f -exec chmod 0644 {} +\n')[1]
        self.fake("wp", '''echo "$1" >> calls
test "$1" != "$FAIL" || exit 23
echo "$1"''')
        self.fake("docker", '''echo container >> calls
case "$*" in
    "run --rm -T --entrypoint sh cli "*) shift 6; exec sh "$@" ;;
    *) exit 20 ;;
esac''')
        for fail in ("", "option"):
            result = subprocess.run(["bash", "-euc", 'compose=(docker); SITE_DIR=.; RUNTIME_DIR=.; WP_TEST_PORT=8888\n' + setup],
                                    cwd=self.directory, env=dict(self.env, FAIL=fail), text=True, capture_output=True)
            self.assertEqual(23 if fail else 0, result.returncode, result.stderr)
            calls = self.directory / "calls"
            expected = ["container", "theme", "plugin", "option"]
            self.assertEqual(expected if fail else expected + ["rewrite", "eval"], calls.read_text().splitlines())
            calls.unlink()
            if not fail:
                self.assertEqual("eval\n", (self.directory / ".htaccess").read_text())

    def test_wordpress_starts_during_the_browser_download_and_any_failed_download_stops_the_start(self):
        start = (ROOT / "ops/integration/start.sh").read_text()
        downloads = start.split('    pull="$ROOT_DIR/ops/integration/pull-images.sh"\n')[1].split('\nfi\n')[0]
        join = start.split('chmod 0644 "$SITE_DIR/.htaccess"\n')[1]
        self.fake("docker", '''case "$1 $2" in
  "image inspect") exit 1;;
  "compose pull") touch compose; other=playwright;;
  "compose up") touch up; exit 0;;
  "pull --quiet") touch playwright; other=up;;
  *) exit 20;;
esac
for attempt in $(seq 1 100); do
    if test -f "$other"; then
        test "$FAIL" != "$1" || exit 21
        exit 0
    fi
    /bin/sleep 0.01
done
exit 22''')
        for fail in ("", "compose", "pull"):
            for name in ("playwright", "compose", "up"):
                (self.directory / name).unlink(missing_ok=True)
            script = f'compose=(docker compose); docker_command=(docker); pull="$PULL"\n{downloads}\n"${{compose[@]}}" up\n{join}'
            result = subprocess.run(["bash", "-euc", script],
                                    env=dict(self.env, FAIL=fail, WP_TEST_PORT="8888", PULL=str(ROOT / "ops/integration/pull-images.sh")),
                                    cwd=self.directory, capture_output=True, text=True, timeout=6)
            self.assertEqual(21 if fail else 0, result.returncode, result.stderr)
            self.assertEqual(fail != "compose", (self.directory / "up").exists())
            self.assertEqual(not fail, "WordPress is ready" in result.stdout)

    def test_site_files_are_old_enough_to_stay_in_the_browser_cache(self):
        lines = [line.strip() for line in (ROOT / "ops/integration/start.sh").read_text().splitlines()]
        dated = [number for number, line in enumerate(lines) if line.startswith("find ") and " -exec touch " in line]
        copies = [number for number, line in enumerate(lines) if re.search(r'^cp |/wp-seed\.sh" site ', line)]
        started = next(number for number, line in enumerate(lines) if '"${compose[@]}" up -d' in line)
        # A file copied after the dating is new again.
        self.assertEqual(len(dated), 2)
        self.assertLess(max(number for number in copies if number < started), dated[0])
        self.assertLess(dated[0], started)
        self.assertLess(max(copies), dated[1])
        site, plugins = (lines[number] for number in dated)
        core, plugin = self.directory / "wp-includes/core.js", self.directory / "wp-content/mu-plugins/plugin.css"
        for file, command in ((core, site), (plugin, plugins)):
            file.parent.mkdir(parents=True)
            file.touch()
            subprocess.run(["bash", "-euc", command], env=dict(self.env, SITE_DIR=str(self.directory)), check=True)
            self.assertGreater(time.time() - file.stat().st_mtime, 29 * 86400)

    def test_checkout_leaves_out_only_plugins_that_no_suite_reads(self):
        job = (ROOT / ".github/workflows/quality.yml").read_text().split("\n  wordpress-integration:\n")[1]
        left_out = {name: "matrix.suite != 'reader-shell'" in line for line in job.splitlines()
                    for name in re.findall(r"!/wordpress/plugins/([\w-]+)/", line)}
        self.assertIn("wp-rocket", left_out)
        # Every script that the job names, and every script that those start.
        scripts, unread = set(), [job]
        while unread:
            named = {ROOT / name for name in re.findall(r"(?:ops|tests)/[\w./-]+\.sh", unread.pop())}
            named = {path for path in named - scripts if path.is_file()}
            scripts |= named
            unread += [path.read_text() for path in named]
        self.assertGreater(len(scripts), 20)
        for known in ("ops/integration/start.sh", "ops/integration/test.sh", "tests/editor-ai/run.sh"):
            self.assertIn(ROOT / known, scripts)
        browser_code = [path for path in (ROOT / "tests").rglob("*") if path.suffix in {".cjs", ".js", ".mjs", ".ts"}]
        for name, kept_for_reader in left_out.items():
            self.assertTrue(subprocess.check_output(["git", "ls-files", f"wordpress/plugins/{name}"], cwd=ROOT),
                            f"{name} left the repository, drop its line")
            for path in scripts:
                self.assertNotRegex(path.read_text(), rf"(?<![\w-]){name}(?![\w-])", f"{path.name} needs {name}")
            for path in browser_code:
                if not (kept_for_reader and path.parent.name == "reader-ui"):
                    self.assertNotIn(f"plugins/{name}", path.read_text(), f"{path} needs {name}")
