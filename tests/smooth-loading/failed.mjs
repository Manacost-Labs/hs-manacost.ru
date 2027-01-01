// An answer that did not come: the line under the list, and lists that work again. The code of the theme, the Arena
// feed and the deck feed is the real one. jQuery is the copy of WordPress: HS_JQUERY or the site of ops/integration/start.sh.
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const root = fileURLToPath(new URL('../../', import.meta.url));
const read = file => readFileSync(root + file, 'utf8');
const jquery = readFileSync(process.env.HS_JQUERY || `${root}.artifacts/integration/site/wp-includes/js/jquery/jquery.min.js`, 'utf8');
const theme = read('wordpress/plugins/td-composer/legacy/Newspaper/js/tagdiv_theme.min.js');
const blocks = theme.slice(theme.indexOf('var tdBlocks={}'), theme.indexOf('"use strict"', theme.indexOf('tdGetBlockObjById:function')));
const gap = '<div style="height:3000px"></div>';
const deck = text => `<div class="hs-deck-card" style="height:1500px">${text}</div>`;
const pages = (active, button) => [1, 2, 3].map(page => `<button type="button" class="${button}${page === active ? ' active is-active' : ''}" data-page="${page}">${page}</button>`).join('');

const html = `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Списки</title>
<style>${read('wordpress/mu-plugins/hs-smooth-loading/smooth-loading.css')}</style><style>body{margin:0}.td_fadeOut_to_1{opacity:.1}</style></head><body>
<div class="td_block_wrap related"><div id="related"><div style="height:200px">Старые статьи</div></div>
  <a href="#" class="td-ajax-prev-page" data-td_block_id="related">Назад</a><a href="#" class="td-ajax-next-page" data-td_block_id="related">Вперёд</a></div>
<div class="td_block_wrap news"><div id="news"><div style="height:200px">Первые новости</div></div>
  <div class="td-load-more-wrap"><a href="#" class="td_ajax_load_more_js" data-td_block_id="news">Ещё новости</a></div></div>
<div class="td_block_wrap endless"><div id="endless"></div></div>
<section class="maf-arena-feed"><form class="maf-filters" data-maf-filters><input type="radio" name="arena_class" value="" checked><input type="radio" name="arena_class" value="mage"><input type="hidden" name="arena_page" value="1" data-maf-page></form>
  <div class="maf-feed-status"></div><div class="maf-grid" data-maf-grid>${deck('Арена 1')}</div><div data-maf-pagination>${pages(1, 'maf-page-btn')}</div></section>${gap}
<script>${jquery}</script>
<script>window.ajaxurl = '/ajax'; window.manacostArenaFeed = { ajaxurl: '/ajax', filterAction: 'arena', texts: { error: 'Ошибка' } };
  const tdDetect = {}, tdLoadingBox = { init() {}, stop() {} }, tdAnimationStack = {}, tdLocalCache = { exist: () => false, set() {} };
  var td_ajax_url = '/ajax', tdBlockNonce = '', tds_theme_color_site_wide = '', tdBlocksArray = ['related', 'news', 'endless'].map(id => ({ id, atts: '{}', td_current_page: 1, max_num_pages: 'related' === id ? 9 : 2 }));
  const enabled = [], tdInfiniteLoader = { computeTopDistances() {}, enable_is_visible_callback: id => enabled.push(id) }; window.tdInfiniteLoader = tdInfiniteLoader;</script>
<script>${blocks}</script>
<script>${read('wordpress/plugins/manacost-arena-feed/assets/arena-feed.js')}</script>
<script>${read('wordpress/mu-plugins/hs-smooth-loading/failed.js')}</script></body></html>`;

