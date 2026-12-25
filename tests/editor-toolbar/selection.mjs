// The floating toolbar over selected text, and VIP locks that never open what is closed.
import assert from 'node:assert/strict';
import { finish, fixture, openEditor, pressOverSelection, report, shots } from './suite.mjs';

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
    await pressOverSelection(page, bar.locator('.mce-hs-tip-menu button'));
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

  await pressOverSelection(page, bar.locator('.mce-colorbutton').first().locator('.mce-open'));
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
  await pressOverSelection(page, bar.locator('.dashicons-format-image'));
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
    await pressOverSelection(page, bar.locator('.dashicons-editor-spellcheck'));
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
    await Promise.all([page.waitForURL(/message=1/), page.locator('#publish').click()]);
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

await finish();
