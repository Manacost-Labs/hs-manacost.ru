import assert from 'node:assert/strict';

// Let the server answer normally but keep the new selection pending until the slider reaches the link.
export async function chooseWithKeyboard(page, link, indicator) {
	await page.mouse.move(1, 1);
	const gate = await link.evaluateHandle(link => {
		const url = link.href;
		const original = window.fetch;
		let release;
		const pending = new Promise(resolve => { release = resolve; });
		window.fetch = async (...args) => {
			const response = await original(...args);
			if (response.url === url) await pending;
			return response;
		};
		return () => { window.fetch = original; release(); };
	});
	try {
		await link.press('Enter');
		const ratio = await link.evaluate(async (link, selector) => {
			const bar = document.querySelector(selector);
			// Trigger style resolution before waiting for the transform transition.
			bar.getBoundingClientRect();
			await Promise.all(bar.getAnimations().map(animation => animation.finished));
			const target = link.getBoundingClientRect();
			const rect = bar.getBoundingClientRect();
			if (link.matches('[aria-current], :hover') || Math.abs(target.left - rect.left) > 2 ||
				Math.abs(target.width - rect.width) > 2) throw new Error('Pending indicator did not move to the keyboard choice');
			const rgb = color => color.match(/[\d.]+/g).map(Number);
			const luminance = channels => {
				const [r, g, b] = channels.map(value => value / 255)
					.map(v => v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
				return 0.2126 * r + 0.7152 * g + 0.0722 * b;
			};
			const style = getComputedStyle(link);
			const top = rgb(style.backgroundColor);
			const alpha = top[3] ?? 1;
			const background = rgb(getComputedStyle(bar).backgroundColor);
			const fill = luminance(background.map((v, i) => v * (1 - alpha) + top[i] * alpha));
			const text = luminance(rgb(style.color));
			return (Math.max(fill, text) + 0.05) / (Math.min(fill, text) + 0.05);
		}, indicator);
		assert.ok(ratio >= 4.5, `${indicator} pending keyboard contrast is ${ratio.toFixed(2)}:1`);
	} finally {
		await gate.evaluate(release => release());
		await gate.dispose();
	}
}
