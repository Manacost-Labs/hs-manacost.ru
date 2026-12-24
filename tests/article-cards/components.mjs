import assert from 'node:assert/strict';
import { revealEditorButton, waitForFocusReturn } from '../support/editor-menus.mjs';

export async function verifyResizeFocus(page, selector) {
  await page.locator(selector).focus();
  const retained = await page.evaluate(async () => {
    if (!window.tinymce?.get('content')) return true;
    const focused = document.activeElement;
    window.tinymce.get('content').execCommand('wpAutoResize');
    if (document.activeElement !== focused) return false;
    window.jQuery(document).trigger('wp-window-resized');
    await new Promise(resolve => setTimeout(resolve, 0));
    return document.activeElement === focused;
  });
  assert.ok(retained, 'Classic Editor autoresize preserves the active modal control');
}

// Exercise the editor in disposable integration WordPress.
export async function insertComponents(page, visual = false) {
  async function open() {
    const button = await revealEditorButton(page.locator('.hs-components-open'));
    if (!(await button.isVisible())) {
      await page.getByRole('tab', { name: 'Post', exact: true }).click();
    }
    await button.click();
    await verifyResizeFocus(page, '#hs-v-type');
  }
  const safe = await page.evaluate(() => window.hsManacostComponents.clean('<div class="hs-article-component hs-v-alert" onclick="alert(1)"><p style="position:fixed">Safe</p><script>alert(1)</script><img src=x onerror="alert(1)"></div>').outerHTML);
  assert.doesNotMatch(safe, /script|img|onclick|onerror|style=/);
  assert.match(safe, /Safe/);
  await open();
  await page.locator('#hs-v-insert').click();
  assert.match(await page.locator('#hs-v-status').innerText(), /Добавьте текст/);
  await page.locator('#hs-v-title').fill('Важно <script>alert(1)</script>');
  await page.locator('#hs-v-body').fill('Первый абзац.\nВторая строка.');
  await page.locator('#hs-v-tone').selectOption('warning');
  assert.equal(await page.locator('#hs-v-preview script').count(), 0);
  if (visual) {
    for (const width of [320, 390, 480, 768, 900, 1024, 1440]) {
      await page.setViewportSize({ width, height: 1000 });
      assert.equal(await page.locator('#hs-v-dialog').evaluate(el => el.scrollWidth <= el.clientWidth + 1), true);
    }
    await page.locator('#hs-v-title').fill('Важно');
    await page.screenshot({ path: '.artifacts/article-cards/screenshots/valyro-editor.png' });
    await page.locator('#hs-v-title').fill('Важно <script>alert(1)</script>');
    await page.locator('#hs-v-dialog').evaluate(el => { el.style.zoom = '2'; });
    assert.equal(await page.locator('#hs-v-dialog').evaluate(el => el.getBoundingClientRect().right <= window.innerWidth + 1), true);
    await page.locator('#hs-v-dialog').evaluate(el => { el.style.zoom = ''; });
  }
  await page.locator('#hs-v-insert').click();
  for (const type of ['spoiler', 'quote', 'tabs', 'table']) {
    await open();
    await page.locator('#hs-v-type').selectOption(type);
    if (type === 'spoiler') {
      await page.locator('#hs-v-title').fill('Подробности');
      await page.locator('#hs-v-body').fill('Скрытый текст спойлера.');
    } else if (type === 'quote') {
      await page.locator('#hs-v-body').fill('Текст цитаты.');
      await page.locator('#hs-v-author').fill('Автор цитаты');
    } else if (type === 'tabs') {
      await page.locator('#hs-v-sections input').nth(0).fill('Первый раздел');
      await page.locator('#hs-v-sections textarea').nth(0).fill('Содержимое первого раздела.');
      await page.locator('#hs-v-sections input').nth(1).fill('Второй раздел');
      await page.locator('#hs-v-sections textarea').nth(1).fill('Содержимое второго раздела.');
      assert.equal(await page.locator('#hs-v-preview [role=tab]').nth(1).getAttribute('aria-selected'), 'true', 'Preview follows the section being edited');
      await page.locator('#hs-v-density').selectOption('compact');
      assert.equal(await page.locator('#hs-v-preview [role=tab]').nth(1).getAttribute('aria-selected'), 'true', 'Formatting keeps the preview tab selected');
      await page.locator('#hs-v-density').selectOption('normal');
      await page.locator('#hs-v-add-section').click();
      await page.locator('#hs-v-sections fieldset').nth(2).waitFor();
      await page.locator('#hs-v-sections fieldset').nth(2).getByRole('button', { name: 'Удалить вкладку' }).click();
    } else {
      await page.locator('#hs-v-caption').fill('Сравнение колод');
      await page.locator('#hs-v-cells input').nth(0).fill('Колода');
      await page.locator('#hs-v-cells input').nth(1).fill('Стоимость');
      await page.locator('#hs-v-cells input').nth(2).fill('Маг');
      await page.locator('#hs-v-cells input').nth(3).fill('1600');
    }
    await page.locator('#hs-v-insert').click();
  }
  await open();
  await page.locator('#hs-v-type').selectOption('author');
  await page.locator('#hs-v-author-name').fill('Редакция Manacost');
  await page.locator('#hs-v-author-bio').fill('Гайды и разборы Hearthstone.');
  await page.locator('#hs-v-social-label').fill('Наш Telegram');
  await page.locator('#hs-v-social-url').fill('javascript:alert(1)');
  await page.locator('#hs-v-insert').click();
  assert.match(await page.locator('#hs-v-status').innerText(), /https/);
  await page.locator('#hs-v-social-url').fill('https://t.me/manacost');
  assert.equal(await page.locator('#hs-v-preview .hs-v-social').getAttribute('href'), 'https://t.me/manacost');
  await page.locator('#hs-v-insert').click();
  for (const type of ['divider', 'icon-list', 'steps', 'callout']) {
    await open();
    await page.locator('#hs-v-type').selectOption(type);
    await page.locator('#hs-v-title').fill('Оформление статьи');
    await page.locator('#hs-v-width').selectOption('narrow');
    await page.locator('#hs-v-density').selectOption('compact');
    if (type === 'divider') await page.locator('#hs-v-divider-style').selectOption('ornament');
    if (type === 'icon-list' || type === 'steps') {
      await page.locator('#hs-v-items').fill('Подготовьте колоду\nСыграйте пробный матч\nОцените результат');
      if (type === 'icon-list') await page.locator('#hs-v-icon').selectOption('star');
      await page.waitForFunction(() => document.querySelectorAll('#hs-v-preview li').length === 3);
      assert.equal(await page.locator('#hs-v-preview li').count(), 3);
    }
    if (type === 'callout') {
      await page.locator('#hs-v-body').fill('Больше разборов и полезных материалов.');
      await page.locator('#hs-v-action-label').fill('Читать разбор');
      await page.locator('#hs-v-action-url').fill('javascript:alert(1)');
      await page.locator('#hs-v-insert').click();
      assert.match(await page.locator('#hs-v-status').innerText(), /https/);
      await page.locator('#hs-v-action-url').fill('https://example.org/article');
      await page.locator('#hs-v-action-target').selectOption('_self');
      await page.locator('#hs-v-tone').selectOption('info');
    }
    if (visual) {
      await page.setViewportSize({ width: 390, height: 844 });
      await page.locator('#hs-v-preview').screenshot({ path: `.artifacts/article-cards/screenshots/decoration-${type}.png` });
    }
    await page.locator('#hs-v-insert').click();
  }
  await open();
  await page.locator('#hs-v-type').selectOption('section');
  await page.locator('#hs-v-title').fill(' ');
  await page.locator('#hs-v-insert').click();
  assert.match(await page.locator('#hs-v-status').innerText(), /заголовок/);
  await page.locator('#hs-v-title').fill('Лучшие колоды недели');
  assert.equal(await page.locator('#hs-v-preview > h2.hs-v-section').innerText(), 'Лучшие колоды недели');
  assert.equal(await page.locator('#hs-v-density').isVisible(), false, 'Spacing has no effect on a section title');
  if (visual) await page.locator('#hs-v-dialog').screenshot({ path: '.artifacts/article-cards/screenshots/decoration-section.png' });
  await page.locator('#hs-v-insert').click();
  await open();
  await page.locator('#hs-v-type').selectOption('button');
  await page.locator('#hs-v-action-label').fill('Открыть мету');
  await page.locator('#hs-v-action-url').fill('javascript:alert(1)');
  await page.locator('#hs-v-insert').click();
  assert.match(await page.locator('#hs-v-status').innerText(), /https/);
  await page.locator('#hs-v-action-url').fill('https://example.org/meta');
  await page.locator('#hs-v-action-target').selectOption('_self');
  if (visual) await page.locator('#hs-v-dialog').screenshot({ path: '.artifacts/article-cards/screenshots/decoration-button.png' });
  await page.locator('#hs-v-button-tone').selectOption('navy');
  await page.locator('#hs-v-insert').click();
  await reopenSectionAndButton(page, open);
  // Reopen through each editor's existing UI and round-trip decoration settings.
  for (const [index, type] of ['divider', 'icon-list', 'steps', 'callout'].entries()) {
    const block = await page.evaluate(() => Boolean(window.hsArticleCards.blockEditor));
    if (block) {
      const canvas = await page.locator('iframe[name="editor-canvas"]').count() ? page.frameLocator('iframe[name="editor-canvas"]') : page;
      await canvas.getByRole('button', { name: 'Настроить компонент', exact: true }).nth(index + 6).click();
    } else {
      await page.evaluate(type => {
        const editor = tinymce.get('content');
        editor.focus(); editor.selection.select(editor.getBody().querySelector(`.hs-v-${type}`));
      }, type);
      await open();
    }
    assert.equal(await page.locator('#hs-v-type').inputValue(), type);
    assert.equal(await page.locator('#hs-v-title').inputValue(), 'Оформление статьи');
    assert.equal(await page.locator('#hs-v-width').inputValue(), 'narrow');
    if (type === 'divider') assert.equal(await page.locator('#hs-v-divider-style').inputValue(), 'ornament');
    if (type === 'icon-list') assert.equal(await page.locator('#hs-v-icon').inputValue(), 'star');
    if (type === 'steps') assert.match(await page.locator('#hs-v-items').inputValue(), /Подготовьте колоду/);
    if (type === 'callout') assert.equal(await page.locator('#hs-v-action-target').inputValue(), '_self');
    await page.locator('#hs-v-insert').click();
  }
  await open();
  await page.keyboard.press('Escape');
  await waitForFocusReturn(page.locator('.hs-components-open'));
}

