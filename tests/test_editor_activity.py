"""HS Editor Activity: accurate wp-admin active-work tracker, users.php columns and stats screen."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
LOADER = ROOT / "wordpress/mu-plugins/hs-editor-activity.php"
PLUGIN = ROOT / "wordpress/mu-plugins/hs-editor-activity"


def read_text(path: Path) -> str:
    return path.read_text(encoding="utf-8")


class HsEditorActivityTest(unittest.TestCase):
    def test_php_logic_fixture(self):
        result = subprocess.run(
            ["php", "tests/fixtures/editor_activity.php"],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_loader_never_runs_on_public_frontend(self):
        loader = read_text(LOADER)
        self.assertIn("if ( ! is_admin() ) {\n\treturn;\n}", loader)
        self.assertLess(
            loader.index("if ( ! is_admin() )"),
            loader.index("class-hs-editor-activity-store.php"),
        )

    def test_tracker_js_parses_and_checks_real_activity(self):
        js_path = PLUGIN / "tracker.js"
        result = subprocess.run(
            ["node", "--check", str(js_path)],
            capture_output=True,
            text=True,
            timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        script = read_text(js_path)
        for required in (
            "document.visibilityState === 'visible'",
            "document.hasFocus()",
            "idleCutoffMs",
            "visibilitychange",
            "pagehide",
            "navigator.sendBeacon",
            "window.tinymce",
            "AddEditor",
            "NodeChange",
        ):
            self.assertIn(required, script)
        for forbidden in ("innerHTML", "outerHTML", "eval(", "localStorage"):
            self.assertNotIn(forbidden, script)

    def test_tracker_js_behavior_in_node_vm(self):
        """Simulate idle tab, hidden tab, TinyMCE iframe blur, and nonce refresh."""
        js_path = PLUGIN / "tracker.js"
        harness = r"""
const fs = require('fs');
const vm = require('vm');

let now = 1_700_000_000_000;
let intervalFn = null;
const docListeners = {};
const winListeners = {};
const jqHandlers = {};
const fetches = [];
const beacons = [];
let visibilityState = 'visible';
let hasFocus = true;
let iframeHasFocus = false;
let nextFetchStatus = 200;
let activeElement = { tagName: 'BODY', id: '', closest: () => null, contentDocument: { hasFocus: () => false } };
const mceEvents = {};
const mceWinListeners = {};
let mceHasFocus = false;

const fakeEditor = {
  id: 'content',
  on(names, fn) {
    names.split(/\s+/).forEach((n) => {
      mceEvents[n] = mceEvents[n] || [];
      mceEvents[n].push(fn);
    });
  },
  hasFocus: () => mceHasFocus,
  getDoc: () => ({ hasFocus: () => iframeHasFocus }),
  getWin: () => ({
    addEventListener(ev, fn) {
      mceWinListeners[ev] = mceWinListeners[ev] || [];
      mceWinListeners[ev].push(fn);
    },
  }),
};

const emit = (map, ev, ...args) => (map[ev] || []).forEach((fn) => fn(...args));

const sandbox = {
  Date: { now: () => now },
  Number,
  Boolean,
  String,
  Math,
  Array,
  URLSearchParams,
  Blob: class Blob { constructor(parts) { this.text = parts.join(''); } },
  navigator: {
    sendBeacon(url, blob) { beacons.push({ url, body: blob.text }); return true; },
  },
  document: {
    get visibilityState() { return visibilityState; },
    get activeElement() { return activeElement; },
    readyState: 'complete',
    hasFocus: () => hasFocus,
    addEventListener(ev, fn) { docListeners[ev] = docListeners[ev] || []; docListeners[ev].push(fn); },
  },
  window: null,
};
sandbox.window = {
  hsEditorActivityConfig: {
    ajaxUrl: '/wp-admin/admin-ajax.php',
    action: 'hs_editor_activity_ping',
    nonce: 'initial-nonce',
    idleCutoffSec: 60,
    flushIntervalSec: 60,
    minHideFlushSec: 5,
  },
  tinymce: { editors: [fakeEditor], on() {} },
  jQuery: (target) => ({
    on(ev, fn) { jqHandlers[ev] = fn; },
  }),
  addEventListener(ev, fn) { winListeners[ev] = winListeners[ev] || []; winListeners[ev].push(fn); },
  setInterval(fn) { intervalFn = fn; return 1; },
  fetch(url, opts) {
    const status = nextFetchStatus;
    fetches.push({ url, body: opts.body, status });
    return Promise.resolve({
      ok: status >= 200 && status < 300,
      status,
      json: () => Promise.resolve({ success: status === 200, data: { nonce: 'refreshed-from-ping' } }),
    });
  },
};

vm.runInNewContext(fs.readFileSync(process.argv[1], 'utf8'), sandbox);

function tick(seconds) {
  for (let i = 0; i < seconds; i += 1) {
    now += 1000;
    intervalFn();
  }
}

// 1. Just opened / idle page with zero interaction -> must NOT count or send pings!
tick(90);
if (fetches.length !== 0 || beacons.length !== 0) {
  throw new Error('Idle tab must not send pings');
}

// 2. Passive NodeChange while unfocused -> must NOT start timer!
hasFocus = false;
mceHasFocus = false;
iframeHasFocus = false;
emit(mceEvents, 'NodeChange');
tick(70);
if (fetches.length !== 0) {
  throw new Error('Unfocused NodeChange must not count');
}

