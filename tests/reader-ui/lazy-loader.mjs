// hs-smooth-loading next to WP Rocket's own loader: pictures start earlier once the reader scrolls, and each starts once.
// It stands here because of the CI suites only this one has the files of WP Rocket. Other engines: node <file> firefox webkit
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const read = path => readFileSync(fileURLToPath(new URL(`../../wordpress/${path}`, import.meta.url)), 'utf8');
const css = read('mu-plugins/hs-smooth-loading/smooth-loading.css');
const js = read('mu-plugins/hs-smooth-loading/smooth-loading.js');
const version = read('plugins/wp-rocket/inc/Engine/Media/Lazyload/Subscriber.php').match(/SCRIPT_VERSION = '([\d.]+)'/)[1];
const lazyload = read(`plugins/wp-rocket/assets/js/lazyload/${version}/lazyload.min.js`);

const plate = 'data:image/svg+xml,%3Csvg%20xmlns=\'http://www.w3.org/2000/svg\'%20viewBox=\'0%200%20300%20200\'%3E%3C/svg%3E';
const picture = id => `<img id="${id}" data-hs-skeleton src="${plate}" data-lazy-src="/${id}.svg" width="300" height="200" alt="">`;
const names = Array.from({ length: 12 }, (_, at) => (at === 6 ? 'p6-lost' : `p${at}`));
// The options of the site, its update() after every insertion, and a list of everything that is put into src.
const page = (ids, extra = '') => `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Лента</title>
<style>${css}</style><style>body{margin:0}img{display:block;margin-bottom:300px}</style><script>window.sources = {};
new MutationObserver(list => list.forEach(({ target }) => (sources[target.id] ??= []).push(target.getAttribute('src'))))
  .observe(document, { subtree: true, attributeFilter: ['src'] });</script></head><body>
<img id="inline" class="manacost-native-thumbnail" width="300" height="200" alt="">
${ids.map(picture).join('')}${extra}
<script>const common = { data_src: 'lazy-src', class_loading: 'lazyloading', class_loaded: 'lazyloaded', threshold: 300 };
window.lazyLoadOptions = [{ ...common, elements_selector: 'img[data-lazy-src],.rocket-lazyload,iframe[data-lazy-src]' }, { ...common, elements_selector: '.rocket-lazyload' }];
window.addEventListener('LazyLoad::Initialized', ({ detail }) => new MutationObserver(() => detail.instance.update()).observe(document.body, { childList: true, subtree: true }));</script>
<script>document.getElementById('inline').src = "${plate}"; /* A picture inside the page, not decoded yet. */
${js}</script><script src="/lazyload.js" async></script></body></html>`;
const feed = Array.from({ length: 30 }, (_, at) => `p${at}`);

const server = createServer((request, response) => {
  if (request.url === '/') return response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' }).end(page(names));
  if (request.url === '/feed') return response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' }).end(page(feed, '<div id="ads" style="display:none"></div>'));
  if (request.url === '/lazyload.js') return response.writeHead(200, { 'content-type': 'text/javascript' }).end(lazyload);
  if (!/^\/p\d+\.svg$/.test(request.url)) return response.writeHead(404).end();
  return response.writeHead(200, { 'content-type': 'image/svg+xml', 'cache-control': 'no-store' }).end('<svg xmlns="http://www.w3.org/2000/svg" width="600" height="400"><rect width="100%" height="100%" fill="#7a5"/></svg>');
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));

try {
  for (const engine of process.argv.length > 2 ? process.argv.slice(2) : ['chromium']) {
    const browser = await launchFixtureBrowser({ engine });
    const tab = await browser.newPage({ viewport: { width: 390, height: 800 } });
    const errors = [];
    tab.on('pageerror', error => errors.push(error.message));
    const loaded = id => tab.waitForFunction(name => document.getElementById(name).classList.contains('lazyloaded'), id, { timeout: 10000 });
    await tab.goto(`http://127.0.0.1:${server.address().port}/`, { waitUntil: 'load' });
    await loaded('p1');
    await tab.waitForTimeout(300);
    assert.equal(await tab.evaluate(() => sources.p2), undefined, `${engine}: WP Rocket keeps its distance on the first screen`);
    await tab.evaluate(() => scrollTo(0, 60));
    await loaded('p2');
    for (const id of ['p6-lost', 'p11', 'p6-lost', 'p0', 'p6-lost', 'p11', 'p0']) {
      await tab.evaluate(name => document.getElementById(name).scrollIntoView(), id);
      await tab.waitForTimeout(250);
    }
    const { inline, ...started } = await tab.evaluate(() => sources);
    assert.deepEqual(started, Object.fromEntries(names.map(name => [name, [`/${name}.svg`]])), `${engine}: every picture starts once, however the reader scrolls`);
    assert.equal(await tab.locator('[data-hs-skeleton]').count(), 0, `${engine}: no picture stays a skeleton`);

    // Something is inserted, as ads and players are, in the very frame in which a picture comes within 1000 px.
    // Firefox and WebKit then still tell WP Rocket about a picture it has let go of, and WP Rocket would take back
    // a load that nobody starts again. Chromium does not, so tests/smooth-loading/browser.mjs checks the setting in CI.
    await tab.goto(`http://127.0.0.1:${server.address().port}/feed`, { waitUntil: 'load' });
    await loaded('p1');
    await tab.evaluate(() => new Promise(resolve => {
      const pictures = [...document.querySelectorAll('[data-lazy-src]')];
      const step = at => {
        const near = pictures.map(picture => picture.getBoundingClientRect().top - innerHeight - 1000);
        scrollBy(0, 40);
        if (at > 3 && near.some(top => top > 0 && top <= 40)) document.getElementById('ads').append(document.createElement('iframe'));
        if (scrollY + innerHeight < document.documentElement.scrollHeight - 5) requestAnimationFrame(() => step(at + 1)); else resolve();
      };
      step(0);
    }));
    await tab.waitForTimeout(1000);
    const empty = await tab.evaluate(() => [...document.querySelectorAll('[data-lazy-src]')].filter(image => image.src.startsWith('data:') || image.hasAttribute('data-hs-skeleton')).map(image => image.id));
    assert.deepEqual(empty, [], `${engine}: no picture is left empty when something is inserted during a scroll`);
    assert.deepEqual(errors, [], engine);
    await browser.close();
    console.log(`Lazy loader next to WP Rocket, ${engine}: PASS`);
  }
} finally {
  server.close();
}