/** The dialog edits a section title and a button in place and keeps what contents links point at. */
async function reopenSectionAndButton(page, open) {
  const block = await page.evaluate(() => Boolean(window.hsArticleCards.blockEditor));
  if (block) {
    const canvas = await page.locator('iframe[name="editor-canvas"]').count() ? page.frameLocator('iframe[name="editor-canvas"]') : page;
    for (const [index, type] of [[10, 'section'], [11, 'button']]) {
      // The toolbar of a selected block covers the button of the short block above it.
      await page.evaluate(() => wp.data.dispatch('core/block-editor').clearSelectedBlock());
      await canvas.getByRole('button', { name: 'Настроить компонент', exact: true }).nth(index).click();
      assert.equal(await page.locator('#hs-v-type').inputValue(), type);
      await page.locator('#hs-v-insert').click();
    }
    return;
  }
  const select = selector => page.evaluate(selector => {
    const editor = tinymce.get('content');
    editor.focus(); editor.selection.select(editor.getBody().querySelector(selector));
  }, selector);
  const heading = () => page.evaluate(() => {
    const node = tinymce.get('content').getBody().querySelector('.hs-v-section');
    return { tag: node.tagName, id: node.id, anchor: Boolean(node.querySelector('a[id="decks"]')), text: node.textContent };
  });
  await page.evaluate(() => {
    const editor = tinymce.get('content'), node = editor.getBody().querySelector('.hs-v-section');
    const own = editor.dom.create('h3', { class: node.className, id: 'best' }, `<a id="decks"></a>${node.textContent}`);
    editor.undoManager.transact(() => node.replaceWith(own));
  });
  await select('.hs-v-section');
  await open();
  assert.equal(await page.locator('#hs-v-type').inputValue(), 'section', 'A section title does not reopen as a note');
  assert.equal(await page.locator('#hs-v-title').inputValue(), 'Лучшие колоды недели');
  await page.locator('#hs-v-width').selectOption('full');
  await page.locator('#hs-v-insert').click();
  assert.deepEqual(await heading(), { tag: 'H3', id: 'best', anchor: true, text: 'Лучшие колоды недели' }, 'Level, id and inner anchor survive the dialog');
  // A new title keeps the targets too, also when an old-style anchor wraps a word.
  await page.evaluate(() => { tinymce.get('content').getBody().querySelector('.hs-v-section').innerHTML = '<a id="decks"></a><a name="week">Лучшие</a> колоды недели'; });
  await select('.hs-v-section');
  await open();
  await page.locator('#hs-v-title').fill('Колоды новой недели');
  await page.locator('#hs-v-insert').click();
  assert.deepEqual(await heading(), { tag: 'H3', id: 'best', anchor: true, text: 'Колоды новой недели' }, 'A renamed title keeps its link targets');
  assert.match(await page.evaluate(() => tinymce.get('content').getContent()), /<h3[^>]* id="best"[^>]*><a id="decks"><\/a><a id="week"><\/a>Колоды новой недели<\/h3>/);
  await select('.hs-v-section');
  await open();
  await page.locator('#hs-v-title').fill('Лучшие колоды недели');
  await page.locator('#hs-v-insert').click();
  await select('.hs-v-button a');
  await open();
  assert.equal(await page.locator('#hs-v-type').inputValue(), 'button');
  assert.equal(await page.locator('#hs-v-button-tone').inputValue(), 'navy');
  assert.equal(await page.locator('#hs-v-action-label').inputValue(), 'Открыть мету');
  assert.equal(await page.locator('#hs-v-action-target').inputValue(), '_self');
  await page.locator('#hs-v-insert').click();
}

