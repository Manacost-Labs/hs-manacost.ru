import assert from 'node:assert/strict';
import { test } from 'node:test';
import { frameBudget } from '../support/frame-budget.mjs';
import { fastDispatch, forcedLayouts, frameMetrics, limits } from './frame-metrics.mjs';

// These are the rules of a run that judges time. The container around may only record it.
process.env.HS_TIME_BUDGETS = 'enforce';

const idle = frameMetrics([], []);
const script = (duration, forced = 0) => ({ ours: true, duration, forced });
const tab = (blocking, ...scripts) => frameMetrics([{ frames: [] }, { frames: [{ blocking, scripts }] }], []);
const run = (...samples) => frameBudget(async index => samples[index - 1], limits);

test('one slow sample is reported, repeated violations fail even with no JS', async () => {
	const slider = frameMetrics([], [{ duration: 50, scripts: [] }]);
	const boundary = tab(10, script(25, 7), script(25, 8), { ours: false, duration: 100, forced: 30 });
	await run(boundary, boundary, boundary);
	for (const [metric, peak] of [
		['tabScript', tab(0, script(26), script(25))],
		['tabForced', tab(0, script(10, 8), script(10, 8))],
		['tabBlocking', tab(11)],
		['sliderLongFrames', slider],
	]) {
		await run(idle, peak, idle);
		await assert.rejects(run(peak, idle, peak), new RegExp(metric));
	}
	await assert.rejects(run(idle, tab(NaN), idle), /Invalid tabBlocking/);
});

test('eleven full runs keep the worst frame, including blocking without JS', async () => {
	const measure = failures => async index => tab(index <= failures ? 11 : 10);
	await frameBudget(measure(5), limits, 11);
	await assert.rejects(frameBudget(measure(6), limits, 11), /tabBlocking median 11/);
	await assert.rejects(frameBudget(measure(0), limits, 10), /odd sample count/);
	await assert.rejects(frameBudget(async index => index === 11 ? tab(NaN) : idle, limits, 11), /Invalid tabBlocking/);
});

test('only stop once every metric has a passing majority of the planned runs', async () => {
	const replay = async (values, expected) => {
		let calls = 0;
		try {
			await frameBudget(async i => {
				calls++;
				return values[i - 1];
			}, limits, 11, { stopOnMajority: true });
		} finally {
			assert.equal(calls, expected);
		}
	};
	await replay(Array(11).fill(idle), 6);
	await replay([tab(11), tab(0, script(60)), tab(11), ...Array(8).fill(idle)], 8);
	await assert.rejects(replay([tab(11), ...Array(5).fill(idle), tab(NaN)], 7), /Invalid tabBlocking/);
	// First CI attempts, including frames where the renderer attributed no script.
	for (const [peaks, median] of [
		[[14, 13, 12, 19, 17, 9, 31, 9, 26, 16, 23], 16],
		[[10, 21.3, 11.4, 10.4, 13.9, 15.4, 17.1, 8.8, 22.1, 4.5, 0], 11.4],
	]) {
		await assert.rejects(replay(peaks.map(value => tab(value)), 11),
			{ message: 'tabBlocking median ' + median + ' ms exceeds 10 ms' });
	}
});

test('slider: replay #701, preserve scripts, blocking, rendering and unknowns', async () => {
	const quiet = { duration: 64, render: 16, blocking: 0, scripts: [] };
	const noise = frameMetrics([], [quiet]);
	assert.equal(noise.sliderLongFrames, 0);
	for (const change of [
		{ scripts: [script(60)] }, { scripts: [script(9, 8)] },
		{ blockingMs: 0.1 }, { renderMs: null }, { render: 25 }, { render: 50 }, { render: 0 }, { render: undefined },
	]) {
		const bad = frameMetrics([], [quiet, { ...quiet, ...change }]);
		assert.equal(bad.sliderLongFrames, 1);
		await assert.rejects(frameBudget(async i => i <= 6 ? bad : noise, limits, 11), /sliderLongFrames median 1/);
	}
});

test('slider trace distinguishes forced reflow from rendering after input', () => {
	const mark = (name, ts) => ({ name, ts, pid: 1, tid: 2 });
	const layout = { ...mark('Layout', 12), ph: 'X' };
	const events = [mark('input-start', 10), mark('input-end', 15),
		{ ...layout, tid: 3 }, { ...layout, ts: 16 }];
	assert.equal(forcedLayouts(events, 'input'), 0);
	assert.equal(forcedLayouts([...events, layout], 'input'), 1);
	assert.throws(() => forcedLayouts([], 'input'), /Missing slider/);
});

test('slider synchronous mutation fails even without a LoAF entry', () => {
	assert.equal(fastDispatch([1, 2, 1, 3]), true);
	assert.equal(fastDispatch([1, 60, 1, 3]), false);
	assert.equal(fastDispatch([1, NaN, 1, 3]), false);
});
