import hashlib
import subprocess
import tempfile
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

    def test_image_downloads_overlap_and_fail_before_fixture_creation(self):
        start = (ROOT / "ops/integration/start.sh").read_text()
        block = start.split('    pull="$ROOT_DIR/ops/integration/pull-images.sh"\n')[1].split('\nfi\n')[0]
        self.fake("docker", '''case "$1" in
  image) exit 1;;
  compose) touch compose; other=playwright;;
  pull) touch playwright; other=compose;;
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
            for name in ("playwright", "compose"):
                (self.directory / name).unlink(missing_ok=True)
            result = subprocess.run(["bash", "-euc", 'compose=(docker compose); docker_command=(docker); pull="$PULL"\n' + block],
                                    env=dict(self.env, FAIL=fail, PULL=str(ROOT / "ops/integration/pull-images.sh")),
                                    cwd=self.directory, capture_output=True, timeout=6)
            self.assertEqual(21 if fail else 0, result.returncode, result.stderr)