export async function verifyComponents(page, selector = '.td-post-content') {
  const scope = page.locator(selector);
  if (await scope.evaluate(el => el.classList.contains('is-layout-constrained'))) {
    const viewport = page.viewportSize();
    for (const width of [320, 390, 768, 1024, 1440]) {
      await page.setViewportSize({ width, height: 1000 });
      const fits = await scope.evaluate(el => {
        const paragraph = el.querySelector(':scope > p');
        if (!paragraph) return false;
        const measure = paragraph.getBoundingClientRect();
        return [...el.querySelectorAll(':scope > .hs-article-component, :scope > .hs-article-cards, :scope > .hs-article-card')].every(block => {
          const rect = block.getBoundingClientRect();
          return rect.width <= measure.width + 1 && rect.x >= measure.x - 1 && rect.right <= measure.right + 1;
        });
      });
      assert.ok(fits, `Components stay within the real theme's article measure at ${width}px`);
    }
    await page.setViewportSize(viewport);
  }
  assert.equal(await scope.locator('.hs-article-component').count(), 12);
  assert.equal(await scope.locator(':is(h2, h3).hs-v-section').innerText(), 'Лучшие колоды недели');
  const flat = scope.locator('.hs-v-button[data-tone="navy"] a');
  assert.equal(await flat.getAttribute('href'), 'https://example.org/meta');
  assert.deepEqual(await flat.evaluate(el => { const style = getComputedStyle(el); return [style.backgroundColor, style.color, style.textDecorationLine]; }),
    ['rgb(11, 58, 82)', 'rgb(255, 255, 255)', 'none'], 'The theme does not repaint the button');
  assert.equal(await scope.locator('.hs-v-divider').getAttribute('data-divider-style'), 'ornament');
  assert.equal(await scope.locator('.hs-v-divider-label').innerText(), 'Оформление статьи');
  assert.equal(await scope.locator('.hs-v-icon-list li').count(), 3);
  assert.equal(await scope.locator('.hs-v-icon-list').getAttribute('data-icon'), 'star');
  assert.equal(await scope.locator('.hs-v-steps ol > li').count(), 3);
  const action = scope.locator('.hs-v-callout .hs-v-action');
  assert.equal(await action.getAttribute('href'), 'https://example.org/article');
  assert.equal(await action.getAttribute('target'), null, 'Current-tab choice survives saving');
  assert.equal(await action.innerText(), 'Читать разбор');
  for (const type of ['divider', 'icon-list', 'steps', 'callout']) {
    const component = scope.locator(`.hs-v-${type}`);
    assert.equal(await component.getAttribute('data-width'), 'narrow');
    assert.equal(await component.getAttribute('data-density'), 'compact');
    assert.equal(await component.evaluate(el => el.scrollWidth <= el.clientWidth + 1), true);
  }
  const social = scope.locator('.hs-v-author .hs-v-social');
  assert.equal(await social.getAttribute('href'), 'https://t.me/manacost');
  assert.equal(await social.getAttribute('target'), '_blank');
  assert.match(await social.getAttribute('rel'), /noopener/);
  assert.match(await scope.locator('.hs-v-alert').innerText(), /<script>alert\(1\)<\/script>/);
  const spoiler = scope.locator('details.hs-v-spoiler');
  await spoiler.locator('summary').click();
  assert.equal(await spoiler.getAttribute('open'), '');
  await spoiler.locator('summary').focus();
  await page.keyboard.press('Enter');
  assert.equal(await spoiler.getAttribute('open'), null);
  const tabs = scope.locator('.hs-v-tabs');
  await tabs.getByRole('tab').first().focus();
  await page.keyboard.press('ArrowRight');
  assert.equal(await tabs.getByRole('tab').nth(1).getAttribute('aria-selected'), 'true');
  assert.equal(await tabs.getByRole('tabpanel').filter({ visible: true }).count(), 1);
  assert.match(await tabs.getByRole('tabpanel').filter({ visible: true }).innerText(), /второго раздела/);
  await page.keyboard.press('Home');
  assert.equal(await tabs.getByRole('tab').first().getAttribute('aria-selected'), 'true');
  assert.equal(await scope.locator('table caption').innerText(), 'Сравнение колод');
  assert.equal(await scope.locator('table th[scope="col"]').count(), 2);
  assert.match(await scope.locator('.hs-v-quote').innerText(), /Автор цитаты/);
}