// The deck feed is another page: only its own script runs there.
const feed = `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Колоды</title></head><body>
<section class="hs-decks-container-server"><form id="hs-decks-filter-form"><input type="radio" name="hs_class" value="" checked><input type="radio" name="hs_class" value="mage"></form>
  <div id="decks-grid" data-server-feed="1" data-per-page="16">${deck('Колоды 1')}</div><div id="hs-load-more"><nav class="hs-feed-pagination-server"><a class="hs-page-btn" data-page="2" href="/hearthstone-top-decks/?hs_page=2">Далее</a></nav></div></section>${gap}
<script>${jquery}</script><script>window.hsDecks = { ajaxurl: '/ajax' };</script>
<script>${read('wordpress/plugins/wp-manacost-decks_old/assets/js/hs-deck-picture.js')}</script>
<script>${read('wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js')}</script>
<script>${read('wordpress/mu-plugins/hs-smooth-loading/failed.js')}</script></body></html>`;

let broken = true;
const asked = [];
const server = createServer(async (request, response) => {
  if (request.url !== '/ajax') return response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' }).end(request.url.startsWith('/hearthstone-top-decks/') ? feed : html);
  const chunks = [];
  for await (const chunk of request) chunks.push(chunk);
  const sent = new URLSearchParams(Buffer.concat(chunks).toString());
  asked.push([sent.get('action'), sent.get('td_current_page') || sent.get('arena_page') || sent.get('hs_page')].join(' '));
  if (broken) return response.writeHead(503).end();
  if (sent.has('hs_page')) return response.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ success: true, data: { html: deck(`Колоды ${sent.get('hs_page')}`), pagination: '', total: 90 } }));
  const answer = sent.get('action') === 'arena'
    ? { success: true, data: { html: deck(`Арена ${sent.get('arena_page')}`), pagination: pages(Number(sent.get('arena_page')), 'maf-page-btn'), total: 90 } }
    : { td_data: '<div style="height:200px">Новые статьи</div>', td_block_id: sent.get('td_block_id') };
  return response.writeHead(200, { 'content-type': sent.get('action') === 'arena' ? 'application/json' : 'text/html' }).end(JSON.stringify(answer));
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));

