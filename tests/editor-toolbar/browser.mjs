// Classic Editor arrangement in a real browser: media row with two menus, tidy TinyMCE rows, moved entry points,
// and the floating toolbar over selected text.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { loginToAdmin } from '../support/integration-login.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';
import { afterEditorResize } from '../support/editor-menus.mjs';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/editor-toolbar/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/editor-toolbar/screenshots';
mkdirSync(shots, { recursive: true });
const report = { checks: [], errors: [], widths: {} };
const browser = await launchFixtureBrowser({ headless: true });

async function openEditor(width, height = 1000, post = fixture.post) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'ru-RU', reducedMotion: 'reduce' });
  context.setDefaultTimeout(90000);
  const page = await context.newPage();
  page.on('pageerror', error => report.errors.push(`${width}: ${error.message}`.slice(0, 300)));
  await loginToAdmin(page, base, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
  await page.goto(`${base}/wp-admin/post.php?post=${post}&action=edit`);
  await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
  return { context, page };
}

const key = node => node.id || node.dataset.mode || [...node.classList].find(name => name !== 'button') || node.tagName;
const MENUS = {
  'hs-editor-toolbar-insert': ['hs-article-cards-open', 'hs-components-open', 'hs-inline-image-open', 'su-generator-button', 'hs-ad-pick-open', 'hs-page-promos-open', 'hs-api-gallery-open'],
  'hs-editor-toolbar-ai': ['cards', 'editor', 'proofread'],
};

// Media row: one button and two menus, DOM order, no overlaps.
async function mediaRow(page) {
  return page.evaluate(() => {
    const keyOf = node => node.id || node.dataset.mode || [...node.classList].find(name => name !== 'button') || node.tagName;
    const row = document.querySelector('#wp-content-media-buttons');
    const shown = node => node.getClientRects().length > 0;
    const top = [...row.querySelectorAll('.button')].filter(shown).map(node => {
      const box = node.getBoundingClientRect();
      return { key: keyOf(node), left: box.left, right: box.right, top: box.top, bottom: box.bottom };
    });
    const menus = Object.fromEntries([...row.querySelectorAll('.hs-editor-toolbar__panel')].map(panel => [panel.id, {
      hidden: panel.hidden, expanded: document.getElementById(`${panel.id}-toggle`).getAttribute('aria-expanded'),
      keys: [...panel.querySelectorAll('.button')].map(keyOf),
    }]));
    const stray = [...row.children].filter(node => !node.matches('.hs-editor-toolbar__group, .hs-editor-toolbar__menu')).length;
    return { top, menus, stray };
  });
}

// Open panel geometry: inside the viewport, items do not overlap, and nothing (TinyMCE toolbar, iframe) covers them.
async function panelGeometry(page, id) {
  return page.evaluate(panelId => {
    const panel = document.getElementById(panelId);
    const box = panel.getBoundingClientRect();
    const items = [...panel.querySelectorAll('.button')].map(node => {
      const rect = node.getBoundingClientRect();
      const hit = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2);
      const covered = !node.contains(hit) && hit !== node;
      return { top: rect.top, bottom: rect.bottom, covered, by: covered ? (hit ? `${hit.tagName}#${hit.id}.${hit.className}`.slice(0, 120) : `nothing at ${Math.round(rect.left)},${Math.round(rect.top)} in ${innerWidth}x${innerHeight}`) : '' };
    });
    return { left: box.left, right: box.right, limit: document.documentElement.clientWidth, items };
  }, id);
}

// Visible TinyMCE rows: lines each one takes (a row that wraps pushes its last buttons onto a new line)
// and the page offset of the toolbar's bottom edge, after «Панель инструментов» shows the second row.
async function toolbarRows(page) {
  await page.evaluate(() => {
    const rows = document.querySelectorAll('#wp-content-editor-container .mce-toolbar-grp > div > .mce-toolbar');
    if (rows[1] && rows[1].offsetParent === null) window.tinymce.get('content').execCommand('WP_Adv');
  });
  await page.waitForFunction(() => document.querySelectorAll('#wp-content-editor-container .mce-toolbar-grp > div > .mce-toolbar')[1]?.offsetParent !== null);
  return page.evaluate(() => {
    const rows = [...document.querySelectorAll('#wp-content-editor-container .mce-toolbar-grp > div > .mce-toolbar')].filter(row => row.offsetParent !== null);
    return {
      lines: rows.map(row => new Set([...row.querySelectorAll('.mce-btn')].filter(button => button.offsetParent !== null).map(button => Math.round(button.getBoundingClientRect().top))).size),
      left: Math.max(0, document.querySelector('#wp-content-editor-tools').getBoundingClientRect().left),
      width: document.querySelector('#wp-content-editor-tools').getBoundingClientRect().width,
      top: document.querySelector('#wp-content-editor-tools').getBoundingClientRect().top + window.scrollY,
      bottom: Math.max(...rows.map(row => row.getBoundingClientRect().bottom)) + window.scrollY,
    };
  });
}

