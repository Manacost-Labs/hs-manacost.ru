import json
import os
import subprocess
import tempfile
import textwrap
import unittest
from pathlib import Path
from typing import cast


ROOT = Path(__file__).resolve().parents[1]
BUILDER = ROOT / "ops/performance/build-admin-performance-report.py"


def raw_evidence(*, ttfb_ms: float = 620.0) -> dict[str, object]:
    sample = {
        "ttfb_ms": ttfb_ms,
        "interactive_ms": 1200.0,
        "sql_queries": 72.0,
        "peak_memory_mb": 64.0,
        "long_tasks": 1.0,
    }
    return {
        "schema_version": 1,
        "environment": "integration",
        "screen": "dashboard",
        "authenticated_role": "administrator",
        "dataset_size": 100,
        "dataset_kind": "published_posts",
        "cache_state": "warm",
        "viewport": "desktop-1440",
        "samples": [dict(sample) for _ in range(5)],
        "functional_checks": {
            "behavior": True,
            "permissions": True,
            "desktop": True,
            "mobile": True,
            "error_path": True,
        },
    }


def budgets() -> dict[str, object]:
    return {
        "schema_version": 1,
        "screens": {
            "dashboard": {
                "ttfb_ms": {"baseline": 800, "budget": 1000, "unit": "ms"},
                "interactive_ms": {
                    "baseline": 1600,
                    "budget": 2000,
                    "unit": "ms",
                },
                "sql_queries": {
                    "baseline": 80,
                    "budget": 100,
                    "unit": "count",
                },
                "peak_memory_mb": {
                    "baseline": 80,
                    "budget": 128,
                    "unit": "MB",
                },
                "long_tasks": {
                    "baseline": 2,
                    "budget": 3,
                    "unit": "count",
                },
            }
        },
    }


