import assert from 'node:assert/strict';
import { test } from 'node:test';
import { frameBudget } from '../support/frame-budget.mjs';
import { frameMetrics, limits } from './frame-metrics.mjs';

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
