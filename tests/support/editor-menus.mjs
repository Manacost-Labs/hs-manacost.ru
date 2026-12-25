// Classic Editor media-row buttons sit in the «Вставить ▾» and «ИИ-помощник ▾» menus (hs-editor-toolbar).
// Browser suites open the menu that holds a button before using it, like an editor would.

/**
 * Open the menu that holds a media-row button; buttons outside a menu (or absent) are left alone.
 *
 * @param {import('playwright').Locator} target Button locator (CSS, role or text).
 * @returns {Promise<import('playwright').Locator>} The button, ready to click.
 */
export async function revealEditorButton(target) {
  const button = target.first();
  if (await button.isVisible()) return button;
  const page = button.page();
  // A CSS locator still finds the hidden button: open exactly its menu.
  if (await button.count()) {
    const toggle = (await button.evaluateHandle(node => node.closest('.hs-editor-toolbar__menu')?.querySelector('.hs-editor-toolbar__toggle') ?? null)).asElement();
    if (toggle && (await toggle.getAttribute('aria-expanded')) !== 'true') await toggle.click();
    return button;
  }
  // Role and text locators skip hidden elements: try each menu until the button shows up.
  const ids = await page.locator('#wp-content-media-buttons .hs-editor-toolbar__toggle').evaluateAll(nodes => nodes.map(node => node.id));
  for (const id of ids) {
    const toggle = page.locator(`#${id}`);
    if (!(await toggle.isVisible())) continue;
    if ((await toggle.getAttribute('aria-expanded')) !== 'true') await toggle.click();
    if (await button.isVisible()) return button;
    await toggle.click();
  }
  return button;
}

/**
 * After a dialog closes, focus is back on its button or, when that button sits in a closed menu,
 * on the menu's button. Pass a CSS locator: role locators cannot match a button in a closed menu.
 *
 * @param {import('playwright').Locator} target Button locator.
 */
export async function waitForFocusReturn(target) {
  const button = target.first();
  await button.page().waitForFunction(node => {
    const active = document.activeElement;
    const menu = node.closest('.hs-editor-toolbar__menu')?.querySelector('.hs-editor-toolbar__toggle');
    return active === node || (node.getClientRects().length === 0 && active === menu);
  }, await button.elementHandle(), { timeout: 5000 });
}

/**
 * Run something that changes the viewport (a resize, a full-page screenshot) and let WordPress finish answering it:
 * common.js fires `wp-window-resized` 200 ms after the last resize, and editor-expand answers with a TinyMCE command
 * that focuses the article. A focus check made before that lands races with core, not with the code under test.
 *
 * @template T
 * @param {import('playwright').Page} page Editor page.
 * @param {() => Promise<T>} action Viewport-changing step.
 * @param {{expectResize?: boolean}} [options] The action certainly resizes: its `resize` event may still be on the way
 *   when the action resolves (setViewportSize), so the wait counts from now instead.
 * @returns {Promise<T>}
 */
export async function afterEditorResize(page, action, { expectResize = false } = {}) {
  await page.evaluate(expected => {
    let state = window.hsTestResize;
    if (!state) {
      state = window.hsTestResize = {};
      window.addEventListener('resize', () => Object.assign(state, { at: performance.now(), awaited: false, answered: false }));
      // The answer to an earlier resize ends nothing: neither before the expected one arrives nor after a newer one.
      window.jQuery?.(document).on('wp-window-resized', () => {
        state.answered = !state.awaited;
        requestAnimationFrame(() => { if (state.answered) state.at = 0; });
      });
    }
    Object.assign(state, { at: expected ? performance.now() : 0, awaited: expected, answered: false });
  }, expectResize);
  const result = await action();
  // No resize, no wait; without jQuery the event never comes, so a quiet second and a half ends the wait.
  await page.waitForFunction(() => !window.hsTestResize?.at || performance.now() - window.hsTestResize.at > 1500, null, { polling: 50, timeout: 5000 });
  return result;
}

/**
 * Resize the viewport once WordPress has settled after it (see afterEditorResize).
 *
 * @param {import('playwright').Page} page Editor page.
 * @param {{width: number, height: number}} size New viewport.
 */
export async function resizeEditorViewport(page, size) {
  const current = page.viewportSize();
  if (current && current.width === size.width && current.height === size.height) return;
  await afterEditorResize(page, () => page.setViewportSize(size), { expectResize: true });
}
