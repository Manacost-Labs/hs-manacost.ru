import hashlib
import json
import os
import re
import shutil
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

    def test_one_download_of_an_image_serves_every_stand_of_the_machine(self):
        start = (ROOT / "ops/integration/start.sh").read_text()
        stand = "docker_command=(docker)\n" + re.search(r"^pull\(\) \{\n.*?^\}\n", start, re.S | re.M).group()
        workflow = (ROOT / ".github/workflows/quality.yml").read_text()
        early = "image=db:1@sha256:aa\n" + re.search(r"^ +flock .+ docker pull .+&$", workflow, re.M).group()
        early += "\nuntil test -f calls; do /bin/sleep 0.02; done\n"
        two_stands = 'pull "$image" & one=$!; pull "$image" & two=$!; wait "$one"; wait "$two"; wait'
        good = 'echo call >>calls; /bin/sleep 0.2; touch "image-${3##*:}"'
        for name, setup, download, github, expected in [
            ("in flight", early, good, "true", 1),
            ("failed early", early, "test -f calls || { echo call >>calls; exit 1; }; " + good, "true", 2),
            ("nothing before the stands", "image=db:1@sha256:aa\n", good, "true", 1),
            ("own server", "image=db:1@sha256:aa\n", good, "", 0),
        ]:
            self.fake("docker", f'case "$1" in image) test -f "image-${{3##*:}}" ;; pull) {download} ;; esac')
            with self.subTest(name):
                result = subprocess.run(["bash", "-euc", stand + setup + two_stands], cwd=self.directory, text=True,
                                        env=dict(self.env, ROOT_DIR=str(ROOT), GITHUB_ACTIONS=github),
                                        capture_output=True, timeout=30)
                self.assertEqual(0, result.returncode, result.stderr)
                calls = self.directory / "calls"
                self.assertEqual(expected, len(calls.read_text().split()) if expected else int(calls.exists()))
            for left in ("calls", "image-aa"):
                (self.directory / left).unlink(missing_ok=True)
        # A download that hangs does not hold the stands for longer than a minute: they begin their own.
        self.assertIn("flock --timeout 60 9 ||", stand)
        self.fake("flock", "exit 1")
        self.fake("docker", 'case "$1" in image) exit 1 ;; pull) echo call >>calls ;; esac')
        result = subprocess.run(["bash", "-euc", stand + "pull db:1@sha256:aa"], cwd=self.directory, text=True,
                                env=dict(self.env, ROOT_DIR=str(ROOT), GITHUB_ACTIONS="true"), capture_output=True)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("call\n", (self.directory / "calls").read_text())

    def test_seed_build_rejects_unverified_cli_and_unexpected_core_before_publish(self):
        script = "ops/integration/wp-seed.sh"
        image = self.directory / "stand-kit/wp-seed.tar"
        image.parent.mkdir()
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

    def test_seed_restores_only_the_pinned_core_and_rejects_replaced_images(self):
        image = self.directory / "stand-kit/wp-seed.tar"
        image.parent.mkdir()
        site = self.directory / "site"
        site.mkdir()
        core = self.directory / "wp-load.php"
        core.write_text("clean")
        os.utime(core, (0, 0))  # Seed tar uses --mtime=@0.
        with tarfile.open(image, "w") as archive:
            archive.add(core, "wordpress/wp-load.php")
        # Pin the small fixture in a private script copy. No runtime override exists.
        script = self.directory / "seed.sh"
        source = (ROOT / "ops/integration/wp-seed.sh").read_text()
        script.write_text(re.sub(r"image_sha256=[0-9a-f]{64}",
                                 "image_sha256=" + hashlib.sha256(image.read_bytes()).hexdigest(), source))
        self.fake("wp", 'echo "$*" >>downloads')
        version = self.invoke(script, "version").stdout.strip()
        for _ in range(2):
            self.assertEqual(0, self.invoke(script, "check").returncode)
            result = self.invoke(script, "site", version, site)
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertEqual("clean", (site / "wp-load.php").read_text())
            self.assertGreater((site / "wp-load.php").stat().st_mtime, 0)
            (site / "wp-load.php").unlink()
        self.assertFalse((self.directory / "downloads").exists())

        with tarfile.open(image, "a") as archive:
            archive.add(core, "wordpress/wp-config.php")
        for state in ("replaced", "missing"):
            if state == "missing":
                image.unlink()
            self.assertNotEqual(0, self.invoke(script, "check").returncode)
            self.assertEqual(0, self.invoke(script, "site", version, site).returncode)
            self.assertEqual([], list(site.iterdir()))
        self.assertEqual([f"core download --version={version} --skip-content --path={site} --quiet"] * 2,
                         (self.directory / "downloads").read_text().splitlines())

    def test_stand_kit_brings_only_what_matches_the_checkout(self):
        tree, kit = self.directory / "tree", self.directory / "stand-kit"
        for folder in ("ops/ci", "ops/integration"):
            (tree / folder).mkdir(parents=True)
        shutil.copy(ROOT / "ops/ci/stand-kit.sh", tree / "ops/ci")
        (tree / "ops/ci/prepare-wp-cli.sh").write_text('echo wp-cli >>"$RUNNER_TEMP/calls"')
        (tree / "ops/integration/wp-seed.sh").write_text('''echo "seed $1" >>"$RUNNER_TEMP/calls"
case "$1" in
    build) echo core >"$RUNNER_TEMP/stand-kit/wp-seed.tar" ;;
    check) grep -q core "$RUNNER_TEMP/stand-kit/wp-seed.tar" ;;
esac''')
        self.fake("npm", '''echo "npm $*" >>"$RUNNER_TEMP/calls"
test -z "$FAIL" || exit 1
rm -rf node_modules && mkdir node_modules && cat package-lock.json >node_modules/installed''')
        self.fake("sudo", 'echo "sudo $1" >>"$RUNNER_TEMP/calls"')

        def git(*args):
            return subprocess.check_output(["git", "-c", "user.name=t", "-c", "user.email=t@example.invalid", *args],
                                           cwd=tree, text=True)

        def run(command, **env):
            calls = self.directory / "calls"
            calls.unlink(missing_ok=True)
            result = subprocess.run(["bash", str(tree / "ops/ci/stand-kit.sh"), command], cwd=self.directory,
                                    env={**self.env, "FAIL": "", **env}, capture_output=True, text=True)
            return result, calls.read_text().splitlines()

        git("init", "-q")
        for name, text in (("package.json", "{}"), ("package-lock.json", "old"), ("page.php", "page")):
            (tree / name).write_text(text)
        git("add", "."), git("commit", "-qm", "main")
        result, calls = run("build")
        self.assertEqual((0, ["wp-cli", "seed build", "npm ci"]), (result.returncode, calls), result.stderr)
        self.assertNotEqual(0, run("build", FAIL="npm")[0].returncode)  # The workflow does not save such a kit.
        self.assertEqual(0, run("build")[0].returncode)

        page = git("rev-parse", "HEAD:page.php").strip()
        packed, tools = self.directory / "packed", ["wp-cli", "sudo install"]
        kit.rename(packed)
        for case, key, expected in (
            ("fresh", "stand-kit-v1", ["seed check"]),
            ("another lock file", "stand-kit-v1", ["npm ci", "seed check"]),
            ("another package.json", "stand-kit-v1", ["npm ci", "seed check"]),
            ("another core", "stand-kit-v1", ["seed check", *tools]),
            ("interrupted download", "", ["npm ci", "seed check", *tools]),
            ("no kit", "", ["npm ci", "seed check", *tools]),
        ):
            with self.subTest(case):
                shutil.rmtree(tree / "node_modules", ignore_errors=True)
                shutil.rmtree(kit, ignore_errors=True)
                (tree / ".git/objects/info/alternates").unlink(missing_ok=True)
                (tree / "package-lock.json").write_text("new" if case == "another lock file" else "old")
                (tree / "package.json").write_text("new" if case == "another package.json" else "{}")
                if case != "no kit":
                    shutil.copytree(packed, kit)
                if case == "another core":
                    (kit / "wp-seed.tar").write_text("other")
                result, calls = run("use", KIT=key)
                self.assertEqual((0, expected), (result.returncode, calls), result.stderr)
                self.assertEqual((tree / "package-lock.json").read_text(), (tree / "node_modules/installed").read_text())
                self.assertEqual(bool(key), kit.exists())
                # Git finds the files that the checkout took from the kit instead of GitHub.
                stored = tree / ".git/objects" / page[:2] / page[2:]
                if key:
                    stored.rename(self.directory / "page")
                try:
                    self.assertEqual("page", git("show", "HEAD:page.php"))
                finally:
                    if key:
                        (self.directory / "page").rename(stored)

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
            before = "compose=(docker); SITE_DIR=.; RUNTIME_DIR=.; WP_TEST_PORT=8888; true & browser=$!\n"
            result = subprocess.run(["bash", "-euc", before + setup], cwd=self.directory,
                                    env=dict(self.env, FAIL=fail), text=True, capture_output=True)
            self.assertEqual(23 if fail else 0, result.returncode, result.stderr)
            calls = self.directory / "calls"
            expected = ["container", "theme", "plugin", "option"]
            self.assertEqual(expected if fail else expected + ["eval"], calls.read_text().splitlines())
            calls.unlink()
            if not fail:
                self.assertEqual("eval\n", (self.directory / ".htaccess").read_text())

    def test_stand_starts_beside_its_downloads_and_stops_at_any_failure(self):
        # A copy of the tree: the real one may hold somebody's running stand.
        tree = self.directory / "tree"
        start = (ROOT / "ops/integration/start.sh").read_text()
        for name in re.findall(r'"\$ROOT_DIR/((?:ops|tests)/[\w./-]+)"', start):
            (tree / name).parent.mkdir(parents=True, exist_ok=True)
            (tree / name).write_bytes((ROOT / name).read_bytes())
        for plugin in re.search(r"^for plugin in (.+); do$", start, re.M).group(1).split():
            (tree / "wordpress/plugins" / plugin).mkdir(parents=True)
        for folder in ("wordpress/themes/Newspaper_new", "wordpress/mu-plugins", "wordpress/plugins/indexpilot/src"):
            (tree / folder).mkdir(parents=True)
        (tree / "ops/integration/start.sh").write_text(start)
        # Work that must run side by side waits for its neighbour. In a queue the first of the two gives up.
        neighbours = '''step() {
    echo "$1" >>calls
    test "$FAIL" != "$1" || exit 21
}
beside() {
    touch "$1"
    test -z "$FAIL" || return 0
    for attempt in $(seq 1 500); do
        test ! -f "$2" || return 0
        /bin/sleep 0.02
    done
    exit 22
}
'''
        (tree / "ops/integration/wp-seed.sh").write_text(neighbours + '''
case "$1" in
    version) echo 1.2.3 ;;
    site) beside files database; step files ;;
esac''')
        self.fake("docker", neighbours + '''
if test "$1" = compose; then shift 7; set -- compose "$@"; fi
case "$*" in
    info) ;;
    "image inspect "*) test -f "image-${3##*:}" ;;
    "pull --quiet mcr.microsoft.com/playwright@"*) beside browser wordpress; step browser ;;
    "pull --quiet "*) step "${3%%:*}-image"; touch "image-${3##*:}" ;;
    "compose config --images database") echo database:1@sha256:aa ;;
    "compose config --images") printf '%s\n' wordpress:1@sha256:bb database:1@sha256:aa cli:1@sha256:cc ;;
    "compose up -d database")
        beside database files
        /bin/sleep 0.2
        touch database-started
        step database ;;
    "compose up -d --wait database wordpress") beside wordpress browser; step wordpress ;;
    "compose run --rm cli core install "*) step install ;;
    "compose run --rm -T --entrypoint sh cli -eu -s") step setup; echo rules ;;
    *) echo "unexpected docker $*" >&2; exit 20 ;;
esac''')
        self.fake("curl", "exit 0")
        fetches = ["browser", "database-image", "wordpress-image", "cli-image"]
        steps = [*fetches, "files", "database", "wordpress", "install", "setup"]
        for github, fail in [("true", ""), ("", ""), *(("true", step) for step in steps)]:
            for name in ("files", "database", "database-started", "at-exit", "browser", "wordpress", "calls",
                         "image-aa", "image-bb", "image-cc"):
                (self.directory / name).unlink(missing_ok=True)
            if not github:
                (self.directory / "browser").touch()  # Nobody downloads it here.
            script = 'bash "$0"; code=$?; test ! -f database-started || touch at-exit; exit $code'
            result = subprocess.run(["bash", "-c", script, str(tree / "ops/integration/start.sh")],
                                    cwd=self.directory, timeout=60,
                                    env=dict(self.env, FAIL=fail, GITHUB_ACTIONS=github, WP_TEST_PORT="8888"),
                                    capture_output=True, text=True)
            with self.subTest(github=github, fail=fail):
                self.assertEqual(21 if fail else 0, result.returncode, result.stderr)
                self.assertEqual(not fail, "WordPress is ready" in result.stdout)
                calls = (self.directory / "calls").read_text().split()
                # Only a machine without the images fetches them apart from the start.
                if not fail:
                    self.assertCountEqual([step for step in steps if github or step not in fetches], calls)
                    self.assertEqual("rules\n", (tree / ".artifacts/integration/site/.htaccess").read_text())
                # The cleanup of a failed suite must not meet a database that is still starting.
                self.assertEqual(fail != "database-image", (self.directory / "at-exit").exists())
                # Nothing installs WordPress after a failed step. The browser is joined last.
                self.assertEqual(not fail or fail in {"browser", "install", "setup"}, "install" in calls)

    def test_site_files_are_old_enough_to_stay_in_the_browser_cache(self):
        lines = [line.strip() for line in (ROOT / "ops/integration/start.sh").read_text().splitlines()]
        dated = [number for number, line in enumerate(lines) if line.startswith("find ") and " -exec touch " in line]
        copies = [number for number, line in enumerate(lines) if re.search(r'^cp |/wp-seed\.sh" site ', line)]
        started = next(number for number, line in enumerate(lines) if '"${compose[@]}" up -d --wait' in line)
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
