// From a skeleton to a picture in three engines, no WordPress. tests/test_smooth_loading.py runs the plugin itself.
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const plugin = fileURLToPath(new URL('../../wordpress/mu-plugins/hs-smooth-loading/', import.meta.url));
const css = readFileSync(`${plugin}smooth-loading.css`, 'utf8');
const js = readFileSync(`${plugin}smooth-loading.js`, 'utf8');

// WP Rocket as it is on the site: a plate in src, the address beside it, a class at every step.
const plate = 'data:image/svg+xml,%3Csvg%20xmlns=\'http://www.w3.org/2000/svg\'%20viewBox=\'0%200%20300%20200\'%3E%3C/svg%3E';
const rocket = (id, attributes = '') => `<img id="${id}" data-hs-skeleton src="${plate}" data-lazy-src="/${id}.svg" width="300" height="200" alt="" ${attributes}>`;
const native = (id, width = 300, height = 200, attributes = '') => `<img id="${id}" src="/${id}.svg" loading="lazy" width="${width}" height="${height}" alt="" ${attributes}>`;
const loader = `window.start = id => { const img = document.getElementById(id); img.classList.add('lazyloading');
  const done = name => () => { img.classList.remove('lazyloading'); img.classList.add(name); };
  img.addEventListener('load', done('lazyloaded')); img.addEventListener('error', done('error')); img.src = img.dataset.lazySrc; };`;
const spy = `window.faded = []; const animate = Element.prototype.animate;
  Element.prototype.animate = function (...call) { faded.push(this.id); return animate.apply(this, call); };
  window.shifts = 0; try { new PerformanceObserver(list => list.getEntries().forEach(entry => { if (!entry.hadRecentInput) shifts += entry.value; })).observe({ type: 'layout-shift', buffered: true }); } catch {}`;
// The gap is longer than the distance at which any engine starts a native lazy picture.
const gap = '<div style="height:6000px"></div>';
const html = `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Статья</title>
<style>${css}</style><style>body{margin:0}img{display:block;max-width:100%;height:auto}</style><script>${spy}${loader}</script></head><body>
<div class="td-post-content">${native('first')}${rocket('top')}${gap}
${rocket('rocket', 'style="object-position:50% 20%"')}${rocket('rocket-lost')}
${native('native')}${native('dim', 300, 200, 'style="opacity:.5"')}${native('native-lost')}${native('icon', 32, 32)}</div>
${native('foreign')}<script>${js}</script></body></html>`;

