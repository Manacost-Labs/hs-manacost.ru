import { expect, test, type BrowserContext } from '@playwright/test';
import { installFrontendObservers } from '../../ops/performance/browser-frontend-profile.mjs';

const creative = '<svg xmlns="http://www.w3.org/2000/svg" width="729" height="90"><rect width="729" height="90" fill="#123b5d"/></svg>';

async function isolate(context: BrowserContext, failed: string[] = []) {
  await context.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.pathname.startsWith('/site-media/')) {
      if (failed.some(part => url.pathname.includes(part))) await route.abort('blockedbyclient');
      else await route.fulfill({ contentType: 'image/svg+xml', body: creative });
    } else if (/728x90\./.test(url.pathname)) {
      // The EasyList image rule that matched the former Playerok filename.
      await route.abort('blockedbyclient');
    } else if (['127.0.0.1', 'localhost'].includes(url.hostname)) await route.continue();
    else await route.abort();
  });
}

const rootSelector = '.site-partnership';

// The longest file: its anonymous pages may share the workers.
test.describe.configure({ mode: 'parallel' });

test('Neverest artwork and its registration link fit the masthead of narrow windows', async ({ page, context }) => {
  test.skip(test.info().project.name !== 'desktop-1440', 'This case resizes the same desktop window.');
  await isolate(context);
  await page.route('**/neverest_manacost_wallpaper_*', route => route.fulfill({ contentType: 'image/svg+xml', body: creative }));
  await page.goto('/?integration-neverest=1', { waitUntil: 'load' });
  const link = page.locator('.mc-wallpaper-link');
  await expect(link).toHaveAttribute('href', '/ad-go/1000000004/');
  // The live header has a row of social links and the theme switch, 331px wide. The disposable site has it switched off.
  await page.locator('.td-header-wrap').evaluate(header => header.insertAdjacentHTML('afterbegin',
    '<div class="td-header-top-menu-full td-container-wrap"><div class="td-container td-header-row td-header-top-menu"><div class="top-bar-style-1">'
    + '<div class="td-header-sp-top-widget" style="position:relative;float:right;width:331px;padding:0"><button id="top-switch" style="width:331px;height:24px"></button></div></div></div></div>'));
  for (const width of [768, 900, 1024, 1165, 1280, 1366, 1439]) {
    await page.setViewportSize({ width, height: 800 });
    const menu = await page.locator('.td-header-menu-wrap').first().boundingBox();
    if (!menu) throw new Error(`Missing menu at ${width}px`);
    for (const side of ['left', 'right']) {
      const wing = link.locator(`.mc-wallpaper-wing-${side}`);
      await expect(wing).toBeVisible();
      const box = await wing.boundingBox();
      if (!box) throw new Error(`Missing campaign at ${width}px`);
      expect(box.y + box.height).toBeLessThanOrEqual(menu.y + 1);
      await expect(wing).toHaveCSS('pointer-events', 'auto');
      expect(await wing.evaluate(node => getComputedStyle(node, '::before').backgroundImage)).toContain('neverest_manacost_wallpaper');
      await wing.click({ trial: true });
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.locator('.site-masthead-mark').click({ trial: true });
    if (width >= 1165) {
      const row = await page.locator('#top-switch').boundingBox();
      const dragon = await link.locator('.mc-wallpaper-wing-right').boundingBox();
      expect(row!.x + row!.width, `the dragon meets the theme switch at ${width}px`).toBeLessThanOrEqual(dragon!.x);
    }
  }
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(link).toBeHidden();
});

// The poster in flat colours: a grey sky, the campaign block, the dragon with its logo and the mountains at the bottom.
const poster = '<svg xmlns="http://www.w3.org/2000/svg" width="2400" height="1500"><rect width="2400" height="1500" fill="#5a5a5a"/>'
  + '<rect y="1000" width="2400" height="300" fill="#0f0"/><rect x="205" y="330" width="375" height="585" fill="#f00"/>'
  + '<rect x="1745" y="205" width="560" height="765" fill="#00f"/></svg>';

test('Neverest scene keeps both subjects whole beside the column and fills the window below them', async ({ page, context }) => {
  test.skip(test.info().project.name !== 'desktop-1440', 'This case resizes the same desktop window.');
  await isolate(context);
  await page.route('**/neverest_manacost_wallpaper_*', route => route.fulfill({ contentType: 'image/svg+xml', body: poster }));
  for (const [width, height] of [[1320, 800], [1366, 650], [1440, 900], [1536, 730], [1600, 900], [1680, 1050], [1920, 950], [1920, 480], [2560, 1300], [3440, 1300], [5120, 1400]]) {
    await page.setViewportSize({ width, height });
    // Wide windows use another file. Load the page at this size, so that its background is ready.
    await page.goto('/?integration-neverest=1', { waitUntil: 'load' });
    if (width < 1440) {
      // The large pair in the masthead comes first; the gutter pair replaces it when the masthead is gone.
      const gutterPair = () => page.evaluate(() => getComputedStyle(document.body, '::after').opacity);
      // It fades out for a quarter of a second.
      await expect.poll(gutterPair, { message: `both pairs show at ${width}px` }).toBe('0');
      await page.addStyleTag({ content: 'body { min-height: 3000px }' });
      await page.evaluate(() => {
        scrollTo(0, 900);
        // The theme pins its menu this way; the disposable site has the sticky menu switched off.
        document.querySelector('.td-header-menu-wrap')?.classList.add('td-affix');
      });
      await expect.poll(gutterPair).toBe('1');
    }
    const column = await page.locator('.td-header-menu-wrap-full').first().boundingBox();
    if (!column) throw new Error('Missing menu column');
    const shot = (await page.screenshot({ scale: 'css' })).toString('base64');
    const seen = await page.evaluate(async ([data, from, to]) => {
      const image = await createImageBitmap(await (await fetch(`data:image/png;base64,${data}`)).blob());
      const canvas = new OffscreenCanvas(image.width, image.height);
      const context = canvas.getContext('2d')!;
      context.drawImage(image, 0, 0);
      const pixels = context.getImageData(0, 0, image.width, image.height).data;
      const find = (channel: number, start: number, end: number) => {
        const box = { left: Infinity, top: Infinity, right: -1, bottom: -1 };
        for (let y = 0; y < image.height; y++) for (let x = Math.ceil(start); x < Math.floor(end); x++) {
          const at = (y * image.width + x) * 4;
          if (pixels[at + channel] < 200 || [0, 1, 2].some(other => other !== channel && pixels[at + other] > 60)) continue;
          box.left = Math.min(box.left, x); box.right = Math.max(box.right, x + 1);
          box.top = Math.min(box.top, y); box.bottom = Math.max(box.bottom, y + 1);
        }
        return box;
      };
      const left = find(0, 0, from as number);
      const right = find(2, to as number, image.width);
      let ground = 0;
      for (let y = Math.floor(image.height / 2); y < image.height; y++) {
        const at = (y * image.width + 4) * 4;
        if (pixels[at + 1] > 40 && pixels[at] < 25) ground = y;
      }
      // The largest jump between neighbouring rows of the sky above each subject. A straight poster edge is a jump.
      const step = Math.max(...([[left, 3], [right, image.width - 4]] as const).map(([box, x]) => {
        let jump = 0;
        for (let y = 1; y < box.top - 1; y++) jump = Math.max(jump, Math.abs(pixels[(y * image.width + x) * 4] - pixels[((y - 1) * image.width + x) * 4]));
        return jump;
      }));
      return { left, right, ground, step };
    }, [shot, column.x, column.x + column.width]);
    const size = `${width}x${height}`;
    for (const [side, ratio] of [['left', 375 / 585], ['right', 560 / 765]] as const) {
      const box = seen[side];
      expect(box.right, `${side} subject is missing at ${size}`).toBeGreaterThan(0);
      // Anything cropped by the column, the window or a fade changes the proportions of the flat rectangle.
      expect(Math.abs((box.right - box.left) / (box.bottom - box.top) / ratio - 1), `${side} subject is cropped at ${size}`).toBeLessThan(0.05);
      for (const x of [box.left + 2, (box.left + box.right) / 2, box.right - 3]) {
        const target = await page.evaluate(([px, py]) => document.elementFromPoint(px, py)?.closest('.mc-wallpaper-link')?.getAttribute('href'),
          [x, (box.top + box.bottom) / 2]);
        expect(target, `${side} subject is not clickable at ${size}`).toBe('/ad-go/1000000004/');
      }
    }
    expect(seen.step, `a straight edge of the poster shows in the sky at ${size}`).toBeLessThan(12);
    expect(seen.ground, `the scenery ends above an empty field at ${size}`).toBeGreaterThan(height * 0.85);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  }
});

test('loaded creatives crossfade automatically without buttons and pause on focus/hover', async ({ page, context }) => {
  await isolate(context);
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.clock.install();
  await page.goto('/', { waitUntil: 'domcontentloaded' });
  const root = page.locator(rootSelector);
  const items = root.locator('.site-partnership__item');
  await expect(root).toHaveAttribute('data-enhanced', '');
  await expect(items.locator('img').first()).toHaveJSProperty('naturalWidth', 729);
  await expect(items.locator('img').nth(1)).toHaveJSProperty('naturalWidth', 729);
  await page.mouse.move(0, 500);
  await page.clock.fastForward(6100);
  await expect(items.nth(1)).toHaveClass(/is-active/);
  await expect(items.nth(1)).toHaveCSS('transition-property', 'opacity');
  await expect(items.nth(1)).toHaveCSS('transition-duration', '0.7s');
  await items.nth(1).focus();
  await page.clock.fastForward(13000);
  await expect(items.nth(1)).toHaveClass(/is-active/);
  await items.first().focus();
  await expect(items.first()).toHaveClass(/is-active/);
  await page.evaluate(() => (document.activeElement as HTMLElement)?.blur());
  // Hover pause is meaningful only for pointer devices.
  if (!(test.info().project.name.includes('mobile'))) {
    await items.first().hover();
    await page.clock.fastForward(13000);
    await expect(items.first()).toHaveClass(/is-active/);
  }
  await page.mouse.move(0, 500);
  await page.evaluate(() => {
    Object.defineProperty(document, 'hidden', { configurable: true, value: true });
    document.dispatchEvent(new Event('visibilitychange'));
  });
  await page.clock.fastForward(13000);
  await expect(items.first()).toHaveClass(/is-active/);
  await page.evaluate(() => {
    Object.defineProperty(document, 'hidden', { configurable: true, value: false });
    document.dispatchEvent(new Event('visibilitychange'));
  });
  await expect(root.getByRole('button')).toHaveCount(0);
  await page.clock.fastForward(6100);
  await expect(items.nth(1)).toHaveClass(/is-active/);
  await page.clock.fastForward(6100);
  await expect(items.first()).toHaveClass(/is-active/);
});

test('reduced motion rotates without a transition and both links remain keyboard accessible', async ({ page, context }) => {
  await isolate(context);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.clock.install();
  await page.goto('/');
  const root = page.locator(rootSelector);
  const items = root.locator('.site-partnership__item');
  await expect(root.getByRole('button')).toHaveCount(0);
  await expect(items.first()).toHaveClass(/is-active/);
  await expect(items.first()).toHaveCSS('transition-duration', '0s');
  // Every partner must still be shown; only the crossfade is dropped.
  await page.clock.fastForward(6100);
  await expect(items.nth(1)).toHaveClass(/is-active/);
  await expect(items.nth(1)).toHaveCSS('opacity', '1');
  await page.clock.fastForward(6100);
  await expect(items.first()).toHaveClass(/is-active/);
  await root.locator('.site-partnership__item').first().focus();
  await page.keyboard.press('Tab');
  await expect(root.locator('.site-partnership__item').nth(1)).toBeFocused();
  await expect(root.locator('.site-partnership__item').nth(1)).toHaveCSS('opacity', '1');
});

for (const failed of [['primary'], ['primary', 'secondary']]) {
  test(`blocked images retain usable partners: ${failed.join(', ')}`, async ({ page, context, baseURL }) => {
    await isolate(context, failed);
    await page.goto('/');
    const root = page.locator(rootSelector);
    const first = root.locator('.site-partnership__item').first();
    await expect(first.locator('img')).toHaveAttribute('data-failed', '');
    if (failed.length === 1) {
      await expect(root.locator('.site-partnership__item').nth(1)).toHaveClass(/is-active/);
    }
    await first.focus();
    await expect(first).toHaveCSS('opacity', '1');
    await expect(first.locator('.site-partnership__fallback')).toBeVisible();
    await expect(first).toHaveAttribute('href', /^\/ad-go\/[0-9]+\/$/);
    const href = (await first.getAttribute('href'))!;
    const redirect = await context.request.get(new URL(href, baseURL).href, {
      maxRedirects: 0,
      headers: { 'Sec-Purpose': 'prefetch' },
    });
    expect(redirect.status()).toBe(302);
    expect(redirect.headers().location).toBe('https://bit.ly/hsmanacostru1811');
  });
}

test('slow second image never becomes an empty automatic slide', async ({ page, context }) => {
  await isolate(context);
  let release: () => void = () => {};
  const gate = new Promise<void>(resolve => { release = resolve; });
  await page.route('**/site-media/secondary-mark/', async route => {
    await gate;
    await route.fulfill({ contentType: 'image/svg+xml', body: creative });
  });
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.clock.install();
  await page.goto('/', { waitUntil: 'domcontentloaded' });
  const items = page.locator('.site-partnership__item');
  await expect(items.first().locator('img')).toHaveJSProperty('naturalWidth', 729);
  await page.clock.fastForward(20000);
  await expect(items.first()).toHaveClass(/is-active/);
  release();
  await expect(items.nth(1).locator('img')).toHaveJSProperty('naturalWidth', 729);
  await page.clock.fastForward(6100);
  await expect(items.nth(1)).toHaveClass(/is-active/);
});

test('cosmetic image hiding reveals readable fallback without reinsertion loops', async ({ page, context }) => {
  await isolate(context);
  await page.goto('/');
  await page.addStyleTag({ content: '.site-partnership__item img { display: none !important; }' });
  const first = page.locator('.site-partnership__item').first();
  await expect(first.locator('.site-partnership__fallback')).toBeVisible();
  await expect(first).toHaveCSS('opacity', '1');
});

test('without JavaScript both partner links remain reachable', async ({ browser, baseURL }) => {
  const context = await browser.newContext({ javaScriptEnabled: false, baseURL });
  await isolate(context);
  const page = await context.newPage();
  await page.goto('/');
  const items = page.locator('.site-partnership__item');
  await expect(items).toHaveCount(2);
  await expect(page.locator('.site-partnership__links').getByRole('link', { name: 'Sirus', exact: true })).toBeVisible();
  await items.nth(1).focus();
  await expect(items.nth(1)).toBeFocused();
  await expect(items.nth(1)).toBeInViewport();
  await expect(items.nth(1)).toHaveCSS('opacity', '1');
  await context.close();
});

// Include both Newspaper breakpoint boundaries and widths between them.
test('banner fits without controls at narrow, intermediate and landscape widths', async ({ page, context }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'Shared responsive matrix');
  await isolate(context);
  for (const width of [320, 390, 600, 767, 768, 900, 1018, 1019, 1024, 1280, 1440]) {
    await page.setViewportSize({ width, height: width >= 768 ? 600 : 844 });
    await page.goto('/');
    const root = page.locator(rootSelector);
    await expect(root.getByRole('button')).toHaveCount(0);
    const creativeBox = await root.locator('.site-partnership__items').boundingBox();
    expect(creativeBox!.x).toBeGreaterThanOrEqual(0);
    expect(creativeBox!.x + creativeBox!.width).toBeLessThanOrEqual(width + 1);
    if (width >= 768) {
      const box = await root.boundingBox();
      const menu = await page.locator('.td-header-menu-wrap-full').boundingBox();
      expect(box!.y + box!.height).toBeLessThanOrEqual(menu!.y);
    }
  }
});

