"""Interaction budgets must include the input frame and the last paint."""
from pathlib import Path
import subprocess
import unittest


class BrowserStabilityTests(unittest.TestCase):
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
        """], cwd=Path(__file__).resolve().parents[1], check=True)
