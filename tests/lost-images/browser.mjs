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
// Everything under /wp-content/uploads/ that is not listed here is lost; for «dropped» the connection breaks.
const uploads = new Map([['good.jpg', picture(600, 400)], ['kept.jpg', picture(900, 600)], ['stranger.jpg', picture(600, 900)]]);
const lost = (name, size = 'width="300" height="200"') => `<img ${size} src="/wp-content/uploads/${name}.jpg" alt="">`;
// The lazy loader leaves a plate with the address beside it until the picture comes to the screen.
const plate = 'data:image/svg+xml,%3Csvg%20xmlns=\'http://www.w3.org/2000/svg\'%20viewBox=\'0%200%20300%20200\'%3E%3C/svg%3E';

const lazy = name => `<img src="${plate}" data-lazy-src="/wp-content/uploads/${name}.jpg" width="300" height="200" alt="">`;
const slider = (id, first, second) => `<div class="td-gallery" id="tdi_${id}" data-case="${id}"><div class="td-gallery-slide-top">1 из 2</div><div class="td-doubleSlider-1">${[lost(first), lazy(second)].map(slide => `<div class="td-slide-item"><figure class="td-slide-galery-figure"><a>${slide}</a></figure></div>`).join('')}</div><div class="td-doubleSlider-2"></div></div>`;
const carousel = (id, ...names) => `<div class="su-carousel" id="su_${id}" data-case="${id}">${names.map(name => `<div class="su-carousel-slide"><a>${lost(name)}<span class="su-carousel-slide-title">Агро Шаман</span></a></div>`).join('')}<div class="su-carousel-nav">Дальше</div></div>`;
const told = (id, text) => `<figure data-case="${id}" class="wp-caption">${lost(`lost-${id}`)}<figcaption class="wp-caption-text">${text}</figcaption></figure>`;
const grid = (id, ...names) => `<div class="su-custom-gallery" data-case="${id}">${names.map(name => `<div class="su-custom-gallery-slide" style="width:90px;height:60px"><a>${lost(name)}<span class="su-custom-gallery-title">Название файла</span></a></div>`).join('')}<div class="su-clear"></div></div>`;