for (const width of [1440, 1024, 768, 390, 320]) {
  const { context, page } = await openEditor(width);
  const { top, menus, stray } = await mediaRow(page);
  const keys = top.map(item => item.key);
  report.widths[width] = { lines: new Set(top.map(item => Math.round(item.top))).size };
  assert.ok(!keys.some(name => /hs-card-changes-open/.test(name)), `${width}: removed buttons are gone from the media row`);
  assert.deepEqual(keys, ['insert-media-button', 'hs-editor-toolbar-insert-toggle', 'hs-editor-toolbar-ai-toggle'], `${width}: Добавить медиафайл | Вставить ▾ | ИИ-помощник ▾`);
  for (const [id, expected] of Object.entries(MENUS)) {
    assert.deepEqual(menus[id], { hidden: true, expanded: 'false', keys: expected }, `${width}: ${id} starts closed with its buttons`);
  }
  assert.equal(stray, 0, `${width}: every control sits in a section`);
  if (width >= 768) assert.equal(report.widths[width].lines, 1, `${width}: the row fits one line`);
  for (let i = 0; i < top.length; i++) {
    for (let j = i + 1; j < top.length; j++) {
      const [a, b] = [top[i], top[j]];
      const overlap = a.left < b.right - 0.5 && b.left < a.right - 0.5 && a.top < b.bottom - 0.5 && b.top < a.bottom - 0.5;
      assert.ok(!overlap, `${width}: ${a.key} and ${b.key} overlap`);
    }
  }
  for (let i = 1; i < top.length; i++) {
    const [prev, next] = [top[i - 1], top[i]];
    assert.ok(next.top > prev.top + 2 || next.left >= prev.right - 0.5, `${width}: ${next.key} follows ${prev.key} in reading order`);
  }
  const overflow = await page.evaluate(() => {
    const limit = document.documentElement.clientWidth + 0.5;
    const owned = [...document.querySelectorAll('#wp-content-editor-tools, #wp-content-media-buttons > *, #wp-content-editor-container .mce-top-part, #wp-content-editor-container .mce-btn')];
    return owned.filter(node => node.getBoundingClientRect().right > limit).map(node => node.id || node.className).slice(0, 5);
  });
  assert.deepEqual(overflow, [], `${width}: editor controls stay inside the viewport`);
  // Show the advanced rows (the editors keep them open) and make sure no empty group draws a stray line.
  await page.evaluate(() => {
    const rows = document.querySelectorAll('#wp-content-editor-container .mce-toolbar-grp > div > .mce-toolbar');
    if (rows[1] && rows[1].offsetParent === null) window.tinymce.get('content').execCommand('WP_Adv');
  });
  await page.waitForFunction(() => document.querySelectorAll('#wp-content-editor-container .mce-toolbar-grp > div > .mce-toolbar')[1]?.offsetParent !== null);
  const emptyGroups = await page.evaluate(() => [...document.querySelectorAll('#wp-content-editor-container .mce-btn-group')].filter(group => group.offsetParent !== null && !group.querySelector('.mce-widget')).length);
  assert.equal(emptyGroups, 0, `${width}: no empty toolbar groups`);
  // Region shots: editor-expand pins the TinyMCE toolbar while scrolling, so element shots never settle.
  // A full-page shot resizes the viewport, and WordPress refocuses the article 200 ms later: wait that out.
  const region = await page.evaluate(() => {
    const tools = document.querySelector('#wp-content-editor-tools').getBoundingClientRect();
    const bottom = document.querySelector('#wp-content-editor-container .mce-top-part').getBoundingClientRect();
    return { x: Math.max(0, tools.left), y: tools.top + window.scrollY, width: Math.min(tools.width, document.documentElement.clientWidth), split: bottom.top - tools.top, height: bottom.bottom - tools.top };
  });
  await afterEditorResize(page, () => page.screenshot({ path: `${shots}/media-row-${width}.png`, fullPage: true, clip: { x: region.x, y: region.y, width: region.width, height: region.split } }));
  await afterEditorResize(page, () => page.screenshot({ path: `${shots}/editor-${width}.png`, fullPage: true, clip: { x: region.x, y: region.y, width: region.width, height: region.height } }));

  // Each menu opens over the editor, inside the viewport, and closes again.
  for (const id of Object.keys(MENUS)) {
    await page.locator(`#${id}-toggle`).click();
    await page.locator(`#${id}`).waitFor();
    assert.equal(await page.locator(`#${id}-toggle`).getAttribute('aria-expanded'), 'true', `${width}: ${id} expanded`);
    const geometry = await panelGeometry(page, id);
    assert.ok(geometry.left >= -0.5 && geometry.right <= geometry.limit + 0.5, `${width}: ${id} panel inside the viewport (${geometry.left}–${geometry.right} of ${geometry.limit})`);
    assert.ok(geometry.items.every(item => !item.covered), `${width}: ${id} items are not covered (${geometry.items.map(item => item.by).filter(Boolean).join(', ')})`);
    for (let i = 1; i < geometry.items.length; i++) assert.ok(geometry.items[i].top >= geometry.items[i - 1].bottom - 0.5, `${width}: ${id} items do not overlap`);
    const shot = await page.evaluate(panelId => {
      const tools = document.querySelector('#wp-content-editor-tools').getBoundingClientRect();
      const panel = document.getElementById(panelId).getBoundingClientRect();
      return { y: tools.top + window.scrollY, height: panel.bottom - tools.top + 12 };
    }, id);
    await afterEditorResize(page, () => page.screenshot({ path: `${shots}/${id.replace('hs-editor-toolbar-', 'menu-')}-${width}.png`, fullPage: true, clip: { x: region.x, y: shot.y, width: region.width, height: shot.height } }));
    await page.locator('#wpbody-content .wrap > h1').first().click();
    await page.locator(`#${id}`).waitFor({ state: 'hidden' });
  }

  if (width === 1440) {
    // TinyMCE rows: grouped, no duplicates, no menu bar, unused and duplicate buttons are gone.
    const toolbar = await page.evaluate(() => {
      const editor = window.tinymce.get('content');
      const rows = [...document.querySelectorAll('#wp-content-editor-container .mce-toolbar-grp > div > .mce-toolbar')];
      const menubar = document.querySelector('#wp-content-editor-container .mce-menubar');
      return {
        settings: [1, 2, 3, 4].map(row => editor.settings[`toolbar${row}`] || ''),
        menubar: editor.settings.menubar,
        menubarShown: Boolean(menubar && menubar.offsetParent !== null),
        rows: rows.filter(row => row.offsetParent !== null).length,
        labels: [...document.querySelectorAll('#wp-content-editor-container .mce-toolbar .mce-btn')].map(button => button.getAttribute('aria-label') || button.textContent.trim()),
      };
    });
    report.toolbar = toolbar;
    const names = toolbar.settings.flatMap(row => row.split(',').filter(name => name && name !== '|'));
    assert.equal(names.length, new Set(names).size, 'no duplicate TinyMCE buttons');
    assert.equal(toolbar.menubar, false, 'no «Файл…Таблица» menu bar');
    assert.equal(toolbar.menubarShown, false, 'the menu bar is not drawn');
    for (const gone of ['copy', 'cut', 'paste', 'wp_code', 'fullscreen', 'unlink', 'image', 'td_button_key', 'styleselect', 'tadv_mark', 'emoticons', 'wp_page', 'wp_more', 'nonbreaking', 'wp_help', 'manacost_rsya', 'mtp_banner', 'mtp_spoiler', 'khs_poll', 'hr']) assert.ok(!names.includes(gone), `${gone} is not on the toolbar`);
    for (const kept of ['formatselect', 'bold', 'strikethrough', 'alignjustify', 'link', 'svl_vip_btn', 'hs_manacost_inline_deck', 'hs_game_icons', 'fontselect', 'fontsizeselect', 'forecolor', 'backcolor', 'subscript', 'indent', 'media', 'table', 'anchor', 'charmap', 'code', 'pastetext', 'searchreplace', 'wp_adv', 'dfw']) assert.ok(names.includes(kept), `${kept} stays on the toolbar`);
    assert.equal(toolbar.settings[2] + toolbar.settings[3], '', 'two toolbar rows');
    // A 1440 px window leaves the editor ~940 px: the project inserts may move to a second line, nothing more.
    toolbar.lines = (await toolbarRows(page)).lines;
    assert.ok(toolbar.lines.length === 2 && toolbar.lines[0] <= 2 && toolbar.lines[1] === 1, `1440: rows take at most 2 + 1 lines (${toolbar.lines})`);
    for (const label of [/Реклама/, /Баннер/, /Спойлер/, /опрос/i]) assert.equal(toolbar.labels.filter(text => label.test(text)).length, 0, `${label} is not on the toolbar`);
    assert.equal(toolbar.labels.filter(text => /VIP/.test(text)).length, 1, 'one VIP button');
    // Tables keep the full menu of the removed «Таблица» menu on their button.
    const tableButton = page.locator('#wp-content-editor-container .mce-toolbar .mce-i-table');
    await tableButton.click();
    await page.locator('.mce-menu:visible').first().waitFor();
    const tableMenu = page.locator(`#${await page.locator('.mce-menu:visible').last().getAttribute('id')}`);
    const tableItems = await tableMenu.locator('.mce-menu-item .mce-text').allTextContents();
    report.tableMenu = tableItems;
    assert.ok(tableItems.length >= 6, `table button has the table menu (${tableItems.join(', ')})`);
    await tableButton.click();
    await tableMenu.waitFor({ state: 'hidden' });

    // «Изменения карт» is gone from the editor: no side box, no dialog.
    assert.equal(await page.locator('#hs-card-changes, #hs-card-changes-dialog, .hs-card-changes-open').count(), 0, 'card changes box is gone');
    assert.equal(await page.locator('#hs-article-versions').count(), 0, 'article versions panel is gone');

    // Keyboard: closed menus keep Tab short; arrows walk an open menu; Esc and Tab close it.
    await page.locator('#insert-media-button').focus();
    const tabbed = [];
    for (let i = 0; i < keys.length; i++) {
      tabbed.push(await page.evaluate(() => document.activeElement.id));
      await page.keyboard.press('Tab');
    }
    assert.deepEqual(tabbed, keys, 'Tab order: Добавить медиафайл, Вставить, ИИ-помощник');
    const focused = () => page.evaluate(() => { const node = document.activeElement; return node.id || node.dataset.mode || [...node.classList].find(name => name !== 'button'); });
    await page.locator('#hs-editor-toolbar-insert-toggle').focus();
    await page.keyboard.press('ArrowDown');
    assert.equal(await focused(), MENUS['hs-editor-toolbar-insert'][0], 'ArrowDown opens the menu on its first item');
    await page.keyboard.press('ArrowDown');
    assert.equal(await focused(), MENUS['hs-editor-toolbar-insert'][1], 'ArrowDown moves to the next item');
    await page.keyboard.press('End');
    assert.equal(await focused(), MENUS['hs-editor-toolbar-insert'].at(-1), 'End jumps to the last item');
    await page.keyboard.press('ArrowDown');
    assert.equal(await focused(), MENUS['hs-editor-toolbar-insert'][0], 'ArrowDown wraps to the first item');
    await page.keyboard.press('Escape');
    assert.equal(await focused(), 'hs-editor-toolbar-insert-toggle', 'Esc returns to the menu button');
    assert.equal(await page.locator('#hs-editor-toolbar-insert').isHidden(), true, 'Esc closes the menu');
    await page.keyboard.press('Enter');
    await page.locator('#hs-editor-toolbar-insert').waitFor();
    await page.keyboard.press('Tab');
    assert.equal(await focused(), MENUS['hs-editor-toolbar-insert'][0], 'Tab enters the open menu');
    for (let i = 0; i < MENUS['hs-editor-toolbar-insert'].length; i++) await page.keyboard.press('Tab');
    assert.equal(await focused(), 'hs-editor-toolbar-ai-toggle', 'Tab past the last item leaves the menu');
    // The panel closes right after focus has moved on (next task).
    await page.locator('#hs-editor-toolbar-insert').waitFor({ state: 'hidden', timeout: 2000 });
    await page.locator('#hs-editor-toolbar-insert-toggle').click();
    await page.locator('#hs-editor-toolbar-ai-toggle').click();
    assert.equal(await page.locator('#hs-editor-toolbar-insert').isHidden(), true, 'opening one menu closes the other');
    // Click the text right of the open panel: with a one-line toolbar the article starts under the panel.
    const firstParagraph = page.frameLocator('#content_ifr').locator('p').first();
    const paragraphWidth = (await firstParagraph.boundingBox()).width;
    await firstParagraph.click({ position: { x: Math.max(8, paragraphWidth - 40), y: 6 } });
    await page.locator('#hs-editor-toolbar-ai').waitFor({ state: 'hidden' });
    report.checks.push('menu-closes-on-text-click');

    // Every media-row button still opens its own interface; after a native dialog focus returns to the menu button.
    const opens = {
      'insert-media-button': '.media-modal:visible',
      'hs-api-gallery-open': '#hs-api-gallery-dialog[open]',
      'hs-article-cards-open': '#hs-article-cards-dialog[open]',
      'hs-components-open': '#hs-v-dialog[open]',
      'hs-inline-image-open': '.media-modal:visible',
      'su-generator-button': '#su-generator:visible',
      'hs-ad-pick-open': '.hs-ad-pick[open]',
      'hs-page-promos-open': '#hs-page-promos-dialog[open]',
      cards: '#hs-editor-ai-dialog[open]',
    };
    for (const [button, opened] of Object.entries(opens)) {
      const selector = /^[a-z]+$/.test(button) ? `#wp-content-media-buttons [data-mode="${button}"]` : `#wp-content-media-buttons #${button}, #wp-content-media-buttons .${button}`;
      const menu = Object.keys(MENUS).find(id => MENUS[id].includes(button));
      if (menu) await page.locator(`#${menu}-toggle`).click();
      await page.locator(selector).first().click();
      await page.locator(opened).first().waitFor({ timeout: 15000 });
      if (menu) await page.locator(`#${menu}`).waitFor({ state: 'hidden' });
      await page.keyboard.press('Escape');
      await page.locator(opened).first().waitFor({ state: 'hidden', timeout: 15000 }).catch(async () => {
        await page.locator('.media-modal-close:visible, #su-generator-close:visible, dialog[open] [id$="close"]').first().click();
      });
      if (menu && opened.includes('[open]')) {
        await page.waitForFunction(id => document.activeElement?.id === `${id}-toggle`, menu, { timeout: 5000 });
      }
      report.checks.push(`opens:${button}`);
    }

    // A dialog dismissed before the panel's deferred close has run hands focus back to an item that is about to
    // disappear. Holding that close back makes the race certain: focus must still end on the menu button.
    const raced = await page.evaluate(() => {
      const later = window.setTimeout;
      window.setTimeout = (callback, delay, ...rest) => later(callback, Math.max(Number(delay) || 0, 150), ...rest);
      let opened = false;
      try {
        document.getElementById('hs-editor-toolbar-ai-toggle').click();
        opened = !document.getElementById('hs-editor-toolbar-ai').hidden;
        document.querySelector('#wp-content-media-buttons [data-mode="cards"]').click();
        opened &&= document.getElementById('hs-editor-ai-dialog').open && !document.getElementById('hs-editor-toolbar-ai').hidden;
      } finally {
        window.setTimeout = later;
      }
      document.getElementById('hs-editor-ai-dialog').dispatchEvent(new Event('cancel', { cancelable: true }));
      return opened;
    });
    assert.ok(raced, 'the dialog opened while its menu was still open');
    await page.waitForFunction(() => document.activeElement?.id === 'hs-editor-toolbar-ai-toggle' && document.getElementById('hs-editor-toolbar-ai').hidden, null, { timeout: 5000 });
    await page.waitForTimeout(300);
    assert.equal(await page.evaluate(() => document.activeElement?.id), 'hs-editor-toolbar-ai-toggle', 'a dialog dismissed before the menu closes returns focus to the menu button');
    report.checks.push('fast-dismiss-focus-return');

    // «Итог»: WordPress's own preview inside the editor; «Визуально» brings the editor back.
    const finalTab = page.locator('#content-final');
    assert.equal((await finalTab.textContent()).trim(), 'Итог', 'third editor tab');
    await finalTab.click();
    await page.waitForFunction(() => /[?&]preview=true/.test(document.querySelector('#hs-editor-final iframe')?.contentWindow?.location.href || ''), null, { timeout: 45000 });
    const finalFrame = page.frameLocator('#hs-editor-final iframe');
    await finalFrame.locator('.su-note').first().waitFor({ timeout: 30000 });
    assert.ok((await finalFrame.locator('body').innerText()).includes('Второй абзац'), 'the article text in the site layout');
    assert.equal(await page.locator('#wp-content-editor-container').isVisible(), false, 'the editor makes room for the result');
    assert.equal(await finalTab.getAttribute('aria-pressed'), 'true', '«Итог» is the pressed tab');
    // «Итог» is not a mode switch: TinyMCE stays the active editor and WordPress does not remember «Код».
    const mode = await page.evaluate(() => ({ visual: document.getElementById('wp-content-wrap').classList.contains('tmce-active'), setting: window.getUserSetting('editor') }));
    assert.ok(mode.visual && mode.setting !== 'html', `«Итог» keeps the Visual editor (${JSON.stringify(mode)})`);
    assert.match(await page.evaluate(() => document.querySelector('#hs-editor-final iframe').contentWindow.location.search), /[?&]hs_final=1(&|$)/, 'the preview is marked as «Итог»');
    assert.equal(await finalFrame.locator('#wpadminbar').count(), 0, 'no admin bar in the result');
    const finalBox = await page.locator('#wp-content-wrap').boundingBox();
    await afterEditorResize(page, () => page.screenshot({ path: `${shots}/final-1440.png`, clip: { x: finalBox.x, y: finalBox.y, width: finalBox.width, height: Math.min(700, finalBox.height) } }));
    await page.waitForFunction(() => !document.getElementById('hs-editor-final').classList.contains('is-loading'), null, { timeout: 30000 });
    assert.match(await page.locator('.hs-editor-final__status').textContent(), /^Так статью увидят читатели · \d\d:\d\d$/, 'the bar says the result is ready');
    assert.equal(await page.locator('#hs-editor-final.is-loading, #hs-editor-final.is-empty').count(), 0, 'the ready result is not dimmed');
    // The preview page renames its window to WordPress's «Просмотр» target; the frame takes its name back.
    assert.equal(await page.evaluate(() => document.querySelector('#hs-editor-final iframe').contentWindow.name), 'hs-editor-final-frame', '«Просмотр» keeps its own tab');
    await page.locator('#content-tmce').click();
    await page.locator('#wp-content-editor-container').waitFor();
    assert.equal(await page.locator('#hs-editor-final').isHidden(), true, '«Визуально» hides the result');
    assert.equal(await finalTab.getAttribute('aria-pressed'), 'false', '«Итог» released');
    report.checks.push('final-tab-site-preview');

    // Smooth switching: back in the editor the page returns to where the author was; an unchanged
    // article shows the page already built at once; a changed one is rebuilt behind the old page.
    const frameWindow = () => page.evaluate(() => document.querySelector('#hs-editor-final iframe').contentWindow.hsProbe || null);
    await page.evaluate(() => { document.querySelector('#hs-editor-final iframe').contentWindow.hsProbe = 'built'; });
    const before = await page.evaluate(() => {
      window.scrollTo(0, 300);
      const y = window.scrollY;
      document.getElementById('content-final').click();
      return y;
    });
    assert.equal(await page.locator('#hs-editor-final').isVisible(), true, '«Итог» again');
    assert.equal(await page.locator('#hs-editor-final.is-loading').count(), 0, 'an unchanged article is not rebuilt');
    assert.equal(await frameWindow(), 'built', 'the same page, not a new preview');
    await page.evaluate(() => document.getElementById('content-tmce').click());
    await page.waitForFunction(y => Math.abs(window.scrollY - y) <= 2, before, { timeout: 5000 });
    report.checks.push('final-tab-returns-to-place');
    await page.evaluate(() => {
      const editor = window.tinymce.get('content');
      editor.dom.add(editor.getBody(), 'p', { id: 'hs-final-probe' }, 'Абзац для проверки итога');
      editor.nodeChanged();
    });
    await finalTab.click();
    assert.equal(await page.locator('#hs-editor-final.is-loading').count(), 1, 'a changed article is rebuilt');
    assert.equal(await page.locator('#hs-editor-final iframe').isVisible(), true, 'the previous page stays while the new one loads');
    try {
      await finalFrame.locator('text=Абзац для проверки итога').waitFor({ timeout: 45000 });
    } catch (error) {
      console.error(JSON.stringify(await page.evaluate(() => {
        const frame = document.querySelector('#hs-editor-final iframe');
        const body = frame.contentDocument?.body?.innerText || '';
        return { url: frame.contentWindow.location.href, panel: document.getElementById('hs-editor-final').className, status: document.querySelector('.hs-editor-final__status').textContent, textarea: document.getElementById('content').value.slice(-300), body: body.slice(0, 400) };
      })));
      throw error;
    }
    await page.waitForFunction(() => !document.getElementById('hs-editor-final').classList.contains('is-loading'));
    assert.equal(await frameWindow(), null, 'the changed article got a new page');
    await page.locator('#content-tmce').click();
    await page.evaluate(() => {
      const editor = window.tinymce.get('content');
      editor.dom.remove(editor.dom.get('hs-final-probe'));
      editor.nodeChanged();
    });
    report.checks.push('final-tab-rebuilds-changed-article');

    // Saving does not touch the article markup.
    await page.locator('#publish').click();
    await page.waitForURL(/message=1/);
    await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
    report.saved = true;
  }
  await context.close();
}

