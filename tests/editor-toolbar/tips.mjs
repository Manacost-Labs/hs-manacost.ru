import assert from 'node:assert/strict';
import { finish, fixture, openEditor, pressOverSelection, report, shots } from './suite.mjs';

// Card tooltips over selected words: the search opens under the selection, filled with the words;
// the card picked wraps them in [hs_card] / [hs_bg] and the author's wording stays.
{
  const { context, page } = await openEditor(1440, 1000, fixture.tips);
  const bar = page.locator('.mce-inline-toolbar-grp.hs-selection-toolbar');
  const press = label => pressOverSelection(page, bar.locator(`.mce-btn[aria-label="${label}"]`));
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
    await press(button);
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
  await press('Подсказка: карта Полей сражений');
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
    await press('Подсказка: карта');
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
    await press('Подсказка: карта');
    await tip.waitFor({ state: 'visible' });
    assert.equal(await tip.locator('.hs-card-tip__search').isDisabled(), true, `«${words}»: no card tooltip after an unclosed [hs_card]`);
    assert.match(await tip.locator('.hs-card-tip__status').textContent(), /без закрывающего/, `«${words}»: the refusal says why`);
    await page.keyboard.press('Escape');
    await tip.waitFor({ state: 'hidden' });
  }
  // An escaped [[hs_bg …]] still pairs with a later [/hs_bg] in WordPress: a BG tooltip after it is refused.
  await select('Мурлок');
  await press('Подсказка: карта Полей сражений');
  await tip.waitFor({ state: 'visible' });
  assert.equal(await tip.locator('.hs-card-tip__search').isDisabled(), true, 'no BG tooltip after an escaped [[hs_bg]]');
  assert.match(await tip.locator('.hs-card-tip__status').textContent(), /без закрывающего/, 'the escaped tag refusal says why');
  await page.keyboard.press('Escape');
  await tip.waitFor({ state: 'hidden' });
  // A Battlegrounds tooltip after it is a different shortcode and stays allowed.
  await select('Сточная крыса после');
  await press('Подсказка: карта Полей сражений');
  await tip.waitFor({ state: 'visible' });
  assert.equal(await tip.locator('.hs-card-tip__search').isDisabled(), false, 'an unclosed [hs_card] does not block a Battlegrounds tooltip');
  await page.keyboard.press('Escape');
  await tip.waitFor({ state: 'hidden' });

  // Inside an existing tooltip the search refuses and points to «Код».
  // The first text with these words is the label of the ready tooltip in the third paragraph.
  await select('Сточная крыса');
  await press('Подсказка: карта Полей сражений');
  await tip.waitFor({ state: 'visible' });
  assert.equal(await tip.locator('.hs-card-tip__search').isDisabled(), true, 'no search inside a tooltip');
  assert.match(await tip.locator('.hs-card-tip__status').textContent(), /уже внутри подсказки/, 'the refusal says why');
  await page.keyboard.press('Escape');
  await tip.waitFor({ state: 'hidden' });
  assert.equal(await content(), html, 'a refused search changes nothing');
  await Promise.all([page.waitForURL(/message=1/), page.locator('#publish').click()]);
  report.checks.push('card-tips');
  await context.close();
}

await finish();
