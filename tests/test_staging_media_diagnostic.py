import os
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "ops/performance/diagnose-media-upload.mjs"


class IsolatedMediaDiagnosticTests(unittest.TestCase):
    def test_cleanup_verifies_lost_delete_responses_without_repeating_delete(self):
        result = subprocess.run(
            ["node", "--input-type=module", "-e", r'''
import assert from 'node:assert/strict';
import { deleteUploadFixture } from './ops/performance/delete-upload-fixture.mjs';
const delays = [];
globalThis.setTimeout = (callback, ms) => {
  delays.push(ms);
  return setImmediate(callback);
};
for (const deleted of [true, false]) {
  const calls = [];
  const rest = async (route, method = 'GET') => {
    calls.push([route, method]);
    if (method === 'DELETE') throw new Error('Lost response');
    return {status: deleted ? 404 : 200};
  };
  if (deleted) await deleteUploadFixture(rest, 123);
  else await assert.rejects(deleteUploadFixture(rest, 123), error =>
    error.name === 'UploadFixtureCleanupError' && error.deleteStatus === null
      && error.verifyStatus === 200 && !error.message.includes('Lost response'));
  const expectedCalls = [['media/123?force=true', 'DELETE']];
  for (let i = 0; i < (deleted ? 1 : 5); i++) expectedCalls.push(['media/123?context=edit', 'GET']);
  assert.deepEqual(calls, expectedCalls);
  assert.deepEqual(delays.splice(0), deleted ? [] : [1500, 1500, 1500, 1500]);
}
let requests = 0;
await assert.rejects(deleteUploadFixture(async () => { requests++; }, '../posts/1'), /Invalid/);
assert.equal(requests, 0);
await assert.rejects(deleteUploadFixture(async (_route, method) => method === 'DELETE'
  ? {status: 200, data: {deleted: true}} : {status: 200}, 123), /absence was not confirmed/);
assert.deepEqual(delays, [1500, 1500, 1500, 1500]);
'''], cwd=ROOT, capture_output=True, text=True, timeout=20,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_network_loss_retries_only_fixture_reads(self):
        script = """
import assert from 'node:assert/strict';
import { fixtureRequest } from './ops/performance/browser-fixture-request.mjs';
const delays = [];
const page = { waitForTimeout: async ms => delays.push(ms) };
for (const method of ['GET', 'POST', 'DELETE']) {
  let sent = 0;
  const send = async () => {
    if (++sent === 1) throw new Error('TypeError: Failed to fetch');
    return 200;
  };
  if (method === 'GET') {
    assert.equal(await fixtureRequest(method, send, page), 200);
    assert.equal(sent, 2);
  } else {
    await assert.rejects(fixtureRequest(method, send, page), /Failed to fetch/);
    assert.equal(sent, 1);
  }
}
assert.deepEqual(delays, [500]);
"""
        subprocess.run(["node", "--input-type=module", "-e", script], cwd=ROOT, check=True)

    def test_preflight_validates_the_published_article_without_following_redirects(self):
        script = """
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { integrationOrigin } from './ops/performance/integration-fixture.mjs';

let response;
const requests = [];
const server = createServer((request, result) => {
  requests.push([request.method, request.url, request.headers.authorization, request.headers.cookie]);
  if (response === null) result.writeHead(302, {location: '/redirect-target'});
  else result.setHeader('content-type', 'application/json');
  result.end(JSON.stringify(response));
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
try {
  const port = String(server.address().port);
  const origin = 'http://127.0.0.1:' + port;
  const env = {
    WP_TEST_POST_ID: '17', WP_TEST_PORT: port, HS_MEDIA_TEST_DISPOSABLE: '1',
    WP_TEST_ADMIN_USER: 'integration-admin', WP_TEST_ADMIN_PASSWORD: 'synthetic',
  };
  const article = {id: 17, status: 'publish', link: origin + '/integration-article/'};
  response = article;
  assert.equal(await integrationOrigin(env), origin);
  for (const invalid of [{id: 1}, {status: 'draft'}, {link: origin + '/another/'},
    {link: 'https://example.invalid/integration-article/'}]) {
    response = {...article, ...invalid};
    await assert.rejects(integrationOrigin(env), /article missing or mismatched/);
  }
  response = null;
  await assert.rejects(integrationOrigin(env));
  assert.deepEqual(requests, Array(6).fill(['GET', '/wp-json/wp/v2/posts/17?_fields=id,link,status', undefined, undefined]));
} finally {
  server.close();
}
"""
        subprocess.run(["node", "--input-type=module", "-e", script], cwd=ROOT, check=True, timeout=15)

    def test_only_disposable_fixture_can_start_diagnostics(self):
        env = {
            "PATH": os.environ["PATH"],
            "WP_TEST_PORT": "8888",
            "WP_TEST_ADMIN_USER": "integration-admin",
            "WP_TEST_ADMIN_PASSWORD": "private-probe-value",
            "WP_TEST_POST_ID": "4",
            "HS_MEDIA_TEST_DISPOSABLE": "1",
        }
        for override in (
            {"WP_TEST_BASE_URL": "https://private-url-value@example.invalid"},
            {"WP_TEST_BASE_URL": "http://127.0.0.1:8888"},
            {"WP_TEST_PORT": "8888@example.invalid"},
            {"WP_TEST_PORT": "80"},
            {"WP_TEST_PORT": "65536"},
            {"HS_MEDIA_TEST_DISPOSABLE": ""},
            {"WP_TEST_POST_ID": ""},
            {"WP_TEST_ADMIN_USER": "another-user"},
            {"WP_TEST_ADMIN_PASSWORD": ""},
        ):
            with self.subTest(override=list(override)):
                result = subprocess.run(
                    ["node", str(SCRIPT)], cwd=ROOT, env={**env, **override},
                    capture_output=True, text=True, timeout=10,
                )
                output = result.stdout + result.stderr
                self.assertNotEqual(0, result.returncode)
                self.assertIn("Disposable integration WordPress required", output)
                self.assertNotIn("private-probe-value", output)
                self.assertNotIn("private-url-value", output)


if __name__ == "__main__":
    unittest.main()
