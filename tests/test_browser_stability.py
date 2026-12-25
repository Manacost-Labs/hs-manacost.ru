"""Interaction budgets must include the input frame and the last paint."""
from pathlib import Path
import re
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]


class BrowserStabilityTests(unittest.TestCase):
    def test_a_missing_optional_element_never_costs_the_default_timeout(self):
        # A locator waits 30 seconds for an absent element. With a caught error
        # the suite stays green and hides the wait. Page head tags have a helper.
        read = re.compile(r"\.(?:getAttribute|textContent|innerText|inputValue)\(([^()]*)\)\s*\.catch\(")
        waits = [f"{path.relative_to(ROOT)}:{source.count(chr(10), 0, match.start()) + 1}"
                 for path in sorted((ROOT / "tests").rglob("*.mjs"))
                 for source in [path.read_text()] for match in read.finditer(source)
                 if "timeout" not in match[1]]
        self.assertEqual([], waits)

    def test_head_value_answers_at_once_and_refuses_a_tag_printed_twice(self):
        subprocess.run(["node", "--input-type=module", "-e", """
            import assert from 'node:assert/strict';
            import { headValue } from './tests/support/page-head.mjs';
            const tags = { 'link[rel="canonical"]': [{ href: 'http://127.0.0.1/page/' }], 'meta[name="robots"]': [{ content: '' }],
                'meta[name="description"]': [{ content: 'one' }, { content: 'two' }] };
            globalThis.document = { querySelectorAll: css => (tags[css] ?? []).map(tag => ({ getAttribute: name => tag[name] ?? null })) };
            const page = { evaluate: async (read, value) => read(value) };
            assert.equal(await headValue(page, 'link[rel="canonical"]', 'href'), 'http://127.0.0.1/page/');
            assert.equal(await headValue(page, 'meta[name="robots"]'), '');
            assert.equal(await headValue(page, 'link[rel="canonical"]'), '');
            assert.equal(await headValue(page, 'meta[property="og:image"]'), '');
            await assert.rejects(headValue(page, 'meta[name="description"]'), /printed 2 times/);
        """], cwd=ROOT, check=True)

    def test_paint_wait_checks_layout_after_paint_and_rechecks_late_transitions(self):
        subprocess.run(["node", "--input-type=module", "-e", """
            import assert from 'node:assert/strict';
            import { waitForPaint } from './tests/support/interaction.mjs';
            let frame = 0, painted = 0;
            globalThis.requestAnimationFrame = callback => {
                frame++;
                callback();
                queueMicrotask(() => { painted = frame; });
            };
            const root = {
                isConnected: true,
                // A visible image can be inserted during the final two paints.
                querySelectorAll: () => frame === 6 ? [{
                    complete: false, getBoundingClientRect: () => ({ top: 0, bottom: 10, left: 0, right: 10 }),
                }] : [],
                getAnimations() {
                    assert.equal(painted, frame, 'style read before paint');
                    return frame === 3 ? [{
                        playState: 'running', effect: { getComputedTiming: () => ({ endTime: 150 }) },
                    }] : [];
                },
            };
            globalThis.document = { querySelector: () => root, fonts: { status: 'loaded' } };
            await waitForPaint({ waitForFunction: async probe => {
                assert.equal(await probe(), false, 'a late transition is still running');
                globalThis.innerWidth = globalThis.innerHeight = 100;
                assert.equal(await probe(), false, 'a visible image is still loading');
                assert.equal(await probe(), true);
            } });
        """], cwd=ROOT, check=True)

    def test_a_state_is_awaited_and_a_missing_one_is_reported(self):
        subprocess.run(["node", "--input-type=module", "-e", """
            import assert from 'node:assert/strict';
            import { reaches } from './tests/support/interaction.mjs';
            const calls = [];
            const page = shown => ({ waitForFunction: async (...call) => {
                calls.push(call);
                if (!shown) throw new Error('Timeout 5000ms exceeded.');
            } });
            const state = () => true;
            assert.equal(await reaches(page(true), state, 7), true);
            assert.equal(await reaches(page(false), state), false);
            assert.deepEqual(calls, [[state, 7, { timeout: 5000 }], [state, undefined, { timeout: 5000 }]]);
        """], cwd=Path(__file__).resolve().parents[1], check=True)

    def test_interaction_keeps_overlapping_and_unattributed_frames(self):
        subprocess.run(["node", "--input-type=module", "-e", """
            import assert from 'node:assert/strict';
            import { interactionFrames } from './tests/support/interaction.mjs';
            import { frameMetrics } from './tests/card-library/frame-metrics.mjs';

            const before = { start: 5, end: 70, blocking: 15, scripts: [] };
            const input = { start: 98, end: 163, blocking: 13, scripts: [] };
            const paint = { start: 580, end: 660, blocking: 30, scripts: [] };
            const frames = interactionFrames([before, input, paint], 100);
            assert.deepEqual(frames, [input, paint]);
            assert.equal(frameMetrics([{ frames }], []).tabBlocking, 30);
            assert.deepEqual(interactionFrames(frames, 100, paint.end), [input]);
            assert.deepEqual(interactionFrames(frames, paint.end), [paint]);
            assert.throws(() => interactionFrames(frames, undefined));
            assert.throws(() => interactionFrames(frames, 100, 100));
        """], cwd=ROOT, check=True)
