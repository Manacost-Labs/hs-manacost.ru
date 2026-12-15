// Browser contract for the article image frame: real PNG files, the theme's caption rules,
// lazy-load placeholders, a foreign-origin picture, phones and the dark theme.
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { deflateSync } from 'node:zlib';
import { fileURLToPath } from 'node:url';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const root = fileURLToPath(new URL('../../', import.meta.url));
const plugin = `${root}wordpress/mu-plugins/hs-article-image-frame/`;

const crcTable = Array.from({ length: 256 }, (_, n) => {
  let c = n;
  for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
  return c >>> 0;
});
const crc32 = bytes => {
  let c = 0xffffffff;
  for (const byte of bytes) c = crcTable[(c ^ byte) & 0xff] ^ (c >>> 8);
  return (c ^ 0xffffffff) >>> 0;
};
const chunk = (type, data) => {
  const body = Buffer.concat([Buffer.from(type, 'ascii'), data]);
  const length = Buffer.alloc(4);
  length.writeUInt32BE(data.length);
  const crc = Buffer.alloc(4);
  crc.writeUInt32BE(crc32(body));
  return Buffer.concat([length, body, crc]);
};
// RGBA PNG; pixel(x, y) returns [r, g, b, a].
const png = (width, height, pixel) => {
  const header = Buffer.alloc(13);
  header.writeUInt32BE(width, 0);
  header.writeUInt32BE(height, 4);
  header.set([8, 6, 0, 0, 0], 8);
  const rows = Buffer.alloc((width * 4 + 1) * height);
  for (let y = 0; y < height; y++) {
    for (let x = 0; x < width; x++) rows.set(pixel(x, y), y * (width * 4 + 1) + 1 + x * 4);
  }
  return Buffer.concat([
    Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
    chunk('IHDR', header),
    chunk('IDAT', deflateSync(rows)),
    chunk('IEND', Buffer.alloc(0)),
  ]);
};
// A screenshot: opaque everywhere, light enough that the caption needs its halo.
const screenshot = png(640, 360, (x, y) => [200 - (y % 40), 190, 170 + (x % 60), 255]);
// A card: clear background around a rounded opaque body.
const card = png(240, 330, (x, y) => {
  const inside = x > 18 && x < 222 && y > 14 && y < 316;
  return inside ? [190, 140, 60, 255] : [0, 0, 0, 0];
});
// Art: dark, opaque (stands for a JPEG the server already marked).
const art = png(530, 700, (x, y) => [40, 60 + (y % 50), 120, 255]);
// Exported art whose one-pixel border is 90 % opaque (alpha 230), as on a live article.
const softEdge = png(640, 360, (x, y) => [70, 90, 140, x === 0 || y === 0 || x === 639 || y === 359 ? 230 : 255]);
// A picture inserted by URL that is too small to frame.
const tiny = png(60, 40, () => [90, 90, 90, 255]);
const fixtures = `${root}tests/image-frame/fixtures/`;
// A small picture with exactly the shape its figure claims.
const small = png(200, 120, (x, y) => [40, 60 + (y % 30), 120, 255]);
// A screenshot whose only transparency is a 4×1 px notch in the middle of its bottom edge.
const notched = png(1280, 720, (x, y) => (y === 719 && x >= 638 && x < 642 ? [0, 0, 0, 0] : [90, 120, 150, 255]));
// A screenshot whose only transparency is 6 px rounded corners: the reduced read misses it.
const rounded = png(1280, 720, (x, y) => {
  const r = 6;
  const cx = x < r ? r : x > 1279 - r ? 1279 - r : x;
  const cy = y < r ? r : y > 719 - r ? 719 - r : y;
  const outside = (x - cx) ** 2 + (y - cy) ** 2 > r * r;
  return outside ? [0, 0, 0, 0] : [60, 90, 120, 255];
});

