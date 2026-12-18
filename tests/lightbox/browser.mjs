import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { deflateSync } from 'node:zlib';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const root = fileURLToPath(new URL('../../', import.meta.url));
const plugin = `${root}wordpress/mu-plugins/hs-manacost-lightbox/`;
const image = (label, width = 960, height = 640) => `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}"><rect width="${width}" height="${height}" fill="#152c39"/><text x="${width / 2}" y="${height / 2}" fill="#d7b77a" font-family="sans-serif" font-size="72" text-anchor="middle">${label}</text></svg>`;
const longCaption = 'Подробное описание изображения для проверки прокрутки на небольшом экране. '.repeat(28).trim();
const assets = new Map([
  ['/lightbox.css', ['text/css', readFileSync(`${plugin}lightbox.css`)]],
  ['/lightbox.js', ['text/javascript', readFileSync(`${plugin}lightbox.js`)]],
  ['/images/one.jpg', ['image/svg+xml', image('ONE')]],
  ['/images/two.webp', ['image/svg+xml', image('TWO')]],
  ['/images/bare.png', ['image/svg+xml', image('BARE')]],
  ['/images/portrait.jpg', ['image/svg+xml', image('PORTRAIT', 640, 960)]],
  ['/images/separator.png', ['image/svg+xml', image('SEPARATOR', 760, 100)]],
  ['/images/framed.jpg', ['image/svg+xml', image('FRAMED', 960, 540)]],
  ['/reader-api/v1/comments/comment-1/attachment', ['image/svg+xml', image('COMMENT')]],
]);

// A small opaque PNG (solid colour), for the second-origin CDN below.
function png(width, height, [red, green, blue]) {
  const crcTable = Array.from({ length: 256 }, (_, n) => {
    let c = n;
    for (let k = 0; k < 8; k += 1) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    return c >>> 0;
  });
  const crc = bytes => bytes.reduce((c, byte) => crcTable[(c ^ byte) & 0xff] ^ (c >>> 8), 0xffffffff) ^ 0xffffffff;
  const chunk = (type, data) => {
    const body = Buffer.concat([Buffer.from(type, 'ascii'), data]);
    const length = Buffer.alloc(4);
    length.writeUInt32BE(data.length);
    const sum = Buffer.alloc(4);
    sum.writeUInt32BE(crc(body) >>> 0);
    return Buffer.concat([length, body, sum]);
  };
  const header = Buffer.alloc(13);
  header.writeUInt32BE(width, 0);
  header.writeUInt32BE(height, 4);
  header.set([8, 2, 0, 0, 0], 8);
  const row = Buffer.concat([Buffer.from([0]), Buffer.from(Array.from({ length: width }, () => [red, green, blue]).flat())]);
  return Buffer.concat([
    Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
    chunk('IHDR', header),
    chunk('IDAT', deflateSync(Buffer.concat(Array.from({ length: height }, () => row)))),
    chunk('IEND', Buffer.alloc(0)),
  ]);
}

const pageHtml = `<!doctype html>
<html lang="ru"><head><meta name="viewport" content="width=device-width"><title>Lightbox fixture</title>
<style>img{max-width:100%;height:auto}</style>
<link rel="stylesheet" href="/lightbox.css"></head><body>
<article>
<div class="td-post-featured-image"><a id="featured-image" href="/images/portrait.jpg"><img class="entry-thumb td-modal-image" src="/images/portrait.jpg" width="640" height="960" alt="Обложка статьи"></a></div>
<div class="td-post-content tagdiv-type">
  <div class="wp-block-gallery">
    <figure><a class="td-modal-image" href="/images/one.jpg" data-caption="Первая карта"><img src="/images/one.jpg" width="960" height="640" alt="Первая карта"></a><figcaption>Первая карта</figcaption></figure>
    <figure><a href="/images/two.webp"><img src="/images/two.webp" width="960" height="640" alt="Вторая карта"></a><figcaption>Вторая карта</figcaption></figure>
  </div>
  <p><img id="bare-image" src="/images/bare.png" data-large-file="/images/bare.png" width="960" height="640" alt="Отдельная иллюстрация"></p>
  <p><img id="separator-image" class="aligncenter wp-image-244727 size-full" src="/images/separator.png" width="760" height="100" alt="Разделитель"></p>
  <figure><a id="long-caption-link" href="/images/portrait.jpg" data-caption="${longCaption}"><img src="/images/portrait.jpg" width="640" height="960" alt="Иллюстрация с длинной подписью"></a></figure>
  <figure class="wp-caption hs-caption-over"><a id="framed-link" href="/images/framed.jpg"><img class="hs-img-full wp-image-321" src="/images/framed.jpg" width="960" height="540" style="width:420px" alt="Арт в рамке"></a><figcaption class="wp-caption-text">Арт в рамке статьи</figcaption></figure>
  <a id="social-link" href="https://t.me/manacost_ru"><img src="/images/one.jpg" width="49" height="49" alt="Telegram"></a>
  <a id="excluded-link" data-no-lightbox href="/images/one.jpg"><img src="/images/one.jpg" width="960" height="640" alt="Не открывать"></a>
  <figure><a id="pair-link" href="/images/two.webp" data-hs-lightbox-pair data-hs-lightbox-title="Карта до и после" aria-haspopup="dialog"><span><img src="/images/one.jpg" width="960" height="640" alt="Карта до изменения" data-hs-label="До"></span><span><img src="/images/two.webp" width="960" height="640" alt="Карта после изменения" data-hs-label="После"></span></a></figure>
  <button id="image-control" type="button"><img src="/images/portrait.jpg" width="160" height="240" alt="Обычная кнопка с изображением"></button>
</div></article>
<section class="mc-comments__list" id="comments"></section>
<div class="entry-content" id="cdn-content"></div>
<div class="entry-content" id="cdn-mixed"></div>
<script>
window.themeLightboxOpens = 0;
window.imageControlClicks = 0;
document.addEventListener('click', event => {
  if (event.target.closest('.td-modal-image')) window.themeLightboxOpens += 1;
});
document.querySelector('#image-control').addEventListener('click', () => { window.imageControlClicks += 1; });
// Hotlinked pictures from a CORS-enabled CDN; #cdn-retried lost its crossorigin after a failed CORS load.
window.addCdnImages = base => {
  document.querySelector('#cdn-content').innerHTML = [
    '<p><a href="' + base + '/anim-1.png"><img id="cdn-one" crossorigin="anonymous" src="' + base + '/anim-1.png" width="960" height="540" alt="Анимация с CDN"></a></p>',
    '<p><img id="cdn-two" crossorigin="anonymous" src="' + base + '/anim-2.png" width="960" height="540" alt="Вторая анимация с CDN"></p>',
    '<p><img id="cdn-retried" data-hs-frame-retried src="' + base + '/retried.png" width="960" height="540" alt="Анимация без CORS"></p>',
    '<p><a href="' + base + '/no-cors/full.png"><img id="cdn-linked" crossorigin="anonymous" src="' + base + '/thumb.png" width="960" height="540" alt="Миниатюра со ссылкой"></a></p>',
    '<a id="cdn-pair" href="' + base + '/pair-b.png" data-hs-lightbox-pair data-hs-lightbox-title="Анимации до и после"><img crossorigin="anonymous" src="' + base + '/pair-a.png" width="960" height="540" alt="До" data-hs-label="До"><img crossorigin="anonymous" src="' + base + '/pair-b.png" width="960" height="540" alt="После" data-hs-label="После"></a>',
  ].join('');
  document.querySelector('#cdn-mixed').innerHTML = [
    '<p><img id="mix-1" crossorigin="anonymous" src="' + base + '/mix-1.png" width="960" height="540" alt="Смешанная галерея 1"></p>',
    '<p><img id="mix-2" src="' + base + '/mix-2.png" width="960" height="540" alt="Смешанная галерея 2"></p>',
    '<p><img id="mix-3" crossorigin="anonymous" src="' + base + '/mix-3.png" width="960" height="540" alt="Смешанная галерея 3"></p>',
  ].join('');
};
window.addCommentImage = () => {
  document.querySelector('#comments').insertAdjacentHTML('beforeend', '<article><a class="mc-comments__image-link" href="/reader-api/v1/comments/comment-1/attachment" target="_blank" rel="noopener" aria-label="Открыть изображение к комментарию"><img class="mc-comments__image" src="/reader-api/v1/comments/comment-1/attachment" width="960" height="640" alt="Изображение к комментарию"></a></article>');
};
</script>
<script>window.hsManacostLightboxConfig={title:'Просмотр изображения',close:'Закрыть',previous:'Предыдущее изображение',next:'Следующее изображение',openOriginal:'Открыть оригинал',loading:'Загрузка изображения',error:'Не удалось загрузить изображение.',imageCount:'%1$d из %2$d',openImage:'Открыть изображение: %s'};</script>
<script src="/lightbox.js" defer></script>
</body></html>`;

const server = createServer((request, response) => {
  if (request.url === '/') {
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    response.end(pageHtml);
    return;
  }
  const asset = assets.get(request.url);
  if (!asset) {
    response.writeHead(404);
    response.end();
    return;
  }
  response.writeHead(200, { 'Content-Type': asset[0], 'Cache-Control': 'public, max-age=31536000, immutable' });
  response.end(asset[1]);
});