const browser = await launchFixtureBrowser();
try {
  const tab = await browser.newPage({ viewport: { width: 390, height: 844 } });
  const errors = [];
  tab.on('pageerror', error => errors.push(error.message));
  await tab.goto(`http://127.0.0.1:${server.address().port}/arena/`);
  const line = after => tab.locator(`${after} + .hs-load-failed`);

  // The block under an article: the old articles are back at once, the arrow asks for the same page again.
  const next = tab.locator('.td-ajax-next-page');
  await next.click();
  await line('#related').waitFor();
  assert.equal(await line('#related').textContent(), 'Не удалось загрузить. Попробуйте ещё раз.');
  assert.equal(await tab.locator('#related').evaluate(list => getComputedStyle(list).opacity), '1', 'the old articles do not stay transparent');
  await next.click();
  await tab.waitForFunction(() => !tdBlocksArray[0].is_ajax_running);
  assert.equal(await line('#related').count(), 1, 'one line however many failures');
  assert.deepEqual(asked.splice(0), ['td_ajax_block 2', 'td_ajax_block 2'], 'a failed page is asked for again, none is skipped');
  broken = false;
  await next.click();
  await tab.getByText('Новые статьи').waitFor();
  assert.equal(await line('#related').count(), 0, 'the line leaves with the next request');
  assert.deepEqual(asked.splice(0), ['td_ajax_block 2']);
  assert.equal(await tab.evaluate(() => tdBlocksArray[0].td_current_page), 2);

  // «Ещё» on the last page: the theme switches the button off at the click, a failure switches it on again.
  broken = true;
  const more = tab.locator('.td_ajax_load_more_js');
  await more.click();
  await line('#news').waitFor();
  assert.deepEqual(await more.evaluate(button => [button.classList.contains('ajax-page-disabled'), tdBlocksArray[1].td_current_page]), [false, 1]);
  broken = false;
  await more.click();
  await tab.locator('#news').getByText('Новые статьи').waitFor();
  assert.equal(await tab.getByText('Первые новости').count(), 1, 'the next articles go below');
  assert.deepEqual(asked.splice(0), ['td_ajax_block 2', 'td_ajax_block 2']);

  // An endless list skips no page and asks again on a later scroll, not at once.
  broken = true;
  await tab.evaluate(() => { tdBlocksArray[2].td_current_page++; tdBlocks.tdAjaxDoBlockRequest(tdBlocksArray[2], 'infinite_load'); });
  await tab.waitForFunction(() => 1 === tdBlocksArray[2].td_current_page);
  assert.deepEqual(await tab.evaluate(() => enabled), []);
  await tab.waitForFunction(() => 'endless' === enabled[0]);
  asked.splice(0);

  // Arena decks: the reader of a page number is below the decks, so the line is there; a new page is read from its first deck.
  broken = true;
  const second = tab.locator('.maf-page-btn[data-page="2"]');
  await second.click();
  await line('[data-maf-pagination]').waitFor();
  assert.equal(await line('[data-maf-pagination]').locator('a').getAttribute('href'), '/arena/?arena_page=2', 'the link opens the page that did not come');
  assert.ok(await line('[data-maf-pagination]').isVisible());
  assert.equal(await tab.getByText('Арена 1').count(), 1, 'the decks stay');
  const below = await tab.evaluate(() => scrollY);
  broken = false;
  await second.click();
  await tab.getByText('Арена 2').waitFor();
  await tab.waitForFunction(from => scrollY < from && !jQuery('html, body').is(':animated'), below);
  assert.equal(await tab.locator('[data-maf-grid]').evaluate(grid => Math.round(grid.getBoundingClientRect().top)), 150, 'the first deck of the new page is under the header');
  assert.equal(await line('[data-maf-pagination]').count(), 0);

  // After a filter the status line above the decks tells it, and the page does not move.
  broken = true;
  await tab.evaluate(() => { scrollTo(0, 0); document.querySelector('[name="arena_class"][value="mage"]').click(); });
  await tab.getByText('Ошибка').waitFor();
  assert.deepEqual([await line('[data-maf-pagination]').count(), await tab.evaluate(() => scrollY)], [0, 0]);

  // The deck feed: the line stands where the reader clicked, under the pages or under the filters.
  await tab.goto(`http://127.0.0.1:${server.address().port}/hearthstone-top-decks/`);
  const further = tab.getByRole('link', { name: 'Далее' });
  await further.click();
  await line('#hs-load-more').waitFor();
  assert.equal(new URL(tab.url()).searchParams.has('hs_page'), false, 'failed page stays out of the address');
  assert.match(await line('#hs-load-more').locator('a').getAttribute('href'), /\/hearthstone-top-decks\/\?(?:.*&)?hs_page=2/);
  assert.equal(await tab.getByText('Колоды 1').count(), 1, 'the decks stay');
  broken = false;
  await further.click();
  await tab.getByText('Колоды 2').waitFor();
  assert.equal(await line('#hs-load-more').count(), 0);
  broken = true;
  await tab.locator('[name="hs_class"][value="mage"]').check();
  await line('#hs-decks-filter-form').waitFor();
  assert.equal(await line('#hs-load-more').count(), 0);
  // Back to the choice whose decks are on the page: nothing to ask for, and nothing has failed any more.
  broken = false;
  await tab.locator('[name="hs_class"][value=""]').check();
  await tab.getByText('Колоды 1').waitFor();
  broken = true;
  await tab.locator('[name="hs_class"][value="mage"]').check();
  await line('#hs-decks-filter-form').waitFor();
  asked.splice(0);
  await tab.locator('[name="hs_class"][value=""]').check();
  await line('#hs-decks-filter-form').waitFor({ state: 'detached' });
  await tab.waitForTimeout(600); // Longer than the pause before a filter asks.
  assert.deepEqual(asked, []);
  assert.deepEqual(errors, []);
  console.log('Failed answers: theme blocks, Arena feed, deck feed, line, retry: PASS');
} finally {
  await browser.close();
  server.close();
}