test('delayed controller never relocates either creative after first paint', async ({ page, context }) => {
  await isolate(context);
  await context.addInitScript(installFrontendObservers);
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  let release: () => void = () => {};
  const gate = new Promise<void>(resolve => { release = resolve; });
  await page.route('**/partner-placements.js*', async route => { await gate; await route.continue(); });
  await page.goto('/', { waitUntil: 'commit' });
  const root = page.locator(rootSelector);
  const items = root.locator('.site-partnership__item');
  await expect(items.first().locator('img')).toHaveJSProperty('naturalWidth', 729);
  await expect(items.nth(1).locator('img')).toHaveJSProperty('naturalWidth', 729);
  await page.waitForTimeout(300); // Let the progressive HTML/CSS paint before JS arrives.
  const rectangles = () => items.evaluateAll(links => links.map(link => {
    const { x, y, width, height } = link.getBoundingClientRect();
    return { x, y, width, height };
  }));
  const before = await rectangles();
  release();
  await expect(root).toHaveAttribute('data-enhanced', '');
  expect(await rectangles()).toEqual(before);
  await page.mouse.move(0, 500);
  await expect(items.nth(1)).toHaveClass(/is-active/, { timeout: 10000 });
  await expect(items.nth(1)).toHaveCSS('opacity', '1');
  const bannerShifts = await page.evaluate<number>(`window.__hsFrontend.shifts
    .filter(shift => shift.sources.some(source => source.classes.includes('site-partnership__item')))
    .reduce((total, shift) => total + shift.value, 0)`);
  expect(bannerShifts).toBe(0);
});


