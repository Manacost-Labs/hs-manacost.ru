import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

// Synthetic Newspaper cover and reader API only; never use a live site.
const root = new URL('../../', import.meta.url).pathname;
const plugin = `${root}wordpress/mu-plugins/hs-manacost-reader/`;
const favoritePhp = "define('ABSPATH','/'); function esc_attr($v){return htmlspecialchars($v,ENT_QUOTES,'UTF-8');} function hs_reader_favorite_article($id){return ['allowed'=>true,'path'=>'/article/'];} require $argv[1]; echo hs_reader_article_favorite_shell(7);";
const favoriteShell = execFileSync('php', ['-r', favoritePhp, `${plugin}article-favorite.php`], { encoding: 'utf8' });
// Real articles also offer «Обсудить» next to «Сохранить».
const discussShell = execFileSync('php', ['-r', favoritePhp.replace('require', "function hs_reader_comment_article($id){return ['allowed'=>true];} require"), `${plugin}article-favorite.php`], { encoding: 'utf8' });
const assets = new Map([
  ['/bootstrap.js', ['text/javascript', readFileSync(`${plugin}bootstrap.js`)]],
  ['/article-favorite.js', ['text/javascript', readFileSync(`${plugin}article-favorite.js`)]],
  ['/article-favorite.css', ['text/css', readFileSync(`${plugin}article-favorite.css`)]],
  ['/ui.css', ['text/css', readFileSync(`${plugin}ui.css`)]],
  ['/mobile-layout.css', ['text/css', readFileSync(`${root}wordpress/mu-plugins/manacost-mobile-layout/mobile-layout.css`)]],
]);
const csrf = 'c'.repeat(43);
let signedIn = false;
let saved = false;
const writes = [];
const cover = `<header class="td-post-title" style="padding:24px;background:#1b1020;color:#fff;font:11px/11px sans-serif">
<h1 class="entry-title">Лучший первый ход на Полях сражений</h1>
<div class="td-module-meta-info"><span class="td-post-date" style="float:left">Ноя 17, 2026</span>
<div class="td-post-views" style="display:inline-block;margin-left:22px;vertical-align:top;line-height:17px">28807</div></div></header>`;
// Newspaper's own stylesheet nudges the date down and gives the view number a shorter line.
const mobileCover = `<style>.td-post-title .td-post-date{position:relative;top:2px;margin-left:4px}.td-post-views{margin-left:22px}.td-icon-views{display:inline-block;margin-right:5px;font:italic 14px/17px sans-serif}.td-post-views span{line-height:15px}</style>`
  + cover.replace('<span class="td-post-date" style="float:left">Ноя 17, 2026', '<span class="td-post-date"><time>Ноя 17, 2026</time>')
    .replace('<div class="td-post-views" style="display:inline-block;margin-left:22px;vertical-align:top;line-height:17px">28807', '<div class="td-post-views"><i class="td-icon-views">◉</i><span>28807</span>');
