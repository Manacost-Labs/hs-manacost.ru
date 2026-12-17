// Take the worst frame across all routes, not the average of a busy tab and idle ones.
// A long-animation-frame entry already crossed the slider threshold before rounding.
export const limits = { tabScript: 50, tabForced: 15, tabBlocking: 10, sliderLongFrames: 0 };

export function frameMetrics(tabs, slider) {
	const sample = { tabScript: 0, tabForced: 0, tabBlocking: 0, sliderLongFrames: slider.length };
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