const assets = new Map([
  ['/frame.css', ['text/css', readFileSync(`${plugin}frame.css`)]],
  ['/frame.js', ['text/javascript', readFileSync(`${plugin}frame.js`)]],
  ['/style.css', ['text/css', readFileSync(`${root}wordpress/themes/Newspaper_new/style.css`)]],
  ['/theme.css', ['text/css', readFileSync(`${root}wordpress/mu-plugins/manacost-shared-theme-styles/critical-td-theme.css`)]],
  ['/dark.css', ['text/css', readFileSync(`${root}wordpress/mu-plugins/manacost-color-scheme/dark.css`)]],
  ['/uploads/shot.png', ['image/png', screenshot]],
  ['/uploads/shot-late.png', ['image/png', screenshot]],
  ['/uploads/card.png', ['image/png', card]],
  ['/uploads/art.png', ['image/png', art]],
  ['/uploads/rounded.png', ['image/png', rounded]],
  ['/uploads/small.png', ['image/png', small]],
  ['/uploads/notched.png', ['image/png', notched]],
  ['/uploads/soft.png', ['image/png', softEdge]],
  ['/cors/clip.gif', ['image/gif', readFileSync(`${fixtures}clip.gif`)]],
  ['/cors/emote.gif', ['image/gif', readFileSync(`${fixtures}emote.gif`)]],
  ['/cors/tiny.png', ['image/png', tiny]],
  ['/photo.jpg', ['image/jpeg', readFileSync(`${fixtures}photo.jpg`)]],
]);

const page = (foreign, dark) => `<!doctype html>
<html lang="ru"${dark ? ' data-hs-theme="dark"' : ''}><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Image frame fixture</title>
<link rel="stylesheet" href="/style.css"><link rel="stylesheet" href="/theme.css"><link rel="stylesheet" href="/dark.css"><link rel="stylesheet" href="/frame.css">
<style>body{margin:0;background:#fff}.td-post-content{max-width:696px;margin:0 auto;padding:0 12px;box-sizing:border-box}img{max-width:100%;height:auto}/* WordPress's mediaelement CSS, loaded with [video] */.wp-video,video.wp-video-shortcode{max-width:100%!important}video.wp-video-shortcode{height:auto}</style>
</head><body><div class="td-main-content-wrap"><article><div class="td-post-content tagdiv-type">
<p>Первый абзац.</p>
<figure id="attachment_1" style="width: 530px" class="wp-caption aligncenter hs-caption-over"><a id="art-link" href="/uploads/art.png"><img id="art" class="wp-image-1 size-full hs-img-full" src="/uploads/art.png" alt="" width="530" height="700"></a><figcaption id="art-caption" class="wp-caption-text">Ученица ведьмы, <a id="credit" href="#credit">полный арт</a></figcaption></figure>
<figure id="probe-figure" style="width: 640px" class="wp-caption aligncenter"><img id="probe-caption" class="wp-image-7 size-full hs-img-probe" src="/uploads/shot.png" alt="" width="640" height="360"><figcaption id="probe-caption-text" class="wp-caption-text">Классифицирует браузер</figcaption></figure>
<p id="after-probe">Абзац под картинкой, которую проверяет браузер.</p>
<figure id="small-figure" style="width: 200px" class="wp-caption alignleft hs-caption-over"><img id="small" class="wp-image-8 size-full hs-img-full" src="/uploads/small.png" alt="" width="200" height="120"><figcaption id="small-caption" class="wp-caption-text">Слишком длинная подпись для такой маленькой картинки, которая не должна вылезать за её край ни на каком экране</figcaption></figure>
<p>Текст рядом с маленькой картинкой.</p>
<p><img id="rounded" class="aligncenter wp-image-9 size-full hs-img-probe" src="/uploads/rounded.png" alt="" width="1280" height="720"></p>
<p><img id="notched" class="aligncenter wp-image-10 size-full hs-img-probe" src="/uploads/notched.png" alt="" width="1280" height="720"></p>
<p><img id="soft" class="aligncenter wp-image-11 size-full hs-img-probe" src="/uploads/soft.png" alt="" width="640" height="360"></p>
<p><img id="cdn-clip" class="aligncenter hs-img-probe" crossorigin="anonymous" src="${foreign}/cors/clip.gif" alt="GIF"></p>
<p><img id="cdn-emote" class="aligncenter hs-img-probe" crossorigin="anonymous" src="${foreign}/cors/emote.gif" alt="GIF"></p>
<p><img id="cdn-tiny" class="aligncenter hs-img-probe" crossorigin="anonymous" src="${foreign}/cors/tiny.png" alt=""></p>
<p><img id="no-cors" class="aligncenter hs-img-probe" crossorigin="anonymous" src="${foreign}/uploads/shot.png" alt=""></p>
<p><img id="foreign-jpg" class="aligncenter hs-img-probe" src="${foreign}/photo.jpg" alt=""></p>
<p>Значок в строке <img id="inline-probe" class="hs-img-probe" crossorigin="anonymous" src="${foreign}/cors/clip.gif" alt="" style="height:1em;width:auto;display:inline"> текста.</p>
<div id="wp-video" style="width: 640px;" class="wp-video"><video class="wp-video-shortcode" width="640" height="360" preload="none" controls></video></div>
<div id="youtube" class="rll-youtube-player" style="position:relative;padding-bottom:56.23%;height:0;overflow:hidden"></div>
<iframe id="vk" class="hs-video-frame" src="about:blank" width="640" height="360"></iframe>
<iframe id="other-iframe" src="about:blank" width="640" height="360"></iframe>
<p><img id="shot" class="aligncenter wp-image-2 size-full hs-img-probe" src="/uploads/shot.png" alt="" width="640" height="360"></p>
<figure style="width: 240px" class="wp-caption aligncenter"><img id="card" class="wp-image-3 size-full hs-img-probe" src="/uploads/card.png" alt="" width="240" height="330"><figcaption id="card-caption" class="wp-caption-text">Карта на прозрачном фоне</figcaption></figure>
<p><img id="lazy" class="aligncenter wp-image-4 size-full hs-img-probe" src="data:image/svg+xml,%3Csvg%20xmlns='http://www.w3.org/2000/svg'%20viewBox='0%200%20640%20360'%3E%3C/svg%3E" data-lazy-src="/uploads/shot-late.png" alt="" width="640" height="360"></p>
<p><img id="foreign" class="aligncenter wp-image-5 size-full hs-img-probe" src="${foreign}/uploads/shot.png" alt="" width="640" height="360"></p>
<p><img id="plain" class="aligncenter" src="/uploads/shot.png" alt="" width="640" height="360"></p>
<p>Последний абзац.</p>
</div></article></div>
<script src="/frame.js" defer></script>
</body></html>`;

