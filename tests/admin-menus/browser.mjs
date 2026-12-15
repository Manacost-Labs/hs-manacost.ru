// «Колоды» and «Настройки» menus, the deck list table and «Настройки → Сервисы сайта» in a real
// browser, as an administrator and as an editor. `node browser.mjs inactive` re-checks the hub
// after ops/integration/admin-menus.sh deactivated Cyr To Lat.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/admin-menus/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const out = '.artifacts/admin-menus';
const shots = `${out}/screenshots`;
mkdirSync(shots, { recursive: true });
const phase = process.argv[2] || 'main';
const report = { phase, checks: [], errors: [], widths: {} };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const path = url => { const u = new URL(url, base); return u.pathname.replace(/^\/wp-admin\//, '') + u.search; };

const DECK_MENU = [
  ['Главная', 'admin.php?page=unified-hs-plugins'],
  ['Список колод', 'edit.php?post_type=hs_deck'],
  ['Добавить колоду', 'post-new.php?post_type=hs_deck'],
  ['Шорткоды', 'admin.php?page=unified-hs-shortcodes'],
];
const HIDDEN_DECK_PAGES = [
  'admin.php?page=unified-hs-settings', 'admin.php?page=unified-hs-stats', 'admin.php?page=unified-hs-archetypes',
  'admin.php?page=unified-hs-logs', 'admin.php?page=unified-hs-stats-import', 'admin.php?page=unified-hs-activity',
  'admin.php?page=hs-decks-english-titles', 'edit.php?post_type=hs_deck&page=hs-decks-tags',
  'edit.php?post_type=hs_deck&page=hs-decks-announcement', 'edit.php?post_type=hs_deck&page=hs-decks-layout',
  'edit.php?post_type=hs_deck&page=hs-decks-help', 'edit.php?post_type=hs_deck&page=hs-decks-about',
];
const CORE_SETTINGS = ['options-general.php', 'options-writing.php', 'options-reading.php', 'options-discussion.php', 'options-media.php', 'options-permalink.php', 'options-privacy.php'];
const HUB = 'options-general.php?page=hs-site-services';
const PLUGIN_PAGES = {
  wprocket: 'WP Rocket', perfmatters: 'Perfmatters', 'redis-cache': 'Redis', cloudflare: 'Cloudflare',
  'ad-inserter.php': 'Ad Inserter', 'adstxt-settings': 'Ads.txt', 'app-adstxt-settings': 'App-ads.txt',
  'tinymce-advanced': 'Advanced Editor Tools', 'cyr-to-lat': 'Cyr To Lat', 'hs-smart-tooltip': 'HS Smart Tooltip',
  'manacost-arena-feed': 'Arena Feed', 'hs-fixture-service': 'Fixture Service',
};
const DENIED = /не разрешено|not allowed to access/i;
const ownedScreen = url => {
  const { pathname, searchParams } = new URL(url);
  const page = searchParams.get('page');
  return (pathname.endsWith('/edit.php') && searchParams.get('post_type') === 'hs_deck' && !page)
    || page === 'unified-hs-plugins' || page === 'hs-site-services';
};

const browser = await launchFixtureBrowser({ headless: true });

async function login(user, password, width = 1440) {
  const context = await browser.newContext({ viewport: { width, height: 1000 } });
  context.setDefaultTimeout(60000);
  const page = await context.newPage();
  page.on('pageerror', e => {
    // Third-party settings screens are not ours to fix; record errors on the owned screens only.
    if (ownedScreen(page.url())) report.errors.push(`${path(page.url())}: ${e.message}`);
  });
  await page.goto(`${base}/wp-login.php`);
  await page.locator('#user_login').fill(user);
  await page.locator('#user_pass').fill(password);
  await page.locator('#wp-submit').click();
  await page.waitForURL(/\/wp-admin\//);
  return { context, page };
}

const submenu = (page, id) => page.locator(`${id} .wp-submenu li a`).evaluateAll(links => links.map(a => [a.textContent.trim(), a.getAttribute('href'), a.closest('li').classList.contains('current')]));

async function open(page, url) {
  const response = await page.goto(`${base}/wp-admin/${url}`);
  await page.waitForLoadState('load');
  // Some plugin screens (Cloudflare) keep re-rendering their app; read the text once it is there.
  const body = await page.locator('#wpbody-content').innerText({ timeout: 15000 })
    .catch(() => page.locator('body').innerText());
  return { status: response.status(), body };
}

// Every text-bearing element of a visible cell stays inside its cell (no overlap with a neighbour).
const overflowingCells = page => page.evaluate(() => {
  const problems = [];
  for (const row of document.querySelectorAll('#the-list tr:not(.hidden)')) {
    for (const cell of row.children) {
      if (!cell.getClientRects().length) continue;
      const box = cell.getBoundingClientRect();
      for (const el of cell.querySelectorAll('a, span, strong, code, button, input')) {
        const actions = el.closest('.row-actions');
        if (actions && getComputedStyle(actions).position !== 'static') continue; // off-screen until hover
        if (el.closest('.hidden, .screen-reader-text, .hs-deck-more__menu')) continue;
        const r = el.getBoundingClientRect();
        if (!r.width || !r.height) continue;
        if (r.left < box.left - 1 || r.right > box.right + 1) {
          problems.push(`${row.id} ${cell.classList[0]} <${el.tagName.toLowerCase()} class="${el.className}"> ${Math.round(r.left)}–${Math.round(r.right)} vs ${Math.round(box.left)}–${Math.round(box.right)}`);
        }
      }
    }
  }
  return problems;
});

async function assertEventually(probe, name, timeout = 5000) {
  const until = Date.now() + timeout;
  while (!(await probe())) {
    assert.ok(Date.now() < until, name);
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  report.checks.push(name);
}

const noPageScroll = page => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);

if (phase === 'main') {
  const { context, page } = await login(env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
  await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });

  // 1. «Колоды»: four items, the rest reachable by URL with «Главная» marked current.
  await open(page, 'admin.php?page=unified-hs-plugins');
  const deckMenu = await submenu(page, '#toplevel_page_unified-hs-plugins');
  check(JSON.stringify(deckMenu.map(([label, href]) => [label, href])) === JSON.stringify(DECK_MENU), `«Колоды» menu is exactly ${DECK_MENU.map(i => i[0]).join(', ')}: ${JSON.stringify(deckMenu)}`);
  const serviceLinks = await page.locator('.unified-hs-service__list a').evaluateAll(links => links.map(a => a.getAttribute('href')));
  check(JSON.stringify(serviceLinks.map(path).sort()) === JSON.stringify([...HIDDEN_DECK_PAGES].sort()), '«Главная» links every hidden deck page under «Служебные страницы»');
  await page.screenshot({ path: `${shots}/decks-home-1440.png`, fullPage: true });
  for (const url of HIDDEN_DECK_PAGES) {
    const { status, body } = await open(page, url);
    check(status === 200 && !DENIED.test(body), `${url} still opens (${status})`);
    check((await page.locator('#wpbody-content h1').first().innerText()).trim() !== '', `${url} renders its page`);
    const menu = await submenu(page, '#toplevel_page_unified-hs-plugins');
    check(menu.length === 4 && menu.find(([, , current]) => current)?.[0] === 'Главная', `${url}: menu stays short and «Главная» is current`);
    check(await page.locator('#toplevel_page_unified-hs-plugins.wp-has-current-submenu').count() === 1, `${url}: «Колоды» stays open`);
  }
  await open(page, 'edit.php?post_type=hs_deck');
  check((await submenu(page, '#toplevel_page_unified-hs-plugins')).find(([, , current]) => current)?.[0] === 'Список колод', 'The list marks «Список колод» as current');

  // 2. The deck list: one column per question, no overlaps, compact row actions.
  const headers = await page.locator('#posts-filter thead th').evaluateAll(ths => ths.map(th => th.id || th.className));
  for (const id of ['title', 'feed_status', 'deck_terms', 'streamer', 'stats', 'shortcode', 'date']) check(headers.includes(id), `Column ${id} is shown`);
  for (const id of ['deck_author', 'engagement', 'last_updated', 'taxonomy-deck_class', 'taxonomy-deck_mode', 'taxonomy-deck_archetype', 'taxonomy-deck_streamer']) check(!headers.includes(id), `Merged column ${id} is gone`);
  check((await page.locator('#posts-filter thead th').allInnerTexts()).filter(t => t.includes('Стример')).length === 1, 'One «Стример» column');
  const fire = `#post-${fixture.decks[1]}`;
  check((await page.locator(`${fire} .column-streamer`).innerText()).includes('Vovapain'), 'The player is shown in the streamer cell');
  check((await page.locator(`${fire} .column-date`).innerText()).includes('обновлено'), 'The date cell shows the later update');
  check(/Огненный маг/.test(await page.locator(`${fire} .column-deck_terms`).innerText()), 'Class and archetype share one cell');

  for (const width of [1280, 1440]) {
    await page.setViewportSize({ width, height: 1000 });
    await page.reload();
    const problems = await overflowingCells(page);
    check(problems.length === 0, `No cell content leaves its cell at ${width}px:\n${problems.join('\n')}`);
    const title = await page.locator('#posts-filter thead th#title').boundingBox();
    report.widths[width] = Math.round(title.width);
    check(title.width >= (width === 1280 ? 260 : 380), `Title column is ${Math.round(title.width)}px wide at ${width}px`);
    check(await noPageScroll(page), `No horizontal page scroll at ${width}px`);
    for (const code of await page.locator('.hs-deck-shortcode').all()) {
      check(await code.evaluate(el => el.scrollWidth <= el.clientWidth + 1), `Shortcode is not cut off at ${width}px`);
    }
    const row = page.locator(`#post-${fixture.decks[0]}`);
    // Scroll first: a scroll after hovering moves the row away from the pointer and hides its actions.
    await row.scrollIntoViewIfNeeded();
    await row.hover();
    const actions = await row.locator('.row-actions').boundingBox();
    check(actions.height <= (width === 1280 ? 42 : 24), `Row actions take ${Math.round(actions.height)}px at ${width}px`);
    const more = row.locator('.hs-deck-more__toggle');
    await more.click();
    check(await more.getAttribute('aria-expanded') === 'true', `«Ещё» opens at ${width}px`);
    const menu = row.locator('.hs-deck-more__menu');
    check(await menu.isVisible(), '«Ещё» shows its menu');
    const menuBox = await menu.boundingBox();
    check(menuBox.x + menuBox.width <= width, '«Ещё» menu stays inside the window');
    await page.screenshot({ path: `${shots}/deck-list-${width}.png`, fullPage: true });
    await page.mouse.click(5, 990);
    check(await more.getAttribute('aria-expanded') === 'false', 'A click elsewhere closes «Ещё»');
  }

  // Every action is still there: the everyday ones in the row, the plugin ones under «Ещё».
  const row = page.locator(`#post-${fixture.decks[0]}`);
  const inline = await row.locator('.row-actions > span').evaluateAll(spans => spans.map(s => s.className));
  check(['edit', 'inline hide-if-no-js', 'trash', 'view', 'hs_archive_deck', 'hs_more'].every(k => inline.includes(k)), `Everyday actions stay in the row: ${inline.join(', ')}`);
  const folded = await row.locator('.hs-deck-more__item').evaluateAll(items => items.map(i => i.classList[1]));
  check(['rocket_purge', 'script_manager', 'indexpilot_shortlink', 'indexpilot_google', 'indexpilot_yandex'].every(k => folded.includes(k)), `Plugin actions are under «Ещё»: ${folded.join(', ')}`);

  // Keyboard: focusing an action shows the row actions (WordPress), Enter opens, Tab enters the
  // menu, Escape closes and returns focus.
  const toggle = row.locator('.hs-deck-more__toggle');
  await toggle.focus();
  await page.keyboard.press('Enter');
  check(await toggle.getAttribute('aria-expanded') === 'true', 'Enter opens «Ещё»');
  await page.keyboard.press('Tab');
  check(await page.evaluate(() => !!document.activeElement.closest('.hs-deck-more__menu')), 'Tab moves into the «Ещё» menu');
  await page.keyboard.press('Escape');
  check(await toggle.getAttribute('aria-expanded') === 'false' && await toggle.evaluate(el => el === document.activeElement), 'Escape closes «Ещё» and returns focus');
  check(await toggle.evaluate(el => getComputedStyle(el).outlineStyle !== 'none' || getComputedStyle(el).boxShadow !== 'none'), '«Ещё» has a visible focus style');

  // Copy the shortcode.
  const copy = row.locator('.hs-deck-copy');
  await copy.click();
  await assertEventually(async () => (await copy.innerText()).includes('Скопировано'), '«Копировать» confirms the copy');
  check(await page.evaluate(() => navigator.clipboard.readText()) === `[hs_deck id="${fixture.decks[0]}"]`, '«Копировать» puts the shortcode on the clipboard');

  // Quick Edit re-renders the row through admin-ajax with the same columns and «Ещё».
  await row.locator('.row-actions .editinline').focus();
  await page.keyboard.press('Enter');
  const quick = page.locator(`#edit-${fixture.decks[0]}`);
  const titleField = quick.locator('input[name="post_title"]');
  await titleField.fill(`${await titleField.inputValue()} (правка)`);
  await quick.locator('button.save').click();
  await page.locator(`#post-${fixture.decks[0]} .row-title`, { hasText: '(правка)' }).waitFor();
  const saved = page.locator(`#post-${fixture.decks[0]}`);
  check(await saved.locator('.column-feed_status .hs-deck-state').count() === 1, 'Quick Edit row keeps the status cell');
  await saved.locator('.hs-deck-more__toggle').focus();
  await page.keyboard.press('Enter');
  check(await saved.locator('.hs-deck-more__menu').isVisible(), '«Ещё» works on a row saved by Quick Edit');
  await page.keyboard.press('Escape');

  // Sorting, term filter, search, Screen Options and a bulk action keep working.
  await page.locator('#posts-filter thead th#title a').click();
  await page.waitForURL(/orderby=title/);
  const titles = await page.locator('#the-list .row-title').allInnerTexts();
  check(JSON.stringify(titles) === JSON.stringify([...titles].sort((a, b) => a.localeCompare(b, 'ru'))) || JSON.stringify(titles) === JSON.stringify([...titles].sort((a, b) => b.localeCompare(a, 'ru'))), 'Sorting by title works');
  await page.locator(`#post-${fixture.decks[1]} .column-deck_terms a`).first().click();
  await page.waitForURL(/deck_class=/);
  check(await page.locator('#the-list tr').count() === 1, 'The class link filters the list');
  await open(page, 'edit.php?post_type=hs_deck');
  await page.locator('#post-search-input').fill('Огненный');
  await page.locator('#search-submit').click();
  await page.waitForURL(/s=/);
  check(await page.locator('#the-list tr').count() === 1, 'Search finds the deck');
  await open(page, 'edit.php?post_type=hs_deck');
  await page.locator('#show-settings-link').click();
  // Each toggle is saved over admin-ajax; wait for it so the preference cannot be lost on navigation.
  const columnsSaved = () => page.waitForResponse(r => r.url().includes('admin-ajax.php') && (r.request().postData() || '').includes('action=hidden-columns'));
  await Promise.all([columnsSaved(), page.locator('#stats-hide').uncheck()]);
  check(await page.locator('#posts-filter thead th#stats').isHidden(), 'Screen Options hides «Статистика»');
  await Promise.all([columnsSaved(), page.locator('#stats-hide').check()]);
  check(await page.locator('#posts-filter thead th#stats').isVisible(), 'Screen Options shows it again');
  await page.locator('#show-settings-link').click();
  await page.locator(`#cb-select-${fixture.decks[1]}`).check();
  await page.locator('#bulk-action-selector-top').selectOption('hs_hide_from_feed');
  await page.locator('#doaction').click();
  await page.waitForURL(/hs_decks_bulk_action=hs_hide_from_feed/);
  check((await page.locator(`#post-${fixture.decks[1]} .column-feed_status`).innerText()).includes('Скрыта'), 'Bulk «Скрыть из ленты» updates the status');
  await page.locator(`#cb-select-${fixture.decks[1]}`).check();
  await page.locator('#bulk-action-selector-top').selectOption('hs_show_in_feed');
  await page.locator('#doaction').click();
  await page.waitForURL(/hs_decks_bulk_action=hs_show_in_feed/);

  // Phone widths: WordPress's priority-column layout, nothing overflows the page.
  for (const width of [782, 390]) {
    await page.setViewportSize({ width, height: 900 });
    await open(page, 'edit.php?post_type=hs_deck');
    check(await page.locator('#posts-filter thead th#feed_status').isHidden(), `Secondary columns collapse at ${width}px`);
    const first = page.locator(`#post-${fixture.decks[0]}`);
    await first.locator('.toggle-row').click();
    check(await first.locator('.column-feed_status').getAttribute('data-colname') === 'Статус' && await first.locator('.column-feed_status').isVisible(), `Expanded row shows the status at ${width}px`);
    check(await noPageScroll(page), `No horizontal page scroll on the list at ${width}px`);
    await page.screenshot({ path: `${shots}/deck-list-${width}.png`, fullPage: true });
  }
  await open(page, 'admin.php?page=unified-hs-plugins');
  check(await noPageScroll(page), 'No horizontal page scroll on «Главная» at 390px');
  await page.screenshot({ path: `${shots}/decks-home-390.png`, fullPage: true });
  await page.setViewportSize({ width: 1440, height: 1000 });

  // 3. «Настройки»: WordPress sections plus «Сервисы сайта»; the plugin pages are cards there.
  await open(page, HUB);
  const settings = await submenu(page, '#menu-settings');
  check(JSON.stringify(settings.map(([, href]) => href)) === JSON.stringify([...CORE_SETTINGS, HUB]), `«Настройки» lists only WordPress sections and the hub: ${JSON.stringify(settings)}`);
  check(settings.find(([, , current]) => current)?.[1] === HUB, '«Сервисы сайта» is current on the hub');
  const cards = await page.locator('.hs-settings-hub__card').evaluateAll(items => items.map(li => {
    const a = li.querySelector('a');
    return { title: a.textContent.trim(), href: a.getAttribute('href'), text: li.querySelector('p').textContent.trim(), group: li.closest('section').querySelector('h2').textContent.trim() };
  }));
  check(JSON.stringify(cards.map(c => c.title).sort()) === JSON.stringify(Object.values(PLUGIN_PAGES).sort()), `The hub has a card for every registered plugin page: ${cards.map(c => c.title).join(', ')}`);
  check(cards.every(c => c.text.length > 20), 'Every card explains its page');
  check(cards.find(c => c.title === 'Fixture Service').group === 'Другие настройки' && cards.find(c => c.title === 'Fixture Service').text === 'Настройки плагина «Fixture Service».', 'An unknown page gets a generic card');
  check(JSON.stringify([...new Set(cards.map(c => c.group))]) === JSON.stringify(['Скорость и кеш', 'Реклама', 'Редактор и тексты', 'Сайт', 'Другие настройки']), 'Cards are grouped in order');
  await page.screenshot({ path: `${shots}/settings-hub-1440.png`, fullPage: true });
  // Keyboard: WordPress's «skip to content» link, then Tab reaches the first card.
  await page.keyboard.press('Tab');
  await page.keyboard.press('Enter');
  const inCard = () => page.evaluate(() => !!document.activeElement?.closest('.hs-settings-hub__card'));
  for (let i = 0; i < 40 && !(await inCard()); i++) await page.keyboard.press('Tab');
  check(await inCard(), 'Tab reaches the cards');
  check(await page.evaluate(() => getComputedStyle(document.activeElement.closest('.hs-settings-hub__card')).outlineStyle !== 'none'), 'A focused card shows a focus outline');
  for (const card of cards) {
    const slug = new URL(card.href, base).searchParams.get('page');
    check(card.href.endsWith(`options-general.php?page=${slug}`) && PLUGIN_PAGES[slug] === card.title, `${card.title} links to its old address`);
    const { status, body } = await open(page, `options-general.php?page=${slug}`);
    check(status < 400 && !DENIED.test(body), `${card.title} page opens (${status})`);
    const menu = await submenu(page, '#menu-settings');
    check(menu.length === CORE_SETTINGS.length + 1 && menu.find(([, , current]) => current)?.[1] === HUB, `On ${card.title} the menu marks «Сервисы сайта»`);
  }
  await page.setViewportSize({ width: 390, height: 900 });
  await open(page, HUB);
  check(await noPageScroll(page), 'No horizontal page scroll on the hub at 390px');
  await page.screenshot({ path: `${shots}/settings-hub-390.png`, fullPage: true });
  await context.close();

  // 4. An editor sees only what they could open before: no decks, one settings card.
  const editor = await login(fixture.editor_login, fixture.editor_password);
  await open(editor.page, 'index.php');
  check(await editor.page.locator('#toplevel_page_unified-hs-plugins').count() === 0, 'Editor has no «Колоды» menu');
  const editorSettings = await submenu(editor.page, '#menu-settings');
  check(JSON.stringify(editorSettings.map(([, href]) => href)) === JSON.stringify([HUB]), `Editor's «Настройки» shows only the hub: ${JSON.stringify(editorSettings)}`);
  await open(editor.page, HUB);
  check(JSON.stringify(await editor.page.locator('.hs-settings-hub__link').allInnerTexts()) === JSON.stringify(['Fixture Service']), 'Editor gets only the card for the page they may open');
  check(DENIED.test((await open(editor.page, 'options-general.php?page=wprocket')).body), 'Editor still cannot open WP Rocket');
  check(DENIED.test((await open(editor.page, 'admin.php?page=unified-hs-stats')).body), 'Editor still cannot open a hidden deck page');
  await editor.context.close();

  // 5. A role that may open only the statistics (no edit_hs_decks, so no «Главная») keeps that entry.
  const stats = await login(fixture.stats_login, fixture.stats_password);
  await open(stats.page, 'index.php');
  const statsMenu = await submenu(stats.page, '#toplevel_page_unified-hs-plugins');
  check(statsMenu.some(([, href]) => href.includes('page=unified-hs-stats')), `A statistics-only role still finds «Статистика» in the menu: ${JSON.stringify(statsMenu)}`);
  check(!DENIED.test((await open(stats.page, 'admin.php?page=unified-hs-stats')).body), 'and can open it');
  await stats.context.close();
} else {
  const { context, page } = await login(env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
  await open(page, HUB);
  const titles = await page.locator('.hs-settings-hub__link').allInnerTexts();
  check(!titles.includes('Cyr To Lat') && titles.includes('WP Rocket'), 'A deactivated plugin leaves no card');
  check(!(await submenu(page, '#menu-settings')).some(([label]) => label === 'Cyr To Lat'), 'Nor a menu item');
  await context.close();
}

await browser.close();
check(report.errors.length === 0, `No JavaScript errors on the owned screens: ${report.errors.join('; ')}`);
writeFileSync(`${out}/report-${phase}.json`, JSON.stringify(report, null, 2));
console.log(`Admin menus browser (${phase}): ${report.checks.length} checks passed`, JSON.stringify(report.widths));
