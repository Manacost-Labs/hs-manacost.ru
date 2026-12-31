// From a skeleton to a picture in three engines, no WordPress. tests/test_smooth_loading.py runs the plugin itself.
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const plugin = fileURLToPath(new URL('../../wordpress/mu-plugins/hs-smooth-loading/', import.meta.url));
const css = readFileSync(`${plugin}smooth-loading.css`, 'utf8');
const js = readFileSync(`${plugin}smooth-loading.js`, 'utf8');
const vendor = fileURLToPath(new URL('../../wordpress/plugins/wp-rocket/', import.meta.url));
const version = readFileSync(`${vendor}inc/Engine/Media/Lazyload/Subscriber.php`, 'utf8').match(/SCRIPT_VERSION = '([\d.]+)'/)[1];
const lazyload = readFileSync(`${vendor}assets/js/lazyload/${version}/lazyload.min.js`, 'utf8');

// WP Rocket as it is on the site: a plate in src, the address beside it, a class at every step.
const plate = 'data:image/svg+xml,%3Csvg%20xmlns=\'http://www.w3.org/2000/svg\'%20viewBox=\'0%200%20300%20200\'%3E%3C/svg%3E';
const rocket = (id, attributes = '') => `<img id="${id}" data-hs-skeleton src="${plate}" data-lazy-src="/${id}.svg" width="300" height="200" alt="" ${attributes}>`;
const native = (id, width = 300, height = 200, attributes = '') => `<img id="${id}" src="/${id}.svg" loading="lazy" width="${width}" height="${height}" alt="" ${attributes}>`;
// Only the calls: which distance is asked for and when. The page /rocket runs the loader of WP Rocket itself.
const rocketApi = `window.asked = []; window.LazyLoad = function (options) { asked.push([options.threshold, options.elements_selector, options.data_src]); };
  window.lazyLoadOptions = [{ threshold: 300, elements_selector: 'img[data-lazy-src],.rocket-lazyload,iframe[data-lazy-src]', data_src: 'lazy-src' }];`;
const loader = `window.start = id => { const img = document.getElementById(id); img.classList.add('lazyloading');
  const done = name => () => { img.classList.remove('lazyloading'); img.classList.add(name); };
  img.addEventListener('load', done('lazyloaded')); img.addEventListener('error', done('error')); img.src = img.dataset.lazySrc; };`;
// The cover of an article: marked by the server as lazy, then made eager by manacost-article-cover.
const cover = '<img id="cover" data-hs-skeleton data-no-lazy="1" fetchpriority="high" loading="eager" src="/cover.svg" width="300" height="200" alt="">';
const eager = id => native(id).replace(' loading="lazy"', '');
const spy = `window.faded = []; const animate = Element.prototype.animate;
  Element.prototype.animate = function (...call) { faded.push(this.id); return animate.apply(this, call); };
  window.shifts = 0; try { new PerformanceObserver(list => list.getEntries().forEach(entry => { if (!entry.hadRecentInput) shifts += entry.value; })).observe({ type: 'layout-shift', buffered: true }); } catch {}`;
// The gap is longer than the distance at which any engine starts a native lazy picture.
const gap = '<div style="height:6000px"></div>';
const page = script => `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Статья</title>
<style>${css}</style><style>body{margin:0}img{display:block;max-width:100%;height:auto}</style><script>${spy}${rocketApi}${loader}</script></head><body>
${cover}<div class="td-post-content">${native('first')}${rocket('top')}${eager('soon')}${gap}
${rocket('rocket', 'style="object-position:50% 20%"')}${rocket('rocket-lost')}
${native('native')}${native('dim', 300, 200, 'style="opacity:.5"')}${native('native-lost')}${native('icon', 32, 32)}</div>
${native('foreign')}${script}</body></html>`;

// WP Rocket's own loader with its options on the site, and a list of everything put into src.
const long = `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Лента</title>
<style>${css}</style><style>body{margin:0}img{display:block;margin-bottom:300px}</style><script>window.sources = {};
new MutationObserver(list => list.forEach(({ target }) => (sources[target.id] ??= []).push(target.getAttribute('src'))))
  .observe(document, { subtree: true, attributeFilter: ['src'] });</script></head><body>
<img id="inline" class="manacost-native-thumbnail" width="300" height="200" alt="">
${Array.from({ length: 12 }, (_, at) => rocket(at === 6 ? 'p6-lost' : `p${at}`)).join('')}
<script>const common = { data_src: 'lazy-src', class_loading: 'lazyloading', class_loaded: 'lazyloaded', threshold: 300 };
window.lazyLoadOptions = [{ ...common, elements_selector: 'img[data-lazy-src],.rocket-lazyload,iframe[data-lazy-src]' }, { ...common, elements_selector: '.rocket-lazyload' }];</script>
<script>document.getElementById('inline').src = "${plate}"; /* A picture inside the page, not decoded yet. */
${js}</script><script src="/lazyload.js" async></script></body></html>`;

