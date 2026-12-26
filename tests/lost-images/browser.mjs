// What a reader sees when the file of a picture is gone: three engines, no WordPress.
// The Playwright image has no PHP, so the rules are cut out of the plugin; tests/test_lost_images.py runs the plugin itself.
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const root = fileURLToPath(new URL('../../', import.meta.url));
const plugins = `${root}wordpress/mu-plugins/`;
const [, rules] = readFileSync(`${plugins}hs-lost-images.php`, 'utf8').match(/<style id="hs-lost-images-css">([\s\S]*?)<\/style>/);
const css = rules.replace(/<\?php echo esc_url\( \$art \. '([\w.]+)' \); \?>/g, '/art/$1');
assert.ok(!css.includes('<?'), 'every rule is known to this check');

const picture = (width, height) => `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><rect width="100%" height="100%" fill="#7a5"/></svg>`;
// Everything under /wp-content/uploads/ that is not listed here is lost.
const uploads = new Map([['good.jpg', picture(600, 400)], ['kept.jpg', picture(900, 600)], ['stranger.jpg', picture(600, 900)]]);
const lost = (name, size = 'width="300" height="200"') => `<img ${size} src="/wp-content/uploads/${name}.jpg" alt="">`;
const plate = 'data:image/svg+xml,%3Csvg%20xmlns=\'http://www.w3.org/2000/svg\'%20viewBox=\'0%200%20300%20200\'%3E%3C/svg%3E';

const head = `<style>${css}</style><script>${readFileSync(`${plugins}hs-lost-images/lost-images.js`, 'utf8')}</script>
<link rel="stylesheet" href="/mobile-layout.css"><style>body{margin:0}img{max-width:100%;height:auto}td{border:1px solid}.td-post-featured-image img{display:block;width:100%}.td-module-thumb{width:356px}</style>`;
const cover = (id, name, width, height) => `<div class="td-post-template-3"><div class="td-post-featured-image" data-case="${id}"><img class="entry-thumb" src="/wp-content/uploads/${name}.jpg" width="${width}" height="${height}" alt=""></div></div>`;
const article = foreign => `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Старая статья</title>${head}</head><body class="single-post">
${cover('cover', 'lost-cover', 1200, 600)}${cover('tall', 'lost-tall', 878, 1171)}${cover('stranger', 'stranger', 1200, 600)}
<div class="td-post-content">
<p data-case="alone">${lost('lost-alone')}</p>
<p data-case="linked"><strong><a href="/wp-content/uploads/lost-linked.jpg">${lost('lost-linked')}</a></strong><br>&nbsp;</p>
<p data-case="beside">Текст рядом ${lost('lost-beside')} остаётся.</p>
<figure data-case="figure" class="wp-caption">${lost('lost-figure')}<figcaption>Подпись к пропавшей картинке</figcaption></figure>
<div class="su-note" data-case="note"><div class="su-note-inner">${lost('lost-note')}</div></div>
<p data-case="anchor-box"><a name="deck">${lost('lost-anchor')}</a></p>
<table data-case="rows"><tbody><tr data-case="row-empty"><td>${lost('lost-left')}</td><td>${lost('lost-right')}</td></tr><tr data-case="row-kept"><td data-case="cell">${lost('lost-cell')}</td><td>Текст строки</td></tr></tbody></table>
<div class="su-spoiler"><div class="su-spoiler-title">Колода</div><div class="su-spoiler-content" data-case="spoiler"><p>${lost('lost-deck')}</p></div></div>
<div class="su-tabs-pane" data-case="tab"><p>${lost('lost-tab')}</p><p>Текст вкладки</p></div>
<p data-case="copy">${lost('kept-300x200')}</p>
<p data-case="sizes"><img src="/wp-content/uploads/good.jpg" srcset="/wp-content/uploads/lost-size-300x200.jpg 300w, /wp-content/uploads/good.jpg 9000w" sizes="100px" width="300" height="200" alt=""></p>
<p data-case="busy">${lost('busy')}</p>
<p data-case="foreign"><img src="${foreign}/wp-content/uploads/lost-foreign.jpg" width="300" height="200" alt=""></p>
<div class="code-block" data-case="ad"><a href="/ad-go/banner/">${lost('lost-banner')}</a></div>
<p data-case="lazy"><img src="${plate}" data-lazy-src="/wp-content/uploads/lost-lazy.jpg" width="300" height="200" alt=""></p>
<p data-case="own">${lost('lost-own', 'class="own" width="300" height="200"')}</p><script>document.querySelector('.own').addEventListener('error', event => { event.target.src = '/wp-content/uploads/good.jpg'; }, { once: true });</script>
<p data-case="good">${lost('good')}</p>
</div>
<div class="td-module-thumb" data-case="thumb"><a href="#card">${lost('lost-thumb-356x220', 'class="entry-thumb" width="356" height="220"')}</a></div>
</body></html>`;