const serve = handler => new Promise(resolve => {
  const server = createServer(handler);
  server.listen(0, '127.0.0.1', () => resolve(server));
});
const foreignServer = await serve((request, response) => {
  const asset = assets.get(request.url);
  // Only /cors/ answers with CORS, like Blizzard's CDN; everything else is a site without it.
  const cors = request.url.startsWith('/cors/') ? { 'Access-Control-Allow-Origin': '*' } : {};
  response.writeHead(asset ? 200 : 404, { 'Content-Type': asset ? asset[0] : 'text/plain', ...cors });
  response.end(asset ? asset[1] : 'missing');
});
const foreignOrigin = `http://localhost:${foreignServer.address().port}`;
const server = await serve((request, response) => {
  if (request.url === '/' || request.url === '/?dark') {
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    response.end(page(foreignOrigin, request.url === '/?dark'));
    return;
  }
  const asset = assets.get(request.url);
  const send = () => {
    response.writeHead(asset ? 200 : 404, { 'Content-Type': asset ? asset[0] : 'text/plain' });
    response.end(asset ? asset[1] : 'missing');
  };
  // The probe arrives after the pictures have loaded or failed, as a deferred script often does.
  if (request.url === '/frame.js') setTimeout(send, 400);
  else send();
});
const origin = `http://127.0.0.1:${server.address().port}`;