let gates = new Map();
/** Pictures wait for release(), so the skeleton can be looked at. */
const gate = name => {
  if (!gates.has(name)) { let open; const ready = new Promise(resolve => { open = resolve; }); gates.set(name, { ready, open }); }
  return gates.get(name);
};
const release = (...ids) => ids.forEach(id => gate(id).open());
const server = createServer(async (request, response) => {
  const html = { '/': page(`<script>${js}</script>`), '/late': page('<script src="/late.js"></script>'), '/rocket': long }[request.url];
  if (html) return response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' }).end(html);
  if (request.url === '/late.js') { await gate('script').ready; return response.writeHead(200, { 'content-type': 'text/javascript' }).end(js); }
  if (request.url === '/lazyload.js') return response.writeHead(200, { 'content-type': 'text/javascript' }).end(lazyload);
  const id = request.url.slice(1).replace('.svg', '');
  await gate(id).ready;
  if (id.endsWith('lost')) return response.writeHead(404).end();
  return response.writeHead(200, { 'content-type': 'image/svg+xml', 'cache-control': 'no-store' }).end('<svg xmlns="http://www.w3.org/2000/svg" width="600" height="400"><rect width="100%" height="100%" fill="#7a5"/></svg>');
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;

const look = (tab, id) => tab.evaluate(name => {
  const image = document.getElementById(name);
  const style = getComputedStyle(image);
  const box = image.getBoundingClientRect();
  return { marked: image.hasAttribute('data-hs-skeleton'), tone: style.backgroundColor, position: style.objectPosition, pulse: style.animationName, opacity: style.opacity, box: [box.width, box.height] };
}, id);
const settled = (tab, id) => tab.waitForFunction(name => {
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
      const tab = await browser.newPage({ viewport: { width: 390, height: 844 }, reducedMotion });
      const errors = [];
      tab.on('pageerror', error => errors.push(error.message));
      await tab.goto(`${origin}/`, { waitUntil: 'domcontentloaded' });

      // The first screen shows native pictures at once; only what WP Rocket holds back has a skeleton.
      assert.equal((await look(tab, 'first')).marked, false, `a picture of the first screen is never held back, ${where}`);
      const top = await look(tab, 'top');
      assert.deepEqual([top.tone, top.box], [TONE, [300, 200]], `the skeleton has the size of the picture, ${where}`);
      for (const id of ['cover', 'soon']) {
        const seen = await look(tab, id);
        assert.deepEqual([seen.tone, seen.position], [TONE, '50% 50%'], `${id} has the tone but is not moved away, ${where}`);
      }
      release('first', 'top', 'cover', 'soon');
      for (const id of ['cover', 'soon']) await settled(tab, id);
      await tab.evaluate(() => start('top'));
      await settled(tab, 'top');
      assert.deepEqual(await tab.evaluate(() => [faded, asked]), [[], []], `nothing fades and no picture is hurried before the reader scrolls, ${where}`);

      // Below the first screen every large picture of an article waits as a skeleton.
      for (const [id, marked] of [['native', true], ['dim', true], ['native-lost', true], ['icon', false], ['foreign', false]]) {
        assert.equal((await look(tab, id)).marked, marked, `${id}: skeleton ${marked}, ${where}`);
      }
      await tab.evaluate(() => { document.getElementById('rocket').scrollIntoView(); start('rocket'); start('rocket-lost'); });
      const waiting = await look(tab, 'rocket');
      assert.deepEqual([waiting.tone, waiting.position, waiting.pulse, waiting.box],
        [TONE, '780px 0px', reducedMotion === 'reduce' ? 'none' : 'hs-skeleton-pulse', [300, 200]],
        `a picture on its way is a calm box, ${where}`);

      release('rocket', 'rocket-lost', 'native', 'native-lost', 'dim', 'icon', 'foreign');
      for (const id of ['rocket', 'rocket-lost', 'native', 'native-lost', 'dim']) await settled(tab, id);
      const ready = await look(tab, 'rocket');
      assert.deepEqual([ready.tone, ready.position, ready.pulse, ready.opacity, ready.box], [CLEAR, '50% 20%', 'none', '1', [300, 200]],
        `nothing of the skeleton is left on a ready picture, ${where}`);
      assert.equal((await look(tab, 'dim')).opacity, '0.5', `a component keeps its own opacity, ${where}`);
      for (const id of ['rocket-lost', 'native-lost']) {
        const lost = await look(tab, id);
        assert.deepEqual([lost.tone, lost.pulse], [CLEAR, 'none'], `${id} does not pretend to load for ever, ${where}`);
      }
      assert.deepEqual((await tab.evaluate(() => faded)).sort(), reducedMotion === 'reduce' ? [] : ['dim', 'native', 'rocket'],
        `each late picture fades in once, ${where}`);
      assert.deepEqual(await tab.evaluate(() => asked), [[1000, 'img[data-lazy-src],.rocket-lazyload', 'lazy-src']], `pictures start earlier once the reader scrolls, ${where}`);
      if (engine === 'chromium') assert.equal(await tab.evaluate(() => shifts), 0, `nothing moves, ${where}`);
      assert.deepEqual(errors, [], where);
      await tab.close();
    }

    // The script is late or blocked: what the server made eager is on the screen all the same, and a late script tidies up.
    gates = new Map();
    release('cover', 'first', 'soon', 'native');
    const late = await browser.newPage({ viewport: { width: 390, height: 844 } });
    await late.goto(`${origin}/late`, { waitUntil: 'commit' });
    await late.waitForFunction(() => document.getElementById('cover')?.complete && document.getElementById('cover').naturalWidth);
    const early = await look(late, 'cover');
    assert.deepEqual([early.marked, early.position, early.opacity], [true, '50% 50%', '1'], `${engine}: the cover does not wait for the script`);
    release('script');
    await settled(late, 'cover');
    assert.equal((await look(late, 'cover')).tone, CLEAR, `${engine}: nothing is left behind a transparent cover`);
    await late.close();

    // With WP Rocket's own loader: pictures start earlier after a scroll, and each starts once, also on the way back.
    gates = new Map();
    const names = Array.from({ length: 12 }, (_, at) => (at === 6 ? 'p6-lost' : `p${at}`));
    release(...names);
    const feed = await browser.newPage({ viewport: { width: 390, height: 800 } });
    await feed.goto(`${origin}/rocket`, { waitUntil: 'load' });
    await feed.waitForFunction(() => document.getElementById('p1').classList.contains('lazyloaded'));
    await feed.waitForTimeout(300);
    assert.equal(await feed.evaluate(() => sources.p2?.length ?? 0), 0, `${engine}: WP Rocket keeps its distance on the first screen`);
    await feed.evaluate(() => scrollTo(0, 60));
    await feed.waitForFunction(() => document.getElementById('p2').classList.contains('lazyloaded'), null, { timeout: 5000 });
    for (const ways of [['p6-lost', 'p11'], ['p6-lost', 'p0'], ['p6-lost', 'p11'], ['p0']]) {
      for (const id of ways) {
        await feed.evaluate(name => document.getElementById(name).scrollIntoView(), id);
        await feed.waitForTimeout(250);
      }
    }
    assert.deepEqual(await feed.evaluate(() => { const { inline, ...started } = sources; return started; }), Object.fromEntries(names.map(name => [name, [`/${name}.svg`]])),
      `${engine}: every picture starts once, however the reader scrolls`);
    assert.equal(await feed.locator('[data-hs-skeleton]').count(), 0, `${engine}: no picture stays a skeleton`);
    await feed.close();

    // Without scripts nobody could take the mark off, so native pictures never get it.
    gates = new Map();
    release('cover', 'first', 'soon', 'native', 'dim', 'native-lost', 'icon', 'foreign');
    const plain = await browser.newPage({ viewport: { width: 390, height: 844 }, javaScriptEnabled: false });
    await plain.goto(`${origin}/`, { waitUntil: 'load' });
    assert.equal(await plain.locator('#native[data-hs-skeleton]').count(), 0, `${engine}: no skeleton without scripts`);
    await plain.locator('#cover').scrollIntoViewIfNeeded();
    const seen = (await plain.locator('#cover').screenshot()).toString('base64');
    assert.equal(seen, (await plain.locator('#first').screenshot()).toString('base64'), `${engine}: the cover is on the screen without scripts`);
    await browser.close();
  }
  console.log('Smooth loading: skeleton, fade, lost pictures, first screen, eager cover, late script, WP Rocket loader, reduced motion, no scripts: PASS');
} finally {
  release(...gates.keys());
  server.close();
}