class AdminPerformanceAutomationTests(unittest.TestCase):
    def test_layout_shift_evidence_records_geometry_without_content(self) -> None:
        script = """
import assert from 'node:assert/strict';
import { installFrontendObservers } from './ops/performance/browser-frontend-profile.mjs';
globalThis.window = globalThis;
const rect = {x:0, y:10, width:390, height:100};
const node = {tagName:'MAIN', classList:['td-main-content-wrap','private-customer-name'], textContent:'secret', id:'private-id'};
globalThis.PerformanceObserver = class {
  constructor(callback) { this.callback = callback; }
  observe({type}) {
    if (type !== 'layout-shift') return;
    this.callback({getEntries:()=>[
      {hadRecentInput:true, startTime:1, value:1, sources:[]},
      {hadRecentInput:false, startTime:100, value:0.12, sources:[{node, previousRect:rect, currentRect:{...rect,y:110}}]},
    ]});
  }
};
installFrontendObservers();
assert.equal(window.__hsFrontend.shifts.length,1);
const shift=window.__hsFrontend.shifts[0];
assert.equal(shift.value,0.12);
assert.equal(shift.sources[0].tag,'MAIN');
assert.equal(shift.sources[0].current.y - shift.sources[0].previous.y,100);
assert.deepEqual(shift.sources[0].classes,['td-main-content-wrap']);
assert.doesNotMatch(JSON.stringify(shift),/secret|private/);
"""
        result = subprocess.run(["node", "--input-type=module", "-e", script], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)

    def test_navigation_recovery_is_bounded_and_specific(self) -> None:
        result = subprocess.run(["node", "--input-type=module", "-e", textwrap.dedent("""
            import assert from 'node:assert/strict';
            import { navigateWithNetworkRecovery } from './ops/performance/browser-fixture-request.mjs';
            const response = { status: () => 200 };
            function page(errors) {
                return { calls: 0, waits: [], async goto(url, options) {
                    this.calls++;
                    assert.equal(url, 'http://127.0.0.1:8888/');
                    assert.equal(options.timeout, 30000);
                    const error = errors.shift(); if (error) throw error; return response;
                }, async waitForTimeout(ms) { this.waits.push(ms); } };
            }
            const network = () => new Error('page.goto: net::ERR_NETWORK_CHANGED');
            const recovered = page([network(), network()]);
            assert.deepEqual(await navigateWithNetworkRecovery(recovered, 'http://127.0.0.1:8888/', {timeout:30000}), {response, retries:2});
            assert.deepEqual(recovered.waits, [1000, 2000]);
            const exhausted = page([network(), network(), network()]);
            await assert.rejects(navigateWithNetworkRecovery(exhausted, 'http://127.0.0.1:8888/', {timeout:30000}), /ERR_NETWORK_CHANGED/);
            assert.equal(exhausted.calls, 3);
            for (const message of ['Timeout exceeded', 'net::ERR_CERT_AUTHORITY_INVALID', 'HTTP 403']) {
                const rejected = page([new Error(message)]);
                await assert.rejects(navigateWithNetworkRecovery(rejected, 'http://127.0.0.1:8888/', {timeout:30000}));
                assert.equal(rejected.calls, 1); assert.equal(rejected.waits.length, 0);
            }
        """)], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)

    def test_diagnostic_error_labels_do_not_export_private_messages(self) -> None:
        script = """
import assert from 'node:assert/strict';
import { classifyDiagnosticFailure } from './ops/performance/browser-fixture-request.mjs';
for (const [message, expected] of [
  ['net::ERR_NETWORK_CHANGED https://private-token.example/', 'network-change'],
  ['Execution context was destroyed private-token', 'navigation-context-lost'],
  ['interrupted by another navigation private-token', 'navigation-interrupted'],
  ['Editor performance probe is unavailable private-token', 'probe-unavailable'],
  ['Article editor returned HTTP 500 private-token', 'http-error'],
  ['Saved title did not round-trip private-token', 'roundtrip-mismatch'],
  ['private-token', 'other'],
]) {
  assert.equal(classifyDiagnosticFailure(new Error(message)), expected);
}
assert.equal(classifyDiagnosticFailure({ name:'TimeoutError',message:'private-token' }), 'timeout');
assert.equal(classifyDiagnosticFailure(null), 'other');
console.log('PASS');
"""
        result = subprocess.run(
            ["node", "--input-type=module", "-e", script], cwd=ROOT,
            capture_output=True, text=True, check=False,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_fixture_transport_preserves_browser_routing_on_a_separate_document(self) -> None:
        script = """
import assert from 'node:assert/strict';
import { createBrowserFixtureRequest } from './ops/performance/browser-fixture-request.mjs';
const calls = [];
const page = {
  goto: async (url, options) => {
    calls.push(['goto', url, options]);
    return { ok: () => true, text: async () => 'abcdef1234' };
  },
  evaluate: async (fn, args) => {
    calls.push(['evaluate', args]);
    return { status: 404, body: '{"code":"missing"}' };
  },
};
const base = 'http://127.0.0.1:8888';
const request = await createBrowserFixtureRequest(page, base);
assert.equal(await (await request.fetch(base + '/wp-admin/admin-ajax.php?action=rest-nonce', {method:'GET'})).text(), 'abcdef1234');
const response = await request.fetch(base + '/wp-json/wp/v2/posts/123?context=edit', {method:'GET',headers:{'X-WP-Nonce':'abcdef1234'},timeout:30000});
assert.equal(response.status(), 404);
assert.deepEqual(await response.json(), {code:'missing'});
assert.equal(calls.filter(c => c[0] === 'goto').length, 1);
assert.equal(calls.filter(c => c[0] === 'evaluate').length, 1);
assert.equal(calls[0][1], base + '/wp-admin/admin-ajax.php?action=rest-nonce');
assert.equal(calls[1][1].url, base + '/wp-json/wp/v2/posts/123?context=edit');
console.log('PASS');
"""
        result = subprocess.run(
            ["node", "--input-type=module", "-e", script], cwd=ROOT,
            capture_output=True, text=True, check=False,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_article_cleanup_uses_request_context_and_refuses_foreign_records(self) -> None:
        script = r"""
import assert from 'node:assert/strict';
import { deleteArticleFixture } from './ops/performance/delete-article-fixture.mjs';
const title = 'Admin performance probe 1791929000000';
for (const scenario of ['owned', 'published', 'foreign-author', 'foreign-title', 'foreign-content', 'lost-delete', 'denied-delete', 'bad-nonce', 'failed-get', 'already-absent', 'no-route-404', 'html-404']) {
  const calls = [];
  let deleted = false;
  const request = {
    async fetch(url, options) {
      calls.push(options.method);
      if (scenario === 'failed-get') throw new Error('private-cookie');
      let status = 200;
      let data = {};
      if (url.includes('rest-nonce')) {
        return { ok: () => true, text: async () => scenario === 'bad-nonce' ? 'login-required' : 'abcdef1234' };
      }
      if (url.includes('users/me')) data = { id: 7 };
      else if (options.method === 'DELETE') {
        if (scenario === 'denied-delete') status = 403;
        else {
          deleted = true;
          if (scenario === 'lost-delete') throw new Error('private-cookie');
        }
      } else if (deleted || ['already-absent','no-route-404','html-404'].includes(scenario)) { status = 404; data = {code:scenario === 'no-route-404' ? 'rest_no_route' : 'rest_post_invalid_id'}; }
      else data = {
        status: scenario === 'published' ? 'publish' : 'draft',
        author: scenario === 'foreign-author' ? 8 : 7,
        title: { raw: scenario === 'foreign-title' ? title + ' unrelated' : title + ' 4' },
        content: { raw: scenario === 'foreign-content' ? 'human content' : 'Synthetic integration performance content. '.repeat(1750) },
      };
      return { status: () => status, ok: () => status === 200, json: async () => { if (scenario === 'html-404') throw new SyntaxError('private-token'); return data; } };
    },
  };
  const result = await deleteArticleFixture(request, 'http://127.0.0.1:8888', 123, title);
  assert.equal(result, ['owned', 'lost-delete', 'already-absent'].includes(scenario), scenario);
  if (scenario.startsWith('foreign-') || ['published', 'bad-nonce', 'failed-get', 'already-absent', 'no-route-404', 'html-404'].includes(scenario)) {
    assert.ok(!calls.includes('DELETE'), scenario);
  }
}
console.log('PASS');
"""
        result = subprocess.run(
            ["node", "--input-type=module", "-e", script], cwd=ROOT,
            capture_output=True, text=True, check=False,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_upload_cleanup_reports_status_without_private_response(self) -> None:
        script = """
import assert from 'node:assert/strict';
import { deleteUploadFixture } from './ops/performance/delete-upload-fixture.mjs';
for (const scenario of ['lost-delete', 'denied-delete', 'failed-verify']) {
  const calls = [];
  globalThis.setTimeout = (callback, ms) => {
    calls.push(ms);
    return setImmediate(callback);
  };
  const rest = async (route, method = 'GET') => {
    calls.push(method);
    if (method === 'DELETE') {
      if (scenario === 'lost-delete') throw new Error('private-token');
      return { status: 403, data: { private: 'private-token' } };
    }
    if (scenario === 'failed-verify') throw new TypeError('private-token');
    return { status: scenario === 'lost-delete' ? 404 : 200 };
  };
  let caught;
  try { await deleteUploadFixture(rest, 123); } catch (error) { caught = error; }
  assert.deepEqual(calls, scenario === 'lost-delete' ? ['DELETE', 'GET']
    : ['DELETE', 'GET', 1500, 'GET', 1500, 'GET', 1500, 'GET', 1500, 'GET']);
  if (scenario === 'lost-delete') assert.equal(caught, undefined);
  else {
    assert.equal(caught.name, 'UploadFixtureCleanupError');
    assert.equal(caught.deleteStatus, 403);
    assert.equal(caught.verifyStatus, scenario === 'failed-verify' ? null : 200);
    assert.ok(!caught.message.includes('private-token'));
    assert.ok(!JSON.stringify(caught).includes('private-token'));
  }
}
console.log('PASS');
"""
        result = subprocess.run(
            ["node", "--input-type=module", "-e", script], cwd=ROOT,
            capture_output=True, text=True, check=False,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_ci_measures_disposable_wordpress_without_staging_credentials(self):
        workflow = (ROOT / ".github/workflows/quality.yml").read_text()
        steps = workflow.split("\n      - name: ")
        upload = next(step for step in steps if "name: ${{ matrix.suite }}-reports" in step)
        self.assertIn("always()", upload)
        self.assertIn("path: .artifacts/admin-performance/reports/", upload)
        self.assertIn("if-no-files-found: error", upload)
        for stage in ("admin-perf", "editor-media", "frontend-perf"):
            selector = f"matrix.suite == '{stage}'"
            self.assertIn(selector, upload)
            job = next(step for step in steps if f"HS_INTEGRATION_STAGE: '{stage}'" in step)
            self.assertIn(selector, job)
            self.assertIn("run: ops/integration/run.sh", job)
            if stage == "admin-perf":
                self.assertIn("HS_ADMIN_PERF_SAMPLES: '7'", job)
            if stage == "editor-media":
                self.assertIn("HS_INTEGRATION_EDITOR_MEDIA: 'true'", job)
                self.assertIn("inputs.editor_media_series", job)
        self.assertNotIn("secrets.STAGING_", workflow)

    def test_report_builder_uses_medians_and_approved_budgets(self) -> None:
        with tempfile.TemporaryDirectory() as temporary_directory:
            temporary = Path(temporary_directory)
            raw_path = temporary / "raw.json"
            budget_path = temporary / "budgets.json"
            _ = raw_path.write_text(json.dumps(raw_evidence()), encoding="utf-8")
            _ = budget_path.write_text(json.dumps(budgets()), encoding="utf-8")

            result = subprocess.run(
                [str(BUILDER), str(raw_path), str(budget_path)],
                cwd=ROOT,
                check=False,
                capture_output=True,
                text=True,
            )

            self.assertEqual(0, result.returncode, result.stderr)
            report = cast(dict[str, object], json.loads(result.stdout))
            self.assertEqual(5, report["sample_count"])
            self.assertEqual("published_posts", report["dataset_kind"])
            metrics = cast(list[dict[str, object]], report["metrics"])
            ttfb = next(metric for metric in metrics if metric["name"] == "ttfb_ms")
            self.assertEqual(620.0, ttfb["after"])
            self.assertEqual(800.0, ttfb["before"])
            self.assertEqual(1000.0, ttfb["budget"])

    def test_report_builder_rejects_sensitive_or_incomparable_input(self) -> None:
        invalid_reports = (
            {**raw_evidence(), "samples": cast(list[object], raw_evidence()["samples"])[:4]},
            {**raw_evidence(), "cache_state": "mixed"},
            {**raw_evidence(), "dataset_kind": "configured_guess"},
            {**raw_evidence(), "session_token": "unsafe"},
        )
        with tempfile.TemporaryDirectory() as temporary_directory:
            temporary = Path(temporary_directory)
            budget_path = temporary / "budgets.json"
            _ = budget_path.write_text(json.dumps(budgets()), encoding="utf-8")
            for index, raw_report in enumerate(invalid_reports):
                raw_path = temporary / f"raw-{index}.json"
                _ = raw_path.write_text(json.dumps(raw_report), encoding="utf-8")
                result = subprocess.run(
                    [str(BUILDER), str(raw_path), str(budget_path)],
                    cwd=ROOT,
                    check=False,
                    capture_output=True,
                    text=True,
                )
                self.assertEqual(2, result.returncode, result.stdout)

    def test_admin_samples_reuse_one_warmed_tab_per_screen(self) -> None:
        source = (ROOT / "ops/performance/collect-admin-performance.mjs").read_text()
        start = source.index("const measurements = ")
        loop = source[start:source.index("const session = ", start)]
        # Run the collector loop offline. A fresh renderer per round skews the
        # first screen, while keeping all 49 navigations in one tab exhausts CI memory.
        # Several tabs are open at once only where the run records time without judging it.
        fixture = f"""
            import assert from 'node:assert/strict';
            import {{ setImmediate as turn }} from 'node:timers/promises';
            import {{ sideBySide }} from '{ROOT / "ops/performance/side-by-side.mjs"}';
        """ + """
            const screens = Array.from({length: 7}, (_, i) => ({name: String(i)}));
            const sampleCount = 7;
            const active = new Set();
            let most = 0;
            const context = { async newPage() {
                const page = { close() { active.delete(page); } };
                active.add(page);
                most = Math.max(most, active.size);
                return page;
            }};
            async function warmUp(page, screen) {
                assert.ok(active.has(page));
                assert.equal(page.warmed, undefined);
                page.warmed = screen;
                await turn();
            }
            async function measure(page, screen) {
                assert.ok(active.has(page));
                assert.equal(page.warmed, screen);
                await turn();
                return screen.name;
            }
        """
        checks = """
            assert.equal(active.size, 0);
            assert.equal(most, Number(process.env.HS_BROWSER_JOBS || 1));
            for (const {name} of screens) {
                assert.deepEqual(measurements.get(name), Array(sampleCount).fill(name));
            }
            // The answers keep the order of the screens, whoever finishes first.
            const slowFirst = async (screen, i = screens.indexOf(screen)) => {
                await new Promise(done => setTimeout(done, 20 * (screens.length - i)));
                return screen.name;
            };
            assert.deepEqual(await sideBySide(screens, slowFirst), screens.map(screen => screen.name));
        """
        for jobs in ("", "1", "4"):
            with self.subTest(jobs=jobs):
                subprocess.run(["node", "--input-type=module"], input=fixture + loop + checks, text=True, timeout=10,
                               check=True, env={**os.environ, "HS_BROWSER_JOBS": jobs})

    def test_browser_collector_and_probe_are_safely_wired(self) -> None:
        collector = ROOT / "ops/performance/collect-admin-performance.mjs"
        probe = ROOT / "wordpress/mu-plugins/hs-admin-performance-probe.php"
        self.assertTrue(collector.is_file())
        self.assertTrue(probe.is_file())

        collector_source = collector.read_text(encoding="utf-8")
        login = (ROOT / "ops/performance/browser-admin-login.mjs").read_text()
        self.assertIn("WP_TEST_ADMIN_USER", login)
        self.assertIn("WP_TEST_ADMIN_PASSWORD", login)
        self.assertIn("loginAdmin(", collector_source)
        self.assertIn("await launchFixtureBrowser()", collector_source)
        self.assertIn("async function warmUp", collector_source)
        self.assertIn("await warmUp(page, screen)", collector_source)
        self.assertIn("sampleCount", collector_source)
        self.assertNotIn("console.log(password", collector_source)
        # Host Docker churn aborts Chromium navigations with ERR_NETWORK_CHANGED;
        # every idempotent admin navigation must use the bounded shared retry.
        self.assertIn("navigateWithNetworkRecovery", collector_source)
        self.assertNotIn("page.goto(", collector_source)
        self.assertIn("navigation_retries", collector_source)

        probe_source = probe.read_text(encoding="utf-8")
        self.assertIn("wp_get_environment_type", probe_source)
        self.assertIn("current_user_can", probe_source)
        self.assertIn("manage_options", probe_source)

        integration_runner = (ROOT / "ops/integration/run.sh").read_text(
            encoding="utf-8"
        )
        self.assertIn("RUN_PERFORMANCE", integration_runner)
        self.assertIn("collect-admin-performance.mjs", integration_runner)

        self.assertIn("HS_MEDIA_TEST_DISPOSABLE=1", integration_runner)
        self.assertIn("HS_ADMIN_PERF_EXTRA_SCREENS=1", integration_runner)
        self.assertIn("integration/runtime.env", integration_runner)
        self.assertIn("evaluate_admin_performance.py", integration_runner)

    def test_sql_probe_requires_explicit_privileged_staging_request(self) -> None:
        php = r"""
<?php
const ABSPATH = '/synthetic/';
const MB_IN_BYTES = 1048576;
function add_action(...$args) {}
function add_filter(...$args) {}
function remove_filter(...$args) {}
function remove_action(...$args) {}
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function wp_get_environment_type() { return getenv('TEST_ENV'); }
function is_admin() { return getenv('TEST_ADMIN') === '1'; }
function wp_doing_ajax() { return getenv('TEST_AJAX') === '1'; }
function current_user_can($capability) { return getenv('TEST_CAP') === '1'; }
function wp_unslash($value) { return $value; }
$_SERVER['REQUEST_METHOD'] = getenv('TEST_METHOD');
$_SERVER['HTTP_X_HS_ADMIN_SQL_PROFILE'] = getenv('TEST_OPTIN');
class wpdb { public $num_queries = 42; public $queries = null; }
class Alternative_DB extends wpdb {}
$wpdb = getenv('TEST_DROPIN') === '1' ? new Alternative_DB() : new wpdb();
$GLOBALS['pagenow'] = getenv('TEST_PAGE') ?: 'index.php';
if (getenv('TEST_SAVE_DEFINED') === '1') define('SAVEQUERIES', false);
require 'wordpress/mu-plugins/hs-admin-performance-probe.php';
hs_admin_performance_probe_enable_sql_profile();
echo json_encode(['enabled' => defined('SAVEQUERIES') && SAVEQUERIES]);
"""
        import os
        valid = {"TEST_ENV": "staging", "TEST_ADMIN": "1", "TEST_AJAX": "0",
                 "TEST_CAP": "1", "TEST_METHOD": "GET", "TEST_OPTIN": "1"}
        cases = [({}, True), ({"TEST_ENV": "local"}, True),
                 ({"TEST_ENV": "production"}, False), ({"TEST_ADMIN": "0"}, False),
                 ({"TEST_AJAX": "1"}, False), ({"TEST_CAP": "0"}, False),
                 ({"TEST_METHOD": "POST"}, False), ({"TEST_OPTIN": ""}, False),
                 ({"TEST_DROPIN": "1"}, False), ({"TEST_SAVE_DEFINED": "1"}, False),
                 ({"TEST_PAGE": "admin-post.php"}, False)]
        for changes, enabled in cases:
            with self.subTest(changes=changes):
                result = subprocess.run(["php"], input=php, text=True, cwd=ROOT,
                    env={**os.environ, **valid, **changes}, capture_output=True, check=False)
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual(enabled, json.loads(result.stdout)["enabled"])

    def test_sql_probe_bounds_memory_and_never_exports_query_values(self) -> None:
        php = r"""
<?php
const ABSPATH = '/synthetic/';
const MB_IN_BYTES = 1048576;
function add_action(...$args) {}
function add_filter(...$args) {}
function remove_filter(...$args) {}
function remove_action(...$args) {}
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function wp_get_environment_type() { return 'staging'; }
function is_admin() { return true; }
function wp_doing_ajax() { return false; }
function current_user_can($capability) { return true; }
function wp_json_encode($value, $flags) { return json_encode($value, $flags); }
function wp_print_inline_script_tag($value, $attributes) { echo $value; }
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_X_HS_ADMIN_SQL_PROFILE'] = '1';
class wpdb { public $num_queries = 42; public $queries = null; }
$wpdb = new wpdb();
$GLOBALS['pagenow'] = 'index.php';
require 'wordpress/mu-plugins/hs-admin-performance-probe.php';
// DECLARE_CALLERS
hs_admin_performance_probe_enable_sql_profile();
for ($index = 0; $index < 1000; ++$index) {
  $sql = 'SELECT private@example.com secret-token';
  $stack = $index < 2 ? 'unsafe(arg=secret-token), hs_example_lookup, wpdb->query' : 'hs_caller_' . $index;
  if ($index === 1) $stack = 'unsafe(hook), HS_EXAMPLE_LOOKUP, wpdb->query';
  if ($index === 3) $stack = 'do_action(unsafe-hook, private_token, unsafe), wpdb->query';
  if ($index === 2) $stack = 'WP_Hook->apply_filters, get_option, wpdb->get_row';
  $returned = hs_admin_performance_probe_collect_query(['preserved' => 1], $sql, 0.001, $stack);
  if (($returned['preserved'] ?? null) !== 1 || ($returned['hs_sql_profile_seq'] ?? null) !== $index + 1 || !empty($wpdb->queries)) throw new RuntimeException('Log is unbounded or custom data lost');
  $wpdb->queries[] = [$sql, 0.001, $stack, microtime(true), $returned];
}
hs_admin_performance_probe_print_metrics();
if (!empty($wpdb->queries)) throw new RuntimeException('Last SQL tuple retained');
"""
        declarations = "\n".join(f"function hs_caller_{index}() {{}}" for index in range(1000))
        php = php.replace("// DECLARE_CALLERS", declarations + "\nfunction hs_example_lookup() {}\nfunction get_option() {}")
        result = subprocess.run(["php"], input=php, text=True, cwd=ROOT,
            capture_output=True, check=False)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertNotIn("private_token", result.stdout)
        self.assertNotIn("secret-token", result.stdout)
        self.assertNotIn("private@example.com", result.stdout)
        measured = json.loads(result.stdout.split(" = ", 1)[1].rstrip(";"))["sql_profile"]
        self.assertEqual(1000, measured["profiled_queries"])
        self.assertEqual(42, measured["queries_before"])
        self.assertLessEqual(len(measured["callers"]), 64)
        self.assertAlmostEqual(1000, measured["total_ms"])
        callers = {item["caller"]: item for item in measured["callers"]}
        self.assertEqual(2, callers["hs_example_lookup"]["count"])
        self.assertEqual(1, callers["get_option"]["count"])

    def test_sql_probe_does_not_remove_foreign_query_logs(self) -> None:
        php = r"""
<?php
const ABSPATH = '/synthetic/';
function add_action(...$args) {}
function add_filter(...$args) {}
function remove_filter(...$args) {}
function remove_action(...$args) {}
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function wp_get_environment_type() { return 'staging'; }
function is_admin() { return true; }
function wp_doing_ajax() { return false; }
function current_user_can($capability) { return true; }
function wp_die(...$args) { throw new RuntimeException('diagnostic unavailable'); }
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_X_HS_ADMIN_SQL_PROFILE'] = '1';
$GLOBALS['pagenow'] = 'index.php';
class wpdb { public $num_queries = 42; public $queries = null; }
$wpdb = new wpdb();
require 'wordpress/mu-plugins/hs-admin-performance-probe.php';
hs_admin_performance_probe_enable_sql_profile();
$data = hs_admin_performance_probe_collect_query([], 'SELECT private-value', 0.001, 'hs_example');
$wpdb->queries[] = ['SELECT private-value', 0.001, 'hs_example', 0, $data];
$foreign = ['foreign-private-value', 0.002, 'foreign', 0, []];
$wpdb->queries[] = $foreign;
try {
  hs_admin_performance_probe_collect_query([], 'SELECT another-private-value', 0.002, 'hs_example');
  throw new LogicException('Incompatible diagnostic must stop');
} catch (RuntimeException $error) {
  if ($wpdb->queries[1] !== $foreign || count($wpdb->queries) !== 2) throw new LogicException('Foreign log was modified');
}
echo 'PASS';
"""
        result = subprocess.run(["php"], input=php, text=True, cwd=ROOT,
            capture_output=True, check=False)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("PASS", result.stdout.strip())

    def test_sql_abort_disarms_before_handler_and_preserves_foreign_log(self) -> None:
        php = r"""
<?php
const ABSPATH = '/synthetic/';
function add_action(...$args) {}
function add_filter(...$args) {}
function remove_filter(...$args) { $GLOBALS['removed_filter'] = true; }
function remove_action(...$args) { $GLOBALS['removed_shutdown'] = true; }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function wp_get_environment_type() { return 'staging'; }
function is_admin() { return true; }
function wp_doing_ajax() { return false; }
function current_user_can($capability) { return true; }
function wp_die($message, ...$args) {
  if (!$GLOBALS['removed_filter'] || !$GLOBALS['removed_shutdown'] || $GLOBALS['hs_admin_sql_profile']['pending'] !== null) throw new LogicException('Not disarmed before handler');
  echo $message;
  // Deliberately return: the abort helper must still stop and preserve foreign data.
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_X_HS_ADMIN_SQL_PROFILE'] = '1';
$GLOBALS['pagenow'] = 'index.php';
$GLOBALS['removed_filter'] = false;
$GLOBALS['removed_shutdown'] = false;
class wpdb { public $num_queries = 42; public $queries = null; }
$wpdb = new wpdb();
require 'wordpress/mu-plugins/hs-admin-performance-probe.php';
hs_admin_performance_probe_enable_sql_profile();
$foreign = ['private-value', 0.001, 'foreign', 0, []];
$wpdb->queries = [$foreign];
if (getenv('TEST_ABORT') === 'limit') $GLOBALS['hs_admin_sql_profile']['profiled_queries'] = 2048;
else $GLOBALS['hs_admin_sql_profile']['pending'] = 1;
register_shutdown_function(function () use ($wpdb, $foreign) {
  hs_admin_performance_probe_release_pending();
  if ($wpdb->queries !== [$foreign]) throw new LogicException('Foreign data changed');
  echo '|shutdown clean';
});
hs_admin_performance_probe_collect_query([], 'SELECT private-query', 0.001, 'hs_example');
throw new LogicException('Returning handler continued the query');
"""
        import os
        for scenario, message in [("limit", "SQL diagnostic query limit reached."),
                                  ("mismatch", "SQL diagnostic unavailable: incompatible query logging.")]:
            with self.subTest(scenario=scenario):
                result = subprocess.run(["php"], input=php, text=True, cwd=ROOT,
                    env={**os.environ, "TEST_ABORT": scenario}, capture_output=True, check=False)
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual(message + "|shutdown clean", result.stdout.strip())

    def test_frontend_cls_windows_start_at_the_first_shift(self) -> None:
        script = """
import assert from 'node:assert/strict';
import { layoutShiftScore } from './ops/performance/browser-frontend-profile.mjs';
const score = times => layoutShiftScore(times.map(time => ({ time, value: 0.015 }))).toFixed(3);
assert.equal(score([]), '0.000');
assert.equal(score([800, 1600, 2400, 3200, 4000, 4800, 5600]), '0.105');
assert.equal(score([800, 1600, 2400, 3200, 4000, 4900, 5800]), '0.090');
assert.equal(score([0, 1000, 1500]), '0.030');
"""
        subprocess.run(["node", "--input-type=module", "-e", script], cwd=ROOT, check=True, timeout=10)

    def test_frontend_detail_routes_use_only_public_permalink_shapes(self) -> None:
        script = """
import assert from 'node:assert/strict';
import { findDetailPath, matchesDetailPage } from './ops/performance/browser-frontend-profile.mjs';
const candidates = ['https://outside.invalid/story/', 'https://hs-manacost.ru/foreign-story/', 'http://127.0.0.1:8888/wp-admin/',
  'http://127.0.0.1:8888/secret/?nonce=private', 'http://127.0.0.1:8888/deck/preview/#comment',
  'http://user@127.0.0.1:8888/deck/sample/', 'http://127.0.0.1:8888//elsewhere/',
  'http://127.0.0.1:8888/news-story/', 'http://127.0.0.1:8888/deck/warlock-19/'];
assert.equal(findDetailPath(candidates, 'article'), '/news-story/');
assert.equal(findDetailPath(candidates, 'deck'), '/deck/warlock-19/');
assert.equal(findDetailPath(candidates.slice(0, -2), 'article'), null);
assert.equal(findDetailPath(['http://127.0.0.1:8888/deck/'], 'article'), null);
const story = 'http://127.0.0.1:8888/news-story/';
assert.ok(matchesDetailPage(story, story, 'article', ['single-post']));
assert.ok(!matchesDetailPage(story, story + '?preview=true', 'article', ['single-post']));
assert.ok(!matchesDetailPage(story, story, 'article', ['page']));
assert.ok(!matchesDetailPage(story, story, 'deck', ['single-post']));
assert.ok(matchesDetailPage(candidates.at(-1), candidates.at(-1), 'deck', ['single-hs_deck']));
assert.equal(findDetailPath(candidates.slice(0, -2), 'deck'), null);
"""
        subprocess.run(["node", "--input-type=module", "-e", script], cwd=ROOT, check=True, timeout=10)

    def test_frontend_lcp_attribution_is_bounded_and_redacted(self) -> None:
        script = """
import assert from 'node:assert/strict';
import { collectFrontendProfile } from './ops/performance/browser-frontend-profile.mjs';
globalThis.location = new URL('http://127.0.0.1:8888/');
globalThis.__hsFrontend = { lcpEntry: {
  startTime: 9852, url: 'http://127.0.0.1:8888/wp-content/uploads/cover.jpg?token=private-token#nonce',
  tag: 'IMG', kind: 'img', loading: 'eager', fetchpriority: 'high',
} };
globalThis.performance = { getEntriesByType: () => Array.from({ length: 30 }, (_, i) => ({
  name: `http://127.0.0.1:8888/wp-content/uploads/${i}.jpg?token=private-token`,
  initiatorType: 'img', startTime: 25, responseEnd: 9700 + i,
  duration: 9675 + i, transferSize: 123000, encodedBodySize: 122770,
})).concat([
  { name: 'http://127.0.0.1:8888/wp-content/uploads/cover.jpg?token=private-token#nonce', initiatorType: 'img',
    startTime: 30, responseEnd: 9800, duration: 9770, transferSize: 123070, encodedBodySize: 122770 },
  { name: 'http://127.0.0.1:8888/wp-admin/admin-ajax.php?nonce=private-token', initiatorType: 'fetch', duration: 99999 },
  { name: 'data:image/png;private-token', initiatorType: 'img', duration: 99999 },
  { name: 'https://untrusted.example/secret.jpg', initiatorType: 'img', duration: 99999 },
]) };
globalThis.innerHeight = 900; globalThis.innerWidth = 390;
const image = (src, overrides = {}) => ({
  src, currentSrc: src, complete: true, naturalWidth: 0,
  getBoundingClientRect: () => ({ top: 10, bottom: 30, left: 0, right: 50, width:50, height:20 }), ...overrides,
});
globalThis.document = { querySelectorAll: () => [
  image('https://untrusted.example/private.jpg'),
  image('http://private-token@127.0.0.1:8888/secret.jpg'),
  image('data:image/png;private-token'),
  image('http://127.0.0.1:8888/offscreen.jpg', { getBoundingClientRect: () => ({top:1000,bottom:1100,left:0,right:50,width:50,height:100}) }),
  image('http://127.0.0.1:8888/pending.jpg', {complete:false}),
  image('http://127.0.0.1:8888/loaded.jpg', {naturalWidth:20}),
  ...Array.from({ length: 20 }, (_, i) => image(`http://127.0.0.1:8888/wp-content/uploads/broken${i}.jpg?token=private-token#nonce`)),
] };
const result = collectFrontendProfile();
assert.equal(result.lcp_resource.path, '/wp-content/uploads/cover.jpg');
assert.equal(result.lcp_tag, 'IMG');
assert.equal(result.lcp_timing.response_end_ms, 9800);
assert.equal(result.lcp_timing.encoded_body_bytes, 122770);
assert.equal(result.transfer_by_type.images, 30 * 123000 + 123070);
assert.equal(result.transfer_by_type.fonts, 0);
assert.equal(result.slowest_resources.length, 12);
assert.equal(result.failed_visible_resources.length, 12);
assert.deepEqual(result.pending_visible_resources, [{origin:'http://127.0.0.1:8888',path:'/pending.jpg'}]);
assert.equal(result.failed_visible_resources[0].path, '/wp-content/uploads/broken0.jpg');
assert.ok(!JSON.stringify(result.failed_visible_resources).includes('offscreen'));
assert.ok(!JSON.stringify(result.failed_visible_resources).includes('pending'));
assert.ok(!JSON.stringify(result.failed_visible_resources).includes('loaded'));
assert.ok(!JSON.stringify(result).includes('private'));
assert.ok(!JSON.stringify(result).includes('untrusted'));
globalThis.document = { querySelectorAll: () => [
  image('http://127.0.0.1:8888/site-media/primary-mark/?token=private-token'),
  image('https://hs-manacost.com/site-media/secondary-mark/'),
  image('https://hs-manacost.ru/site-media/mark/3/webp/?v=42'),
  image('http://127.0.0.1:8888/site-media/private-token/'),
] };
assert.deepEqual(collectFrontendProfile().failed_visible_resources.map(item => item.path), [
  '/site-media/primary-mark/', '/site-media/secondary-mark/', '/site-media/mark/3/webp/',
]);
globalThis.__hsFrontend = {};
assert.equal(collectFrontendProfile().lcp_resource, null);
console.log('PASS');
"""
        result = subprocess.run(
            ["node", "--input-type=module", "-e", script], cwd=ROOT,
            capture_output=True, text=True, check=False,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_browser_sql_profile_never_exports_query_text(self) -> None:
        script = """
import { collectSqlProfile } from './ops/performance/browser-sql-profile.mjs';
const unavailable = collectSqlProfile();
globalThis.QueryMonitorData = { data: { db_queries: { data: { rows: [
  { sql: 'SELECT private@example.com secret-token', ltime: 0.01,
    stack: ['wpdb->query', 'hs_example_lookup'] },
  { sql: 'UPDATE private@example.com', ltime: 0.005,
    stack: ['wpdb->query', 'hs_example_lookup'] },
  { sql: 'SELECT another secret-token', ltime: 0.003,
    stack: ['unsafe caller with arguments'] },
] } } } };
console.log(JSON.stringify({ unavailable, measured: collectSqlProfile() }));
"""
        result = subprocess.run(
            ["node", "--input-type=module", "-e", script],
            cwd=ROOT,
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertNotIn("private@example.com", result.stdout)
        self.assertNotIn("secret-token", result.stdout)
        profile = json.loads(result.stdout)
        self.assertFalse(profile["unavailable"]["available"])
        self.assertEqual(3, profile["measured"]["profiled_queries"])
        self.assertEqual("hs_example_lookup", profile["measured"]["top_callers"][0]["caller"])
        self.assertEqual(2, profile["measured"]["top_callers"][0]["count"])
        self.assertEqual("hs_example_lookup", profile["measured"]["top_by_count"][0]["caller"])


if __name__ == "__main__":
    _ = unittest.main()