// A second origin like the Blizzard CDN: CORS for any origin and cacheable. `Vary: Origin` keeps the
// browser's HTTP cache from handing a CORS copy to a no-CORS request: real 20–50 MB GIFs do not stay in
// that cache, so only the in-page image cache, which is keyed by CORS mode, may serve a second request.
const cdnRequests = new Map();
const cdnPicture = png(320, 180, [21, 44, 57]);
const cdn = createServer((request, response) => {
  const path = new URL(request.url, 'http://cdn.test').pathname;
  cdnRequests.set(path, (cdnRequests.get(path) || 0) + 1);
  const headers = { 'Content-Type': 'image/png', 'Cache-Control': 'public, max-age=733', Vary: 'Origin' };
  if (!path.startsWith('/no-cors/')) headers['Access-Control-Allow-Origin'] = '*';
  response.writeHead(200, headers);
  response.end(cdnPicture);
});

await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
await new Promise(resolve => cdn.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
const cdnOrigin = `http://localhost:${cdn.address().port}`;
let browser;

try {
  browser = await launchFixtureBrowser({
    headless: true,
    ...(process.env.READER_TEST_CHROMIUM ? { executablePath: process.env.READER_TEST_CHROMIUM } : {}),
  });
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  const pageErrors = [];
  page.on('pageerror', error => pageErrors.push(error.message));
  await page.addInitScript(() => {
    window.lightboxLayoutReads = 0;
    window.lightboxPreloadAllocations = 0;
    const original = Element.prototype.getBoundingClientRect;
    Element.prototype.getBoundingClientRect = function (...args) {
      window.lightboxLayoutReads += 1;
      return original.apply(this, args);
    };
    window.Image = new Proxy(window.Image, {
      construct(Target, args) {
        window.lightboxPreloadAllocations += 1;
        return new Target(...args);
      },
    });
  });
  await page.goto(origin, { waitUntil: 'load' });

  // Records the viewer on every animation frame from the next one on (2 s), to check motion frame by frame.
  const recordFrames = (pageImageSelector = null) => page.evaluate(selector => {
    const recording = window.lightboxFrames = [];
    const started = performance.now();
    const box = element => (element ? element.getBoundingClientRect().toJSON() : null);
    const sample = () => {
      if (window.lightboxFrames !== recording) return;
      const viewer = document.querySelector('dialog.hs-lightbox');
      const image = viewer?.querySelector('.hs-lightbox__image');
      const ghost = viewer?.querySelector('.hs-lightbox__ghost');
      const style = image ? getComputedStyle(image) : null;
      const pageImage = selector ? document.querySelector(selector) : null;
      window.lightboxFrames.push({
        time: performance.now(),
        open: Boolean(viewer?.open),
        ready: Boolean(viewer?.open && image?.classList.contains('is-ready')),
        source: image?.getAttribute('src') || '',
        transform: style?.transform || 'none',
        opacity: style ? Number(style.opacity) : 0,
        willChange: style?.willChange || 'auto',
        image: box(image),
        ghost: ghost ? { rect: box(ghost), opacity: Number(getComputedStyle(ghost).opacity) } : null,
        ghostOpacities: viewer ? [...viewer.querySelectorAll('.hs-lightbox__ghost')].map(copy => Number(getComputedStyle(copy).opacity)) : [],
        // A stable id per animation object, to tell one continuous motion from a restarted one.
        animations: image ? image.getAnimations().map(animation => (animation.hsTestId ??= (window.lightboxAnimationIds = (window.lightboxAnimationIds || 0) + 1))) : [],
        backdrop: viewer?.open ? Number(getComputedStyle(viewer, '::backdrop').opacity) : null,
        layout: viewer?.open ? ['.hs-lightbox__surface', '.hs-lightbox__stage', '.hs-lightbox__figure', '.hs-lightbox__toolbar', '.hs-lightbox__previous', '.hs-lightbox__next']
          .map(part => box(viewer.querySelector(part)))
          .map(rect => rect && [rect.x, rect.y, rect.width, rect.height].map(Math.round).join(',')) : null,
        pageHidden: pageImage ? getComputedStyle(pageImage).visibility === 'hidden' : null,
      });
      if (performance.now() - started < 2000) requestAnimationFrame(sample);
    };
    requestAnimationFrame(sample);
  }, pageImageSelector);
  const recordedFrames = () => page.evaluate(() => window.lightboxFrames);
  // The shown picture has finished moving: no running animation, no outgoing copy.
  const settle = () => page.waitForFunction(() => {
    const shown = document.querySelector('dialog.hs-lightbox[open] .hs-lightbox__image.is-ready');
    return Boolean(shown) && shown.getAnimations().length === 0 && !document.querySelector('.hs-lightbox__ghost');
  });
  const near = (a, b, tolerance) => ['x', 'y', 'width', 'height'].every(key => Math.abs(a[key] - b[key]) <= tolerance);
  // Every animation 4× slower, so a test can act in the middle of a motion on a busy machine.
  const slowMotion = () => page.evaluate(() => {
    const animate = Element.prototype.animate;
    Element.prototype.animate = function (keyframes, options) {
      return animate.call(this, keyframes, typeof options === 'number' ? options * 4 : { ...options, duration: options.duration * 4 });
    };
    window.restoreAnimate = () => { Element.prototype.animate = animate; };
  });
  const normalMotion = () => page.evaluate(() => window.restoreAnimate());
  const shownIsReady = () => page.waitForFunction(() => Boolean(document.querySelector('dialog.hs-lightbox[open] .hs-lightbox__image.is-ready')));

  assert.equal(await page.getByRole('dialog').count(), 0, 'dialog DOM is created lazily');
  assert.equal(await page.evaluate(() => window.lightboxLayoutReads), 0, 'initial enhancement performs no forced layout reads');
  assert.equal(await page.locator('#social-link').getAttribute('data-hs-lightbox-trigger'), null, 'small external icons are excluded');
  assert.equal(await page.locator('#excluded-link').getAttribute('data-hs-lightbox-trigger'), null, 'explicit opt-out is respected');
  assert.equal(await page.locator('#image-control img').getAttribute('data-hs-lightbox-trigger'), null, 'images used by controls are excluded');
  await page.locator('#image-control').click();
  assert.equal(await page.evaluate(() => window.imageControlClicks), 1, 'control keeps its original activation');
  assert.equal(await page.getByRole('dialog').count(), 0, 'control image does not create the lightbox');

  const featured = page.getByRole('link', { name: 'Обложка статьи' });
  assert.equal(await featured.getAttribute('data-hs-lightbox-trigger'), 'true', 'Newspaper featured images remain enhanced outside article content');
  await featured.focus();
  await featured.click();
  let dialog = page.getByRole('dialog', { name: 'Просмотр изображения' });
  await dialog.waitFor({ state: 'visible' });
  assert.equal(await dialog.getByRole('img', { name: 'Обложка статьи' }).getAttribute('src'), `${origin}/images/portrait.jpg`);
  assert.equal(await page.evaluate(() => window.themeLightboxOpens), 0, 'featured image does not open the Newspaper popup too');
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  assert.equal(await featured.evaluate(element => document.activeElement === element), true, 'featured image focus is restored');

  const first = page.getByRole('link', { name: 'Первая карта' });
  // Modified and middle clicks stay the browser's: the viewer neither cancels nor stops them, so the
  // event reaches window uncancelled and the browser opens the link as usual. The test cancels it only
  // there, after the viewer had its turn, so no tab opens (new tabs were slow and flaky under load).
  for (const [label, options, type] of [
    ['Control-click', { modifiers: ['Control'] }, 'click'],
    ['middle-click', { button: 'middle' }, 'auxclick'],
  ]) {
    await page.evaluate(type => {
      window.lightboxNativeActivation = null;
      window.addEventListener(type, event => {
        window.lightboxNativeActivation = { prevented: event.defaultPrevented, href: event.target.closest('a')?.getAttribute('href') || '' };
        event.preventDefault();
      }, { once: true });
    }, type);
    await first.click(options);
    assert.deepEqual(await page.evaluate(() => window.lightboxNativeActivation), { prevented: false, href: '/images/one.jpg' }, `${label} reaches the page uncancelled, so the link opens natively`);
    assert.equal(await page.getByRole('dialog').count(), 0, `${label} does not create the lightbox`);
  }
  await page.evaluate(() => { window.themeLightboxOpens = 0; });

  await first.focus();
  await first.click();
  dialog = page.getByRole('dialog', { name: 'Просмотр изображения' });
  await dialog.waitFor({ state: 'visible' });
  assert.equal(await page.evaluate(() => window.themeLightboxOpens), 0, 'capture handler prevents the Newspaper popup from opening');
  assert.equal(await page.locator('html').getAttribute('data-hs-lightbox-open'), 'true');
  assert.equal(await dialog.getByRole('img', { name: 'Первая карта' }).getAttribute('src'), `${origin}/images/one.jpg`);
  assert.equal(await dialog.getByRole('img', { name: 'Первая карта' }).getAttribute('fetchpriority'), 'high');
	assert.equal(await dialog.getByRole('img', { name: 'Первая карта' }).getAttribute('draggable'), 'false');
	assert.equal(await dialog.locator('.hs-lightbox__stage').evaluate(element => getComputedStyle(element).userSelect), 'none');
  await settle();
  const appearance = await dialog.evaluate(element => {
    const image = getComputedStyle(element.querySelector('.hs-lightbox__image'));
    return {
      backdrop: getComputedStyle(element, '::backdrop').backgroundColor,
      backdropFilter: getComputedStyle(element, '::backdrop').backdropFilter,
      surface: getComputedStyle(element.querySelector('.hs-lightbox__surface')).backgroundColor,
      border: image.borderTopWidth,
      radius: image.borderTopLeftRadius,
      shadow: image.boxShadow,
    };
  });
  assert.equal(appearance.backdrop, 'rgba(10, 18, 24, 0.48)', 'gentle dimming keeps the page visible behind the enlarged image');
  assert.match(appearance.backdropFilter, /^blur\(6px\)$/, 'and softly blurred');
  assert.equal(appearance.surface, 'rgba(0, 0, 0, 0)', 'viewer adds no panel background');
  assert.equal(appearance.border, '0px', 'image has no decorative frame');
  assert.equal(appearance.radius, '0px', 'a picture the article does not frame keeps square corners');
  assert.equal(appearance.shadow, 'none', 'transparent image has no rectangular shadow');
  assert.equal(await page.evaluate(() => window.lightboxPreloadAllocations), 1, 'a two-image gallery preloads its one neighbour once');
  assert.equal(await dialog.getByText('1 из 2').isVisible(), true);
  assert.equal(await dialog.getByText('Первая карта', { exact: true }).last().isVisible(), true);
  assert.equal(await dialog.getByRole('button', { name: 'Закрыть' }).evaluate(element => document.activeElement === element), true, 'close button receives focus');
  if (process.env.LIGHTBOX_SCREENSHOT) await page.screenshot({ path: process.env.LIGHTBOX_SCREENSHOT });

  await page.keyboard.press('ArrowRight');
  assert.equal(await dialog.getByRole('img', { name: 'Вторая карта' }).getAttribute('src'), `${origin}/images/two.webp`);
  assert.equal(await dialog.getByText('2 из 2').isVisible(), true);
	assert.equal(await page.evaluate(() => window.getSelection()?.isCollapsed ?? true), true, 'gallery navigation must not select the page');
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  assert.equal(await first.evaluate(element => document.activeElement === element), true, 'focus returns to the opener');
  assert.equal(await page.locator('html').getAttribute('data-hs-lightbox-open'), null);

  const bare = page.locator('#bare-image');
  assert.equal(await bare.getAttribute('role'), 'button');
  assert.equal(await bare.getAttribute('tabindex'), '0');
  await bare.focus();
  await page.keyboard.press('Enter');
  await dialog.waitFor({ state: 'visible' });
  assert.equal(await dialog.getByRole('img', { name: 'Отдельная иллюстрация' }).getAttribute('src'), `${origin}/images/bare.png`);
  await dialog.locator('.hs-lightbox__stage').click({ position: { x: 24, y: 24 } });
  await dialog.waitFor({ state: 'hidden' });
  assert.equal(await bare.evaluate(element => document.activeElement === element), true, 'clicking outside the image restores focus');

  await bare.click();
  await dialog.locator('.hs-lightbox__image.is-ready').waitFor();
  await dialog.locator('.hs-lightbox__image').click();
  assert.equal(await dialog.isVisible(), true, 'tapping the image does not close it');
  const emptyArea = await dialog.locator('.hs-lightbox__figure').boundingBox();
  await page.mouse.click(emptyArea.x + 2, emptyArea.y + 2);
  await dialog.waitFor({ state: 'hidden' });
  assert.equal(await bare.evaluate(element => document.activeElement === element), true, 'tapping empty space around the image closes the viewer');

  // A wide separator is shown at its natural size, as large as on the page. Its page copy
  // steps aside while the viewer shows it, so the light backdrop never shows it twice.
  await page.evaluate(() => {
    window.lightboxEvents = [];
    for (const type of ['show', 'close']) {
      document.addEventListener(`hs-lightbox:${type}`, event => window.lightboxEvents.push({
        type,
        image: event.detail?.image?.id || null,
        source: event.detail?.source ? new URL(event.detail.source).pathname : '',
        tools: event.detail?.tools?.className || '',
      }));
    }
  });
  const separator = page.locator('#separator-image');
  await separator.click();
  await dialog.locator('.hs-lightbox__image.is-ready').waitFor();
  assert.equal(await dialog.getByRole('img', { name: 'Разделитель' }).getAttribute('src'), `${origin}/images/separator.png`);
  assert.equal(await separator.evaluate(element => getComputedStyle(element).visibility), 'hidden', 'the page copy of the shown image is not painted a second time');
  assert.equal(await page.locator('img[data-hs-lightbox-shown]').count(), 1, 'exactly one page image steps aside');
  if (process.env.LIGHTBOX_SEPARATOR_SCREENSHOT) await page.screenshot({ path: process.env.LIGHTBOX_SEPARATOR_SCREENSHOT });
  await page.keyboard.press('ArrowRight');
  assert.equal(await separator.evaluate(element => getComputedStyle(element).visibility), 'visible', 'navigation restores the previous page copy');
  assert.equal(await page.locator('img[data-hs-lightbox-shown]').count(), 1, 'the next page copy steps aside instead');
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  assert.equal(await page.locator('[data-hs-lightbox-shown]').count(), 0, 'closing restores every page image');
  assert.equal(await separator.evaluate(element => getComputedStyle(element).visibility), 'visible');
  const events = await page.evaluate(() => window.lightboxEvents);
  assert.deepEqual(events[0], { type: 'show', image: 'separator-image', source: '/images/separator.png', tools: 'hs-lightbox__tools' }, 'extensions learn which page image is shown');
  assert.equal(events.filter(event => event.type === 'show').length, 2, 'every shown image is announced');
  assert.equal(events.at(-1).type, 'close', 'closing is announced');
  assert.equal(await page.locator('.hs-lightbox__tools').evaluate(element => getComputedStyle(element).display), 'none', 'the empty tool slot takes no space for visitors');

  // An extension panel that owns its keys keeps arrows and Escape away from the viewer.
  await first.click();
  await dialog.getByText('1 из 2').waitFor();
  await page.evaluate(() => {
    const tools = document.querySelector('.hs-lightbox__tools');
    const button = document.createElement('button');
    button.type = 'button';
    button.id = 'extension-tool';
    button.textContent = 'Инструмент';
    tools.append(button);
    tools.setAttribute('data-hs-lightbox-own-keys', '');
    button.focus();
  });
  await page.keyboard.press('ArrowRight');
  assert.equal(await dialog.getByText('1 из 2').isVisible(), true, 'arrows inside an extension panel do not change the image');
  await page.keyboard.press('Escape');
  assert.equal(await dialog.isVisible(), true, 'Escape inside an extension panel does not close the viewer');
  await page.evaluate(() => {
    const tools = document.querySelector('.hs-lightbox__tools');
    tools.removeAttribute('data-hs-lightbox-own-keys');
    document.querySelector('#extension-tool').remove();
  });
  await dialog.getByRole('button', { name: 'Закрыть' }).focus();
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });

  // A close request the page may no longer cancel (Chrome's second Escape, the Android back gesture)
  // while an extension owns the keys, and a dialog closed by the browser itself, still restore the
  // article: image shown, page scrolls, one close announced. Simulated directly, as headless Chrome
  // keeps both Escapes cancelable.
  for (const how of ['non-cancelable cancel', 'native close']) {
    await first.click();
    await dialog.getByText('1 из 2').waitFor();
    const state = await page.evaluate(how => {
      const element = document.querySelector('.hs-lightbox__tools').closest('dialog');
      const tools = document.querySelector('.hs-lightbox__tools');
      const button = document.createElement('button');
      button.type = 'button';
      button.id = 'extension-tool';
      tools.append(button);
      tools.setAttribute('data-hs-lightbox-own-keys', '');
      button.focus();
      let closes = 0;
      document.addEventListener('hs-lightbox:close', () => { closes += 1; });
      if (how === 'non-cancelable cancel') element.dispatchEvent(new Event('cancel', { cancelable: false }));
      HTMLDialogElement.prototype.close.call(element);
      // Wait (up to 2 s) until the page is released rather than a fixed delay.
      const started = performance.now();
      return new Promise(resolve => {
        const check = () => {
          if (document.documentElement.dataset.hsLightboxOpen && performance.now() - started < 2000) {
            requestAnimationFrame(check);
            return;
          }
          tools.removeAttribute('data-hs-lightbox-own-keys');
          button.remove();
          resolve({
            open: element.open,
            closes,
            flag: document.documentElement.dataset.hsLightboxOpen || null,
            hidden: [...document.querySelectorAll('img')].filter(img => !img.closest('dialog')).some(img => getComputedStyle(img).visibility === 'hidden'),
          });
        };
        requestAnimationFrame(check);
      });
    }, how);
    assert.equal(state.open, false, `${how}: the viewer is closed`);
    assert.equal(state.flag, null, `${how}: the page scrolls again`);
    assert.equal(state.hidden, false, `${how}: the article image is shown again`);
    assert.equal(state.closes, 1, `${how}: closing is announced once`);
  }

  await page.evaluate(() => window.addCommentImage());
  await page.getByRole('link', { name: 'Открыть изображение к комментарию' }).click();
  await dialog.waitFor({ state: 'visible' });
  assert.equal(await dialog.getByRole('img', { name: 'Изображение к комментарию' }).getAttribute('src'), `${origin}/reader-api/v1/comments/comment-1/attachment`);
  await page.keyboard.press('Escape');

  await page.setViewportSize({ width: 320, height: 640 });
  await first.click();
  await dialog.waitFor({ state: 'visible' });
  await settle();
  for (const viewport of [
    { width: 320, height: 640 },
    { width: 390, height: 844 },
    { width: 844, height: 390 },
    { width: 768, height: 1024 },
    { width: 1024, height: 768 },
    { width: 1440, height: 900 },
  ]) {
    await page.setViewportSize(viewport);
    const geometry = await page.evaluate(() => {
      const dialog = document.querySelector('.hs-lightbox');
      const surface = dialog.querySelector('.hs-lightbox__surface');
      const image = dialog.querySelector('.hs-lightbox__image');
      const caption = dialog.querySelector('.hs-lightbox__caption');
      const controls = [...dialog.querySelectorAll('button')].map(button => button.getBoundingClientRect());
      return {
        dialogWidth: dialog.getBoundingClientRect().width,
        dialogRight: dialog.getBoundingClientRect().right,
        surfaceRight: surface.getBoundingClientRect().right,
        imageWidth: image.getBoundingClientRect().width,
        imageCaptionGap: caption.getBoundingClientRect().top - image.getBoundingClientRect().bottom,
        overflow: document.documentElement.scrollWidth - innerWidth,
        viewport: innerWidth,
        toolbarHeight: dialog.querySelector('.hs-lightbox__toolbar').getBoundingClientRect().height,
        stagePadding: getComputedStyle(dialog.querySelector('.hs-lightbox__stage')).paddingLeft,
        controls: controls.map(rect => ({ width: rect.width, height: rect.height })),
        backdropFilter: getComputedStyle(dialog, '::backdrop').backdropFilter,
        counter: (() => {
          const counter = dialog.querySelector('.hs-lightbox__counter');
          const style = getComputedStyle(counter);
          return { background: style.backgroundColor, border: style.borderTopWidth, height: counter.getBoundingClientRect().height };
        })(),
      };
    });
    const phoneLayout = viewport.width <= 600 || (viewport.width <= 950 && viewport.height <= 520);
    if (phoneLayout) {
      assert.equal(geometry.backdropFilter, 'none', `phones keep the dimming without the blur at ${viewport.width}x${viewport.height}`);
      assert.deepEqual(geometry.counter, { background: 'rgba(20, 38, 48, 0.82)', border: '1px', height: 44 }, `over unblurred page text the counter matches the 44px buttons at ${viewport.width}x${viewport.height}`);
    } else {
      assert.equal(geometry.backdropFilter, 'blur(6px)', `larger screens keep the soft blur at ${viewport.width}x${viewport.height}`);
      assert.equal(geometry.counter.background, 'rgba(0, 0, 0, 0)', `over the blur the counter is plain text at ${viewport.width}x${viewport.height}`);
    }
    assert.ok(geometry.overflow <= 0, `modal must not create horizontal overflow at ${viewport.width}px`);
    assert.ok(geometry.dialogWidth <= geometry.viewport && geometry.imageWidth <= geometry.viewport, JSON.stringify({ viewport, geometry }));
    assert.ok(Math.abs(geometry.viewport - geometry.dialogRight) <= 1 && Math.abs(geometry.viewport - geometry.surfaceRight) <= 1, `modal must paint through the full viewport at ${viewport.width}px`);
    assert.ok(geometry.imageCaptionGap <= 24, `caption stays attached at ${viewport.width}px: ${geometry.imageCaptionGap}`);
    assert.ok(geometry.controls.every(control => control.width >= 44 && control.height >= 44), `modal controls keep 44px targets at ${viewport.width}px`);
    if (viewport.width <= 600 || viewport.height <= 520) {
      assert.ok(geometry.toolbarHeight <= 48, `compact phone toolbar leaves more room for the image at ${viewport.width}px`);
      assert.equal(geometry.stagePadding, '0px', 'portrait and landscape phones use the full available image width');
    }
    if (viewport.width === 320 && process.env.LIGHTBOX_MOBILE_SCREENSHOT) await page.screenshot({ path: process.env.LIGHTBOX_MOBILE_SCREENSHOT });
  }
  await page.keyboard.press('Escape');

  await page.locator('#long-caption-link').click();
  await dialog.waitFor({ state: 'visible' });
  await settle();
  for (const viewport of [
    { width: 320, height: 640 },
    { width: 768, height: 512 },
    { width: 1440, height: 900 },
  ]) {
    await page.setViewportSize(viewport);
    const geometry = await dialog.locator('.hs-lightbox__caption').evaluate(element => {
      const caption = element.getBoundingClientRect();
      const image = element.parentElement.querySelector('.hs-lightbox__image').getBoundingClientRect();
      const modal = element.closest('.hs-lightbox').getBoundingClientRect();
      return {
        captionBottom: caption.bottom,
        imageBottom: image.bottom,
        imageCaptionGap: caption.top - image.bottom,
        captionTop: caption.top,
        modalBottom: modal.bottom,
        modalTop: modal.top,
        clientHeight: element.clientHeight,
        scrollHeight: element.scrollHeight,
      };
    });
    assert.ok(geometry.captionBottom <= geometry.modalBottom && geometry.captionTop >= geometry.modalTop, JSON.stringify({ viewport, geometry }));
    assert.ok(geometry.imageBottom <= geometry.captionTop, JSON.stringify({ viewport, geometry }));
    assert.ok(geometry.imageCaptionGap <= 24, `caption stays visually attached to its image at ${viewport.width}x${viewport.height}: ${geometry.imageCaptionGap}`);
    assert.ok(geometry.scrollHeight > geometry.clientHeight, `long portrait caption remains scrollable at ${viewport.width}x${viewport.height}`);
  }
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  assert.deepEqual(pageErrors, []);

  // Opening: the picture zooms from its exact place and size on the page (FLIP, transform only)
  // while the backdrop fades in; the first painted frame is never the enlarged picture.
  const framed = page.locator('#framed-link img');
  await framed.scrollIntoViewIfNeeded();
  // Decoding a large photo takes a few frames: the picture must not show at its final size meanwhile.
  await page.evaluate(() => {
    const decode = HTMLImageElement.prototype.decode;
    HTMLImageElement.prototype.decode = function () {
      return new Promise(resolve => setTimeout(resolve, 120)).then(() => decode.call(this));
    };
    window.restoreImageDecode = () => { HTMLImageElement.prototype.decode = decode; };
  });
  await recordFrames('#framed-link img');
  await framed.click();
  await settle();
  await page.evaluate(() => window.restoreImageDecode());
  const framedOnPage = await framed.evaluate(element => element.getBoundingClientRect().toJSON());
  let frames = await recordedFrames();
  const firstShown = frames.find(frame => frame.ready);
  assert.notEqual(firstShown.transform, 'none', 'the first frame of the shown picture is transformed onto the page picture');
  assert.ok(near(firstShown.image, framedOnPage, 2), `the zoom starts exactly over the page picture: ${JSON.stringify({ first: firstShown.image, page: framedOnPage })}`);
  assert.ok(firstShown.image.width < framedOnPage.width + 2 && firstShown.image.width < 500, 'the zoom starts at the page size, not the enlarged size');
  assert.match(firstShown.willChange, /transform/, 'the layer hint is set while the picture moves');
  assert.ok(frames.filter(frame => frame.ready && frame.transform !== 'none').length >= 3, 'the zoom runs over several frames');
  assert.ok(frames.find(frame => frame.open).backdrop < 0.5, 'the backdrop fades in with the zoom');
  await page.waitForFunction(() => getComputedStyle(document.querySelector('dialog.hs-lightbox'), '::backdrop').opacity === '1');
  const framedView = await dialog.evaluate(element => {
    const image = getComputedStyle(element.querySelector('.hs-lightbox__image'));
    const caption = getComputedStyle(element.querySelector('.hs-lightbox__caption'));
    return {
      transform: image.transform,
      willChange: image.willChange,
      radius: image.borderTopLeftRadius,
      shadow: image.boxShadow,
      width: element.querySelector('.hs-lightbox__image').getBoundingClientRect().width,
      captionFont: caption.fontFamily,
      captionWeight: caption.fontWeight,
      captionColor: caption.color,
      captionHalo: caption.textShadow,
      captionBackground: caption.backgroundColor,
      captionBorder: caption.borderTopWidth,
    };
  });
  assert.equal(framedView.transform, 'none', 'the zoom settles');
  assert.equal(framedView.willChange, 'auto', 'the layer hint is dropped once the picture stops');
  assert.ok(framedView.width > framedOnPage.width * 1.5, 'the picture ends enlarged');
  assert.equal(framedView.radius, '6px', 'a framed article picture keeps its 6px corners');
  assert.match(framedView.shadow, /rgba\(0, 0, 0/, 'and gets a soft deep shadow');
  assert.match(framedView.captionFont, /Open Sans/, 'the caption uses the site font');
  assert.equal(framedView.captionWeight, '700', 'bold, like the caption on article pictures');
  assert.equal(framedView.captionColor, 'rgba(255, 255, 255, 0.92)');
  assert.notEqual(framedView.captionHalo, 'none', 'with the dark halo of the article caption');
  assert.equal(framedView.captionBackground, 'rgba(0, 0, 0, 0)', 'and no box around it');
  assert.equal(framedView.captionBorder, '0px');
  if (process.env.LIGHTBOX_FRAMED_SCREENSHOT) await page.screenshot({ path: process.env.LIGHTBOX_FRAMED_SCREENSHOT });

  // Closing plays the zoom back onto the page picture; the page copy comes back only when it lands,
  // and focus returns to the opener.
  // The animation's finished promise closes the dialog before the next rAF.
  // Inspect the actual effect synchronously after the viewer handles Escape.
  const sampleClose = async () => {
    await recordFrames('#framed-link img');
    await page.evaluate(() => {
      window.closeSamples = [];
      window.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const viewer = document.querySelector('dialog.hs-lightbox[open]');
        const image = viewer.querySelector('.hs-lightbox__image.is-ready');
        const original = document.querySelector('#framed-link img');
        const animation = image.getAnimations().find(a => a.effect.getTiming().fill === 'forwards');
        if (!animation) return;
        const duration = animation.effect.getComputedTiming().activeDuration;
        animation.pause();
        for (const fraction of [0, 0.25, 0.5, 0.75, 1]) {
          animation.currentTime = fraction * duration;
          const style = getComputedStyle(image);
          window.closeSamples.push({
            open: viewer.open, ready: image.classList.contains('is-ready'),
            image: image.getBoundingClientRect().toJSON(),
            transform: style.transform, opacity: Number(style.opacity),
            pageHidden: getComputedStyle(original).visibility === 'hidden',
          });
        }
        animation.currentTime = 0;
        animation.play();
      }, { once: true });
    });
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'hidden' });
    const samples = await page.evaluate(() => window.closeSamples);
    assert.equal(samples.length, 5, 'the image has a closing animation');
    assert.ok(samples.every(frame => frame.open && frame.ready));
    return samples;
  };
  const closingFrames = await sampleClose();
  assert.ok((await recordedFrames()).filter(frame => frame.open).every(frame => frame.pageHidden),
    'the page copy stays hidden throughout playback');
  assert.ok(closingFrames.slice(1).every((frame, i) => frame.image.width < closingFrames[i].image.width),
    'the picture shrinks continuously toward its page copy');
  assert.ok(closingFrames.filter(frame => frame.transform !== 'none').length >= 3, 'closing plays the zoom in reverse');
  assert.ok(closingFrames.every(frame => frame.pageHidden), 'the page copy stays hidden while the picture flies back');
  assert.ok(near(closingFrames.at(-1).image, framedOnPage, 8), `the picture lands on its page copy: ${JSON.stringify({ last: closingFrames.at(-1).image, page: framedOnPage })}`);
  assert.equal(await framed.evaluate(element => getComputedStyle(element).visibility), 'visible', 'the page copy is visible again after the close animation');
  assert.equal(await page.locator('#framed-link').evaluate(element => document.activeElement === element), true, 'closing restores focus to the opener');
  assert.equal(await page.locator('html').getAttribute('data-hs-lightbox-open'), null);

  // A page copy that is now out of view: the picture fades and shrinks a little instead of flying off-screen.
  await framed.click();
  await settle();
  await framed.evaluate(element => { element.style.transform = 'translateY(-4000px)'; });
  frames = await sampleClose();
  assert.ok(frames[0].opacity === 1 && frames[2].opacity < 0.9 && frames.at(-1).opacity === 0,
    'an off-screen original triggers a full fade');
  frames.push(...(await recordedFrames()).filter(frame => frame.open && frame.ready));
  assert.ok(frames.every(frame => frame.image.y > -100 && frame.image.width > 300), `and stays in place: ${JSON.stringify(frames.map(frame => frame.image.y))}`);
  await framed.evaluate(element => element.style.removeProperty('transform'));

  // Previous/next: a short crossfade with a slide; the viewer, its stage and controls never change size or place,
  // the outgoing picture stays where it was and the next one is laid out at its final size from its first frame.
  await first.click();
  await settle();
  const outgoing = await dialog.locator('.hs-lightbox__image').evaluate(element => element.getBoundingClientRect().toJSON());
  await recordFrames();
  await page.keyboard.press('ArrowRight');
  await dialog.getByText('2 из 2').waitFor();
  await settle();
  const incomingFinal = await dialog.locator('.hs-lightbox__image').evaluate(element => element.getBoundingClientRect().toJSON());
  frames = (await recordedFrames()).filter(frame => frame.open);
  assert.equal(new Set(frames.map(frame => frame.layout.join('|'))).size, 1, `the dialog keeps its size and place while the picture changes: ${[...new Set(frames.map(frame => frame.layout.join('|')))].join(' / ')}`);
  const ghostFrames = frames.filter(frame => frame.ghost);
  assert.ok(ghostFrames.length >= 2, 'the outgoing picture fades out over several frames');
  assert.ok(near(ghostFrames[0].ghost.rect, outgoing, 1), 'the outgoing picture starts where it was');
  assert.ok(ghostFrames.at(-1).ghost.opacity < ghostFrames[0].ghost.opacity, 'and fades');
  const incoming = frames.filter(frame => frame.ready && frame.source.endsWith('/images/two.webp'));
  assert.ok(incoming[0].opacity < 0.5, 'the next picture fades in');
  assert.ok(Math.abs(incoming[0].image.width - incomingFinal.width) < 1 && Math.abs(incoming[0].image.height - incomingFinal.height) < 1 && Math.abs(incoming[0].image.y - incomingFinal.y) < 1, `the next picture does not jump in size: ${JSON.stringify({ first: incoming[0].image, final: incomingFinal })}`);
  assert.ok(Math.abs(incoming[0].image.x - incomingFinal.x) <= 25, 'it slides in by a short step only');
  assert.ok(incoming.some(frame => frame.transform !== 'none'), 'with a short slide');
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });

  // Race guards. Escape while the picture is still decoding: it never zooms in or hides its page copy
  // later, and the viewer closes promptly.
  await page.evaluate(() => {
    window.lightboxCloses = 0;
    document.addEventListener('hs-lightbox:close', () => { window.lightboxCloses += 1; });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') window.lightboxEscapeAt ??= performance.now(); }, true);
    document.querySelector('dialog.hs-lightbox').addEventListener('close', () => { window.lightboxClosedAt = performance.now(); });
    // Decoding finishes a set time after the Escape, whatever the test's own latency.
    const decode = HTMLImageElement.prototype.decode;
    HTMLImageElement.prototype.decode = function () {
      return new Promise(resolve => {
        const wait = () => {
          if (window.lightboxEscapeAt === undefined) setTimeout(wait, 5);
          else setTimeout(resolve, Math.max(0, window.lightboxEscapeAt + window.lightboxDecodeDelay - performance.now()));
        };
        wait();
      }).then(() => decode.call(this));
    };
    window.restoreImageDecode = () => { HTMLImageElement.prototype.decode = decode; };
  });
  const resetRaceMarks = () => page.evaluate(() => { window.lightboxCloses = 0; window.lightboxEscapeAt = undefined; window.lightboxClosedAt = undefined; });
  // 150 ms lands while the viewer is still closing (about 260 ms); 600 ms lands after it closed.
  for (const [delay, when] of [[150, 'while the viewer closes'], [600, 'after the viewer closed']]) {
    await page.evaluate(delay => { window.lightboxDecodeDelay = delay; }, delay);
    await resetRaceMarks();
    await recordFrames('#framed-link img');
    await framed.click();
    await dialog.waitFor();
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'hidden' });
    await page.waitForTimeout(delay + 300);
    const decodeRace = await page.evaluate(() => ({ closeTook: window.lightboxClosedAt - window.lightboxEscapeAt, closes: window.lightboxCloses }));
    frames = await recordedFrames();
    assert.ok(decodeRace.closeTook < 400, `Escape before the picture is decoded closes the viewer at once: ${decodeRace.closeTook} ms`);
    assert.ok(frames.every(frame => !frame.ready), `a decode that finishes ${when} never shows the picture`);
    assert.ok(frames.every(frame => !frame.pageHidden), `a decode that finishes ${when} never hides the page copy`);
    assert.equal(await page.locator('[data-hs-lightbox-shown]').count(), 0);
    assert.equal(await page.locator('.hs-lightbox__image.is-ready').count(), 0, `the decode that finished ${when} left nothing shown`);
    assert.equal(decodeRace.closes, 1);
    assert.equal(await page.locator('#framed-link').evaluate(element => document.activeElement === element), true, 'focus returns to the opener');
  }
  await page.evaluate(() => window.restoreImageDecode());

  // Escape during the opening zoom (slowed down 4×): the picture turns back from where it is, without
  // jumping to full size, and lands on the page copy; the page and focus are restored.
  await slowMotion();
  await resetRaceMarks();
  await recordFrames('#framed-link img');
  await framed.click();
  await page.waitForFunction(() => (document.querySelector('dialog.hs-lightbox[open] .hs-lightbox__image.is-ready')?.getAnimations()[0]?.currentTime ?? 0) > 150);
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await normalMotion();
  // Scrolling is locked while the viewer is open, so the page copy is where the picture had to land.
  const framedNow = await framed.evaluate(element => element.getBoundingClientRect().toJSON());
  frames = await recordedFrames();
  const escapeAt = await page.evaluate(() => window.lightboxEscapeAt);
  const zooming = frames.filter(frame => frame.open && frame.ready);
  const lastBefore = zooming.filter(frame => frame.time < escapeAt).at(-1);
  // The first frame after the key press may still be the opening zoom's next step.
  const widthsAfter = zooming.filter(frame => frame.time > escapeAt).map(frame => Math.round(frame.image.width));
  assert.notEqual(lastBefore.transform, 'none', 'Escape came during the opening zoom');
  assert.ok(Math.max(...widthsAfter) < framedView.width - 20, `the picture turns back from where it is, never from full size (${Math.round(framedView.width)}): ${Math.round(lastBefore.image.width)} → ${widthsAfter.join(',')}`);
  assert.ok(near(zooming.at(-1).image, framedNow, 8), `and lands on the page copy: ${JSON.stringify({ last: zooming.at(-1).image, page: framedNow })}`);
  assert.equal(await page.locator('[data-hs-lightbox-shown]').count(), 0, 'no page picture stays marked as shown');
  assert.equal(await framed.evaluate(element => getComputedStyle(element).visibility), 'visible', 'the page copy is visible again');
  assert.equal(await page.locator('#framed-link').evaluate(element => document.activeElement === element), true, 'focus returns to the opener');

  // An arrow key during the closing animation changes nothing: same counter, no crossfade copy.
  await first.click();
  await settle();
  await recordFrames();
  await page.keyboard.press('Escape');
  await page.keyboard.press('ArrowRight');
  await page.waitForFunction(() => !document.querySelector('dialog.hs-lightbox').open, null, { timeout: 2000 }).catch(() => {});
  frames = await recordedFrames();
  assert.ok(frames.every(frame => !frame.ghost), 'no crossfade copy appears while the viewer closes');
  assert.equal(await page.locator('.hs-lightbox__counter').textContent(), '1 из 2', 'the counter does not change while the viewer closes');
  assert.equal(await page.evaluate(() => document.querySelector('dialog.hs-lightbox').open), false, 'an arrow key while closing does not keep the viewer open');
  assert.equal(await first.evaluate(element => document.activeElement === element), true);

  // Outgoing copies finish their own fade: a quick second press keeps the first copy fading, and
  // closing meanwhile lets both fade out instead of removing them.
  await first.click();
  await settle();
  await slowMotion();
  await recordFrames();
  await page.keyboard.press('ArrowRight');
  await shownIsReady();
  await page.keyboard.press('ArrowLeft');
  await shownIsReady();
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await normalMotion();
  frames = (await recordedFrames()).filter(frame => frame.open);
  assert.ok(frames.some(frame => frame.ghostOpacities.length >= 2), 'a quick second press keeps the first outgoing copy fading');
  const lastWithCopies = frames.filter(frame => frame.ghostOpacities.length).at(-1);
  assert.ok(Math.max(...lastWithCopies.ghostOpacities) < 0.25, `closing lets the outgoing copies fade out, not vanish: ${JSON.stringify(lastWithCopies.ghostOpacities)}`);

  // Holding an arrow key: at most two full-size copies fade at once, the newest ones.
  await first.click();
  await settle();
  await slowMotion();
  await recordFrames();
  for (let press = 0; press < 6; press += 1) {
    await page.keyboard.press('ArrowRight');
    await shownIsReady();
  }
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await normalMotion();
  frames = (await recordedFrames()).filter(frame => frame.open);
  assert.equal(Math.max(...frames.map(frame => frame.ghostOpacities.length)), 2, `held arrows keep only the last two copies: ${frames.map(frame => frame.ghostOpacities.length).join('')}`);

  // Closing during the next picture's fade-in starts from its current opacity, not from fully opaque.
  await first.click();
  await settle();
  await slowMotion();
  await resetRaceMarks();
  await recordFrames();
  await page.keyboard.press('ArrowRight');
  await page.waitForFunction(() => {
    const animation = document.querySelector('dialog.hs-lightbox[open] .hs-lightbox__image.is-ready')?.getAnimations()[0];
    return Boolean(animation) && animation.currentTime > 120;
  });
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await normalMotion();
  frames = (await recordedFrames()).filter(frame => frame.open && frame.ready);
  const fadeEscapeAt = await page.evaluate(() => window.lightboxEscapeAt);
  const beforeClose = frames.filter(frame => frame.time < fadeEscapeAt).at(-1);
  const afterClose = frames.find(frame => frame.time > fadeEscapeAt);
  assert.ok(beforeClose.opacity < 0.9, `Escape came while the next picture faded in: ${beforeClose.opacity}`);
  assert.ok(afterClose.opacity <= beforeClose.opacity + 0.15, `closing continues from the current opacity: ${beforeClose.opacity} → ${afterClose.opacity}`);

  // A second Escape or close click during the closing zoom changes nothing: the picture keeps shrinking
  // onto the page copy, closing is announced once, and the page and focus are restored.
  for (const how of ['double Escape', 'close button twice']) {
    await framed.click();
    await settle();
    await resetRaceMarks();
    await recordFrames('#framed-link img');
    // Sample the end of the actual closing effect before cleanup can cancel it.
    // Rewind in the same task so both close requests exercise normal playback.
    await page.evaluate(() => {
      const image = document.querySelector('dialog.hs-lightbox[open] .hs-lightbox__image.is-ready');
      const animate = image.animate;
      window.closeLanding = null;
      image.animate = function (frames, options) {
        delete image.animate;
        const motion = animate.call(this, frames, options);
        motion.pause();
        try {
          motion.currentTime = motion.effect.getComputedTiming().activeDuration;
          if (image.closest('dialog[open]')) {
            window.closeLanding = image.getBoundingClientRect().toJSON();
          }
        } finally {
          motion.currentTime = 0;
          motion.play();
        }
        return motion;
      };
    });
    if (how === 'double Escape') {
      await page.keyboard.press('Escape');
      await page.waitForTimeout(90);
      await page.keyboard.press('Escape');
    } else {
      const close = dialog.getByRole('button', { name: 'Закрыть' });
      await close.click();
      await page.waitForTimeout(90);
      await close.click({ force: true }).catch(() => {});
    }
    await dialog.waitFor({ state: 'hidden' });
    const pageCopy = await framed.evaluate(element => element.getBoundingClientRect().toJSON());
    frames = (await recordedFrames()).filter(frame => frame.open && frame.ready);
    const widths = frames.map(frame => Math.round(frame.image.width));
    assert.ok(widths.every((width, index) => index === 0 || width <= widths[index - 1] + 1), `${how}: the picture keeps shrinking, it never restarts: ${widths.join(',')}`);
    assert.equal(new Set(frames.flatMap(frame => frame.animations)).size, 1, `${how}: one closing motion, not restarted by the second request`);
    const landing = await page.evaluate(() => window.closeLanding);
    assert.ok(landing, `${how}: the closing effect has a measured endpoint`);
    assert.ok(near(landing, pageCopy, 8), `${how}: it lands on the page copy: ${JSON.stringify({ landing, page: pageCopy })}`);
    assert.equal(await page.evaluate(() => window.lightboxCloses), 1, `${how}: closing is announced once`);
    assert.equal(await framed.evaluate(element => getComputedStyle(element).visibility), 'visible', `${how}: the page copy is back`);
    assert.equal(await page.locator('#framed-link').evaluate(element => document.activeElement === element), true, `${how}: focus returns to the opener`);
    assert.equal(await page.locator('html').getAttribute('data-hs-lightbox-open'), null, `${how}: the page scrolls again`);
  }

  // Reduced transparency: the same dimming without the blur.
  const devtools = await page.context().newCDPSession(page);
  await devtools.send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-transparency', value: 'reduce' }] });
  await first.click();
  await dialog.waitFor();
  assert.deepEqual(await dialog.evaluate(element => {
    const backdrop = getComputedStyle(element, '::backdrop');
    return [backdrop.backgroundColor, backdrop.backdropFilter];
  }), ['rgba(10, 18, 24, 0.48)', 'none'], 'reduced transparency keeps the dimming and drops the blur');
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await devtools.send('Emulation.setEmulatedMedia', { features: [] });
  await devtools.detach();

  // Reduced motion: no zoom, no slide, no fade: the viewer appears, changes and closes at once.
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await recordFrames();
  await first.click();
  await dialog.locator('.hs-lightbox__image.is-ready').waitFor();
  await page.waitForFunction(() => window.lightboxFrames.filter(frame => frame.ready).length >= 3);
  frames = await recordedFrames();
  assert.ok(frames.filter(frame => frame.ready).every(frame => frame.transform === 'none' && frame.opacity === 1), 'reduced motion: the picture appears without zoom');
  assert.ok(frames.filter(frame => frame.open).every(frame => frame.backdrop === 1), 'reduced motion: the backdrop appears at once');
  assert.equal(await dialog.locator('.hs-lightbox__image').evaluate(element => element.getAnimations().length), 0, 'reduced motion: no animation runs');
  await page.keyboard.press('ArrowRight');
  await dialog.getByText('2 из 2').waitFor();
  assert.equal(await page.locator('.hs-lightbox__ghost').count(), 0, 'reduced motion: images change without a crossfade');
  await page.keyboard.press('Escape');
  assert.equal(await page.evaluate(() => document.querySelector('dialog.hs-lightbox').open), false, 'reduced motion: the viewer closes at once');
  assert.equal(await first.evaluate(element => document.activeElement === element), true, 'reduced motion: focus returns to the opener');
  await page.emulateMedia({ reducedMotion: 'no-preference' });

  // A [data-hs-lightbox-pair] trigger shows its images side by side and never joins gallery navigation.
  const pairLink = page.locator('#pair-link');
  await pairLink.focus();
  await page.keyboard.press('Enter');
  const pairDialog = page.getByRole('dialog', { name: 'Карта до и после' });
  await pairDialog.waitFor();
  assert.deepEqual(await pairDialog.locator('.hs-lightbox__pair-caption').allTextContents(), ['До', 'После']);
  assert.deepEqual(await pairDialog.locator('.hs-lightbox__pair-image').evaluateAll(list => list.map(image => image.alt)), ['Карта до изменения', 'Карта после изменения']);
  const [pairLeft, pairRight] = await pairDialog.locator('.hs-lightbox__pair-image').evaluateAll(list => list.map(image => image.getBoundingClientRect().toJSON()));
  assert.ok(pairRight.x >= pairLeft.x + pairLeft.width - 1 && Math.abs(pairLeft.y - pairRight.y) < 4, 'pair images sit side by side');
  const captionBottom = await pairDialog.locator('.hs-lightbox__pair-caption').first().evaluate(element => element.getBoundingClientRect().bottom);
  assert.ok(pairLeft.y - captionBottom >= 0 && pairLeft.y - captionBottom <= 24, 'captions sit directly above their images');
  assert.match(await pairDialog.evaluate(element => getComputedStyle(element, '::backdrop').backdropFilter), /blur\(/, 'pair backdrop blurs the page behind');
  assert.equal(await pairDialog.evaluate(element => getComputedStyle(element, '::backdrop').backgroundColor), 'rgba(8, 14, 18, 0.55)', 'a pair dims the page more than a single picture (0.48)');
  assert.equal(await pairDialog.locator('.hs-lightbox__pair-arrow[aria-hidden="true"]').count(), 1, 'one decorative arrow between the two cards');
  const pairArrow = await pairDialog.locator('.hs-lightbox__pair-arrow').evaluate(element => element.getBoundingClientRect().toJSON());
  assert.ok(pairArrow.x >= pairLeft.x + pairLeft.width - 1 && pairArrow.x + pairArrow.width <= pairRight.x + 1, 'arrow sits between the cards');
  assert.ok(Math.abs(pairArrow.y + pairArrow.height / 2 - (pairLeft.y + pairLeft.height / 2)) < 8, 'arrow is level with the middle of the cards');
  assert.equal(await pairDialog.locator('.hs-lightbox__nav').evaluateAll(list => list.every(button => getComputedStyle(button).display === 'none')), true, 'no gallery navigation in pair mode');
  assert.equal(await pairDialog.locator('.hs-lightbox__pair').evaluate(element => getComputedStyle(element).transform), 'none', 'a pair fades in without moving');
  await page.keyboard.press('ArrowRight');
  assert.equal(await pairDialog.locator('.hs-lightbox__pair-image').count(), 2, 'arrow keys do nothing in pair mode');
  await page.keyboard.press('Escape');
  await pairDialog.waitFor({ state: 'hidden' });
  assert.equal(await pairLink.evaluate(element => document.activeElement === element), true, 'closing a pair restores the opener');
  const pairShow = (await page.evaluate(() => window.lightboxEvents)).filter(event => event.type === 'show').at(-1);
  assert.equal(pairShow.image, null, 'a pair announces no single page image');
  assert.equal(await page.locator('#pair-link img[data-hs-lightbox-trigger]').count(), 0, 'pair images are not enhanced as single-image triggers');

  // CORS pictures (crossorigin on the page): the viewer, its preloads and pairs request them in the same
  // mode, so each file is downloaded once; a page picture without the attribute stays without it.
  await page.evaluate(base => window.addCdnImages(base), cdnOrigin);
  await page.waitForFunction(() => [...document.querySelectorAll('#cdn-content img')].every(image => image.complete && image.naturalWidth > 0));
  const cdnCount = path => cdnRequests.get(path) || 0;
  const quiet = () => page.waitForTimeout(400);
  assert.deepEqual(['/anim-1.png', '/anim-2.png', '/retried.png', '/thumb.png'].map(cdnCount), [1, 1, 1, 1], 'the page loads each CDN picture once');
  const cdnOpener = page.locator('#cdn-one');
  await cdnOpener.scrollIntoViewIfNeeded();
  await cdnOpener.click();
  await settle();
  await quiet();
  const shownImage = dialog.locator('.hs-lightbox__image');
  assert.equal(cdnCount('/anim-1.png'), 1, 'opening a CORS picture does not download it again');
  assert.equal(cdnCount('/anim-2.png'), 1, 'the preloaded neighbour reuses the page copy too');
  assert.equal(await shownImage.getAttribute('crossorigin'), 'anonymous', 'the viewer copies the CORS mode of the page picture');
  assert.equal(await dialog.locator('.hs-lightbox__original').getAttribute('href'), `${cdnOrigin}/anim-1.png`, '«Открыть оригинал» still links the file');
  await page.keyboard.press('ArrowRight');
  await dialog.getByText('2 из 4').waitFor();
  await settle();
  await quiet();
  assert.equal(cdnCount('/anim-1.png') + cdnCount('/anim-2.png'), 2, 'the crossfade and the next picture download nothing again');
  await page.keyboard.press('ArrowRight');
  await dialog.getByText('3 из 4').waitFor();
  await settle();
  await quiet();
  assert.equal(await shownImage.getAttribute('crossorigin'), null, 'a page picture whose CORS load failed is shown without CORS too');
  assert.equal(cdnCount('/retried.png'), 1, 'and is not downloaded again');
  await page.keyboard.press('ArrowRight');
  await dialog.getByText('4 из 4').waitFor();
  await page.waitForFunction(() => document.querySelector('dialog[open] .hs-lightbox__image.is-ready') || !document.querySelector('dialog[open] .hs-lightbox__error').hidden);
  assert.equal(await dialog.locator('.hs-lightbox__error').isHidden(), true, 'a linked full-size file on a host without CORS still opens');
  await settle();
  assert.equal(await shownImage.getAttribute('crossorigin'), null, 'it loads once more as a plain image');
  await quiet();
  assert.equal(cdnCount('/retried.png'), 1, 'stepping from a plain picture to a CORS one does not fetch the plain one again');
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await page.locator('#cdn-pair').click();
  const cdnPairDialog = page.getByRole('dialog', { name: 'Анимации до и после' });
  await cdnPairDialog.waitFor();
  await page.waitForFunction(() => [...document.querySelectorAll('.hs-lightbox__pair-image')].every(image => image.complete && image.naturalWidth > 0));
  await quiet();
  assert.deepEqual(await cdnPairDialog.locator('.hs-lightbox__pair-image').evaluateAll(list => list.map(image => image.getAttribute('crossorigin'))), ['anonymous', 'anonymous'], 'pair images copy the CORS mode one by one');
  assert.deepEqual([cdnCount('/pair-a.png'), cdnCount('/pair-b.png')], [1, 1], 'a pair of CORS pictures downloads nothing again');
  await page.keyboard.press('Escape');
  await cdnPairDialog.waitFor({ state: 'hidden' });

  // A gallery mixing CORS and plain pictures, back and forth: changing the viewer's mode never
  // fetches the picture it is leaving in the other mode.
  const mixOpener = page.locator('#mix-1');
  await mixOpener.scrollIntoViewIfNeeded();
  await mixOpener.click();
  await settle();
  for (const [key, counter] of [['ArrowRight', '2 из 3'], ['ArrowRight', '3 из 3'], ['ArrowLeft', '2 из 3'], ['ArrowLeft', '1 из 3'], ['ArrowLeft', '3 из 3'], ['ArrowRight', '1 из 3']]) {
    await page.keyboard.press(key);
    await dialog.getByText(counter).waitFor();
    await settle();
  }
  await quiet();
  assert.deepEqual(['/mix-1.png', '/mix-2.png', '/mix-3.png'].map(cdnCount), [1, 1, 1], 'moving between CORS and plain pictures downloads each once');
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });

  // Library zoom links sit next to the card, not around the thumbnail.
  await page.evaluate(async () => {
    const library = document.createElement('section');
    library.id = 'hs-card-library';
    library.className = 'entry-content';
    library.innerHTML = ['slow.jpg', 'two.webp', 'portrait.jpg'].map((file, index) => `
      <div><a class="hscl-card__link" href="/card/${index}"><img src="/images/one.jpg" width="180" alt="Карта ${index + 1}"></a>
      <a data-hs-lightbox data-zoom-medium="/images/one.jpg" href="/images/${file}">Увеличить ${index + 1}</a></div>
    `).join('');
    document.body.append(library);
    await Promise.all([...library.querySelectorAll('img')].map(img => img.decode()));
  });
  const zoom = page.getByRole('link', { name: 'Увеличить 1' });
  const slowUrl = origin + '/images/slow.jpg';
  let releaseOriginal;
  const pendingOriginal = new Promise(resolve => { releaseOriginal = resolve; });
  await page.route(slowUrl, async route => {
    await pendingOriginal;
    await route.fulfill({ contentType: 'image/svg+xml', body: image('ORIGINAL') });
  });
  const hasFocus = element => document.activeElement === element;
  try {
    await Promise.all([page.waitForRequest(slowUrl), zoom.press('Enter')]);
    await dialog.locator('.hs-lightbox__preview').waitFor();
    assert.ok(await dialog.getByRole('button', { name: 'Закрыть' }).evaluate(hasFocus), 'preview takes focus');
    // Keep the same request alive when closing clears the viewer image src.
    await page.evaluate(url => {
      window.originalProbe = new Image();
      window.originalProbe.src = url;
    }, slowUrl);
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'hidden' });
    assert.ok(await zoom.evaluate(hasFocus), 'Escape returns focus to the library zoom link');
    await page.evaluate(() => {
      window.reopened = false;
      const observer = new MutationObserver(() => { window.reopened = true; });
      observer.observe(document.querySelector('dialog.hs-lightbox'), { attributeFilter: ['open'] });
      window.stopWatching = () => observer.disconnect();
    });
  } finally {
    releaseOriginal();
  }
  await page.evaluate(() => window.originalProbe.decode());
  await quiet();
  assert.equal(await page.evaluate(() => {
    window.stopWatching();
    return window.reopened || document.querySelector('dialog.hs-lightbox').open;
  }), false, 'a late original must not reopen the viewer');
  assert.ok(await zoom.evaluate(hasFocus), 'a late original leaves focus on the zoom link');

  // Observe CSS starts and Web Animations throughout opening and both rapid changes.
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.evaluate(() => {
    const viewer = document.querySelector('dialog.hs-lightbox');
    const motion = new Set();
    const record = event => motion.add(event.propertyName || event.animationName);
    viewer.addEventListener('transitionrun', record);
    viewer.addEventListener('animationstart', record);
    const animate = Element.prototype.animate;
    Element.prototype.animate = function (...args) {
      if (viewer.contains(this)) motion.add('Element.animate');
      return animate.apply(this, args);
    };
    window.finishMotionCheck = () => {
      Element.prototype.animate = animate;
      viewer.removeEventListener('transitionrun', record);
      viewer.removeEventListener('animationstart', record);
      return [...motion];
    };
  });
  await zoom.press('Enter');
  await dialog.getByText('1 из 3').waitFor();
  await settle();
  await page.keyboard.press('ArrowRight');
  await page.keyboard.press('ArrowRight');
  await dialog.getByText('3 из 3').waitFor();
  await dialog.locator('.hs-lightbox__image.is-ready[src$="/portrait.jpg"]').waitFor();
  await quiet();
  assert.deepEqual(await page.evaluate(() => window.finishMotionCheck()), [], 'reduced motion: library opening and rapid changes run no transitions or animations');
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  assert.ok(await zoom.evaluate(hasFocus), 'navigation preserves the original zoom link as focus target');

  // No .entry-content fallback: the library gallery itself must group the three links.
  await page.locator('#hs-card-library').evaluate(library => library.classList.replace('entry-content', 'hscl-gallery'));
  const galleryOpener = page.getByRole('link', { name: 'Увеличить 2' });
  // Leave focus on link 1 so native dialog restoration cannot mask a missing opener.focus().
  await galleryOpener.evaluate(link => link.click());
  await dialog.getByText('2 из 3').waitFor();
  await settle();
  assert.ok(await dialog.getByRole('button', { name: 'Закрыть' }).evaluate(hasFocus), 'gallery opens on Close');

  const tabAndActivate = async (name, steps) => {
    const button = dialog.getByRole('button', { name });
    await page.keyboard.press('Tab');
    assert.ok(await button.evaluate(hasFocus), `Tab reaches ${name}`);
    for (const [key, index, file] of steps) {
      await page.keyboard.press(key);
      assert.equal(await dialog.locator('.hs-lightbox__counter').textContent(), `${index} из 3`, `${name}: ${key} changes the card`);
      await dialog.locator(`.hs-lightbox__image.is-ready[src$="/${file}"]`).waitFor();
      assert.ok(await button.evaluate(hasFocus), `${name}: ${key} keeps focus on the button`);
    }
  };
  await tabAndActivate('Предыдущее изображение', [['Enter', 1, 'slow.jpg'], ['Space', 3, 'portrait.jpg']]);
  await tabAndActivate('Следующее изображение', [['Enter', 1, 'slow.jpg'], ['Space', 2, 'two.webp'], ['Enter', 3, 'portrait.jpg']]);

  // Native cancel can also close the dialog if the Escape key handler is missing.
  await page.evaluate(() => {
    window.addEventListener('keydown', event => {
      window.galleryEscapeHandled = event.key === 'Escape' && event.defaultPrevented;
    }, { once: true });
  });
  await page.keyboard.press('Escape');
  assert.equal(await page.evaluate(() => window.galleryEscapeHandled), true, 'the viewer handles Escape before native cancel');
  await dialog.waitFor({ state: 'hidden' });
  assert.ok(await galleryOpener.evaluate(hasFocus), 'Escape restores the opening link, not the last card');

  // The still-modal dialog owns focus until its close animation finishes.
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await galleryOpener.press('Enter');
  await settle();
  // Dispatch Enter in the same task, after the viewer's capture handler for Escape.
  const enterOnEscape = () => page.evaluate(() => {
    window.enterDuringClose = null;
    window.addEventListener('keydown', event => {
      if (event.key !== 'Escape' || !event.defaultPrevented) return;
      const button = document.activeElement;
      const closing = !!button.closest('dialog.hs-lightbox[open]:not(.is-visible)');
      const enter = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
      button.dispatchEvent(enter);
      window.enterDuringClose = { closing, handled: enter.defaultPrevented };
    }, { once: true });
  });
  await enterOnEscape();
  await page.keyboard.press('Escape');
  assert.deepEqual(await page.evaluate(() => window.enterDuringClose), { closing: true, handled: true });
  await quiet();
  await settle();
  assert.equal(await dialog.locator('.hs-lightbox__counter').textContent(), '2 из 3');
  assert.ok(await dialog.getByRole('button', { name: 'Закрыть' }).evaluate(hasFocus));
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  assert.ok(await galleryOpener.evaluate(hasFocus), 'reopening retains the same focus target');

  // Escape cannot change a close already started by the button into a keyboard reopen.
  await galleryOpener.press('Enter');
  await settle();
  await enterOnEscape();
  await dialog.getByRole('button', { name: 'Закрыть' }).evaluate(button => {
    button.click();
    button.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
  });
  assert.deepEqual(await page.evaluate(() => window.enterDuringClose), { closing: true, handled: false });
  await dialog.waitFor({ state: 'hidden' });
  assert.ok(await galleryOpener.evaluate(hasFocus), 'button close still restores the gallery link');
  assert.deepEqual(pageErrors, []);

  const phone = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
  await phone.goto(origin);
  const phoneOpener = phone.locator('.wp-block-gallery a').first();
  await phoneOpener.tap();
  const phoneDialog = phone.getByRole('dialog', { name: 'Просмотр изображения' });
  await phoneDialog.getByText('1 из 2').waitFor();
  assert.deepEqual(await phoneDialog.evaluate(element => {
    const backdrop = getComputedStyle(element, '::backdrop');
    return [backdrop.backgroundColor, backdrop.backdropFilter];
  }), ['rgba(10, 18, 24, 0.48)', 'none'], 'phones keep the dimming without a full-screen blur');
  assert.equal(await phoneDialog.locator('.hs-lightbox__counter').evaluate(element => getComputedStyle(element).backgroundColor), 'rgba(20, 38, 48, 0.82)', 'over unblurred page text the counter sits on the buttons\' navy');
  await phoneDialog.getByRole('button', { name: 'Следующее изображение' }).tap();
  await phoneDialog.getByText('2 из 2').waitFor();
  await phoneDialog.getByRole('button', { name: 'Закрыть' }).tap();
  await phoneDialog.waitFor({ state: 'hidden' });
  assert.equal(await phoneOpener.evaluate(element => document.activeElement === element), true, 'touch opening, navigation and closing restore the opener');
  const phonePair = phone.locator('#pair-link');
  await phonePair.tap();
  const phonePairDialog = phone.getByRole('dialog', { name: 'Карта до и после' });
  await phonePairDialog.waitFor();
  assert.deepEqual(await phonePairDialog.evaluate(element => {
    const backdrop = getComputedStyle(element, '::backdrop');
    return [backdrop.backgroundColor, backdrop.backdropFilter];
  }), ['rgba(8, 14, 18, 0.55)', 'none'], 'a pair on a phone keeps its darker dimming without the blur');
  const [phoneTop, phoneBottom] = await phonePairDialog.locator('.hs-lightbox__pair-image').evaluateAll(list => list.map(image => image.getBoundingClientRect().toJSON()));
  const phoneArrow = await phonePairDialog.locator('.hs-lightbox__pair-arrow svg').evaluate(element => element.getBoundingClientRect().toJSON());
  assert.ok(phoneBottom.y >= phoneTop.y + phoneTop.height - 1, 'pair stacks on phones');
  assert.ok(phoneArrow.y >= phoneTop.y + phoneTop.height - 1 && phoneArrow.y + phoneArrow.height <= phoneBottom.y + 1, 'arrow points down between the stacked cards');
  assert.ok(phoneArrow.height > phoneArrow.width, 'arrow turns downwards on phones');
  assert.ok(phoneBottom.y + phoneBottom.height <= 844, 'both stacked cards fit the phone screen');
  await phonePairDialog.getByRole('button', { name: 'Закрыть' }).tap();
  await phonePairDialog.waitFor({ state: 'hidden' });
  await phone.close();
  console.log('content-lightbox-browser: pass');
} finally {
  if (browser) await browser.close();
  await new Promise(resolve => server.close(resolve));
  await new Promise(resolve => cdn.close(resolve));
}