const browser = await launchFixtureBrowser();
const failures = [];
try {
  for (const [label, viewport, theme] of [
    ['desktop', { width: 1440, height: 1000 }, 'light'],
    ['phone', { width: 320, height: 800 }, 'light'],
    ['dark', { width: 390, height: 800 }, 'dark'],
  ]) {
    const context = await browser.newContext({ viewport });
    const tab = await context.newPage();
    const errors = [];
    tab.on('pageerror', error => errors.push(error.message));
    // Every layout shift from the first paint on: the browser probe must never move the page.
    await tab.addInitScript(() => {
      window.hsShifts = [];
      new PerformanceObserver(list => {
        for (const entry of list.getEntries()) window.hsShifts.push(entry.value);
      }).observe({ type: 'layout-shift', buffered: true });
    });
    await tab.goto(theme === 'dark' ? `${origin}/?dark` : origin, { waitUntil: 'load' });
    await tab.waitForFunction(() => !document.querySelector('#shot.hs-img-probe, #card.hs-img-probe, #foreign.hs-img-probe, #probe-caption.hs-img-probe, #rounded.hs-img-probe, #notched.hs-img-probe, #soft.hs-img-probe, #cdn-clip.hs-img-probe, #cdn-emote.hs-img-probe, #cdn-tiny.hs-img-probe, #no-cors.hs-img-probe, #foreign-jpg.hs-img-probe, #inline-probe.hs-img-probe'));
    await tab.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));

    const state = await tab.evaluate(() => {
      const info = id => {
        const element = document.getElementById(id);
        const style = getComputedStyle(element);
        const rect = element.getBoundingClientRect();
        return {
          classes: [...element.classList],
          radius: style.borderTopLeftRadius,
          shadow: style.boxShadow,
          rect: { top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right, width: rect.width },
        };
      };
      const caption = document.getElementById('art-caption');
      const captionRect = caption.getBoundingClientRect();
      const captionStyle = getComputedStyle(caption);
      const art = document.getElementById('art').getBoundingClientRect();
      const hit = document.elementFromPoint(captionRect.left + 8, captionRect.bottom - 30);
      const credit = document.getElementById('credit').getBoundingClientRect();
      const creditHit = document.elementFromPoint(credit.left + credit.width / 2, credit.top + credit.height / 2);
      const small = document.getElementById('small').getBoundingClientRect();
      const smallCaption = document.getElementById('small-caption').getBoundingClientRect();
      const probeImage = document.getElementById('probe-caption').getBoundingClientRect();
      const probeCaption = document.getElementById('probe-caption-text');
      return {
        shifts: window.hsShifts.reduce((sum, value) => sum + value, 0),
        rounded: info('rounded'),
        notched: info('notched'),
        soft: info('soft'),
        cdnClip: info('cdn-clip'),
        cdnEmote: info('cdn-emote'),
        cdnTiny: info('cdn-tiny'),
        noCors: { ...info('no-cors'), loaded: document.getElementById('no-cors').naturalWidth, retried: document.getElementById('no-cors').hasAttribute('data-hs-frame-retried'), cors: document.getElementById('no-cors').hasAttribute('crossorigin') },
        foreignJpg: info('foreign-jpg'),
        inlineProbe: info('inline-probe'),
        video: info('wp-video'),
        youtube: info('youtube'),
        vk: info('vk'),
        otherIframe: info('other-iframe'),
        probe: info('probe-caption'),
        probeCaption: { position: getComputedStyle(probeCaption).position, top: probeCaption.getBoundingClientRect().top, imageBottom: probeImage.bottom },
        creditHit: creditHit && creditHit.id,
        small: { top: small.top, bottom: small.bottom, captionTop: smallCaption.top, captionBottom: smallCaption.bottom },
        smallClip: getComputedStyle(document.getElementById('small-caption')).overflowY === 'hidden',
        art: info('art'),
        shot: info('shot'),
        card: info('card'),
        lazy: info('lazy'),
        foreign: info('foreign'),
        plain: info('plain'),
        caption: {
          rect: { top: captionRect.top, bottom: captionRect.bottom, left: captionRect.left, right: captionRect.right },
          color: captionStyle.color,
          weight: captionStyle.fontWeight,
          align: captionStyle.textAlign,
          position: captionStyle.position,
          shadow: captionStyle.textShadow,
        },
        cardCaption: document.getElementById('card-caption').getBoundingClientRect().top,
        figureBottom: document.getElementById('attachment_1').getBoundingClientRect().bottom,
        artBottom: art.bottom,
        hitId: hit && (hit.id || hit.closest('[id]')?.id),
        scrollWidth: document.documentElement.scrollWidth,
      };
    });

    const check = (condition, message) => { if (!condition) failures.push(`${label}: ${message}`); };
    check(errors.length === 0, `page errors: ${errors.join('; ')}`);
    check(state.art.classes.includes('hs-img-full') && state.art.radius === '6px', `server-marked art is framed (${state.art.radius})`);
    check(state.art.shadow === 'rgba(0, 0, 0, 0.9) 5px 5px 18px 0px', `art shadow ${state.art.shadow}`);
    check(state.shot.classes.includes('hs-img-full') && !state.shot.classes.includes('hs-img-probe'), `opaque screenshot is framed: ${state.shot.classes}`);
    check(state.shot.radius === '6px', 'screenshot corners are rounded');
    check(!state.card.classes.includes('hs-img-full') && state.card.shadow === 'none' && state.card.radius === '0px', 'transparent card stays untouched');
    check(state.cardCaption >= state.card.rect.bottom - 1, 'a cut-out keeps its caption under the picture');
    check(!state.foreign.classes.includes('hs-img-full') && !state.foreign.classes.includes('hs-img-probe'), 'an unreadable foreign picture is left as the theme shows it');
    check(!state.plain.classes.includes('hs-img-full') && state.plain.shadow === 'none', 'a picture without the class is unchanged');
    check(state.lazy.classes.includes('hs-img-probe'), 'the lazy-load placeholder is not classified');
    check(state.caption.position === 'absolute', 'caption sits on the picture');
    check(Math.abs(state.caption.rect.bottom - state.artBottom) <= 1, `caption ends at the picture's bottom edge (${state.caption.rect.bottom} vs ${state.artBottom})`);
    check(state.caption.rect.top > state.art.rect.top, 'caption stays inside the picture');
    check(Math.abs(state.caption.rect.left - state.art.rect.left) <= 1 && Math.abs(state.caption.rect.right - state.art.rect.right) <= 1, 'caption spans the picture width');
    check(state.caption.align === 'center' && state.caption.weight === '700', 'caption is bold and centred');
    check(state.caption.color === 'rgba(255, 255, 255, 0.9)', `caption is white in the ${theme} theme (${state.caption.color})`);
    check(state.caption.shadow.includes('rgba(0, 0, 0, 0.9)'), 'caption has its dark halo');
    check(Math.abs(state.figureBottom - state.artBottom) <= 1, 'the caption box ends with the picture');
    check(state.hitId === 'art' || state.hitId === 'art-link', `a click on the caption reaches the picture (${state.hitId})`);
    check(state.creditHit === 'credit', `a link in the caption stays clickable (${state.creditHit})`);
    check(state.probe.classes.includes('hs-img-full'), 'a captioned picture the browser classifies is framed');
    check(state.probeCaption.position === 'static' && state.probeCaption.top >= state.probeCaption.imageBottom - 1, 'its caption stays under the picture');
    check(state.shifts < 0.0001, `the browser probe never moves the page (layout shift ${state.shifts.toFixed(5)})`);
    check(state.small.captionTop >= state.small.top - 0.5 && state.small.captionBottom <= state.small.bottom + 0.5, `a long caption never spills out of a small picture (${JSON.stringify(state.small)})`);
    check(state.smallClip, 'the text of a too-long caption is clipped inside its box, not drawn outside it');
    check(!state.rounded.classes.includes('hs-img-full') && !state.rounded.classes.includes('hs-img-probe'), 'a picture with transparent rounded corners is a cut-out');
    check(!state.notched.classes.includes('hs-img-full'), 'a picture with a transparent notch on one edge is a cut-out');
    check(state.soft.classes.includes('hs-img-full'), 'a full picture with a 90 % opaque border is framed');
    check(state.cdnClip.classes.includes('hs-img-full') && state.cdnClip.radius === '6px', `an opaque GIF from a CORS host is framed (${state.cdnClip.classes})`);
    check(!state.cdnEmote.classes.includes('hs-img-full') && state.cdnEmote.shadow === 'none', 'a GIF on a transparent background stays as it is');
    check(!state.cdnTiny.classes.includes('hs-img-full') && !state.cdnTiny.classes.includes('hs-img-probe'), 'a picture inserted by URL that is too small stays as it is');
    check(state.noCors.loaded > 0 && state.noCors.retried && !state.noCors.cors && !state.noCors.classes.includes('hs-img-full'), `a failed CORS request loads the picture again without CORS (${JSON.stringify(state.noCors)})`);
    check(state.foreignJpg.classes.includes('hs-img-full'), 'an unreadable JPEG from another site is framed: JPEG is never transparent');
    check(!state.inlineProbe.classes.includes('hs-img-full') && state.inlineProbe.shadow === 'none', 'a picture drawn as an icon in a line of text stays as it is');
    for (const [name, box] of [['video', state.video], ['youtube', state.youtube], ['vk', state.vk]]) {
      check(box.radius === '6px' && box.shadow === 'rgba(0, 0, 0, 0.9) 5px 5px 18px 0px', `${name} player gets the frame (${box.radius} / ${box.shadow})`);
    }
    check(state.otherIframe.radius === '0px' && state.otherIframe.shadow === 'none', 'another iframe stays as it is');

    // While the lightbox shows the art, its page copy is hidden and so is the caption on it.
    const hiddenCaption = await tab.evaluate(() => {
      document.getElementById('art').setAttribute('data-hs-lightbox-shown', 'true');
      const hidden = getComputedStyle(document.getElementById('art-caption')).visibility;
      document.getElementById('art').removeAttribute('data-hs-lightbox-shown');
      return [hidden, getComputedStyle(document.getElementById('art-caption')).visibility];
    });
    check(hiddenCaption[0] === 'hidden' && hiddenCaption[1] === 'visible', `the caption hides with the picture under the lightbox (${hiddenCaption})`);
    check(state.scrollWidth <= viewport.width, `no horizontal scroll (${state.scrollWidth})`);

    // The real picture replaces the placeholder later, as a lazy loader does.
    await tab.evaluate(() => {
      const image = document.getElementById('lazy');
      image.src = image.dataset.lazySrc;
    });
    await tab.waitForFunction(() => !document.getElementById('lazy').classList.contains('hs-img-probe'));
    const lazyClasses = await tab.evaluate(() => [...document.getElementById('lazy').classList]);
    check(lazyClasses.includes('hs-img-full'), 'a lazy picture is framed once the real file loads');

    await tab.screenshot({ path: `${root}.artifacts/image-frame/${label}.png`, fullPage: true }).catch(() => {});
    await context.close();
  }

  // Anti-fingerprinting browsers return made-up canvas data (here: every pixel opaque). Nothing
  // may be framed on such data: the cut-out card stays as it is, and so does the screenshot.
  const spoofed = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const tab = await spoofed.newPage();
  await tab.addInitScript(() => {
    const read = CanvasRenderingContext2D.prototype.getImageData;
    CanvasRenderingContext2D.prototype.getImageData = function (...args) {
      const data = read.apply(this, args);
      for (let index = 3; index < data.data.length; index += 4) data.data[index] = 255;
      return data;
    };
  });
  await tab.goto(origin, { waitUntil: 'load' });
  await tab.waitForFunction(() => !document.querySelector('#shot.hs-img-probe, #card.hs-img-probe'));
  const spoofedClasses = await tab.evaluate(() => ['card', 'shot'].map(id => document.getElementById(id).classList.contains('hs-img-full')));
  if (spoofedClasses.some(Boolean)) failures.push(`spoofed canvas: nothing may be framed (card, shot: ${spoofedClasses})`);
  await spoofed.close();
} finally {
  await browser.close();
  server.close();
  foreignServer.close();
}

assert.deepEqual(failures, [], failures.join('\n'));
console.log('Image frame browser contract: OK');
