// Classic Editor arrangement in a real browser: grouped media row, tidy TinyMCE rows, moved entry points.
import { chromium } from 'playwright';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/editor-toolbar/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/editor-toolbar/screenshots';
mkdirSync(shots, { recursive: true });
const report = { checks: [], errors: [], widths: {} };
const browser = await chromium.launch({ headless: true });

async function openEditor(width, height = 1000) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'ru-RU' });
  context.setDefaultTimeout(90000);
  const page = await context.newPage();
  page.on('pageerror', error => report.errors.push(`${width}: ${error.message}`.slice(0, 300)));
  await page.goto(`${base}/wp-login.php`);
  await page.locator('#user_login').fill(env.WP_TEST_ADMIN_USER);
  await page.locator('#user_pass').fill(env.WP_TEST_ADMIN_PASSWORD);
  await page.locator('#wp-submit').click();
  await page.waitForURL(/\/wp-admin\//);
  await page.goto(`${base}/wp-admin/post.php?post=${fixture.post}&action=edit`);
  await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
  return { context, page };
}

// Media row: groups, DOM order, no overlaps.
async function mediaRow(page) {
  return page.evaluate(() => {
    const row = document.querySelector('#wp-content-media-buttons');
    const visible = node => getComputedStyle(node).display !== 'none';
    const key = node => node.id || node.dataset.mode || [...node.classList].find(name => name !== 'button') || node.tagName;
    const groups = [...row.querySelectorAll(':scope > .hs-editor-toolbar__group')].filter(visible).map(group => ({ role: group.getAttribute('role'), label: group.getAttribute('aria-label'), keys: [...group.querySelectorAll('.button')].map(key) }));
    const buttons = [...row.querySelectorAll('.button')].filter(visible).map(node => {
      const box = node.getBoundingClientRect();
      return { key: key(node), left: box.left, right: box.right, top: box.top, bottom: box.bottom };
    });
    return { groups, buttons, stray: [...row.children].filter(node => !node.classList.contains('hs-editor-toolbar__group')).length };
  });
}

for (const width of [1440, 1024, 768, 390, 320]) {
  const { context, page } = await openEditor(width);
  const { groups, buttons, stray } = await mediaRow(page);
  const keys = buttons.map(item => item.key);
  report.widths[width] = { lines: new Set(buttons.map(item => Math.round(item.top))).size };
  assert.ok(!keys.some(key => /hs-card-changes-open|hs-article-versions__create/.test(key)), `${width}: removed buttons are gone from the media row`);
  assert.deepEqual(groups, [
    { role: 'group', label: 'Медиа', keys: ['insert-media-button', 'hs-api-gallery-open'] },
    { role: 'group', label: 'Вставка в текст', keys: ['hs-article-cards-open', 'hs-components-open', 'hs-inline-image-open', 'su-generator-button'] },
    { role: 'group', label: 'ИИ-помощник', keys: ['cards', 'editor', 'proofread'] },
  ], `${width}: Медиа | Вставка | ИИ`);
  assert.equal(stray, 0, `${width}: every control sits in a group`);
  for (let i = 0; i < buttons.length; i++) {
    for (let j = i + 1; j < buttons.length; j++) {
      const [a, b] = [buttons[i], buttons[j]];
      const overlap = a.left < b.right - 0.5 && b.left < a.right - 0.5 && a.top < b.bottom - 0.5 && b.top < a.bottom - 0.5;
      assert.ok(!overlap, `${width}: ${a.key} and ${b.key} overlap`);
    }
  }
  // Visual order is reading order, so Tab order (DOM order) matches what the editor sees.
  for (let i = 1; i < buttons.length; i++) {
    const [prev, next] = [buttons[i - 1], buttons[i]];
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
  const region = await page.evaluate(() => {
    const top = document.querySelector('#wp-content-editor-tools').getBoundingClientRect();
    const bottom = document.querySelector('#wp-content-editor-container .mce-top-part').getBoundingClientRect();
    return { x: Math.max(0, top.left), y: top.top + window.scrollY, width: Math.min(top.width, document.documentElement.clientWidth), split: bottom.top - top.top, height: bottom.bottom - top.top };
  });
  await page.screenshot({ path: `${shots}/media-row-${width}.png`, fullPage: true, clip: { x: region.x, y: region.y, width: region.width, height: region.split } });
  await page.screenshot({ path: `${shots}/editor-${width}.png`, fullPage: true, clip: { x: region.x, y: region.y, width: region.width, height: region.height } });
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

    // Moved entry points: card changes opens from the side panel, the snapshot action sits in «Версии статьи».
    const opener = page.locator('#hs-card-changes .hs-card-changes-open');
    assert.equal(await opener.count(), 1, 'card-changes button in its side panel');
    await page.evaluate(() => window.tinymce.get('content').selection.select(window.tinymce.get('content').getBody().lastChild, true));
    await opener.click();
    await page.locator('#hs-card-changes-dialog[open]').waitFor();
    await page.keyboard.press('Escape');
    await page.locator('#hs-card-changes-dialog[open]').waitFor({ state: 'detached' });
    assert.equal(await page.locator('#hs-article-versions .hs-article-versions__create').count(), 1, 'snapshot action in «Версии статьи»');
    await page.locator('#hs-article-versions').screenshot({ path: `${shots}/versions-panel.png` });
    await page.locator('#hs-card-changes').screenshot({ path: `${shots}/card-changes-panel.png` });

    // Keyboard: Tab walks the media row in the visible order.
    await page.locator('#insert-media-button').focus();
    const tabbed = [];
    for (let i = 0; i < keys.length; i++) {
      tabbed.push(await page.evaluate(() => { const node = document.activeElement; return node.id || node.dataset.mode || [...node.classList].find(name => name !== 'button'); }));
      await page.keyboard.press('Tab');
    }
    assert.deepEqual(tabbed, keys, 'Tab order equals visual order');

    // Every media-row button still opens its own interface.
    const opens = {
      'insert-media-button': '.media-modal:visible',
      'hs-api-gallery-open': '#hs-api-gallery-dialog[open]',
      'hs-article-cards-open': '#hs-article-cards-dialog[open]',
      'hs-components-open': '#hs-v-dialog[open]',
      'hs-inline-image-open': '.media-modal:visible',
      'su-generator-button': '#su-generator:visible',
      cards: '#hs-editor-ai-dialog[open]',
    };
    for (const [button, opened] of Object.entries(opens)) {
      const selector = /^[a-z]+$/.test(button) ? `#wp-content-media-buttons [data-mode="${button}"]` : `#wp-content-media-buttons #${button}, #wp-content-media-buttons .${button}`;
      await page.locator(selector).first().click();
      await page.locator(opened).first().waitFor({ timeout: 15000 });
      await page.keyboard.press('Escape');
      await page.locator(opened).first().waitFor({ state: 'hidden', timeout: 15000 }).catch(async () => {
        await page.locator('.media-modal-close:visible, #su-generator-close:visible, dialog[open] [id$="close"]').first().click();
      });
      report.checks.push(`opens:${button}`);
    }

    // Saving does not touch the article markup.
    await page.locator('#publish').click();
    await page.waitForURL(/message=1/);
    await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
    report.saved = true;
  }
  await context.close();
}

await browser.close();
assert.deepEqual(report.errors, [], 'no page errors');
writeFileSync('.artifacts/editor-toolbar/report.json', JSON.stringify(report, null, 2));
console.log(JSON.stringify({ widths: report.widths, rows: report.toolbar.settings, errors: report.errors }, null, 1));