// The theme moves its gallery with a jQuery plugin: this one only remembers which parts were told to stop.
const theme = `<script>window.stopped = []; window.jQuery = box => ({ find: parts => ({ iosSlider: order => box.querySelectorAll(parts).forEach(part => stopped.push([order, box.dataset.case, part.className])) }) });</script>`;
const head = `<style>${css}</style><script>${readFileSync(`${plugins}hs-lost-images/lost-images.js`, 'utf8')}</script>${theme}
<link rel="stylesheet" href="/mobile-layout.css"><style>body{margin:0}img{max-width:100%;height:auto}td{border:1px solid}.td-post-featured-image img{display:block;width:100%}.td-module-thumb{width:356px}.gallery-item{position:relative}.gallery-caption{position:absolute;bottom:0}</style>`;
const cover = (id, name, width, height) => `<div class="td-post-template-3"><div class="td-post-featured-image" data-case="${id}"><img class="entry-thumb" src="/wp-content/uploads/${name}.jpg" width="${width}" height="${height}" alt=""></div></div>`;
const article = foreign => `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Старая статья</title>${head}</head><body class="single-post">
${cover('cover', 'lost-cover', 1200, 600)}${cover('tall', 'lost-tall', 878, 1171)}${cover('stranger', 'stranger', 1200, 600)}
<div class="td-post-content">
<p data-case="known"><br><a><img class="hs-lost" width="300" height="200"></a></p>
<p data-case="alone">${lost('lost-alone')}</p>
<p data-case="linked"><strong><a href="/wp-content/uploads/lost-linked.jpg">${lost('lost-linked')}</a></strong><br>&nbsp;</p>
<p data-case="beside">Текст рядом ${lost('lost-beside')} остаётся.</p>
<figure data-case="figure" class="wp-caption">${lost('lost-figure')}<figcaption>Важные карты, которых лишился Чернокнижник весной 2018 года</figcaption></figure>
<div data-case="caption" class="wp-caption" id="attachment_77">${lost('lost-caption')}<p class="wp-caption-text">Подпись редактора</p></div>
<div class="su-spoiler"><div class="su-spoiler-content"><figure data-case="code" class="wp-caption hs-caption-over" id="attachment_78"><a>${lost('lost-code', 'class="hs-img-full" width="300" height="200"')}</a><figcaption class="wp-caption-text">AAECAZ8FApG8ArnBAg7TvALbA+PLAtOqArPBArEIncICpwWnCNmuAqgF+NICAA==</figcaption></figure></div></div>
${told('sentence', 'Рада, что эту колоду ослабили!')}${told('quote', '«Рада, что эту колоду ослабили!»')}${told('address', 'https://example.org/status/1071')}${told('story', 'Пример расстановки провокаций вокруг существ, которые бьют сразу по всему столу')}
<div class="gallery"><figure class="gallery-item" data-case="column"><div class="gallery-icon"><a>${lost('lost-column')}</a></div><figcaption class="wp-caption-text gallery-caption">Колода была сильна, пока её не ослабили.</figcaption></figure></div>
<figure data-case="figure-text">${lost('lost-figure-text')}<div>Состав колоды</div><figcaption>Колода недели</figcaption></figure>
<figure data-case="figure-pair">${lost('lost-pair')}${lost('good', 'class="pair" width="60" height="40"')}<figcaption>Две картинки</figcaption></figure>
<p data-case="picture"><picture><source srcset="/wp-content/uploads/lost-wide.jpg" media="(min-width: 1px)">${lost('lost-narrow-300x200')}</picture></p>
<p data-case="picture-same"><picture><source srcset="/wp-content/uploads/lost-same.jpg">${lost('lost-same')}</picture></p>
<p data-case="target"><span id="cards">${lost('lost-target')}</span></p>
<div class="su-note" data-case="note"><div class="su-note-inner">${lost('lost-note')}</div></div>
<p data-case="anchor-box"><a name="deck">${lost('lost-anchor')}</a></p>
<table data-case="rows"><tbody><tr data-case="row-empty"><td>${lost('lost-left')}</td><td>${lost('lost-right')}</td></tr><tr data-case="row-kept"><td data-case="cell">${lost('lost-cell')}</td><td>Текст строки</td></tr></tbody></table>
<table data-case="tall-cell"><tbody><tr><td rowspan="2" data-case="hero">Герой</td><td>Первая строка</td></tr><tr data-case="row-tall"><td>${lost('lost-tall-row')}</td></tr><tr><td data-case="below">Следующий</td><td>Третья строка</td></tr></tbody></table>
<div class="su-spoiler"><div class="su-spoiler-title">Колода</div><div class="su-spoiler-content" data-case="spoiler"><p>${lost('lost-deck')}</p></div></div>
<div class="su-tabs-pane" data-case="tab"><p>${lost('lost-tab')}</p><p>Текст вкладки</p></div>
<p data-case="copy">${lost('kept-300x200')}</p>
<p data-case="sizes"><img src="/wp-content/uploads/good.jpg" srcset="/wp-content/uploads/lost-size-300x200.jpg 300w, /wp-content/uploads/good.jpg 9000w" sizes="100px" width="300" height="200" alt=""></p>
<p data-case="busy">${lost('busy')}</p>
<p data-case="dropped">${lost('dropped')}</p>
<p data-case="foreign"><img src="${foreign}/wp-content/uploads/lost-foreign.jpg" width="300" height="200" alt=""></p>
${['404', '410', '403', '503', 'live', 'drop'].map(id => `<p data-case="remote-${id}"><img crossorigin="anonymous" src="${foreign}/remote-${id}-300x200.jpg" width="300" height="200" alt="Архив"></p>`).join('')}
<div class="su-carousel" data-case="mixed">${lost('lost-local')}<img src="${plate}" data-lazy-src="${foreign}/remote-lazy.jpg" width="300" height="200" alt="Позже"></div>
<picture data-case="mixed-picture"><source srcset="/wp-content/uploads/lost-primary.jpg"><img src="${foreign}/remote-other.jpg" width="300" height="200" alt="Другая версия"></picture>
<div class="code-block" data-case="ad"><a href="/ad-go/banner/">${lost('lost-banner')}</a></div>
<p data-case="lazy">${lazy('lost-lazy')}</p>
<div class="su-note" data-case="slider-note"><div class="su-note-inner">${slider('slider', 'lost-slide-1', 'lost-slide-2')}</div></div>
${slider('slider-kept', 'lost-slide-3', 'good')}
${carousel('carousel', 'lost-slide-4', 'good')}${carousel('carousel-lost', 'lost-slide-5', 'lost-slide-6')}
${grid('grid', 'lost-tile-1', 'lost-tile-2')}${grid('grid-kept', 'lost-tile-3', 'good')}
<p data-case="late"><img width="300" height="200" alt=""></p>
<p data-case="own">${lost('lost-own', 'class="own" width="300" height="200"')}</p><script>document.querySelector('.own').addEventListener('error', event => { event.target.src = '/wp-content/uploads/good.jpg'; }, { once: true });</script>
<p data-case="good">${lost('good')}</p>
</div>
<div class="td-module-thumb" data-case="thumb"><a href="#card">${lost('lost-thumb-356x220', 'class="entry-thumb" width="356" height="220"')}</a></div>
</body></html>`;

