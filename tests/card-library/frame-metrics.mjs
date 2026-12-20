// Take the worst frame across all routes, not the average of a busy tab and idle ones.
// A long-animation-frame entry already crossed the slider threshold before rounding.
export const limits = { tabScript: 50, tabForced: 15, tabBlocking: 10, sliderLongFrames: 0 };

// Only discount a short render (under half the long-frame threshold)
// without scripts or blocking. Missing observations fail closed.
export function sliderViolation(frame) {
	const render = 'renderMs' in frame ? frame.renderMs : frame.render;
	const blocking = 'blockingMs' in frame ? frame.blockingMs : frame.blocking;
	return !(Array.isArray(frame.scripts) && frame.scripts.length === 0 &&
		blocking === 0 && Number.isFinite(render) && render > 0 && render < 25 &&
		Number.isFinite(frame.duration) && frame.duration >= 50);
}

export function fastDispatch(times) {
	return times.length === 4 && times.every(ms => Number.isFinite(ms) && ms >= 0 && ms < 50);
}

// A forced layout can be shorter than the LoAF reporting threshold.
// Inspect only the dispatch stack on the renderer thread, never the next paint.
export function forcedLayouts(events, label) {
	const mark = suffix => events.find(e => e.name === label + suffix);
	const a = mark('-start');
	const b = mark('-end');
	if (!a || !b || a.pid !== b.pid || a.tid !== b.tid || !(a.ts <= b.ts)) {
		throw new Error('Missing slider trace markers: ' + label);
	}
	return events.filter(e => e.name === 'Layout' && e.pid === a.pid && e.tid === a.tid &&
		e.ts >= a.ts && e.ts < b.ts && (e.ph === 'X' || e.ph === 'B')).length;
}

export function frameMetrics(tabs, slider) {
	const sample = { tabScript: 0, tabForced: 0, tabBlocking: 0, sliderLongFrames: slider.filter(sliderViolation).length };
	for (const { frames } of tabs) {
		for (const frame of frames) {
			const ours = frame.scripts.filter(script => script.ours);
			sample.tabScript = Math.max(sample.tabScript, ours.reduce((sum, item) => sum + item.duration, 0));
			sample.tabForced = Math.max(sample.tabForced, ours.reduce((sum, item) => sum + item.forced, 0));
			// A frame can block input even without an attributed script.
			sample.tabBlocking = Math.max(sample.tabBlocking, frame.blocking);
		}
	}
	return sample;
}
