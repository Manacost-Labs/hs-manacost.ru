import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';

const image = '<img width="220" height="140" alt="Карта" src="data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' width=\'220\' height=\'140\'/%3E">';

test.beforeEach(async ({ page }) => {
  await page.setContent('<!doctype html><meta name="viewport" content="width=device-width"><body class="single-post"><article class="td-post-content"></article></body>');
  for (const sheet of ['themes/Newspaper_new/style', 'plugins/manacost-shortcodes/includes/css/shortcodes.full',
    'mu-plugins/manacost-mobile-layout/mobile-layout', 'mu-plugins/hs-manacost-lightbox/lightbox']) {
    await page.addStyleTag({ path: `wordpress/${sheet}.css` });
  }
});

test('A bright cover cannot wash out its headline and long words do not stretch phone paragraphs', async ({ page }) => {
  for (const sheet of ['td-composer/legacy/Newspaper/assets/css/td_legacy_main', 'td-standard-pack/Newspaper/assets/css/td_standard_pack_main']) {
    await page.addStyleTag({ path: `wordpress/plugins/${sheet}.css` });
  }
  // This Playwright image has no PHP. Load the exact inline sheet emitted for single articles.
  const cover = readFileSync('wordpress/mu-plugins/manacost-article-cover.php', 'utf8');
  const content = cover.match(/<style id="manacost-article-reading">([\s\S]*?)<\/style>/)?.[1];
  if (content) await page.addStyleTag({ content });
  await page.locator('article').evaluate(el => {
    el.innerHTML = `<p style="text-align: justify;">Противостояние Чернокнижников</p><p style="text-align:center">По центру</p>
      <h2 style="background-color:#f0e5d3"><span style="color: #00ccff;">Маг</span> <span style="color: #ffcc00;">Паладин</span> <span style="color: #999999;">Жрец</span></h2>`;
    el.insertAdjacentHTML('beforebegin', `<div class="td-post-template-3"><div class="td-post-header">
      <div class="td-post-header-holder td-image-gradient"><div class="td-post-featured-image" style="height:450px;background:#fff"></div>
      <header class="td-post-title"><h1 class="entry-title">Срочный нерф Друида в Стандарте — уже в игре!</h1>
      <p class="td-post-sub-title">Что изменилось в игре после обновления</p></header></div></div></div>`);
  });
  await page.setViewportSize({ width: 1024, height: 768 });
  const title = page.locator('h1');
  const rect = (await title.boundingBox())!;
  // Sample the white artwork immediately beside the first line after compositing the gradient.
  const pixel = await page.screenshot({ scale: 'css', clip: { x: Math.floor(rect.x) - 4, y: Math.floor(rect.y) + 10, width: 1, height: 1 } });
  const brightest = await page.evaluate(async data => {
    const img = new Image();
    img.src = 'data:image/png;base64,' + data;
    await img.decode();
    const ctx = document.createElement('canvas').getContext('2d')!;
    ctx.drawImage(img, 0, 0);
    return Math.max(...ctx.getImageData(0, 0, 1, 1).data.slice(0, 3));
  }, pixel.toString('base64'));
  expect.soft(brightest).toBeLessThanOrEqual(118); // White on #767676 meets 4.5:1.
  expect.soft(await title.evaluate(el => Number(getComputedStyle(el).fontWeight))).toBeGreaterThanOrEqual(600);
  expect.soft(await page.locator('p[style]').first().evaluate(el => getComputedStyle(el).textAlign)).toBe('justify');
  await page.setViewportSize({ width: 390, height: 844 });
  expect.soft(await page.locator('p[style]').evaluateAll(els => els.map(el => getComputedStyle(el).textAlign))).toEqual(['start', 'center']);
  const luminance = (color: string) => {
    const [r, g, b] = color.match(/\d+/g)!.map(Number).map(c => c / 255)
      .map(v => v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
  };
  const paper = luminance(await page.locator('h2').evaluate(el => getComputedStyle(el).backgroundColor));
  for (const text of await page.locator('h2 span').evaluateAll(els => els.map(el => getComputedStyle(el).color))) {
    expect.soft((paper + 0.05) / (luminance(text) + 0.05), text).toBeGreaterThanOrEqual(4.5);
  }
});

test('Classic gallery captions wrap within their own column', async ({ page }) => {
  for (const count of [4, 5]) {
    const tile = `<figure class="gallery-item"><div class="gallery-icon">${image}</div>
      <figcaption class="wp-caption-text gallery-caption">Противостояние Чернокнижников</figcaption></figure>`;
    await page.locator('article').evaluate((el, html) => { el.innerHTML = html; },
      `<div class="gallery gallery-columns-${count}">${Array(count).fill(tile).join('\n')}</div>`);
    for (const width of [320, 390, 540, 768, 1024, 1440]) {
      await page.setViewportSize({ width, height: 800 });
      const { fit, columns } = await page.locator('.gallery-caption').evaluateAll(captions => ({
        fit: captions.every(el => el.scrollWidth <= el.clientWidth + 1),
        columns: captions.filter(el => el.getBoundingClientRect().top === captions[0].getBoundingClientRect().top).length,
      }));
      expect.soft(fit, `${count} columns at ${width}px`).toBeTruthy();
      expect.soft(columns).toBe(width < 768 ? 2 : count);
    }
  }
});

test('A missing Karazhan card takes the same space as its neighbours', async ({ page }) => {
  // WordPress reserves this intrinsic size for lazy images with sizes="auto".
  await page.addStyleTag({ content: 'img:is([sizes=auto i],[sizes^="auto," i]){contain-intrinsic-size:3000px 1500px} .hs-lost{display:none!important}' });
  const source = readFileSync('wordpress/mu-plugins/hs-manacost-seo-audit/class-archive-media.php', 'utf8');
  const content = source.match(/<style>([\s\S]*?)<\/style>/)?.[1];
  if (content) await page.addStyleTag({ content });
  const attrs = 'loading="lazy" sizes="auto, 44vw" width="256" height="388"';
  const art = 'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="256" height="388"/%3E';
  await page.locator('article').evaluate((el, html) => { el.innerHTML = html; },
    `<div class="hscl-gallery hs-kara">
      <a href="#one"><img ${attrs} src='${art}' alt="Первая карта"><span>Первая карта</span></a>
    </div>
    <div class="hscl-gallery hs-kara">
      <a href="#two"><img ${attrs} src="data:image/png,invalid" alt="Портал: Луносвет" onerror="this.classList.add('is-broken')">
        <noscript><img src='${art}' alt="Портал: Луносвет"></noscript><span>Портал: Луносвет</span></a>
    </div>`);
  const missing = page.getByAltText('Портал: Луносвет');
  await page.locator('a[href="#two"]').scrollIntoViewIfNeeded();
  await expect.poll(() => missing.evaluate((img: HTMLImageElement) => img.complete && !img.naturalWidth)).toBe(true);
  await page.getByAltText('Первая карта').evaluate((img: HTMLImageElement) => img.decode());
  await expect(page.getByText('Первая карта')).toBeHidden({ timeout: 500 });
  await expect(page.getByText('Портал: Луносвет')).toBeVisible();
  for (const gone of [true, false]) {
    // Lost Images hides a confirmed 404. Even a whole missing row must stay usable.
    await missing.evaluate((img, hidden) => img.classList.toggle('hs-lost', hidden), gone);
    for (const width of [320, 390, 768, 1440]) {
      await page.setViewportSize({ width, height: 820 });
      const [normal, failed] = await page.locator('.hs-kara a').evaluateAll(items => items.map(i => i.clientHeight));
      expect(normal).toBeGreaterThan(100);
      expect(Math.abs(failed - normal), String(width)).toBeLessThanOrEqual(1);
    }
    await expect(page.getByRole('link', { name: 'Портал: Луносвет', exact: true })).toHaveAttribute('href', '#two');
  }
});

test('Rated galleries keep room for the voting controls when captions are present', async ({ page }) => {
  await page.addStyleTag({ path: 'wordpress/mu-plugins/hs-api-gallery/ratings.css' });
  const tile = `<figure class="gallery-item"><div class="gallery-icon">${image}</div>
    <figcaption class="gallery-caption">Карта</figcaption><div class="hs-gallery-rating">
    <div class="hs-gallery-rating__stars">${'<button>★</button>'.repeat(5)}</div></div></figure>`;
  await page.locator('article').evaluate((el, html) => { el.innerHTML = html; },
    `<div class="gallery hs-gallery-rated gallery-columns-4" style="--hs-gallery-columns:3;max-width:640px">${tile.repeat(3)}</div>`);
  for (const width of [390, 1024]) {
    await page.setViewportSize({ width, height: 800 });
    const layout = await page.locator('.hs-gallery-rated').evaluate(el => ({
      coarse: matchMedia('(any-pointer: coarse)').matches,
      fits: [...el.children].every(card => card.scrollWidth <= card.clientWidth + 1),
      rows: new Set([...el.children].map(card => card.getBoundingClientRect().top)).size,
    }));
    expect.soft(layout.fits).toBe(true);
    expect.soft(layout.rows).toBe(width === 390 ? (layout.coarse ? 3 : 2) : (layout.coarse ? 2 : 1));
  }
});

test('An old carousel exposes all its links while Swiper is absent and yields to a running slider', async ({ page }) => {
  const slide = `<div class="su-carousel-slide"><a href="#card">${image}<span class="su-carousel-slide-title">Чернокнижник</span></a></div>`;
  await page.locator('article').evaluate((el, html) => { el.innerHTML = html; },
    `<div class="su-carousel su-carousel-responsive-no" style="width:600px;height:100px">
      <div class="su-carousel-slides">${slide.repeat(6)}</div>
      <div class="su-carousel-nav"><div class="su-carousel-direction"><span class="su-carousel-prev"></span></div></div></div>`);
  const slider = page.locator('.su-carousel');
  // The shared viewer also runs on the Arena table. Only carousel pages opt into sizing its track.
  expect(await slider.evaluate(box => box.getBoundingClientRect().height)).toBe(100);
  await page.addStyleTag({ path: 'wordpress/mu-plugins/hs-manacost-lightbox/carousel.css' });
  const fits = await slider.evaluate(box => {
    const frame = box.getBoundingClientRect();
    return frame.right <= innerWidth && [...box.querySelectorAll('a, img, span.su-carousel-slide-title')].every(item => {
      const rect = item.getBoundingClientRect();
      return rect.width > 0 && rect.height > 0 && rect.bottom <= frame.bottom + 1 && rect.right <= frame.right + 1;
    });
  });
  expect.soft(fits).toBe(true);
  await expect.soft(slider.locator('.su-carousel-nav')).toHaveCSS('display', 'none', { timeout: 500 });
  await slider.locator('.su-carousel-slides').evaluate(el => { el.style.width = '1200px'; });
  await expect(slider).toHaveCSS('height', '100px');
  await expect(slider.locator('.su-carousel-nav')).toHaveCSS('display', 'block');
});