// A wide window (editor ~1240 px, as on the editors' screens): two rows, one line each, no menu bar.
{
  const { context, page } = await openEditor(1745);
  const rows = await toolbarRows(page);
  report.widths[1745] = { toolbarLines: rows.lines };
  assert.deepEqual(rows.lines, [1, 1], '1745: each toolbar row fits one line');
  assert.equal(await page.locator('#wp-content-editor-container .mce-menubar').count(), 0, '1745: no menu bar');
  await page.screenshot({ path: `${shots}/toolbar-1745.png`, fullPage: true, clip: { x: rows.left, y: rows.top, width: rows.width, height: rows.bottom - rows.top + 8 } });
  await context.close();
}

// Floating toolbar over selected text, on the second article. The phone run does not save,
// so the desktop run starts from the same markup and saves the result.
for (const width of [390, 1440]) {
  const { context, page } = await openEditor(width, 900, fixture.format);
  const frame = page.frameLocator('#content_ifr');
  const content = () => page.evaluate(() => window.tinymce.get('content').getContent());
  const bar = page.locator('.mce-inline-toolbar-grp.hs-selection-toolbar');
  async function selectWord(paragraph) {
    // On a phone editor-expand pins a tall toolbar over the text once the editor scrolls under the
    // admin bar; stop just before that, with the toolbar in flow and the first lines below it.
    await page.evaluate(() => {
      // Drop the previous selection: its toolbar would cover the line above it.
      const editor = window.tinymce.get('content');
      editor.selection.collapse(false);
      editor.nodeChanged();
      const wrap = document.getElementById('wp-content-wrap');
      window.scrollTo(0, wrap.getBoundingClientRect().top + window.scrollY - 60);
    });
    await page.waitForTimeout(200);
    await frame.locator('p').nth(paragraph).dblclick({ position: { x: 8, y: 6 } });
    await bar.waitFor({ state: 'visible' });
    return page.evaluate(() => window.tinymce.get('content').selection.getContent({ format: 'text' }).trim());
  }
  await frame.locator('p').first().click({ position: { x: 60, y: 6 } });
  await page.waitForTimeout(400);
  assert.equal(await bar.isVisible(), false, `${width}: a caret alone shows no toolbar`);

  assert.equal(await selectWord(1), 'Второй', `${width}: double-click selects a word`);
  const geometry = await bar.evaluate(node => {
    const box = node.getBoundingClientRect();
    const frameBox = document.getElementById('content_ifr').getBoundingClientRect();
    const selected = window.tinymce.get('content').selection.getRng().getBoundingClientRect();
    return {
      left: box.left, right: box.right, top: box.top, bottom: box.bottom, limit: document.documentElement.clientWidth,
      selectionTop: selected.top + frameBox.top, selectionBottom: selected.bottom + frameBox.top,
      labels: [...node.querySelectorAll('.mce-btn')].map(button => button.getAttribute('aria-label')),
    };
  });
  report.selection = geometry.labels;
  // Bold, italic, strikethrough and link stay on the main toolbar; over the selection: colours, icon,
  // clear formatting, the five card tooltips and the two AI actions.
  // On a phone the five card buttons are one «Подсказка» button, so the toolbar stays one row.
  const tipLabels = width <= 600 ? ['Подсказка к карте'] : ['Подсказка: карта', 'Подсказка: карта Полей сражений', 'Подсказка: герой Полей сражений', 'Подсказка: хрономальная карта', 'Подсказка: аксессуар, аномалия, тёмный дар, компаньон'];
  assert.equal(geometry.labels.length, 6 + tipLabels.length, `${width}: text colour, background, icon, clear, card tooltips, two AI actions (${geometry.labels})`);
  assert.equal(geometry.labels[2], 'Значок перед текстом', `${width}: icon button label`);
  assert.deepEqual(geometry.labels.slice(4, 4 + tipLabels.length), tipLabels, `${width}: card tooltip buttons`);
  assert.deepEqual(geometry.labels.slice(4 + tipLabels.length), ['ИИ: заполнить карты', 'ИИ: пунктуация и опечатки'], `${width}: AI actions on the selection`);
  const buttonWidths = await bar.evaluate(node => [...node.querySelectorAll('.mce-btn, .mce-separator')].map(item => Math.round(item.getBoundingClientRect().width)));
  assert.ok(geometry.bottom - geometry.top < 60, `${width}: the selection toolbar is one row (${geometry.bottom - geometry.top}px, ${buttonWidths})`);
  if (width <= 600) {
    // One «Подсказка» button opens the card search with the kind chooser on top.
    await bar.locator('.mce-hs-tip-menu button').click();
    const tipBox = page.locator('#hs-card-tip');
    await tipBox.waitFor({ state: 'visible' });
    assert.deepEqual((await tipBox.locator('.hs-card-tip__kinds .hs-card-tip__sub').allTextContents()).map(text => text.trim()), ['Карта', 'Карта БГ', 'Герой', 'Хрономальная', 'Доп. карта'], `${width}: the search offers every kind`);
    await tipBox.locator('.hs-card-tip__kinds .hs-card-tip__sub', { hasText: 'Карта БГ' }).click();
    assert.equal((await tipBox.locator('.hs-card-tip__title').textContent()).trim(), 'Карта Полей сражений', `${width}: a kind switches the search`);
    assert.equal(await tipBox.locator('.hs-card-tip__search').inputValue(), 'Второй', `${width}: the selected word stays in the search`);
    const pickerBox = await tipBox.boundingBox();
    assert.ok(pickerBox.x >= 0 && pickerBox.x + pickerBox.width <= width + 0.5, `${width}: the search fits the phone`);
    await page.screenshot({ path: `${shots}/card-tips-phone-${width}.png` });
    await page.keyboard.press('Escape');
    await tipBox.waitFor({ state: 'hidden' });
    assert.equal(await selectWord(1), 'Второй', `${width}: the word selected again after the search`);
  }
  assert.equal(await bar.locator('.mce-i-bold, .mce-i-italic, .mce-i-strikethrough, .mce-i-link').count(), 0, `${width}: no bold, italic, strikethrough or link over the selection`);
  assert.ok(geometry.left >= -0.5 && geometry.right <= geometry.limit + 0.5, `${width}: selection toolbar inside the viewport`);
  assert.ok(geometry.bottom <= geometry.selectionTop + 1 || geometry.top >= geometry.selectionBottom - 1, `${width}: toolbar does not cover the selection ${JSON.stringify(geometry)}`);
  assert.ok(Math.min(Math.abs(geometry.selectionTop - geometry.bottom), Math.abs(geometry.top - geometry.selectionBottom)) < 40, `${width}: toolbar sits next to the selection`);
  const pad = 40;
  const clip = { x: 0, y: Math.max(0, Math.min(geometry.top, geometry.selectionTop) - pad), width: Math.min(width, 900), height: Math.abs(geometry.selectionBottom - geometry.top) + pad * 2 };
  await page.screenshot({ path: `${shots}/selection-${width}.png`, clip });

  await bar.locator('.mce-colorbutton').first().locator('.mce-open').click();
  const green = page.locator('.mce-colorbutton-grid:visible div[data-mce-color="#00AB00"]');
  await green.waitFor();
  assert.equal(await green.getAttribute('title'), 'Зелёный', `${width}: site colours come first`);
  if (width === 1440) {
    const panel = await page.locator('.mce-floatpanel:visible').boundingBox();
    await page.screenshot({ path: `${shots}/selection-colours-${width}.png`, clip: { x: Math.max(0, panel.x - 20), y: Math.max(0, panel.y - 70), width: panel.width + 40, height: panel.height + 90 } });
  }
  await green.click();
  assert.match(await content(), /<span style="color: #00ab00;?">Второй/i, `${width}: text colour from the selection toolbar`);

  assert.equal(await selectWord(0), 'Первый', `${width}: select the first word`);
  await bar.locator('.dashicons-format-image').click();
  const modal = page.locator('.media-modal:visible');
  await modal.waitFor();
  // A fresh library opens on «Upload files»; the icon is picked from the library tab.
  if (await modal.locator('#menu-item-browse').isVisible()) await modal.locator('#menu-item-browse').click();
  await modal.locator('li.attachment').first().click();
  await modal.locator('.media-button-select').click();
  await modal.waitFor({ state: 'hidden' });
  assert.match(await content(), /<p><img [^>]*class="hs-inline-image"[^>]*>\s*Первый абзац/, `${width}: icon from the media library before the selected text`);
  report.checks.push(`selection:${width}`);
  if (width === 1440) {
    // Subscript, the one menu-bar format the articles use, from its row-2 button.
    await page.evaluate(() => {
      const editor = window.tinymce.get('content');
      if (!editor.settings.toolbar2 || document.querySelectorAll('#wp-content-editor-container .mce-toolbar-grp > div > .mce-toolbar')[1]?.offsetParent === null) editor.execCommand('WP_Adv');
      const text = [...editor.getBody().querySelectorAll('p')].flatMap(p => [...p.childNodes]).find(node => node.nodeType === 3 && node.data.includes('абзац для значка'));
      const range = editor.dom.createRng();
      const start = text.data.indexOf('абзац');
      range.setStart(text, start);
      range.setEnd(text, start + 'абзац'.length);
      editor.selection.setRng(range);
      editor.nodeChanged();
    });
    await page.locator('#wp-content-editor-container .mce-toolbar-grp .mce-i-subscript').click();
    assert.match(await content(), /<sub>абзац<\/sub>/, `${width}: subscript from the toolbar`);

    // AI on the selection: the same dialog as the «ИИ-помощник ▾» menu, scoped to the selected words.
    assert.equal(await selectWord(1), 'Второй', `${width}: select a word for the AI action`);
    await bar.locator('.dashicons-editor-spellcheck').click();
    const aiDialog = page.locator('#hs-editor-ai-dialog[open]');
    await aiDialog.waitFor();
    assert.equal((await aiDialog.locator('#hs-editor-ai-title').textContent()).trim(), 'Пунктуация и опечатки', `${width}: AI dialog from the selection toolbar`);
    assert.match(await aiDialog.locator('#hs-editor-ai-scope').textContent(), /Только выделение/, `${width}: AI works on the selection`);
    await page.keyboard.press('Escape');
    await aiDialog.waitFor({ state: 'detached' });

    // «Значки»: a Hearthstone icon goes into the text as an inline image, at the height of the line.
    await page.evaluate(() => {
      const editor = window.tinymce.get('content');
      editor.selection.select(editor.getBody().lastChild, true);
      editor.selection.collapse(false);
      editor.nodeChanged();
    });
    await page.locator('#wp-content-editor-container .mce-hs-game-icons-button button').click();
    const iconPanel = page.locator('.hs-game-icons');
    await iconPanel.waitFor();
    assert.equal(await iconPanel.locator('.hs-game-icons__item').count(), 332, 'all game icons in the panel');
    assert.deepEqual(await iconPanel.locator('.hs-game-icons__tab').allTextContents(), ['Оформление', 'Классы', 'Герои', 'Силы героев', 'Характеристики', 'Редкость', 'Поля сражений: таверна', 'Поля сражений: типы', 'Игровой интерфейс', 'Эмоции БГ']);
    // One group at a time: «Оформление» (screws, rivet, star, flame, arrow) first.
    assert.equal(await iconPanel.locator('.hs-game-icons__item:visible').count(), 7, 'the first tab shows the ornaments');
    assert.equal(await iconPanel.locator('[data-hs-icon="deco-screw"]').isVisible(), true, 'the screw is offered');
    const iconBox = await iconPanel.boundingBox();
    assert.ok(iconBox.x >= 0 && iconBox.x + iconBox.width <= width + 0.5, 'icon panel inside the viewport');
    await page.screenshot({ path: `${shots}/game-icons-${width}.png`, clip: { x: Math.max(0, iconBox.x - 8), y: Math.max(0, iconBox.y - 48), width: iconBox.width + 16, height: iconBox.height + 56 } });
    await iconPanel.locator('.hs-game-icons__tab', { hasText: 'Классы' }).click();
    assert.equal(await iconPanel.locator('.hs-game-icons__item:visible').count(), 12, '«Классы» shows twelve classes');
    await iconPanel.locator('[data-hs-icon="class-mage"]').click();
    await iconPanel.waitFor({ state: 'hidden' });
    const withIcon = await content();
    assert.match(withIcon, /<img [^>]*class="hs-inline-image hs-game-icon"[^>]*>/, 'game icon inserted inline');
    assert.match(withIcon, /<img [^>]*src="[^"]*\/hs-editor-toolbar\/game-icons\/class-mage\.webp"[^>]*alt="Маг"|<img [^>]*alt="Маг"[^>]*src="[^"]*\/hs-editor-toolbar\/game-icons\/class-mage\.webp"/, 'mage icon with its name');
    const iconHeight = await page.frameLocator('#content_ifr').locator('img.hs-inline-image.hs-game-icon').evaluate(img => img.getBoundingClientRect().height / parseFloat(getComputedStyle(img.parentElement).fontSize));
    assert.ok(iconHeight > 0.8 && iconHeight < 1.2, `the icon is as tall as the text in the editor (${iconHeight})`);
    // «Крупно слева»: a hero portrait at its own size, floated left like the VIP articles' portraits.
    await page.locator('#wp-content-editor-container .mce-hs-game-icons-button button').click();
    await iconPanel.waitFor();
    assert.equal(await iconPanel.locator('.hs-game-icons__tab[aria-selected="true"]').textContent(), 'Классы', 'the panel reopens on the last tab');
    await iconPanel.locator('.hs-game-icons__size-option', { hasText: 'Крупно слева' }).click();
    await iconPanel.locator('.hs-game-icons__tab', { hasText: 'Герои' }).click();
    await iconPanel.locator('[data-hs-icon="hero-mage"]').click();
    await iconPanel.waitFor({ state: 'hidden' });
    assert.match(await content(), /<img [^>]*class="alignleft hs-game-icon"[^>]*hero-mage\.webp[^>]*>|<img [^>]*hero-mage\.webp[^>]*class="alignleft hs-game-icon"[^>]*>/, 'hero portrait floated left');
    const portrait = await page.frameLocator('#content_ifr').locator('img.alignleft.hs-game-icon').evaluate(img => ({ height: img.getBoundingClientRect().height, float: getComputedStyle(img).float }));
    assert.ok(portrait.height > 40 && portrait.float === 'left', `portrait at its own size (${JSON.stringify(portrait)})`);

    // VIP: with nothing selected the dialog offers an empty lock; a selection goes under the lock as it is.
    await page.locator('#wp-content-editor-container .mce-hs-vip-button button').click();
    const vip = page.locator('#svl-vip-dialog[open]');
    await vip.waitFor();
    assert.match(await vip.locator('.svl-vip-scope').textContent(), /Ничего не выделено/, 'empty selection explained');
    assert.equal((await vip.locator('.svl-vip-submit').textContent()).trim(), 'Вставить замок');
    // The dialog shows the lock as readers see it, rendered by the plugin with the site's styles.
    await vip.frameLocator('iframe.svl-vip-preview').locator('.svl-wrapper').first().waitFor({ timeout: 20000 });
    assert.equal(await vip.locator('iframe.svl-vip-preview').getAttribute('sandbox'), 'allow-same-origin', 'the preview frame may not run scripts');
    assert.equal(await vip.locator('iframe.svl-vip-preview').evaluate(frame => frame.contentDocument.scripts.length), 0, 'the preview page has no scripts');
    await vip.getByRole('button', { name: 'Отмена', exact: true }).click();
    await vip.waitFor({ state: 'hidden' });
    await page.evaluate(() => {
      const editor = window.tinymce.get('content');
      editor.selection.select(editor.getBody().querySelectorAll('p')[1], true);
      editor.nodeChanged();
    });
    await page.locator('#wp-content-editor-container .mce-hs-vip-button button').click();
    await vip.waitFor();
    assert.match(await vip.locator('.svl-vip-scope').textContent(), /Под замок уйдут выделенные абзацы целиком: 1 абзац, \d+ символ(а|ов)?, 2 картинки\./, 'selection size explained');
    assert.equal((await vip.locator('.svl-vip-submit').textContent()).trim(), 'Закрыть выделенное');
    await vip.locator('input[name="code"]').fill('test-code');
    // Quotes and brackets in the teaser must neither end the attribute nor close the tag.
    await vip.locator('textarea[name="teaser"]').fill('Колода "Wild" [гайд] /]');
    // A look from the plugin's themes: the preview follows the choice.
    await vip.locator('select[name="theme"]').selectOption('dark');
    await vip.frameLocator('iframe.svl-vip-preview').locator('.svl-theme-dark').first().waitFor({ timeout: 20000 });
    await vip.locator('.svl-vip-submit').click();
    await vip.waitFor({ state: 'hidden' });
    assert.match(await content(), /<p>\[vip_locker code="test-code" theme="dark" teaser="Колода \u201dWild\u201d \(гайд\) \/\)"\]<\/p>\s*<p>[\s\S]*Второй[\s\S]*class-mage\.webp[\s\S]*<\/p>\s*<p>\[\/vip_locker\]<\/p>/, 'the selected paragraph, icon included, under the lock');
    // With the cursor inside the lock, VIP edits that lock instead of adding another one.
    await page.evaluate(() => {
      const editor = window.tinymce.get('content');
      const paragraph = [...editor.getBody().querySelectorAll('p')].find(node => node.textContent.includes('Второй'));
      editor.selection.select(paragraph, true);
      editor.selection.collapse(true);
      editor.nodeChanged();
    });
    await page.locator('#wp-content-editor-container .mce-hs-vip-button button').click();
    await vip.waitFor();
    assert.equal((await vip.locator('#svl-vip-title').textContent()).trim(), 'VIP-замок: изменить', 'the dialog edits the lock');
    assert.equal(await vip.locator('input[name="code"]').inputValue(), 'test-code', 'the lock code is prefilled');
    assert.equal((await vip.locator('.svl-vip-submit').textContent()).trim(), 'Сохранить');
    await vip.locator('input[name="code"]').fill('new-code');
    await vip.locator('.svl-vip-submit').click();
    await vip.waitFor({ state: 'hidden' });
    const edited = await content();
    assert.equal((edited.match(/\[vip_locker\b/g) || []).length, 1, 'still one lock');
    assert.equal(await page.evaluate(() => window.tinymce.get('content').getBody().querySelectorAll('p p').length), 0, 'no paragraph nested in another');
    assert.match(edited, /\[vip_locker code="new-code" theme="dark" teaser="Колода \u201dWild\u201d \(гайд\) \/\)"\]/, 'the lock keeps its look and teaser with the new code');
    await page.locator('#publish').click();
    await page.waitForURL(/message=1/);
    report.formatted = true;
  }
  await context.close();
}

// VIP safety on a published article, never saved: a lock is never widened into another lock, edits keep
// every attribute, and an empty lock leaves the block around the cursor in place.
{
  const { context, page } = await openEditor(1440, 900, fixture.post);
  const vip = page.locator('#svl-vip-dialog[open]');
  const vipButton = page.locator('#wp-content-editor-container .mce-hs-vip-button button');
  const content = () => page.evaluate(() => window.tinymce.get('content').getContent());
  const setup = (html, select) => page.evaluate(([markup, mode]) => {
    const editor = window.tinymce.get('content');
    editor.setContent(markup);
    const blocks = editor.getBody().children;
    const range = editor.getDoc().createRange();
    if (mode === 'shift-down') { range.setStart(blocks[0].firstChild, 0); range.setEnd(blocks[1], 0); }
    if (mode === 'into-lock') { range.setStart(blocks[0].firstChild, 0); range.setEnd(blocks[2].firstChild, 3); }
    if (mode === 'inside-lock') { range.setStart(blocks[1].firstChild, 2); range.collapse(true); }
    if (mode === 'table-cell') { range.setStart(editor.getBody().querySelector('td'), 0); range.collapse(true); }
    if (mode === 'inline-caret') { range.setStart(blocks[1].firstChild, 1); range.collapse(true); }
    if (mode === 'inline-select') { range.setStart(blocks[1].firstChild, 0); range.setEnd(blocks[1].firstChild, blocks[1].firstChild.length); }
    if (mode === 'shift-up') { range.setStart(blocks[2], blocks[2].childNodes.length); range.setEnd(blocks[3].firstChild, blocks[3].firstChild.length); }
    editor.selection.setRng(range);
    editor.nodeChanged();
  }, [html, select]);
  const locked = '<p>Public 0</p><p>[vip_locker code="x1"]</p><p>Secret</p><p>[/vip_locker]</p>';

  // Shift+Down from the paragraph before a lock ends at the start of its opening line: only «Public 0» is wrapped.
  await setup(locked, 'shift-down');
  await vipButton.click();
  await vip.waitFor();
  assert.match(await vip.locator('.svl-vip-scope').textContent(), /: 1 абзац, /, 'the next block is not taken');
  await vip.locator('.svl-vip-submit').click();
  await vip.waitFor({ state: 'detached' });
  assert.match(await content(), /^<p>\[vip_locker code="[^"]+"\]<\/p>\s*<p>Public 0<\/p>\s*<p>\[\/vip_locker\]<\/p>\s*<p>\[vip_locker code="x1"\]<\/p>\s*<p>Secret<\/p>\s*<p>\[\/vip_locker\]<\/p>$/, 'the existing lock stays whole');

  // A selection running into a lock is refused: nothing closed may become public.
  await setup(locked, 'into-lock');
  await vipButton.click();
  await vip.waitFor();
  assert.match(await vip.locator('.svl-vip-scope').textContent(), /задевает другой VIP-замок/, 'the refusal is explained');
  assert.equal(await vip.locator('.svl-vip-submit').isDisabled(), true, 'the lock cannot be inserted');
  await vip.getByRole('button', { name: 'Отмена', exact: true }).click();
  await vip.waitFor({ state: 'detached' });
  assert.equal(await content(), locked, 'the article is unchanged');

  // Editing keeps every attribute in every quoting style and changes only what the author changed.
  await setup(`<p>[vip_locker code=KEEP123 theme='dark' garland="0" message="M"]</p><p>Secret</p><p>[/vip_locker]</p>`, 'inside-lock');
  await vipButton.click();
  await vip.waitFor();
  assert.equal(await vip.locator('input[name="code"]').inputValue(), 'KEEP123', 'an unquoted code is read');
  assert.equal(await vip.locator('select[name="theme"]').inputValue(), 'dark', 'a single-quoted theme is read');
  await vip.locator('textarea[name="teaser"]').fill('Новый тизер');
  await vip.locator('.svl-vip-submit').click();
  await vip.waitFor({ state: 'detached' });
  assert.match(await content(), /^<p>\[vip_locker code="KEEP123" theme="dark" garland="0" message="M" teaser="Новый тизер"\]<\/p>/, 'the other attributes stay');

  // A lock whose opening tag shares its paragraph with text («[vip_locker]<br>…»): the cursor or a selection
  // inside it must not get a new lock, which would close it early and publish the rest.
  const inlineLock = '<p>[vip_locker code="K"]<br>S1</p><p>S2</p><p>S3<br>[/vip_locker]</p>';
  for (const mode of ['inline-caret', 'inline-select']) {
    await setup(inlineLock, mode);
    const untouched = await content();
    await vipButton.click();
    await vip.waitFor();
    assert.match(await vip.locator('.svl-vip-scope').textContent(), /начинается в одном абзаце с текстом/, `${mode}: the inline lock is recognised`);
    assert.equal(await vip.locator('.svl-vip-submit').isDisabled(), true, `${mode}: nothing can be inserted`);
    await vip.getByRole('button', { name: 'Отмена', exact: true }).click();
    await vip.waitFor({ state: 'detached' });
    assert.equal(await content(), untouched, `${mode}: the article is unchanged`);
  }

  // Shift+Up from below a lock starts on its closing line: only the new paragraph is wrapped.
  await setup('<p>[vip_locker code="x1"]</p><p>Secret</p><p>[/vip_locker]</p><p>Public 1</p>', 'shift-up');
  await vipButton.click();
  await vip.waitFor();
  assert.match(await vip.locator('.svl-vip-scope').textContent(), /: 1 абзац, /, 'the closing line is not taken');
  await vip.locator('.svl-vip-submit').click();
  await vip.waitFor({ state: 'detached' });
  assert.match(await content(), /^<p>\[vip_locker code="x1"\]<\/p>\s*<p>Secret<\/p>\s*<p>\[\/vip_locker\]<\/p>\s*<p>\[vip_locker code="[^"]+"\]<\/p>\s*<p>Public 1<\/p>\s*<p>\[\/vip_locker\]<\/p>$/, 'the existing lock stays whole');

  // The cursor on a lock's own opening line edits that lock (a new lock there would land inside it), and
  // clearing its code would switch it to the site's default code: that is refused.
  await setup(locked, 'inside-lock');
  await vipButton.click();
  await vip.waitFor();
  assert.equal((await vip.locator('#svl-vip-title').textContent()).trim(), 'VIP-замок: изменить', 'the opening line belongs to its lock');
  assert.equal(await vip.locator('input[name="code"]').inputValue(), 'x1');
  await vip.locator('input[name="code"]').fill('');
  assert.equal(await vip.locator('.svl-vip-submit').isDisabled(), true, 'an empty code cannot be saved');
  await vip.getByRole('button', { name: 'Отмена', exact: true }).click();
  await vip.waitFor({ state: 'detached' });

  // A gallery view (non-editable) selected inside a lock puts the selection on the body itself; the caret
  // can sit on the body between blocks too. Both belong to the lock: the dialog edits it, nothing is inserted.
  await page.evaluate(() => window.tinymce.get('content').setContent('<p>[vip_locker code="x1"]</p><p>Secret A</p><p>[gallery ids="1"]</p><p>Secret B</p><p>[/vip_locker]</p>'));
  await page.waitForFunction(() => window.tinymce.get('content').getBody().querySelector('.wpview'), null, { timeout: 15000 });
  for (const mode of ['view', 'body-caret']) {
    const untouched = await content();
    await page.evaluate(selection => {
      const editor = window.tinymce.get('content');
      const body = editor.getBody();
      const index = [...body.childNodes].indexOf(body.querySelector('.wpview'));
      const range = editor.getDoc().createRange();
      range.setStart(body, selection === 'view' ? index : 2);
      if (selection === 'view') range.setEnd(body, index + 1); else range.collapse(true);
      editor.selection.setRng(range);
    }, mode);
    await vipButton.click();
    await vip.waitFor();
    assert.equal((await vip.locator('#svl-vip-title').textContent()).trim(), 'VIP-замок: изменить', `${mode}: the position inside the lock is recognised`);
    await vip.getByRole('button', { name: 'Отмена', exact: true }).click();
    await vip.waitFor({ state: 'detached' });
    assert.equal(await content(), untouched, `${mode}: the article is unchanged`);
  }

  // An escaped closing tag in the text still closes a lock in WordPress: wrapping such a paragraph is refused,
  // while an escaped opening tag (documentation) does not block the paragraphs below it.
  await setup('<p>Write [[/vip_locker]] to close.</p><p>Paid part</p>', 'shift-down');
  await page.evaluate(() => {
    const editor = window.tinymce.get('content');
    const blocks = editor.getBody().children;
    const range = editor.getDoc().createRange();
    range.setStart(blocks[0].firstChild, 0);
    range.setEnd(blocks[1].firstChild, blocks[1].firstChild.length);
    editor.selection.setRng(range);
  });
  await vipButton.click();
  await vip.waitFor();
  assert.equal(await vip.locator('.svl-vip-submit').isDisabled(), true, 'an escaped closing tag in the selection is refused');
  await vip.getByRole('button', { name: 'Отмена', exact: true }).click();
  await vip.waitFor({ state: 'detached' });
  await setup('<p>Use [[vip_locker code="x"]] in the editor.</p><p>Below</p>', 'inside-lock');
  await vipButton.click();
  await vip.waitFor();
  assert.equal((await vip.locator('.svl-vip-submit').textContent()).trim(), 'Вставить замок', 'an escaped opening tag is not a lock');
  assert.equal(await vip.locator('.svl-vip-submit').isDisabled(), false);
  await vip.getByRole('button', { name: 'Отмена', exact: true }).click();
  await vip.waitFor({ state: 'detached' });

  // An empty lock from a table cell goes after the table and keeps it.
  await setup('<table><tbody><tr><td></td></tr></tbody></table>', 'table-cell');
  await vipButton.click();
  await vip.waitFor();
  await vip.locator('.svl-vip-submit').click();
  await vip.waitFor({ state: 'detached' });
  const afterTable = await content();
  assert.match(afterTable, /<table[\s\S]*<\/table>\s*<p>\[vip_locker code="[^"]+"\]<\/p>/, 'the table stays, the lock follows it');
  report.checks.push('vip-safety');
  await context.close();
}

// Card tooltips over selected words: the search opens under the selection, filled with the words;
// the card picked wraps them in [hs_card] / [hs_bg] and the author's wording stays.
{
  const { context, page } = await openEditor(1440, 1000, fixture.tips);
  const bar = page.locator('.mce-inline-toolbar-grp.hs-selection-toolbar');
  const tip = page.locator('#hs-card-tip');
  const content = () => page.evaluate(() => window.tinymce.get('content').getContent());
  async function select(words) {
    await page.evaluate(text => {
      const editor = window.tinymce.get('content');
      editor.focus();
      const walker = editor.getDoc().createTreeWalker(editor.getBody(), NodeFilter.SHOW_TEXT);
      let node = walker.nextNode();
      while (node && !node.data.includes(text)) node = walker.nextNode();
      const range = editor.dom.createRng();
      range.setStart(node, node.data.indexOf(text));
      range.setEnd(node, node.data.indexOf(text) + text.length);
      // WordPress shows the floating toolbar only over a selection in view.
      (range.startContainer.parentElement || range.startContainer).scrollIntoView({ block: 'center' });
      editor.selection.setRng(range);
      editor.nodeChanged();
    }, words);
    await bar.waitFor({ state: 'visible' });
  }
  async function pick(words, button, options = {}) {
    await select(words);
    await bar.locator(`.mce-btn[aria-label="${button}"]`).click();
    await tip.waitFor({ state: 'visible' });
    const input = tip.locator('.hs-card-tip__search');
    assert.equal(await input.inputValue(), words.trim(), `«${words}»: the search starts from the selected words`);
    if (options.sub) await tip.locator('.hs-card-tip__sub', { hasText: options.sub }).click();
    if (options.query) await input.fill(options.query);
    const first = tip.locator('.hs-card-tip__option').first();
    await first.waitFor();
    if (options.expect) assert.match(await first.locator('.hs-card-tip__name').textContent(), options.expect, `«${words}»: the first card found`);
    if (options.shot) {
      const box = await tip.boundingBox();
      await page.screenshot({ path: `${shots}/card-tips-${options.shot}.png`, clip: { x: Math.max(0, box.x - 24), y: Math.max(0, box.y - 90), width: box.width + 48, height: box.height + 110 } });
    }
    await input.press('Enter');
    await tip.waitFor({ state: 'hidden' });
  }
  // Ready-made tooltips in the text. The editor has no hs-tooltip.css, and a set icon is an SVG without a size
  // of its own: every one used to fill the column.
  const readyIcons = page.frameLocator('#content_ifr').locator('.hs-card-tooltip img');
  assert.equal(await readyIcons.count(), 3, 'a set icon, a tavern tier and a marker');
  for (const icon of await readyIcons.all()) {
    await icon.scrollIntoViewIfNeeded();
    const { name, loaded, lines } = await icon.evaluate(async img => {
      await img.decode().catch(() => {});
      return { name: img.className, loaded: img.naturalWidth > 0, lines: img.getBoundingClientRect().height / parseFloat(getComputedStyle(img.parentElement).fontSize) };
    });
    assert.ok(loaded, `${name}: the address leads to the file`);
    assert.ok(lines > 0.8 && lines < 1.2, `${name}: as tall as the text in the editor (${lines})`);
  }
  await pick('Сточной крысой', 'Подсказка: карта Полей сражений', { expect: /Сточная крыса/, shot: 'bg' });
  // A double-click also takes the next space; it stays outside the shortcode (the site trims labels).
  await pick('Вандар ', 'Подсказка: герой Полей сражений', { expect: /Вандар/, shot: 'hero' });
  await pick('Дарнасский пирог', 'Подсказка: аксессуар, аномалия, тёмный дар, компаньон', { expect: /Дарнасский пирог/, shot: 'extra' });
  await pick('Хрономальная гниль', 'Подсказка: хрономальная карта', { expect: /Хрономальная гниль/ });
  await pick('Сакральный дар', 'Подсказка: аксессуар, аномалия, тёмный дар, компаньон', { sub: 'Тёмный дар', expect: /Сакральный дар/ });
  // After a self-closing [hs_card id="…" /] in the same paragraph a card tooltip is allowed.
  await pick('Лирой', 'Подсказка: карта', { expect: /Лирой/, shot: 'card' });
  // Dragged past the end of a line: the selection ends after the <br>, which must stay in the text.
  await page.evaluate(() => {
    const editor = window.tinymce.get('content');
    editor.focus();
    const walker = editor.getDoc().createTreeWalker(editor.getBody(), NodeFilter.SHOW_TEXT);
    let node = walker.nextNode();
    while (node && !node.data.includes('Черепашонок')) node = walker.nextNode();
    const next = node.nextSibling.nextSibling;
    const range = editor.dom.createRng();
    range.setStart(node, node.data.indexOf('Черепашонок'));
    range.setEnd(next, 0);
    // WordPress shows the floating toolbar only over a selection in view.
    (range.startContainer.parentElement || range.startContainer).scrollIntoView({ block: 'center' });
    editor.selection.setRng(range);
    editor.nodeChanged();
  });
  await bar.waitFor({ state: 'visible' });
  await bar.locator('.mce-btn[aria-label="Подсказка: карта Полей сражений"]').click();
  await tip.waitFor({ state: 'visible' });
  await tip.locator('.hs-card-tip__option').first().waitFor();
  await tip.locator('.hs-card-tip__search').press('Enter');
  await tip.waitFor({ state: 'hidden' });
  const html = await content();
  assert.match(html, /\[hs_bg id="BG19_010"\]Сточной крысой\[\/hs_bg\]/, 'BG minion wrapped');
  assert.match(html, /\[hs_bg id="[^"]+" kind="dark_gift"\]Сакральный дар\[\/hs_bg\]/, 'dark gift keeps its kind');
  assert.match(html, /\[hs_card id="[^"]+"\]Лирой\[\/hs_card\]/, 'constructed card wrapped');
  assert.match(html, /\]Вандар\[\/hs_bg\] и через/, 'the space after the selection stays outside the shortcode');
  assert.match(html, /\]Черепашонок\[\/hs_bg\]<br ?\/?>\s*и всё/, 'a line break at the edge of the selection stays in the text');

  async function refused(setup, reason) {
    await page.evaluate(setup);
    await bar.waitFor({ state: 'visible' });
    await bar.locator('.mce-btn[aria-label="Подсказка: карта"]').click();
    await tip.waitFor({ state: 'visible' });
    assert.equal(await tip.locator('.hs-card-tip__search').isDisabled(), true, `${reason}: no search`);
    assert.match(await tip.locator('.hs-card-tip__status').textContent(), reason, `${reason}: the refusal says why`);
    await page.keyboard.press('Escape');
    await tip.waitFor({ state: 'hidden' });
  }
  // A link in the selection would vanish from the tooltip label on the site.
  await refused(() => {
    const editor = window.tinymce.get('content');
    editor.focus();
    const link = editor.getBody().querySelector('a[href="https://example.test/"]');
    const range = editor.dom.createRng();
    range.setStart(link.previousSibling, 0);
    range.setEnd(link.firstChild, 5);
    // WordPress shows the floating toolbar only over a selection in view.
    (range.startContainer.parentElement || range.startContainer).scrollIntoView({ block: 'center' });
    editor.selection.setRng(range);
    editor.nodeChanged();
  }, /ссылка, картинка или другое оформление/);
  // Part of a shortcode tag in the selection.
  await refused(() => {
    const editor = window.tinymce.get('content');
    editor.focus();
    const walker = editor.getDoc().createTreeWalker(editor.getBody(), NodeFilter.SHOW_TEXT);
    let node = walker.nextNode();
    while (node && !node.data.includes('BG19_010"]Сточная')) node = walker.nextNode();
    const at = node.data.indexOf('BG19_010"]Сточ');
    const range = editor.dom.createRng();
    range.setStart(node, at);
    range.setEnd(node, at + 'BG19_010"]Сточ'.length);
    // WordPress shows the floating toolbar only over a selection in view.
    (range.startContainer.parentElement || range.startContainer).scrollIntoView({ block: 'center' });
    editor.selection.setRng(range);
    editor.nodeChanged();
  }, /шорткод/);
  // Inside a shortcode attribute: the unclosed «[» before the selection.
  await refused(() => {
    const editor = window.tinymce.get('content');
    editor.focus();
    const walker = editor.getDoc().createTreeWalker(editor.getBody(), NodeFilter.SHOW_TEXT);
    let node = walker.nextNode();
    while (node && !node.data.includes('BG19_010"]Сточная')) node = walker.nextNode();
    const at = node.data.indexOf('BG19_010');
    const range = editor.dom.createRng();
    range.setStart(node, at);
    range.setEnd(node, at + 'BG19_010'.length);
    // WordPress shows the floating toolbar only over a selection in view.
    (range.startContainer.parentElement || range.startContainer).scrollIntoView({ block: 'center' });
    editor.selection.setRng(range);
    editor.nodeChanged();
  }, /Выделение задевает шорткод/);
  // WordPress pairs an [hs_card …] without its closing tag with the next [/hs_card] in the post:
  // a card tooltip after it is refused, in the same paragraph and later.
  for (const words of ['Сточная крыса после', 'Лирой Дженкинс снова']) {
    await page.evaluate(text => {
      const editor = window.tinymce.get('content');
      editor.focus();
      const walker = editor.getDoc().createTreeWalker(editor.getBody(), NodeFilter.SHOW_TEXT);
      let node = walker.nextNode();
      while (node && !node.data.includes(text)) node = walker.nextNode();
      const range = editor.dom.createRng();
      range.setStart(node, node.data.indexOf(text));
      range.setEnd(node, node.data.indexOf(text) + text.length);
      // WordPress shows the floating toolbar only over a selection in view.
      (range.startContainer.parentElement || range.startContainer).scrollIntoView({ block: 'center' });
      editor.selection.setRng(range);
      editor.nodeChanged();
    }, words);
    await bar.waitFor({ state: 'visible' });
    await bar.locator('.mce-btn[aria-label="Подсказка: карта"]').click();
    await tip.waitFor({ state: 'visible' });
    assert.equal(await tip.locator('.hs-card-tip__search').isDisabled(), true, `«${words}»: no card tooltip after an unclosed [hs_card]`);
    assert.match(await tip.locator('.hs-card-tip__status').textContent(), /без закрывающего/, `«${words}»: the refusal says why`);
    await page.keyboard.press('Escape');
    await tip.waitFor({ state: 'hidden' });
  }
  // An escaped [[hs_bg …]] still pairs with a later [/hs_bg] in WordPress: a BG tooltip after it is refused.
  await select('Мурлок');
  await bar.locator('.mce-btn[aria-label="Подсказка: карта Полей сражений"]').click();
  await tip.waitFor({ state: 'visible' });
  assert.equal(await tip.locator('.hs-card-tip__search').isDisabled(), true, 'no BG tooltip after an escaped [[hs_bg]]');
  assert.match(await tip.locator('.hs-card-tip__status').textContent(), /без закрывающего/, 'the escaped tag refusal says why');
  await page.keyboard.press('Escape');
  await tip.waitFor({ state: 'hidden' });
  // A Battlegrounds tooltip after it is a different shortcode and stays allowed.
  await select('Сточная крыса после');
  await bar.locator('.mce-btn[aria-label="Подсказка: карта Полей сражений"]').click();
  await tip.waitFor({ state: 'visible' });
  assert.equal(await tip.locator('.hs-card-tip__search').isDisabled(), false, 'an unclosed [hs_card] does not block a Battlegrounds tooltip');
  await page.keyboard.press('Escape');
  await tip.waitFor({ state: 'hidden' });

  // Inside an existing tooltip the search refuses and points to «Код».
  // The first text with these words is the label of the ready tooltip in the third paragraph.
  await select('Сточная крыса');
  await bar.locator('.mce-btn[aria-label="Подсказка: карта Полей сражений"]').click();
  await tip.waitFor({ state: 'visible' });
  assert.equal(await tip.locator('.hs-card-tip__search').isDisabled(), true, 'no search inside a tooltip');
  assert.match(await tip.locator('.hs-card-tip__status').textContent(), /уже внутри подсказки/, 'the refusal says why');
  await page.keyboard.press('Escape');
  await tip.waitFor({ state: 'hidden' });
  assert.equal(await content(), html, 'a refused search changes nothing');
  await page.locator('#publish').click();
  await page.waitForURL(/message=1/);
  report.checks.push('card-tips');
  await context.close();
}

await browser.close();
assert.deepEqual(report.errors, [], 'no page errors');
writeFileSync('.artifacts/editor-toolbar/report.json', JSON.stringify(report, null, 2));
console.log(JSON.stringify({ widths: report.widths, rows: report.toolbar.settings, errors: report.errors }, null, 1));