let asked = [];
const server = createServer((request, response) => {
  const name = request.url.replace('/wp-content/uploads/', '');
  const send = (status, type, body) => { response.writeHead(status, { 'content-type': type, 'cache-control': 'no-store' }); response.end(body); };
  if (request.url === '/article/') return send(200, 'text/html; charset=utf-8', article(`http://localhost:${server.address().port}`));
  if (request.url === '/mobile-layout.css') return send(200, 'text/css', readFileSync(`${plugins}manacost-mobile-layout/mobile-layout.css`));
  if (request.url.startsWith('/art/')) return send(200, 'image/svg+xml', picture(1676, 600));
  if (name !== request.url && request.method === 'HEAD') asked.push(name);
  if (uploads.has(name)) return send(200, 'image/svg+xml', uploads.get(name));
  return send(name === 'busy.jpg' ? 503 : 404, 'text/plain', 'no picture');
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;

try {
  for (const engine of (process.env.LOST_IMAGES_ENGINES || 'chromium firefox webkit').split(' ')) {
    const browser = await launchFixtureBrowser({ headless: true, engine });
    for (const width of [1440, 768, 390]) {
      const where = `${engine} ${width}px`;
      asked = [];
      const page = await browser.newPage({ viewport: { width, height: 900 } });
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.goto(`${origin}/article/`, { waitUntil: 'load' });
      // As the lazy loader does it: the address arrives long after the page.
      await page.evaluate(() => { const image = document.querySelector('[data-case=lazy] img'); image.src = image.dataset.lazySrc; });
      await page.waitForFunction(() => document.querySelector('[data-case=lazy]').matches('.hs-lost') && document.querySelector('[data-case=thumb] img').matches('.hs-lost-thumb')
        && document.querySelector('[data-case=tall] img').matches('.hs-lost-cover') && document.querySelector('[data-case=copy] img').naturalWidth === 900, null, { timeout: 15000 })
        .catch(() => assert.fail(`${where}: lost pictures are still on the page`));
      await page.waitForLoadState('networkidle');

      const seen = await page.evaluate(() => {
        const find = (id, inside = '') => document.querySelector(`[data-case="${id}"]${inside}`);
        const box = id => { const rect = find(id).getBoundingClientRect(); return { width: rect.width, height: rect.height }; };
        const image = id => { const img = find(id, ' img'); const style = getComputedStyle(img); const rect = img.getBoundingClientRect();
          return { src: img.currentSrc.replace(location.origin, ''), loaded: img.naturalWidth > 0, look: img.className, display: style.display, width: rect.width, height: rect.height, art: style.backgroundImage }; };
        const ids = [...document.querySelectorAll('[data-case]')].map(element => element.dataset.case);
        return { boxes: Object.fromEntries(ids.map(id => [id, box(id)])), images: Object.fromEntries(ids.filter(id => find(id, ' img')).map(id => [id, image(id)])),
          notes: [...document.querySelectorAll('.hs-lost-note')].map(note => [note.parentElement.dataset.case, note.textContent, note.getBoundingClientRect().height > 0]),
          anchor: !document.querySelector('[name="deck"]').closest('.hs-lost'), overflow: document.documentElement.scrollWidth - innerWidth };
      });
      const { boxes, images } = seen;
      const say = value => `${where}: ${JSON.stringify(value)}`;

      for (const id of ['alone', 'linked', 'figure', 'note', 'row-empty', 'lazy']) assert.equal(boxes[id].height, 0, `${id} leaves with its picture, ${say(boxes[id])}`);
      for (const id of ['beside', 'anchor-box', 'cell', 'tab']) assert.equal(images[id].height, 0, `the picture in ${id} is hidden, ${say(images[id])}`);
      for (const id of ['beside', 'row-kept', 'cell', 'tab']) assert.ok(boxes[id].height > 0 && boxes[id].width > 0, `${id} stays: it holds text or keeps the table straight, ${say(boxes[id])}`);
      assert.ok(seen.anchor, `${where}: a link from the contents still has its target`);
      assert.deepEqual(seen.notes, [['spoiler', 'Картинка не сохранилась', true]], `only an emptied spoiler explains itself, ${say(seen.notes)}`);

      assert.ok(images.copy.loaded && images.copy.src === '/wp-content/uploads/kept.jpg', `a lost small copy gives way to the original, ${say(images.copy)}`);
      assert.ok(images.sizes.loaded && images.sizes.src === '/wp-content/uploads/good.jpg', `a lost srcset size gives way to src, ${say(images.sizes)}`);
      for (const id of ['busy', 'foreign', 'ad']) assert.ok(!images[id].look && images[id].display !== 'none' && boxes[id].height > 0, `${id} is not a lost picture of ours, ${say([images[id], boxes[id]])}`);
      assert.ok(images.good.loaded && !images.good.look, say(images.good));
      assert.ok(images.own.loaded && images.own.look === 'own' && images.own.height > 0, `a component with its own substitute shows it, ${say(images.own)}`);

      // The box is the one the browser reserved for the registered size, so nothing below it moves.
      const phone = width < 768;
      assert.ok(images.cover.look.includes('hs-lost-cover') && images.cover.art.includes(phone ? '/art/838.webp' : '/art/1676.webp'), `the cover shows the art of the sections, ${say(images.cover)}`);
      assert.ok(Math.abs(images.thumb.height - images.thumb.width * 220 / 356) <= 1 && images.thumb.width > 300, `the thumbnail keeps its shape, ${say(images.thumb)}`);
      if (!phone) {
        assert.ok(Math.abs(images.cover.height - width / 2) <= 1, `the cover keeps its shape, ${say(images.cover)}`);
        assert.ok(images.tall.height <= Math.min(873, width * 0.75) + 1, `a portrait cover does not push the article off the screen, ${say(images.tall)}`);
        // Only Chromium reads width and height into attr(): elsewhere the limit above works alone.
        if (engine === 'chromium') assert.ok(Math.abs(images.stranger.height - width / 2) <= 1, `another file under the same name keeps the registered shape, ${say(images.stranger)}`);
      }
      assert.ok(seen.overflow <= 0, say(seen.overflow));
      assert.deepEqual(errors, [], where);
      assert.equal(new Set(asked).size, asked.length, `one question per file, ${say(asked)}`);
      if (engine !== 'webkit') assert.deepEqual(asked.filter(name => name !== 'busy.jpg'), [], `the browser already knows the answer, ${say(asked)}`);
      await page.close();
    }
    await browser.close();
  }
  console.log('Lost pictures: hidden text pictures, covers, thumbnails, surviving copies, notes and untouched ads: PASS');
} finally {
  server.close();
}
