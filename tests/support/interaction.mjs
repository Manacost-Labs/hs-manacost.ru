// A URL or a navigation mark can land before fonts, visible art and transitions finish.
// Let the final paint and its PerformanceObserver notification run before reading the frames.
export async function waitForPaint(page, selector) {
    await page.waitForFunction(async selector => {
        const root = document.querySelector(selector);
        if (!root) return false;
        // A rAF callback still runs before layout. Read animations and image boxes
        // in the following task so the probe doesn't force a pending style/layout pass.
        const afterPaint = () => new Promise(resolve => requestAnimationFrame(() => setTimeout(resolve, 0)));
        await document.fonts.ready;
        await afterPaint();
        const running = () => root.getAnimations({ subtree: true }).filter(animation =>
            animation.playState === 'running' && Number.isFinite(animation.effect?.getComputedTiming().endTime));
        const animations = running();
        if (animations.length) {
            await Promise.allSettled(animations.map(animation => animation.finished));
            await afterPaint();
        }
        // Late transitions can insert images while the observer drains.
        await afterPaint();
        await afterPaint();
        for (const image of root.querySelectorAll('img[src]')) {
            if (image.complete) continue;
            const box = image.getBoundingClientRect();
            if (box.bottom > 0 && box.top < innerHeight && box.right > 0 && box.left < innerWidth) return false;
        }
        return root.isConnected && document.fonts.status === 'loaded' && running().length === 0;
    }, selector);
}

// True once the page shows the state, false after five seconds. A fixed pause loses to the
// transition when another stand shares the processor: its last frame may come much later.
// Keep the pause as well if the page may show this state before the change begins.
export const reaches = (page, state, arg) => page.waitForFunction(state, arg, { timeout: 5000 }).then(() => true, () => false);

// Run inside the page. Listen before dispatch, so Playwright doesn't have to
// query the render thread every frame during a throttled navigation.
export function clickForSwap(link, timeout = 10000) {
    return new Promise((resolve, reject) => {
        const target = link.href;
        const observer = new PerformanceObserver(list => {
            if (!list.getEntriesByName('hs-soft-nav:end').some(mark => mark.detail?.href === target)) return;
            observer.disconnect();
            clearTimeout(timer);
            resolve();
        });
        observer.observe({ type: 'mark' });
        const timer = setTimeout(() => {
            observer.disconnect();
            reject(new Error('Missing hs-soft-nav:end after click'));
        }, timeout);
        performance.mark('swap:start');
        link.click();
    });
}

// The frame handling a click can start before its listener or performance mark.
// Read at the end of the interaction, including rendering without any attributed script.
export function interactionFrames(frames, from, next = Infinity) {
    if (!Number.isFinite(from) || !(next > from)) throw new Error('Missing or unordered interaction marks');
    return frames.filter(frame => frame.end >= from && frame.end < next);
}