let asked = [], loads = {}, online = false, remote = [];
const server = createServer((request, response) => {
  const name = request.url.replace('/wp-content/uploads/', '');
  // One request per connection: WebKit repeats a broken one on another open connection and would lose the requests there.
  const send = (status, type, body) => { response.writeHead(status, { 'content-type': type, 'cache-control': 'no-store', connection: 'close' }); response.end(body); };
  if (request.headers.host.startsWith('localhost:')) {
    remote.push(`${request.method} ${request.url}`);
    if (name.startsWith('/remote-')) {
      response.setHeader('Access-Control-Allow-Origin', '*');
      response.setHeader('Timing-Allow-Origin', '*');
      if (name.startsWith('/remote-live-')) return send(200, 'image/svg+xml', picture(300, 200));
      if (name.startsWith('/remote-drop-')) return request.socket.destroy();
      return send(Number(name.split('-')[1]) || 404, 'text/plain', 'no picture');
    }
  }
  if (request.url === '/article/') return send(200, 'text/html; charset=utf-8', article(`http://localhost:${server.address().port}`));
  if (request.url === '/mobile-layout.css') return send(200, 'text/css', readFileSync(`${plugins}manacost-mobile-layout/mobile-layout.css`));
  if (request.url === '/art/online') online = true;
  if (request.url.startsWith('/art/')) return send(200, 'image/svg+xml', picture(1676, 600));
  if (name !== request.url && request.method === 'HEAD') asked.push(name);
  if (name !== request.url && request.method === 'GET') loads[name] = (loads[name] || 0) + 1;
  if (name === 'dropped.jpg' || (name === 'lost-late.jpg' && !online)) return request.socket.destroy();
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
      remote = [];
      loads = {};
      online = false;
      const page = await browser.newPage({ viewport: { width, height: 900 } });
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.goto(`${origin}/article/`, { waitUntil: 'load' });
      // As the lazy loader does it: the address arrives long after the page.
      await page.evaluate(() => { const image = document.querySelector('[data-case=lazy] img'); image.src = image.dataset.lazySrc; });
      // A long article: a load the loader broke off, hundreds of other files, and the same file asked for once more.
      await page.evaluate(async () => {
        const image = document.querySelector('[data-case=late] img');
        const load = () => new Promise(resolve => { image.onerror = resolve; image.src = '/wp-content/uploads/lost-late.jpg'; });
        await load();
        for (let file = 0; file < 260; file += 20) await Promise.all(Array.from({ length: 20 }, (_, index) => fetch(`/art/${file + index}`).then(answer => answer.text())));
        await fetch('/art/online').then(answer => answer.text());
        await load();
      });
      await page.waitForFunction(() => document.querySelector('[data-case=lazy]').matches('.hs-lost') && document.querySelector('[data-case=thumb] img').matches('.hs-lost-thumb')
        && document.querySelector('[data-case=late]').matches('.hs-lost') && document.querySelector('[data-case=slider-note]').matches('.hs-lost')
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
          left: ['hero', 'below'].map(id => find(id).getBoundingClientRect().x), pair: document.querySelector('.pair').getBoundingClientRect().height,
          slides: [...find('slider-kept').querySelectorAll('img')].map(img => [img.naturalWidth, img.getBoundingClientRect().height > 0]),
          carousel: [...find('carousel').querySelectorAll('.su-carousel-slide span')].map(title => title.getBoundingClientRect().height > 0),
          stopped, told: ['sentence', 'quote', 'address', 'story', 'code'].map(id => find(id, ' figcaption').getBoundingClientRect().height > 0), over: find('code').matches('.hs-caption-over'),
          tiles: [...find('grid-kept').querySelectorAll('.su-custom-gallery-slide')].map(tile => tile.getBoundingClientRect().height),
          targets: ['[name="deck"]', '#cards'].every(target => !document.querySelector(target).closest('.hs-lost')), overflow: document.documentElement.scrollWidth - innerWidth };
      });
      const { boxes, images } = seen;
      const say = value => `${where}: ${JSON.stringify(value)}`;

      for (const id of ['known', 'alone', 'linked', 'figure', 'caption', 'picture', 'picture-same', 'note', 'row-empty', 'lazy', 'slider-note', 'carousel-lost', 'grid', 'late']) assert.equal(boxes[id].height, 0, `${id} leaves with its picture, ${say(boxes[id])}`);
      for (const id of ['beside', 'anchor-box', 'target', 'figure-text', 'figure-pair', 'row-tall', 'cell', 'tab']) assert.equal(images[id].height, 0, `the picture in ${id} is hidden, ${say(images[id])}`);
      for (const id of ['beside', 'column', 'figure-text', 'row-kept', 'cell', 'tab']) assert.ok(boxes[id].height > 0 && boxes[id].width > 0, `${id} stays: it holds text or keeps the table straight, ${say(boxes[id])}`);
      assert.ok(seen.pair > 30, `the second picture of a figure stays, ${say(seen.pair)}`);
      assert.equal(seen.left[0], seen.left[1], `the row below a tall cell keeps its columns, ${say(seen.left)}`);
      assert.deepEqual([seen.slides[1], boxes['slider-kept'].height > 0], [[600, true], true], `a slider shows the pictures it still has, ${say(seen.slides)}`);
      assert.deepEqual(seen.stopped, [['destroy', 'slider', 'td-doubleSlider-1'], ['destroy', 'slider', 'td-doubleSlider-2']], `a hidden gallery stops waiting for the arrow keys, one with a picture does not, ${say(seen.stopped)}`);
      assert.deepEqual(seen.carousel, [false, true], `a lost slide leaves with its title, ${say(seen.carousel)}`);
      assert.deepEqual([seen.told, seen.over], [[true, true, true, true, true], false], `a sentence, an address, a long text and the code of a deck stay readable without the picture, ${say([seen.told, seen.over])}`);
      assert.deepEqual(seen.tiles, [0, 60], `a gallery closes up around a lost picture, ${say(seen.tiles)}`);
      assert.ok(seen.targets, `${where}: a link from the contents still has its target`);
      assert.deepEqual(seen.notes, [['spoiler', 'Картинка не сохранилась', true]], `only an emptied spoiler explains itself, ${say(seen.notes)}`);

      assert.ok(images.copy.loaded && images.copy.src === '/wp-content/uploads/kept.jpg', `a lost small copy gives way to the original, ${say(images.copy)}`);
      assert.ok(images.sizes.loaded && images.sizes.src === '/wp-content/uploads/good.jpg', `a lost srcset size gives way to src, ${say(images.sizes)}`);
      for (const id of ['busy', 'dropped', 'foreign', 'ad']) assert.ok(!images[id].look && images[id].display !== 'none' && boxes[id].height > 0, `${id} is not a lost picture of ours, ${say([images[id], boxes[id]])}`);
      for (const code of [404, 410]) {
        const status = await page.locator(`[data-case=remote-${code}] img`).evaluate(img => performance.getEntriesByName(img.src, 'resource').at(-1)?.responseStatus);
        if (engine === 'chromium') assert.equal(status, code, 'the fixture exposes a definite status to Chromium');
        assert.equal(boxes[`remote-${code}`].height === 0, status === code, `only a visible HTTP ${code} confirms a lost external file, ${where}`);
      }
      for (const id of ['remote-403', 'remote-503', 'remote-live', 'remote-drop', 'mixed']) assert.ok(boxes[id].height > 0, `${id} stays, ${where}`);
      assert.ok(images['remote-live'].loaded, where);
      const restored = await page.locator('[data-case=remote-404] img').evaluate(async img => {
        await new Promise((resolve, reject) => {
          img.onload = resolve;
          img.onerror = reject;
          img.src = '/wp-content/uploads/good.jpg';
        });
        return img.getBoundingClientRect().height > 0;
      });
      assert.ok(restored, `a later replacement for a remote file is visible, ${where}`);
      assert.deepEqual(remote.filter(call => !/^GET \/(remote-(404|410|403|503|live|drop)-300x200|wp-content\/uploads\/lost-foreign)\.jpg$/.test(call)), [],
        `no probing, original-size retry or forced lazy loads against other hosts, ${where}`);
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
      // The late file broke off on purpose: it is asked for as many times as it is needed.
      asked = asked.filter(name => name !== 'lost-late.jpg');
      delete loads['lost-late.jpg'];
      assert.equal(new Set(asked).size, asked.length, `one question per file, ${say(asked)}`);
      if (engine !== 'webkit') assert.deepEqual(asked, [], `the browser already knows the answer, ${say(asked)}`);
      // Twice is WebKit itself: it looks a picture up in advance and then loads it.
      const often = Object.entries(loads).filter(([name, times]) => name.startsWith('lost-') && times > 2);
      assert.deepEqual(often, [], `a lost file is not asked for again and again, ${say(often)}`);
      await page.close();
    }
    await browser.close();
  }
  console.log('Lost pictures: hidden text pictures, covers, thumbnails, surviving copies, notes and untouched ads: PASS');
} finally {
  server.close();
}