// 3. Click into TinyMCE iframe: parent window blurs while iframe document HAS focus!
activeElement = { tagName: 'IFRAME', id: 'content_ifr', closest: () => ({}), contentDocument: { hasFocus: () => iframeHasFocus } };
mceHasFocus = true;
iframeHasFocus = true;
emit(mceEvents, 'focus');
emit(winListeners, 'blur');
for (let i = 0; i < 60; i += 1) {
  if (i % 20 === 0) emit(mceEvents, 'keydown');
  tick(1);
}
if (fetches.length !== 1 || !fetches[0].body.includes('seconds=60')) {
  throw new Error('TinyMCE active typing after parent blur must flush 60s, got ' + JSON.stringify(fetches));
}

// 4. OS Alt-Tab while browser remains visible & activeElement stays content_ifr -> iframeHasFocus=false MUST pause!
hasFocus = false;
iframeHasFocus = false;
emit(mceEvents, 'blur');
emit(winListeners, 'blur');
tick(90);
if (fetches.length !== 1) {
  throw new Error('OS Alt-Tab with activeElement=content_ifr must pause immediately, got ' + JSON.stringify(fetches));
}

// Allow all Promise microtasks (.then + .json + .finally) to settle.
async function flushMicrotasks() {
  for (let i = 0; i < 10; i += 1) {
    await Promise.resolve();
  }
}

(async () => {
  await flushMicrotasks();
  if (sandbox.window.hsEditorActivityConfig.nonce !== 'refreshed-from-ping') {
    throw new Error('Nonce must refresh from ping JSON response');
  }

  // 5. 403 expired nonce halts flushes until heartbeat-tick refreshes nonce, then recovers!
  hasFocus = true;
  nextFetchStatus = 403;
  emit(docListeners, 'keydown');
  tick(30);
  emit(docListeners, 'keydown');
  tick(30);
  await flushMicrotasks();
  if (fetches.length !== 2 || fetches[1].status !== 403) {
    throw new Error('Expected 403 flush attempt, got ' + JSON.stringify(fetches));
  }
  // While nonceExpired=true, further ticks must NOT spam failing requests.
  emit(docListeners, 'keydown');
  tick(30);
  emit(docListeners, 'keydown');
  tick(35);
  if (fetches.length !== 2) {
    throw new Error('Expired nonce must not spam failing AJAX requests');
  }
  // Heartbeat refreshes nonce -> next tick recovers and flushes accumulated seconds!
  nextFetchStatus = 200;
  jqHandlers['heartbeat-tick.hsEditorActivity']({}, { hs_editor_activity_nonce: 'refreshed-from-hb' });
  if (sandbox.window.hsEditorActivityConfig.nonce !== 'refreshed-from-hb') {
    throw new Error('Nonce must refresh from heartbeat-tick');
  }
  emit(docListeners, 'keydown');
  tick(1);
  await flushMicrotasks();
  if (fetches.length !== 3 || !fetches[2].body.includes('nonce=refreshed-from-hb')) {
    throw new Error('Expected recovery flush with refreshed heartbeat nonce, got ' + JSON.stringify(fetches));
  }

  // 6. Short 6s activity (+6s remainder from 126s capped flush) then hide tab -> flushes 12s via sendBeacon!
  hasFocus = true;
  emit(docListeners, 'keydown');
  tick(6);
  visibilityState = 'hidden';
  emit(docListeners, 'visibilitychange');
  if (beacons.length !== 1 || !beacons[0].body.includes('seconds=12')) {
    throw new Error('Hide flush >=5s must sendBeacon all remaining seconds, got ' + JSON.stringify(beacons));
  }

  // 7. Hidden tab ticks must count 0.
  tick(120);
  if (fetches.length !== 3 || beacons.length !== 1) {
    throw new Error('Hidden tab must not accumulate or flush');
  }
  console.log('PASS_JS');
})().catch((err) => {
  console.error(err);
  process.exit(1);
});
"""
        result = subprocess.run(
            ["node", "-e", harness, str(js_path)],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS_JS")

    def test_ajax_handler_enforces_capability_and_nonce_first(self):
        tracker = read_text(PLUGIN / "class-hs-editor-activity-tracker.php")
        self.assertIn("add_action( 'wp_ajax_' . self::AJAX_ACTION", tracker)
        self.assertNotIn("wp_ajax_nopriv_", tracker)
        self.assertLess(tracker.index("current_user_can( 'edit_posts' )"), tracker.index("check_ajax_referer("))
        self.assertLess(tracker.index("check_ajax_referer("), tracker.index("HS_Editor_Activity_Store::record_ping("))

    def test_stats_css_is_scoped_and_responsive(self):
        css = read_text(PLUGIN / "stats.css")
        self.assertIn("@media (max-width: 782px)", css)
        for line in css.splitlines():
            rule = line.strip()
            if not rule.endswith("{") or rule.startswith(("@", "/*")):
                continue
            for selector in rule[:-1].split(","):
                sel = selector.strip()
                self.assertTrue(
                    sel.startswith(".hs-editor-stats") or sel.startswith(".hs-editor-col-"),
                    f"Unscoped CSS rule: {rule}",
                )

    def test_files_under_500_lines_and_no_suppressions(self):
        for path in [LOADER, *PLUGIN.glob("*.php")]:
            text = read_text(path)
            self.assertLessEqual(len(text.splitlines()), 500, path.name)
            self.assertNotIn("phpcs:ignore", text, path.name)
            self.assertNotIn("phpcs:disable", text, path.name)
            self.assertNotIn("@phpstan-ignore", text, path.name)


if __name__ == "__main__":
    unittest.main()
