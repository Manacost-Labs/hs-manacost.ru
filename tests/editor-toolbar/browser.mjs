// Classic Editor arrangement in a real browser: media row with two menus, tidy TinyMCE rows and moved entry points.
import assert from 'node:assert/strict';
import { afterEditorResize } from '../support/editor-menus.mjs';
import { finish, openEditor, report, shots } from './suite.mjs';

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
    // WordPress strips the notice from the address about 100 ms after the page arrives, so start looking before the click.
    await Promise.all([page.waitForURL(/message=1/), page.locator('#publish').click()]);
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

await finish();
console.log(JSON.stringify({ widths: report.widths, rows: report.toolbar.settings, errors: report.errors }, null, 1));
