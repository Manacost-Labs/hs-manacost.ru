import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { fileURLToPath } from 'node:url';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

// The shipped PHP row, styles and script at the end of an article. Only the Reader service is a stand-in;
// its rules live in services/reader/test/reader-article-reactions-http.test.js.
const root = process.env.READER_UI_SOURCE_ROOT || fileURLToPath(new URL('../../', import.meta.url));
const plugin = `${root}/wordpress/mu-plugins/hs-manacost-reader`;
const php = "define('ABSPATH','/'); function esc_attr($v){return htmlspecialchars($v,ENT_QUOTES,'UTF-8');} require $argv[1]; echo hs_reader_article_reactions_shell(7);";
const shell = execFileSync('php', ['-r', php, `${plugin}/article-reactions.php`], { encoding: 'utf8' });
const read = path => readFileSync(`${root}/${path}`);
const assets = new Map([
  ['/theme.css', ['text/css', read('wordpress/themes/Newspaper_new/style.css')]],
  ['/dark.css', ['text/css', read('wordpress/mu-plugins/manacost-color-scheme/dark.css')]],
  ...['ui.css', 'reactions.css', 'bootstrap.js', 'reactions.js', 'emoji-2de97932.webp'].map(name => [`/${name}`,
    [{ css: 'text/css', js: 'text/javascript', webp: 'image/webp' }[name.split('.')[1]], readFileSync(`${plugin}/${name}`)]]),
]);
const kinds = ['like', 'thanks', 'fire', 'laugh', 'wow', 'sad', 'angry', 'dislike'];
const row = (counts, selected = null) => ({ reactions: kinds.map((kind, index) => ({ kind, count: counts[index], selected: kind === selected })) });
let state, status, session, held, hold, reads, writes, bootstraps;
const reset = () => { state = row([128, 41, 17, 1240, 3, 0, 9, 12400]); status = 200; session = null; held = []; hold = false; reads = 0; writes = []; bootstraps = 0; };
reset();
const json = (response, code, value) => { response.writeHead(code, { 'content-type': 'application/json', 'cache-control': 'no-store' }); response.end(JSON.stringify(value)); };
function vote(kind) {
  state = { reactions: state.reactions.map(value => ({ kind: value.kind, count: value.count - Number(value.selected) + Number(value.kind === kind), selected: value.kind === kind })) };
  return state;
}
const server = createServer(async (request, response) => {
  const url = new URL(request.url, 'http://fixture');
  const asset = assets.get(url.pathname);
  if (asset) { response.writeHead(200, { 'content-type': asset[0] }); response.end(asset[1]); return; }
  if (url.pathname === '/') {
    response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
    response.end(`<!doctype html><html lang=ru${url.search === '?dark' ? ' data-hs-theme=dark' : ''}><meta charset=utf-8><meta name=viewport content="width=device-width"><link rel=stylesheet href=/theme.css><link rel=stylesheet href=/ui.css><link rel=stylesheet href=/reactions.css>${url.search === '?dark' ? '<link rel=stylesheet href=/dark.css>' : ''}<body><main style="max-width:696px;margin:auto;padding:20px"><div class="td-post-content tagdiv-type"><p style="height:${url.search === '?far' ? 3000 : 20}px">Текст статьи</p>${shell}<p data-after>После статьи</p></div></main><script src=/bootstrap.js></script><script src=/reactions.js></script>`);
    return;
  }
  if (url.pathname === '/reader-api/v1/bootstrap') { bootstraps++; json(response, session ? 200 : 401, session ? { csrfToken: session } : { error: 'not_authenticated' }); return; }
  if (url.pathname === '/reader-api/v1/threads/7/reactions' && request.method === 'GET') { reads++; if (hold) held.push(response); else json(response, status, status === 200 ? state : {}); return; }
  if (url.pathname === '/reader-api/v1/threads/7/reactions' && request.method === 'PUT') {
    let text = ''; for await (const chunk of request) text += chunk;
    const { reaction } = JSON.parse(text);
    writes.push([reaction, request.headers['x-reader-csrf'], request.headers['x-reader-reaction']]);
    if (hold) { held.push({ response, reaction }); return; }
    const code = typeof status === 'function' ? status(request) : status;
    json(response, code, code === 200 ? vote(reaction) : { error: 'refused' }); return;
  }
  response.writeHead(url.pathname === '/favicon.ico' ? 204 : 404); response.end();
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
let browser;
try {
  browser = await launchFixtureBrowser({ headless: true, ...(process.env.READER_TEST_CHROMIUM ? { executablePath: process.env.READER_TEST_CHROMIUM } : {}) });
  const page = await browser.newPage(); page.setDefaultTimeout(4000);
  const errors = []; page.on('pageerror', error => errors.push(error.message));
  const group = page.getByRole('complementary', { name: 'Реакции на статью' });
  const names = () => group.getByRole('button').evaluateAll(nodes => nodes.map(node => node.getAttribute('aria-label') + (node.getAttribute('aria-pressed') === 'true' ? ' *' : '')));
  const until = async (check, label) => { for (let wait = 0; wait < 300; wait++) { if (await check()) return; await page.waitForTimeout(10); } assert.fail(label); };
  const open = async (search = '') => { await page.goto(origin + '/' + search); if (search !== '?far') await group.getByRole('button', { name: 'Нравится: 128' }).waitFor(); };
  const button = name => group.getByRole('button', { name });

  for (const width of [320, 390, 768, 1280]) for (const theme of ['', '?dark']) {
    await page.setViewportSize({ width, height: 700 });
    hold = true; await page.goto(origin + '/' + theme); await until(() => held.length, 'counts were not asked');
    const place = () => page.locator('[data-after]').evaluate(node => node.getBoundingClientRect().top);
    const before = await place();
    hold = false; json(held.pop(), 200, state); await button('Нравится: 128').waitFor();
    assert.equal(await place(), before, `the counts move nothing at ${width}px`);
    assert.deepEqual(await group.locator('.mc-article-reactions__count').allInnerTexts(), ['128', '41', '17', '1,2К', '3', '', '9', '12К']);
    await button('Огонь: 17').click(); await button('Огонь: 18').waitFor();
    await until(() => writes.length, 'the choice was not sent');
    // The picture that has just been pressed jumps over the edge of its button for a moment.
    await group.evaluate(node => Promise.all(node.getAnimations({ subtree: true }).map(animation => animation.finished)));
    const boxes = await group.getByRole('button').evaluateAll(nodes => nodes.map(node => {
      const box = node.getBoundingClientRect(), style = getComputedStyle(node);
      return { top: box.top, width: Math.round(box.width), height: box.height, fits: node.scrollWidth <= node.clientWidth && node.lastElementChild.getBoundingClientRect().height < 20 && node.lastElementChild.getBoundingClientRect().right <= box.right, color: style.color, background: style.backgroundColor };
    }));
    const columns = width === 1280 || width === 768 ? 8 : 4;
    assert.ok(boxes.every((box, index) => box.top === boxes[index - index % columns].top && Math.abs(box.width - boxes[0].width) <= 1 && box.width >= 44 && box.height >= 52 && box.fits), `equal buttons, ${columns} in a row at ${width}px: ${JSON.stringify(boxes)}`);
    const light = color => color.match(/[\d.]+/g).slice(0, 3).map(Number).map(value => value / 255).map(value => value <= .04045 ? value / 12.92 : ((value + .055) / 1.055) ** 2.4)
      .reduce((sum, value, index) => sum + value * [.2126, .7152, .0722][index], 0);
    await page.waitForTimeout(200);
    for (const [color, background] of await group.getByRole('button').evaluateAll(nodes => nodes.map(node => [getComputedStyle(node).color, getComputedStyle(node).backgroundColor]))) {
      const levels = [light(color), light(background)].sort((a, b) => b - a);
      assert.ok((levels[0] + .05) / (levels[1] + .05) >= 4.5, `counts are readable${theme}: ${color} on ${background}`);
    }
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
    if (process.env.READER_UI_SCREENSHOTS) await page.screenshot({ path: `${process.env.READER_UI_SCREENSHOTS}/article-reactions-${width}${theme && '-dark'}.png` });
    reset();
  }

  // One vote: another kind replaces it, the same kind takes it back.
  await open(); assert.deepEqual(await names(), ['Нравится: 128', 'Обожаю: 41', 'Огонь: 17', 'Смешно: 1240', 'Ого: 3', 'Грустно: 0', 'Злит: 9', 'Не нравится: 12400']);
  await button(/^Грустно/).press('Enter'); await until(() => writes.length === 1, 'the first vote');
  await button(/^Ого:/).click(); await until(() => writes.length === 2, 'the second vote');
  assert.deepEqual(await names(), ['Нравится: 128', 'Обожаю: 41', 'Огонь: 17', 'Смешно: 1240', 'Ого: 4 *', 'Грустно: 0', 'Злит: 9', 'Не нравится: 12400']);
  await button(/^Ого:/).click(); await until(() => writes.length === 3, 'the vote is taken back');
  assert.deepEqual(writes, [['sad', '', '1'], ['wow', '', '1'], [null, '', '1']], 'a guest sends no CSRF value');
  assert.deepEqual(await names(), ['Нравится: 128', 'Обожаю: 41', 'Огонь: 17', 'Смешно: 1240', 'Ого: 3', 'Грустно: 0', 'Злит: 9', 'Не нравится: 12400']);

  // While one press travels, only the last of the next ones follows it.
  reset(); await open(); hold = true;
  await button(/^Нравится/).click(); await until(() => held.length, 'held');
  for (const name of [/^Обожаю/, /^Огонь/, /^Смешно/]) await button(name).click();
  assert.equal((await names()).filter(name => name.endsWith('*')).join(), 'Смешно: 1241 *', 'the page shows the last choice at once');
  hold = false; const first = held.pop(); json(first.response, 200, vote(first.reaction));
  await until(() => writes.length === 2, 'the last choice follows');
  assert.deepEqual(writes.map(([reaction]) => reaction), ['like', 'laugh']);
  await until(async () => (await names())[0] === 'Нравится: 128', 'the service has the last word');

  // A press before the counts have come.
  reset(); hold = true; await page.goto(origin); await until(() => held.length, 'counts are held');
  await button(/^Огонь/).click(); hold = false; json(held.pop(), 200, state);
  await until(() => writes.length === 1, 'the early press is sent');
  await until(async () => (await names())[2] === 'Огонь: 18 *', 'the early press is counted'); assert.equal(reads, 1);

  // Refusals bring the known state back and say why.
  reset(); await open(); status = 429; await button(/^Огонь/).click();
  await group.getByRole('alert').filter({ hasText: 'Слишком много реакций' }).waitFor();
  assert.equal((await names())[2], 'Огонь: 17');
  status = 503; await button(/^Огонь/).click(); await group.getByRole('alert').filter({ hasText: 'Не удалось сохранить' }).waitFor();
  status = 200; await button(/^Огонь/).click(); await until(async () => (await names())[2] === 'Огонь: 18 *', 'works again');
  assert.equal(await group.getByRole('alert').count(), 0);

  // A service older than the page: a kind it does not know is refused and does not stay pressed.
  reset(); const six = value => ({ reactions: value.reactions.slice(0, 6) }); state = six(state); hold = true; await page.goto(origin); await until(() => held.length, 'counts are held');
  await button(/^Злит/).click(); assert.equal((await names())[6], 'Злит: 1 *'); status = 400; hold = false; json(held.pop(), 200, state);
  await group.getByRole('alert').filter({ hasText: 'Не удалось сохранить' }).waitFor();
  assert.deepEqual((await names()).slice(5), ['Грустно: 0', 'Злит: 0', 'Не нравится: 0']);

  // The session of another tab: the CSRF value is asked again once, never in a circle.
  reset(); await open(); await button(/^Ого:/).click(); await until(() => writes.length === 1, 'guest vote');
  session = 'new-session'; status = request => request.headers['x-reader-csrf'] === session ? 200 : 403;
  await button(/^Огонь/).click(); await until(() => writes.length === 3, 'the reader has signed in meanwhile');
  assert.deepEqual(writes.slice(1).map(([, csrf]) => csrf), ['', 'new-session']);
  status = () => 403; writes = []; await button(/^Смешно/).click(); await group.getByRole('alert').waitFor(); assert.equal(writes.length, 2);

  // The counts are asked when the end of the article is near, and trouble there leaves plain buttons.
  reset(); await open('?far'); await page.waitForTimeout(300); assert.equal(reads, 0);
  await page.evaluate(() => scrollTo(0, 1e6)); await until(() => reads === 1, 'asked near the end');
  reset(); status = 503; await page.goto(origin); await until(() => reads === 1, 'asked');
  assert.deepEqual(await names(), ['Нравится', 'Обожаю', 'Огонь', 'Смешно', 'Ого', 'Грустно', 'Злит', 'Не нравится']);
  assert.equal(await group.getByRole('alert').count(), 0);
  assert.deepEqual(errors, []);
  console.log('article-reactions: pass');
} finally {
  await browser?.close(); server.closeAllConnections(); await new Promise(resolve => server.close(resolve));
}