const server = createServer(async (req, res) => {
  const asset = assets.get(req.url);
  if (asset) { res.writeHead(200, { 'content-type': asset[0] }); return res.end(asset[1]); }
  if (req.url === '/article/') {
    res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
    return res.end(`<!doctype html><meta charset="utf-8"><meta name=viewport content="width=device-width"><link rel=stylesheet href=/ui.css><link rel=stylesheet href=/article-favorite.css><body style="margin:0">${cover}<div class="td-post-content">${favoriteShell}<p data-article-first>Текст статьи.</p></div><script defer src=/bootstrap.js></script><script defer src=/article-favorite.js></script>`);
  }
  const template = req.url.match(/^\/article-template-(3|11)\/$/)?.[1];
  if (template) {
    // Template 3 is the ordinary cover, which manacost-mobile-layout turns into a flex row on phones. Template 11 puts the title beside a video, in a 324px column on a desktop.
    res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
    return res.end(`<!doctype html><meta charset="utf-8"><meta name=viewport content="width=device-width"><link rel=stylesheet href=/ui.css><link rel=stylesheet href=/mobile-layout.css><link rel=stylesheet href=/article-favorite.css><style>@media (min-width:1019px){.td-post-template-11>div{width:372px}}</style><body class="single-post" style="margin:0"><div class="td-post-template-${template}"><div>${mobileCover}</div></div><div class="td-post-content">${discussShell}<p>Текст статьи.</p></div><script defer src=/bootstrap.js></script><script defer src=/article-favorite.js></script>`);
  }
  if (req.url === '/account/') { res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' }); return res.end('<!doctype html><title>Вход</title>'); }
  if (req.url === '/reader-api/v1/bootstrap?postId=7') {
    if (!signedIn) { res.writeHead(401, { 'content-type': 'application/json' }); return res.end('{"error":"unauthenticated"}'); }
    res.writeHead(200, { 'content-type': 'application/json' });
    return res.end(JSON.stringify({ profile: { id: 'r1', displayName: 'Я' }, csrfToken: csrf, favorite: { postId: 7, saved } }));
  }
  if (req.url === '/reader-api/v1/favorites/7' && ['PUT', 'DELETE'].includes(req.method)) {
    for await (const _chunk of req) { /* drain */ }
    if (req.headers['x-reader-csrf'] !== csrf) { res.writeHead(403); return res.end(); }
    saved = req.method === 'PUT'; writes.push(req.method);
    res.writeHead(200, { 'content-type': 'application/json' });
    return res.end(JSON.stringify({ postId: 7, saved }));
  }
  res.writeHead(404); res.end();
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
let browser;
try {
  browser = await launchFixtureBrowser({ headless: true,
    ...(process.env.READER_TEST_CHROMIUM ? { executablePath: process.env.READER_TEST_CHROMIUM } : {}) });
  const page = await browser.newPage();
  const toggle = page.locator('[data-favorite-toggle]');
  // The button shows a choice before it sends it, and stays locked until the server has answered.
  const settled = pressed => page.waitForFunction(pressed => {
    const button = document.querySelector('[data-favorite-toggle]');
    return button?.getAttribute('aria-pressed') === String(pressed) && !button.disabled;
  }, pressed);
  for (const width of [1440, 320]) {
    await page.setViewportSize({ width, height: 700 });
    signedIn = false; saved = false; writes.length = 0;
    await page.goto(`${origin}/article/`, { waitUntil: 'load' });
    await page.waitForFunction(() => document.querySelector('[data-mc-article-favorite]')?.classList.contains('mc-article-favorite--meta'));
    const placement = await page.evaluate(() => {
      const shell = document.querySelector('[data-mc-article-favorite]');
      const button = shell.querySelector('button').getBoundingClientRect();
      const views = document.querySelector('.td-post-views').getBoundingClientRect();
      const style = getComputedStyle(shell.querySelector('button'));
      return { height: button.height, fontSize: parseFloat(style.fontSize), radius: style.borderTopLeftRadius, parent: shell.parentElement.className, centerDelta: Math.abs((button.top + button.height / 2) - (views.top + views.height / 2)),
        rowHeight: document.querySelector('.td-module-meta-info').getBoundingClientRect().height, overflow: document.documentElement.scrollWidth - innerWidth,
        statusText: shell.querySelector('[data-favorite-status]').textContent };
    });
    assert.equal(placement.parent, 'td-module-meta-info', 'the save action joins the cover meta row');
    assert.ok(placement.centerDelta <= 2, `the save button is centred on the view counter: ${JSON.stringify(placement)}`);
    // Phones reserve 16px of padding around the row before the script moves the actions in.
    assert.ok(placement.rowHeight <= (width < 768 ? 34 : 18), `the actions must not grow the cover meta row: ${JSON.stringify(placement)}`);
    assert.ok(placement.height >= 40 && placement.fontSize >= 13, `the save button is a comfortable target: ${JSON.stringify(placement)}`);
    assert.equal(placement.radius, '4px', 'the action is the flat site button, not a pill');
    assert.equal(placement.overflow, 0, `no horizontal overflow at ${width}px`);
    assert.equal(placement.statusText, '', 'guests are not nagged before they press the button');
    assert.equal(await page.getByRole('button', { name: 'Сохранить', exact: true }).isVisible(), true);
    assert.equal(await page.locator('[data-favorite-login]').isVisible(), false, 'the cover keeps one compact control for guests');

    await toggle.click();
    await page.waitForURL(url => url.pathname === '/account/' && url.hash === '#login=%2Farticle%2F');
    signedIn = true;
    await page.goto(`${origin}/article/`, { waitUntil: 'load' });
    await settled(true);
    assert.deepEqual(writes, ['PUT'], 'the article is saved once after returning from login');
    assert.equal(await toggle.textContent(), 'Сохранено');
    assert.equal(await page.locator('[data-favorite-status]').textContent(), 'Статья сохранена в избранное.');
    assert.equal(await page.evaluate(() => sessionStorage.getItem('mc-article-favorite-pending')), null, 'the login intent is one-shot');

    await page.reload({ waitUntil: 'load' });
    await settled(true);
    assert.deepEqual(writes, ['PUT'], 'a reload never repeats the saved intent');
    await toggle.click();
    await settled(false);
    assert.deepEqual(writes, ['PUT', 'DELETE']);
    assert.equal(await toggle.textContent(), 'Сохранить');
    await page.evaluate(() => document.activeElement?.blur());
    for (let step = 0; step < 4 && !await toggle.evaluate(element => document.activeElement === element); step++) await page.keyboard.press('Tab');
    const focus = await toggle.evaluate(element => ({ active: document.activeElement === element, activeTag: document.activeElement?.outerHTML.slice(0, 80), outline: getComputedStyle(element).outlineStyle, width: getComputedStyle(element).outlineWidth }));
    assert.ok(focus.active && focus.outline !== 'none', `keyboard focus stays visible on the cover: ${JSON.stringify(focus)}`);
  }
  // Opening a page briefly is not reading it. A long article also needs real progress.
  const reading = await browser.newPage();
  const records = [];
  const interestKey = 'a'.repeat(32);
  let optedIn = false;
  await reading.clock.install();
  await reading.route('**/reader-api/v1/reading-history', route => {
    const req = route.request();
    if (req.headers()['x-reader-interests'] === 'signal') {
      assert.equal(req.headers()['x-reader-csrf'], csrf);
      records.push(req.postDataJSON().signal);
      return route.fulfill({ json: { ok: true } });
    }
    records.push([req.method(), req.headers()['x-reader-csrf'], req.postDataJSON()]);
    return route.fulfill({ json: optedIn ? { ok: true, interestKey } : { ok: true } });
  });
  const visit = async () => {
    await reading.goto(origin + '/article/', { waitUntil: 'networkidle' });
    await reading.evaluate(() => {
      document.querySelector('.td-post-content').style.height = '4000px';
      const meta = document.createElement('script');
      meta.dataset.readingKind = 'article';
      meta.dataset.readingTopics = 'mage-hearthstone novosti unrelated';
      document.head.append(meta);
    });
    await reading.addScriptTag({ path: plugin + '../plausible-analytics/reading.js' });
  };
  await visit();
  await reading.clock.fastForward(11000);
  assert.deepEqual(records, [], 'Staying at the top does not count');
  // Restoring an unfinished article from the back/forward cache starts a fresh visible interval.
  await reading.evaluate(() => {
    window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }));
    window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
    document.dispatchEvent(new Event('visibilitychange'));
  });
  const synced = reading.waitForResponse('**/reader-api/v1/reading-history', { timeout: 5000 });
  await reading.evaluate(() => window.scrollTo(0, 1900));
  await reading.clock.runFor(11000);
  await synced;
  assert.deepEqual(records, [['PUT', csrf, { postId: 7 }]], 'Sync one read to the signed account');
  await reading.clock.runFor(20000);
  assert.equal(records.length, 1, 'No interest request before account consent');
  optedIn = true;
  await visit();
  await reading.clock.runFor(20000);
  assert.equal(records.length, 1, 'Time alone is not enough');
  const sent = seconds => reading.waitForResponse(r => r.url().endsWith('/reading-history')
    && r.request().postDataJSON().signal?.seconds === seconds, { timeout: 5000 });
  const firstSignal = sent(15);
  await reading.evaluate(() => window.scrollTo(0, 1900));
  await reading.clock.runFor(1000);
  await firstSignal;
  const longSignal = sent(60);
  await reading.clock.runFor(40000);
  await longSignal;
  assert.deepEqual(records.slice(2), [15, 60].map(seconds => ({
    key: interestKey, hero: 'mage-hearthstone', topic: 'novosti', seconds,
  })));
  await reading.evaluate(() => { document.cookie = 'hs_reading_paused=1; Path=/; Secure'; });
  await visit();
  await reading.evaluate(() => window.scrollTo(0, 2200));
  await reading.clock.runFor(12000);
  assert.equal(records.length, 4, 'Paused history stays private');
  await reading.close();
  signedIn = false; saved = false;
  const measureRow = () => page.evaluate(() => {
    const meta = document.querySelector('.td-post-title > .td-module-meta-info');
    const items = ['.td-post-date', '.td-post-views', '[data-favorite-toggle]', '.mc-article-favorite__discuss'].map(selector => meta.querySelector(selector).getBoundingClientRect());
    // Text lines are compared by their own line boxes, so a theme offset on the date shows up.
    const lines = ['.td-post-date time', '.td-post-views span'].map(selector => { const range = document.createRange(); range.selectNodeContents(meta.querySelector(selector)); return range.getBoundingClientRect(); });
    const centers = [...lines, ...items.slice(2)].map(box => box.top + box.height / 2);
    const box = meta.getBoundingClientRect();
    return { centerSpread: Math.max(...centers) - Math.min(...centers), textHeights: items.slice(0, 2).map(item => item.height), gapBelowText: Math.min(...items.slice(2).map(item => item.top)) - Math.max(...lines.map(line => line.bottom)),
      rightOverflow: Math.max(...items.map(item => item.right)) - box.right, leftOrder: items.every((item, index) => index === 0 || item.left >= items[index - 1].right),
      labels: [...meta.querySelectorAll('.mc-article-favorite__button > span')].map(label => label.getBoundingClientRect().width > 2), overflow: document.documentElement.scrollWidth - innerWidth };
  });
  for (const template of [3, 11]) {
    await page.setViewportSize({ width: 390, height: 700 });
    await page.goto(`${origin}/article-template-${template}/`, { waitUntil: 'load' });
    await page.waitForFunction(() => document.querySelector('[data-mc-article-favorite]')?.classList.contains('mc-article-favorite--meta'));
    // Every phone width, so the label/icon switch never lets labels spill out of the row.
    for (let width = 320; width <= 767; width += width < 500 ? 1 : 89) {
      const where = `at ${width}px in template ${template}`;
      await page.setViewportSize({ width, height: 700 });
      const row = await measureRow();
      assert.ok(row.centerSpread <= 1 && row.leftOrder, `date, views, save and discuss share one centred row ${where}: ${JSON.stringify(row)}`);
      assert.ok(row.textHeights.every(height => height <= 18), `date and views never wrap ${where}: ${JSON.stringify(row)}`);
      assert.ok(row.rightOverflow <= 0 && row.overflow === 0, `the actions stay inside the cover ${where}: ${JSON.stringify(row)}`);
      if (width >= 480) assert.deepEqual(row.labels, [true, true], `labels stay visible when they fit ${where}`);
      if (width >= 390) assert.equal(row.labels[0], true, `save keeps its label on an ordinary phone ${where}`);
      if (width % 40 === 0 || width === 767) {
        assert.equal(await page.getByRole('button', { name: 'Сохранить', exact: true }).isVisible(), true, `save keeps its name ${where}`);
        assert.equal(await page.getByRole('link', { name: 'Обсудить', exact: true }).isVisible(), true, `discuss keeps its name ${where}`);
      }
    }
  }
  // Beside a video the actions do not fit after the date: they take the next line instead of covering it.
  await page.setViewportSize({ width: 1440, height: 700 });
  const beside = await measureRow();
  assert.ok(beside.gapBelowText >= 6 && beside.rightOverflow <= 0, `the actions stand clear of the date beside a video: ${JSON.stringify(beside)}`);
  assert.deepEqual(beside.labels, [true, true], 'the own line has room for both labels');
  console.log('Reader favorite cover regression: meta placement, one-row phone cover with discuss, video cover, guest login intent, one-shot auto-save and toggle: PASS');
} finally {
  await browser?.close();
  server.close();
}