test('blocked controller leaves visible partner links usable with JavaScript enabled', async ({ page, context }) => {
  await isolate(context);
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.setViewportSize({ width: 320, height: 844 });
  await page.route('**/partner-placements.js*', route => route.abort('blockedbyclient'));
  await page.goto('/', { waitUntil: 'commit' });
  const root = page.locator(rootSelector);
  await expect(root).not.toHaveAttribute('data-enhanced', '');
  const fallback = root.locator('.site-partnership__links');
  // They wait for the controller, so they never flash over the banner, and then they are there.
  await expect(fallback).toHaveCSS('opacity', '0');
  await expect(fallback).toHaveCSS('opacity', '1', { timeout: 10000 });
  await expect(fallback).toHaveCSS('pointer-events', 'auto');
  await expect(fallback.getByRole('link', { name: 'Playerok', exact: true })).toBeVisible();
  await expect(fallback.getByRole('link', { name: 'Sirus', exact: true })).toBeVisible();
  const headerBox = await root.boundingBox();
  for (const link of await fallback.getByRole('link').all()) {
    const box = await link.boundingBox();
    expect(box!.y).toBeGreaterThanOrEqual(headerBox!.y);
    expect(box!.y + box!.height).toBeLessThanOrEqual(headerBox!.y + headerBox!.height);
  }
  // The wait is an animation, so with reduced motion there is none and the links are there at once.
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await expect(fallback).toHaveCSS('animation-name', 'none');
  await expect(fallback).toHaveCSS('opacity', '1');
});

test('late controller preserves keyboard focus on the selected partner', async ({ page, context }) => {
  await isolate(context);
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  let release: () => void = () => {};
  const gate = new Promise<void>(resolve => { release = resolve; });
  await page.route('**/partner-placements.js*', async route => { await gate; await route.continue(); });
  await page.goto('/', { waitUntil: 'commit' });
  const root = page.locator(rootSelector);
  const fallback = root.locator('.site-partnership__links');
  await fallback.getByRole('link', { name: 'Sirus', exact: true }).focus();
  await expect(fallback).toHaveCSS('opacity', '1');
  release();
  await expect(root.locator('.site-partnership__item').nth(1)).toBeFocused();
  await expect(root.locator('.site-partnership__item').nth(1)).toHaveCSS('opacity', '1');
});