let gates = new Map();
/** Pictures wait for release(), so the skeleton can be looked at. */
const gate = name => {
  if (!gates.has(name)) { let open; const ready = new Promise(resolve => { open = resolve; }); gates.set(name, { ready, open }); }
  return gates.get(name);
};
const release = (...ids) => ids.forEach(id => gate(id).open());
const server = createServer(async (request, response) => {
  if (request.url === '/') return response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' }).end(html);
  const id = request.url.slice(1).replace('.svg', '');
  await gate(id).ready;
  if (id.endsWith('lost')) return response.writeHead(404).end();
  return response.writeHead(200, { 'content-type': 'image/svg+xml', 'cache-control': 'no-store' }).end('<svg xmlns="http://www.w3.org/2000/svg" width="600" height="400"><rect width="100%" height="100%" fill="#7a5"/></svg>');
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}/`;

const look = (page, id) => page.evaluate(name => {
  const image = document.getElementById(name);
  const style = getComputedStyle(image);
  const box = image.getBoundingClientRect();
  return { marked: image.hasAttribute('data-hs-skeleton'), tone: style.backgroundColor, position: style.objectPosition, pulse: style.animationName, opacity: style.opacity, box: [box.width, box.height] };
}, id);
const settled = (page, id) => page.waitForFunction(name => {
  const image = document.getElementById(name);
  return !image.hasAttribute('data-hs-skeleton') && image.complete && !image.getAnimations().length;
}, id, { timeout: 15000 });
const TONE = 'rgba(118, 134, 150, 0.2)';
const CLEAR = 'rgba(0, 0, 0, 0)';

try {
  for (const engine of ['chromium', 'firefox', 'webkit']) {
    const browser = await launchFixtureBrowser({ engine });
    for (const reducedMotion of ['no-preference', 'reduce']) {
      gates = new Map();
      const where = `${engine}, ${reducedMotion}`;
      const page = await browser.newPage({ viewport: { width: 390, height: 844 }, reducedMotion });
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.goto(origin, { waitUntil: 'domcontentloaded' });

      // The first screen shows native pictures at once; only what WP Rocket holds back has a skeleton.
      assert.equal((await look(page, 'first')).marked, false, `a picture of the first screen is never held back, ${where}`);
      const top = await look(page, 'top');
      assert.deepEqual([top.tone, top.box], [TONE, [300, 200]], `the skeleton has the size of the picture, ${where}`);
      release('first', 'top');
      await page.evaluate(() => start('top'));
      await settled(page, 'top');
      assert.deepEqual(await page.evaluate(() => faded), [], `nothing fades before the reader scrolls, ${where}`);

      // Below the first screen every large picture of an article waits as a skeleton.
      for (const [id, marked] of [['native', true], ['dim', true], ['native-lost', true], ['icon', false], ['foreign', false]]) {
        assert.equal((await look(page, id)).marked, marked, `${id}: skeleton ${marked}, ${where}`);
      }
      await page.evaluate(() => { document.getElementById('rocket').scrollIntoView(); start('rocket'); start('rocket-lost'); });
      const waiting = await look(page, 'rocket');
      assert.deepEqual([waiting.tone, waiting.position, waiting.pulse, waiting.box],
        [TONE, '780px 0px', reducedMotion === 'reduce' ? 'none' : 'hs-skeleton-pulse', [300, 200]],
        `a picture on its way is a calm box, ${where}`);

      release('rocket', 'rocket-lost', 'native', 'native-lost', 'dim', 'icon', 'foreign');
      for (const id of ['rocket', 'rocket-lost', 'native', 'native-lost', 'dim']) await settled(page, id);
      const ready = await look(page, 'rocket');
      assert.deepEqual([ready.tone, ready.position, ready.pulse, ready.opacity, ready.box], [CLEAR, '50% 20%', 'none', '1', [300, 200]],
        `nothing of the skeleton is left on a ready picture, ${where}`);
      assert.equal((await look(page, 'dim')).opacity, '0.5', `a component keeps its own opacity, ${where}`);
      for (const id of ['rocket-lost', 'native-lost']) {
        const lost = await look(page, id);
        assert.deepEqual([lost.tone, lost.pulse], [CLEAR, 'none'], `${id} does not pretend to load for ever, ${where}`);
      }
      assert.deepEqual((await page.evaluate(() => faded)).sort(), reducedMotion === 'reduce' ? [] : ['dim', 'native', 'rocket'],
        `each late picture fades in once, ${where}`);
      if (engine === 'chromium') assert.equal(await page.evaluate(() => shifts), 0, `nothing moves, ${where}`);
      assert.deepEqual(errors, [], where);
      await page.close();
    }

    // Without scripts nobody could take the mark off, so native pictures never get it.
    gates = new Map();
    release('first', 'native', 'dim', 'native-lost', 'icon', 'foreign');
    const plain = await browser.newPage({ viewport: { width: 390, height: 844 }, javaScriptEnabled: false });
    await plain.goto(origin, { waitUntil: 'load' });
    assert.equal(await plain.locator('#native[data-hs-skeleton]').count(), 0, `${engine}: no skeleton without scripts`);
    await browser.close();
  }
  console.log('Smooth loading: skeleton, fade, lost pictures, first screen, reduced motion, no scripts: PASS');
} finally {
  release(...gates.keys());
  server.close();
}
