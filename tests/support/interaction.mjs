// A URL or a navigation mark can land before fonts, visible art and transitions finish.
// Let the final paint and its PerformanceObserver notification run before reading the frames.
export async function waitForPaint(page, selector) {
    await page.waitForFunction(async selector => {
        const root = document.querySelector(selector);
        if (!root) return false;
        const frame = () => new Promise(resolve => requestAnimationFrame(resolve));
        await document.fonts.ready;
        await frame();
        const animations = root.getAnimations({ subtree: true }).filter(animation =>
            animation.playState === 'running' && Number.isFinite(animation.effect?.getComputedTiming().endTime));
        await Promise.allSettled(animations.map(animation => animation.finished));
        for (const image of root.querySelectorAll('img[src]')) {
            if (image.complete) continue;
            const box = image.getBoundingClientRect();
            if (box.bottom > 0 && box.top < innerHeight && box.right > 0 && box.left < innerWidth) return false;
        }
        await frame();
        await frame();
        return root.isConnected && document.fonts.status === 'loaded';
    }, selector);
}

// The frame handling a click can start before its listener or performance mark.
// Read at the end of the interaction, including rendering without any attributed script.
export function interactionFrames(frames, from, next = Infinity) {
    if (!Number.isFinite(from) || !(next > from)) throw new Error('Missing or unordered interaction marks');
    return frames.filter(frame => frame.end >= from && frame.end < next);
}
