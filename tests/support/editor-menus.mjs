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
