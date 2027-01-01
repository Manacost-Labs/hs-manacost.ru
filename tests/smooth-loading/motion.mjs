// The change of pages and a block that opens inside one, in three engines, no WordPress.
// tests/smooth-loading/first-screen.php runs the server part on a real WordPress.
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const root = fileURLToPath(new URL('../../wordpress/mu-plugins/', import.meta.url));
const wait = readFileSync(`${root}hs-smooth-loading/first-screen.js`, 'utf8');
const unfold = readFileSync(`${root}hs-smooth-loading/unfold.js`, 'utf8');
const navigation = readFileSync(`${root}manacost-site-navigation.css`, 'utf8');

const SLOW = 500;
const spy = `addEventListener('pagereveal', () => { window.revealed = { ms: performance.now(), content: !!document.getElementById('hs-first-screen') }; });`;
const head = `<!doctype html><html lang="ru"><head><meta charset="utf-8"><script>${wait}</script><script>${spy}</script><meta name="viewport" content="width=device-width"><title>Страница</title><style>${navigation}</style></head><body><nav><a id="next" href="/slow">Дальше</a> <a id="stuck" href="/stuck">Зависла</a></nav>`;
const main = '<main><h1>Содержимое</h1><p><a id="hs-first-screen" href="/">Колода</a></p></main><p>Ниже</p></body></html>';
const list = `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Фильтры</title>
<style>body{margin:0}#panel{height:300px}#panel[hidden]{display:none}#list{height:2000px}</style></head><body><main><div><button id="toggle">Фильтры</button><div id="panel" hidden>Класс</div></div><div id="list">Колоды</div><div id="more">Ещё</div></main><footer id="footer">Подвал</footer>
<script>${unfold}</script></body></html>`;

const held = [];
const server = createServer((request, response) => {
  const url = request.url;
  if (!['/', '/slow', '/stuck', '/list'].includes(url)) return response.writeHead(404).end();
  response.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-store' });
  if (url === '/list') return response.end(list);
  if (url === '/') return response.end(head + main);
  // The menu arrives, the content is late. The filler makes an engine draw what it has.
  response.write(`${head}<!-- ${'x'.repeat(8192)} -->`);
  if (url === '/slow') return setTimeout(() => response.end(main), SLOW);
  return held.push(response);
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
const revealed = tab => tab.waitForFunction(() => window.revealed).then(value => value.jsonValue());

try {
  for (const engine of ['chromium', 'firefox', 'webkit']) {
    const browser = await launchFixtureBrowser({ engine });
    const errors = [];
    const open = async (reducedMotion, path) => {
      const tab = await browser.newPage({ viewport: { width: 390, height: 844 }, reducedMotion });
      tab.on('pageerror', error => errors.push(String(error)));
      await tab.goto(origin + path, { waitUntil: 'commit' });
      return tab;
    };

    // From page to page. The wait is a feature of Chromium; the others must simply go on working.
    const reader = await open('no-preference', '/');
    await reader.locator('#next').click();
    await reader.waitForURL('**/slow');
    await reader.locator('h1').waitFor();
    if (engine === 'chromium') {
      assert.equal((await revealed(reader)).content, true, 'the old page stays until the first screen of the new one is there');
      await reader.reload({ waitUntil: 'commit' });
      assert.equal((await revealed(reader)).content, false, 'a reload waits for nothing');
      await reader.goto(`${origin}/`);
      await reader.locator('#stuck').click();
      await reader.waitForURL('**/stuck', { waitUntil: 'commit' });
      const late = await revealed(reader);
      assert.equal(late.content, false);
      assert.ok(late.ms > 700 && late.ms < 2500, `a page that hangs is shown after a second: ${late.ms}`);

      const visitor = await open('no-preference', '/slow');
      const first = await revealed(visitor);
      assert.deepEqual([first.content, first.ms < SLOW], [false, true], `a first visit waits for nothing: ${first.ms}`);
      // A page that the browser opens ahead has no page before it yet.
      const ahead = await browser.newPage();
      await ahead.addInitScript(() => Object.defineProperty(document, 'prerendering', { value: true }));
      await ahead.goto(`${origin}/slow`, { waitUntil: 'commit' });
      assert.equal((await revealed(ahead)).content, true, 'a page opened ahead waits too');
      const calm = await open('reduce', '/');
      await calm.locator('#next').click();
      await calm.waitForURL('**/slow', { waitUntil: 'commit' });
      assert.equal((await revealed(calm)).content, false, 'nothing fades with reduced motion, so nothing waits');
      await Promise.all([visitor.close(), ahead.close(), calm.close()]);
    }
    held.splice(0).forEach(response => response.end());
    await reader.close();

    // A block that opens: the list below starts where it was and ends where it belongs.
    for (const reducedMotion of ['no-preference', 'reduce']) {
      const tab = await open(reducedMotion, '/list');
      const press = () => tab.evaluate(() => {
        const at = id => document.getElementById(id).getBoundingClientRect().top;
        const panel = document.getElementById('panel');
        const before = at('list');
        hsUnfold([panel], () => { panel.hidden = !panel.hidden; });
        const moving = document.getAnimations();
        moving.forEach(animation => { animation.pause(); animation.currentTime = 0; });
        const start = [at('list'), at('more') - at('list'), getComputedStyle(panel).opacity];
        moving.forEach(animation => animation.finish());
        return { before, start, end: at('list'), ids: moving.map(animation => animation.effect.target.id).sort() };
      });
      const opened = await press();
      const closed = await press();
      assert.equal(opened.end - opened.before, 300, `${engine}: the block takes its place`);
      assert.equal(closed.end, opened.before);
      if (reducedMotion === 'reduce') {
        assert.deepEqual([opened.ids, closed.ids], [[], []], `${engine}: nothing moves with reduced motion`);
      } else {
        assert.deepEqual(opened.ids, ['list', 'more', 'panel'], `${engine}: the page after the content stays still`);
        assert.deepEqual(opened.start, [opened.before, 2000, '0'], `${engine}: the list does not jump, the block fades in`);
        assert.deepEqual([closed.ids, closed.start[0]], [['list', 'more'], closed.before], `${engine}: and back`);
      }
      // A second tap while the list is still on its way: it turns back from where it is seen.
      const turn = await tab.evaluate(() => {
        const at = () => document.getElementById('list').getBoundingClientRect().top;
        const panel = document.getElementById('panel');
        const toggle = () => hsUnfold([panel], () => { panel.hidden = !panel.hidden; });
        const hold = ms => document.getAnimations().forEach(animation => { animation.pause(); animation.currentTime = ms; });
        const home = at();
        toggle();
        hold(40);
        const seen = at();
        toggle();
        hold(0);
        const turned = at();
        document.getAnimations().forEach(animation => animation.finish());
        return { home, seen, turned, end: at() };
      });
      assert.equal(turn.end, turn.home);
      if (reducedMotion !== 'reduce') {
        assert.ok(turn.seen > turn.home && turn.seen < turn.home + 300, `${engine}: caught on its way: ${turn.seen}`);
        assert.ok(Math.abs(turn.turned - turn.seen) < 1, `${engine}: a quick second tap does not throw the list: ${turn.seen} -> ${turn.turned}`);
      }
      await tab.close();
    }
    assert.deepEqual(errors, [], `${engine}: no script errors`);
    await browser.close();
  }
  console.log('Motion: a page changes into a finished one, a hanging page, a first visit, reduced motion, an opening block: PASS');
} finally {
  held.splice(0).forEach(response => response.end());
  server.close();
  server.closeAllConnections();
}
