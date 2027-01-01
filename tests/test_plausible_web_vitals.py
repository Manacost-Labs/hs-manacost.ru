from __future__ import annotations

import json
import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PLAUSIBLE_PLUGIN = ROOT / "wordpress/mu-plugins/plausible-analytics.php"
WEB_VITALS_PLUGIN = ROOT / "wordpress/mu-plugins/manacost-web-vitals.php"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


class PlausibleWebVitalsTest(unittest.TestCase):
    def render(
        self, *, host: str, environment: str, web_vitals_enabled: bool = True
    ) -> dict[str, object]:
        script = f"""
        define('ABSPATH', '/');
        define('MANACOST_WEB_VITALS_ENABLED', {str(web_vitals_enabled).lower()});
        $GLOBALS['removed_actions'] = [];
        function add_action($tag, $callback, $priority = 10, $accepted_args = 1) {{}}
        function add_filter($tag, $callback, $priority = 10, $accepted_args = 1) {{}}
        function remove_action($tag, $callback, $priority = 10) {{
            $GLOBALS['removed_actions'][] = [$tag, $callback, $priority];
        }}
        function plugins_url($path, $file) {{ return '/' . $path; }}
        function wp_enqueue_script($handle, $url, ...$args) {{ $GLOBALS['assets'][] = $url; }}
        function is_admin() {{ return false; }}
        function is_singular($type = '') {{ return false; }}
        function is_page() {{ return false; }}
        function is_front_page() {{ return true; }}
        function is_home() {{ return true; }}
        function is_category() {{ return false; }}
        function is_tag() {{ return false; }}
        function is_search() {{ return false; }}
        function is_404() {{ return false; }}
        function is_archive() {{ return false; }}
        function home_url($path = '') {{ return 'https://{host}' . $path; }}
        function wp_parse_url($url, $component = -1) {{ return parse_url($url, $component); }}
        function wp_get_environment_type() {{ return {json.dumps(environment)}; }}
        function esc_attr($value) {{ return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }}
        require {json.dumps(str(PLAUSIBLE_PLUGIN))};
        require {json.dumps(str(WEB_VITALS_PLUGIN))};
        ob_start();
        Manacost_Web_Vitals::disable_staging_tracker();
        if ({json.dumps(environment == 'production')}) {{
            Manacost_Plausible_Analytics::render_tracker();
        }}
        Manacost_Web_Vitals::render();
        $html = ob_get_clean();
        echo json_encode(['assets' => $GLOBALS['assets'] ?? [], 'html' => $html, 'removed' => $GLOBALS['removed_actions']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        """
        completed = subprocess.run(
            [PHP_BINARY, "-r", script],
            check=False,
            capture_output=True,
            text=True,
        )
        self.assertEqual(completed.returncode, 0, completed.stderr)
        return json.loads(completed.stdout)

    def test_staging_is_inert(self) -> None:
        result = self.render(host="test.hs-manacost.ru", environment="staging")

        self.assertEqual(result["html"], "")
        self.assertEqual(result["removed"][0][0], "wp_head")
        self.assertEqual(result["removed"][0][2], 20)

    def test_production_emits_one_tracker_and_sampled_web_vitals(self) -> None:
        result = self.render(host="hs-manacost.ru", environment="production")["html"]

        self.assertEqual(result.count('data-domain="hs-manacost.ru"'), 1)
        self.assertEqual(result.count('src="https://hs-manacost.ru/mca/script.js"'), 1)
        self.assertIn('id="manacost-web-vitals"', result)
        self.assertIn('Math.random()>0.05', result)
        self.assertIn('largest-contentful-paint', result)
        self.assertIn('layout-shift', result)
        self.assertIn("type:'event'", result)
        self.assertIn("plausible('Web Vital'", result)
        self.assertNotIn('location.href', result)
        self.assertNotIn('localStorage', result)
        self.assertNotIn('document.cookie', result)

    def test_reading_time_skips_background_and_idle_and_keeps_guest_weights_local(self):
        result = self.render(host="hs-manacost.ru", environment="production")
        self.assertIn("/plausible-analytics/reading.js", result["assets"])
        self.assertFalse(self.render(host="test.hs-manacost.ru", environment="staging")["assets"])
        script = ROOT / "wordpress/mu-plugins/plausible-analytics/reading.js"
        harness = """
const assert = require('node:assert/strict');
const store = new Map(), events = [];
const localStorage = {getItem: k => store.get(k) ?? null, setItem: (k,v) => store.set(k,v), removeItem: k => store.delete(k)};
function visit(cookie = '', hidden = false, home = false) {
    const handlers = {}, listen = (k,f) => {handlers[k] = f};
    let now = 0, tick;
    const window = {addEventListener:listen, dispatchEvent(){}, plausible:(name, {props}) => events.push([name, props])};
    const input = {addEventListener:listen};
    const document = {cookie, hidden, addEventListener:listen,
        createElement: tag => tag === 'label' ? {append(){}} : input, querySelector: s => s === 'script[data-reading-kind]' ?
        {dataset: {readingTopics:'mage-hearthstone polya-srazhenij', readingKind:'article'}} : home ? {before(){}} : null};
    require('node:vm').runInNewContext(require('fs').readFileSync(process.argv[1],'utf8'), {
        window, document, navigator:{}, localStorage, location:{pathname:'/guide/',search:'',hash:''},
        performance:{now:()=>now}, setInterval:f=>{tick=f}, clearInterval(){}, Event
    });
    return {input, window, handlers, document, advance(ms){now+=ms; tick?.();}};
}
let p = visit('', true);
p.advance(120000);
assert.equal(events.length,0);
p.document.hidden = false;
p.handlers.visibilitychange();
p.advance(15000);
assert.equal(events.length,1);
assert.equal(events[0][1].hero_class, 'mage-hearthstone');
assert.equal(events[0][1].seconds, '15');
assert.equal(store.size,0);
p.advance(90000);
assert.equal(events.length,1);
p.handlers.scroll();
p.advance(15000);
assert.equal(events.at(-1)[1].seconds,'60');
assert.equal(events.length,2);
store.set('hs-interest-opt-in','1');
p = visit();
p.advance(15000);
assert.ok(p.window.hsReadingInterests()['mage-hearthstone'] > 0);
const before = JSON.stringify([...store]);
visit('mc_reader_signed_in=1').advance(15000);
assert.equal(JSON.stringify([...store]),before);
const count = events.length;
visit('hs_reading_paused=1').advance(60000);
assert.equal(events.length,count);
assert.ok(!JSON.stringify(events).includes('/guide/'));
const paused = visit('hs_reading_paused=1', false, true);
assert.equal(paused.input.checked,true);
assert.equal(paused.input.disabled,false);
paused.input.checked = false;
paused.handlers.change();
assert.equal(paused.input.disabled,true);
assert.equal(store.size,0);
assert.deepEqual(Object.keys(p.window.hsReadingInterests()), []);
"""
        subprocess.run(["node", "-e", harness, str(script)], check=True, timeout=10)

    def test_observers_measure_foreground_sessions_and_flush_once(self) -> None:
        html = self.render(host="hs-manacost.ru", environment="production")["html"]
        script = html.split('<script id="manacost-web-vitals">')[1].split('</script>')[0]
        harness = """
const assert = require('node:assert/strict');
function run(hidden, prerendering = false, supportsCLS = true) {
    const observers = {}, handlers = {}, events = [];
    class PerformanceObserver {
        constructor(callback) { this.callback = callback; this.queue = []; }
        observe({type}) { observers[type] = this; }
        disconnect() { this.closed = true; }
        takeRecords() { return this.queue.splice(0); }
        emit(...entries) { this.callback({getEntries: () => entries}); }
    }
    PerformanceObserver.supportedEntryTypes = supportsCLS ? ['layout-shift', 'event', 'largest-contentful-paint'] : ['event', 'largest-contentful-paint'];
    const listen = (event, fn) => { handlers[event] = fn; };
    const document = {addEventListener: listen, prerendering, visibilityState: hidden ? 'hidden' : 'visible'};
    const window = {addEventListener: listen, PerformanceObserver, plausible: (event, {props}) => events.push(props)};
    const performance = {getEntriesByType: () => [{activationStart: prerendering ? 10000 : 0}], interactionCount: 52};
    require('node:vm').runInNewContext(process.argv[1], {window, document, performance, PerformanceObserver,
                                                       Math: Object.assign(Object.create(Math), {random: () => 0})});
    if (prerendering) {
        assert.deepEqual(Object.keys(observers), []);
        document.visibilityState = 'visible';
        document.prerendering = false;
        handlers.prerenderingchange();
    } else if (hidden) {
        assert.deepEqual(Object.keys(observers), []);
        assert.equal(events.length, 0);
        return;
    }
    const shifts = observers['layout-shift'];
    if (supportsCLS) shifts.emit({startTime: 10100, value: 0.06}, {startTime: 10400, value: 0.06},
                {startTime: 10500, value: 0.9, hadRecentInput: true},
                {startTime: 11400, value: 0.08}, {startTime: 12400, value: 0.08});
    observers['largest-contentful-paint'].queue.push({startTime: prerendering ? 11600 : 1600});
    observers.event.emit({interactionId: 7, duration: 760}, {interactionId: 7, duration: 640},
                         {interactionId: 0, duration: 980}, {interactionId: 14, duration: 144});
    document.visibilityState = 'hidden';
    handlers.visibilitychange();
    handlers.pagehide();
    assert.equal(events.length, supportsCLS ? 3 : 2);
    assert.ok(Object.values(observers).every(o => o.closed));
    const values = Object.fromEntries(events.map(e => [e.metric, e.value_bucket]));
    assert.deepEqual(values, {LCP: '1-2.5s', ...(supportsCLS ? {CLS:'0.1-0.25'} : {}), INP: '100-200ms'});
    if (prerendering) assert.ok(events.every(e => e.navigation_type === 'prerender'));
}
run(true);
run(false);
run(true, true);
run(false, false, false);
"""
        subprocess.run(["node", "-e", harness, script], check=True, timeout=10)

    def test_production_mirror_uses_same_property_without_second_tracker(self) -> None:
        result = self.render(host="hs-manacost.com", environment="production")["html"]

        self.assertEqual(result.count('data-domain="hs-manacost.ru"'), 1)
        self.assertEqual(result.count('id="manacost-web-vitals"'), 1)

    def test_web_vitals_can_be_disabled_without_disabling_the_existing_tracker(self) -> None:
        result = self.render(
            host="hs-manacost.ru",
            environment="production",
            web_vitals_enabled=False,
        )["html"]

        self.assertEqual(result.count('data-domain="hs-manacost.ru"'), 1)
        self.assertNotIn('id="manacost-web-vitals"', result)


if __name__ == "__main__":
    unittest.main()
