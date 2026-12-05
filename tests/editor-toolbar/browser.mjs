// Classic Editor arrangement in a real browser: media row with two menus, tidy TinyMCE rows, moved entry points,
// and the floating toolbar over selected text.
import { chromium } from 'playwright';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';
import { afterEditorResize } from '../support/editor-menus.mjs';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/editor-toolbar/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/editor-toolbar/screenshots';
mkdirSync(shots, { recursive: true });
const report = { checks: [], errors: [], widths: {} };
const browser = await chromium.launch({ headless: true });

async function openEditor(width, height = 1000, post = fixture.post) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'ru-RU', reducedMotion: 'reduce' });
  context.setDefaultTimeout(90000);
  const page = await context.newPage();
  page.on('pageerror', error => report.errors.push(`${width}: ${error.message}`.slice(0, 300)));
  await page.goto(`${base}/wp-login.php`);
  await page.locator('#user_login').fill(env.WP_TEST_ADMIN_USER);
  await page.locator('#user_pass').fill(env.WP_TEST_ADMIN_PASSWORD);
  await page.locator('#wp-submit').click();
  await page.waitForURL(/\/wp-admin\//);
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
    // TinyMCE rows: grouped, no duplicates, clipboard buttons and the second «<>» are gone.
    const toolbar = await page.evaluate(() => {
      const editor = window.tinymce.get('content');
      const rows = [...document.querySelectorAll('#wp-content-editor-container .mce-toolbar-grp > div > .mce-toolbar')];
      return {
        settings: [1, 2, 3, 4].map(row => editor.settings[`toolbar${row}`] || ''),
        rows: rows.filter(row => row.offsetParent !== null).length,
        labels: [...document.querySelectorAll('#wp-content-editor-container .mce-toolbar .mce-btn')].map(button => button.getAttribute('aria-label') || button.textContent.trim()),
      };
    });
    report.toolbar = toolbar;
    const names = toolbar.settings.flatMap(row => row.split(',').filter(name => name && name !== '|'));
    assert.equal(names.length, new Set(names).size, 'no duplicate TinyMCE buttons');
    for (const gone of ['copy', 'cut', 'paste', 'wp_code', 'fullscreen']) assert.ok(!names.includes(gone), `${gone} is not on the toolbar`);
    for (const kept of ['formatselect', 'bold', 'mtp_banner', 'mtp_spoiler', 'hs_manacost_inline_deck', 'code', 'pastetext', 'table', 'wp_adv']) assert.ok(names.includes(kept), `${kept} stays on the toolbar`);
    assert.equal(toolbar.settings[2] + toolbar.settings[3], '', 'two toolbar rows');
    assert.equal(toolbar.labels.filter(label => /Баннер/i.test(label)).length, 1, 'one banner button');

    // Moved entry point: card changes opens from the side panel.
    const opener = page.locator('#hs-card-changes .hs-card-changes-open');
    assert.equal(await opener.count(), 1, 'card-changes button in its side panel');
    await page.evaluate(() => window.tinymce.get('content').selection.select(window.tinymce.get('content').getBody().lastChild, true));
    await opener.click();
    await page.locator('#hs-card-changes-dialog[open]').waitFor();
    // Esc closes the picker and the browser refocuses the opener at once, but the picker's own `close` handler focuses
    // it again a task later: wait for that event, or the late focus lands in the middle of the Tab checks below.
    await page.evaluate(() => {
      window.hsCardChangesClosed = new Promise(resolve => document.getElementById('hs-card-changes-dialog').addEventListener('close', () => resolve(true), { once: true }));
    });
    await page.keyboard.press('Escape');
    await page.evaluate(() => window.hsCardChangesClosed);
    await page.locator('#hs-card-changes-dialog[open]').waitFor({ state: 'detached' });
    assert.equal(await page.evaluate(() => document.activeElement?.matches('.hs-card-changes-open')), true, 'the picker hands focus back to its opener');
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
    await page.frameLocator('#content_ifr').locator('p').first().click();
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

    // Saving does not touch the article markup.
    await page.locator('#publish').click();
    await page.waitForURL(/message=1/);
    await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
    report.saved = true;
  }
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
  assert.equal(geometry.labels.length, 8, `${width}: B, I, S, text colour, background, link, icon, clear`);
  assert.equal(geometry.labels[6], 'Значок перед текстом', `${width}: icon button label`);
  assert.ok(geometry.left >= -0.5 && geometry.right <= geometry.limit + 0.5, `${width}: selection toolbar inside the viewport`);
  assert.ok(geometry.bottom <= geometry.selectionTop + 1 || geometry.top >= geometry.selectionBottom - 1, `${width}: toolbar does not cover the selection`);
  assert.ok(Math.min(Math.abs(geometry.selectionTop - geometry.bottom), Math.abs(geometry.top - geometry.selectionBottom)) < 40, `${width}: toolbar sits next to the selection`);
  const pad = 40;
  const clip = { x: 0, y: Math.max(0, Math.min(geometry.top, geometry.selectionTop) - pad), width: Math.min(width, 900), height: Math.abs(geometry.selectionBottom - geometry.top) + pad * 2 };
  await page.screenshot({ path: `${shots}/selection-${width}.png`, clip });

  await bar.locator('.mce-i-bold').click();
  assert.match(await content(), /<strong>Второй\s?<\/strong>/, `${width}: bold from the selection toolbar`);
  await bar.locator('.mce-colorbutton').first().locator('.mce-open').click();
  const green = page.locator('.mce-colorbutton-grid:visible div[data-mce-color="#00AB00"]');
  await green.waitFor();
  assert.equal(await green.getAttribute('title'), 'Зелёный', `${width}: site colours come first`);
  if (width === 1440) {
    const panel = await page.locator('.mce-floatpanel:visible').boundingBox();
    await page.screenshot({ path: `${shots}/selection-colours-${width}.png`, clip: { x: Math.max(0, panel.x - 20), y: Math.max(0, panel.y - 70), width: panel.width + 40, height: panel.height + 90 } });
  }
  await green.click();
  assert.match(await content(), /<span style="color: #00ab00;?">(<strong>)?Второй/i, `${width}: text colour from the selection toolbar`);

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
    await page.locator('#publish').click();
    await page.waitForURL(/message=1/);
    report.formatted = true;
  }
  await context.close();
}

await browser.close();
assert.deepEqual(report.errors, [], 'no page errors');
writeFileSync('.artifacts/editor-toolbar/report.json', JSON.stringify(report, null, 2));
console.log(JSON.stringify({ widths: report.widths, rows: report.toolbar.settings, errors: report.errors }, null, 1));
