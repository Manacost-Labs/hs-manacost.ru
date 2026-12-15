// Separator & Placeholder Quick Insert in a real WordPress: settings sections, the Classic picker,
// and the admin-only «В разделители и заглушки» button in the site lightbox.
//
//   node tests/spqi/browser.mjs before   — screenshots of the lightbox with the base revision
//   node tests/spqi/browser.mjs          — full scenario against the current revision
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/spqi/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/spqi/screenshots';
const mode = process.argv[2] || 'full';
mkdirSync(shots, { recursive: true });
const report = { checks: [], errors: [] };
const browser = await launchFixtureBrowser({ headless: true });

function check(ok, name) {
  report.checks.push({ name, ok: Boolean(ok) });
  assert.ok(ok, name);
}

async function newPage(width, height = 900, options = {}) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'ru-RU', reducedMotion: 'reduce', ...options });
  context.setDefaultTimeout(60000);
  const page = await context.newPage();
  page.on('pageerror', error => report.errors.push(`${width}: ${error.message}`.slice(0, 300)));
  return { context, page };
}

async function login(page, user, password) {
  await page.goto(`${base}/wp-login.php`);
  await page.locator('#user_login').fill(user);
  await page.locator('#user_pass').fill(password);
  await page.locator('#wp-submit').click();
  await page.waitForURL(/\/wp-admin\//);
}

const lightbox = page => page.locator('dialog.hs-lightbox[open]');

// Open the article image in the lightbox with the image a quarter down the screen, like a reader scrolling to it.
async function openArticleImage(page, attachment, { tap = false } = {}) {
  const image = page.locator(`.td-post-content img.wp-image-${attachment}, .tdb_single_content img.wp-image-${attachment}`).first();
  await image.waitFor();
  await page.evaluate(id => {
    const element = document.querySelector(`img.wp-image-${id}`);
    window.scrollTo(0, element.getBoundingClientRect().top + window.scrollY - window.innerHeight * 0.25);
  }, attachment);
  if (tap) await image.tap();
  else await image.click();
  await lightbox(page).locator('.hs-lightbox__image.is-ready').waitFor();
  return image;
}

try {
  if (mode === 'before') {
    for (const [width, height] of [[1440, 900], [390, 844]]) {
      const { context, page } = await newPage(width, height, width < 600 ? { isMobile: true, hasTouch: true } : {});
      await page.goto(fixture.url);
      await openArticleImage(page, fixture.separator, { tap: width < 600 });
      await page.screenshot({ path: `${shots}/lightbox-separator-before-${width}.png` });
      await context.close();
    }
  } else {
    // ---------- Visitor: one copy of the separator, no admin code ----------
    for (const [width, height] of [[1440, 900], [390, 844]]) {
      const { context, page } = await newPage(width, height, width < 600 ? { isMobile: true, hasTouch: true } : {});
      await page.goto(fixture.url);
      check(await page.locator('script[src*="lightbox-tools"], link[href*="lightbox-tools"]').count() === 0, `Visitor page has no admin script at ${width}px`);
      const separator = await openArticleImage(page, fixture.separator, { tap: width < 600 });
      check(await separator.evaluate(element => getComputedStyle(element).visibility) === 'hidden', `The page copy of the separator steps aside while the lightbox shows it at ${width}px`);
      check(await lightbox(page).locator('.spqi-lbt').count() === 0, `Visitor lightbox has no admin button at ${width}px`);
      await page.screenshot({ path: `${shots}/lightbox-separator-after-${width}.png` });
      await page.keyboard.press('Escape');
      await page.locator('dialog.hs-lightbox').waitFor({ state: 'hidden' });
      check(await separator.evaluate(element => getComputedStyle(element).visibility) === 'visible', `Closing restores the page copy at ${width}px`);
      await context.close();
    }

    // Anonymous REST writes are refused.
    const anonymous = await fetch(`${base}/wp-json/spqi/v1/sections/misc/items`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ attachment_id: fixture.separator }),
    });
    check(anonymous.status === 401, 'Anonymous REST add is 401');
    // A malformed `url` (an array) is a 400, never a PHP fatal: validation runs before esc_url_raw().
    const arrayGet = await fetch(`${base}/wp-json/spqi/v1/sections?url[]=x`);
    check(arrayGet.status === 400, `Array url on GET /sections is 400 (${arrayGet.status})`);
    const arrayPost = await fetch(`${base}/wp-json/spqi/v1/sections/misc/items`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'url%5B%5D=x&attachment_id%5B%5D=1',
    });
    check(arrayPost.status === 400, `Array url on POST /items is 400 (${arrayPost.status})`);
    // Shadowed sources: core validates only the winning value but sanitizes every source.
    const shadowPost = await fetch(`${base}/wp-json/spqi/v1/sections/misc/items?url%5B%5D=x`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'url=https%3A%2F%2Fexample.com%2Fa.png',
    });
    check(shadowPost.status === 400, `Array url in the query behind a body url is 400 (${shadowPost.status})`);
    const shadowGet = await fetch(`${base}/wp-json/spqi/v1/sections?url%5B%5D=x`, {
      method: 'GET',
      headers: { 'Content-Type': 'application/json' },
      body: undefined,
    });
    check(shadowGet.status === 400 || shadowGet.status === 401, `Array url on GET with no body is refused (${shadowGet.status})`);
    const shadowJson = await fetch(`${base}/wp-json/spqi/v1/sections/misc/items?url%5B%5D=x&attachment_id%5B%5D=1`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ url: 'https://example.com/a.png', attachment_id: 1 }),
    });
    check(shadowJson.status === 400, `Array url/attachment_id in the query behind a JSON body is 400 (${shadowJson.status})`);

    // ---------- Administrator in the lightbox ----------
    const admin = await newPage(1440, 900);
    await login(admin.page, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
    const page = admin.page;
    const noNonce = await page.evaluate(async id => {
      const response = await fetch('/wp-json/spqi/v1/sections/misc/items', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ attachment_id: id }) });
      return response.status;
    }, fixture.separator);
    check(noNonce === 401, 'A logged-in cookie without the REST nonce cannot add (CSRF)');

    await page.goto(fixture.url);
    const printed = await page.evaluate(() => JSON.stringify(window.spqiLightboxTools || null));
    check(printed !== 'null' && !/"nonce"|"[a-f0-9]{10}"/.test(printed), 'Admin page settings carry no nonce');
    await openArticleImage(page, fixture.separator);
    const toggle = lightbox(page).getByRole('button', { name: 'В разделители и заглушки' });
    await toggle.waitFor();
    check(await toggle.getAttribute('aria-expanded') === 'false', 'Button starts collapsed');
    await toggle.click();
    const panel = lightbox(page).locator('#spqi-lbt-panel');
    await panel.locator('.spqi-lbt__option').first().waitFor();
    const options = await panel.locator('.spqi-lbt__option').evaluateAll(list => list.map(button => [button.querySelector('.spqi-lbt__option-label').textContent, button.querySelector('.spqi-lbt__option-meta').textContent]));
    check(JSON.stringify(options) === JSON.stringify([['Разделители', 'уже здесь'], ['Заглушки', '1'], ['Разное', '0'], ['Превью', '0'], ['Баннеры', '1']]), `Panel lists built-in and custom sections with membership: ${JSON.stringify(options)}`);
    const panelBox = await panel.boundingBox();
    check(panelBox.x >= 0 && panelBox.x + panelBox.width <= 1440 && panelBox.y + panelBox.height <= 900, 'Panel fits the screen at 1440px');
    await page.screenshot({ path: `${shots}/lightbox-admin-panel-1440.png` });

    await panel.getByRole('button', { name: /Заглушки/ }).click();
    await panel.locator('.spqi-lbt__status', { hasText: 'Добавлено в «Заглушки».' }).waitFor();
    check(await panel.getByRole('button', { name: /Заглушки/ }).locator('.spqi-lbt__option-meta').textContent() === 'уже здесь', 'Section is marked after adding');
    await page.screenshot({ path: `${shots}/lightbox-admin-added-1440.png` });
    await panel.getByRole('button', { name: /Заглушки/ }).click();
    await panel.locator('.spqi-lbt__status', { hasText: 'Уже в этой секции: «Заглушки».' }).waitFor();
    check(true, 'Repeating the add reports «уже в этой секции»');

    // Keyboard: arrows move inside the panel, Escape closes only the panel, then the viewer works as before.
    await panel.getByRole('button', { name: /Разделители/ }).focus();
    await page.keyboard.press('ArrowDown');
    check(await page.evaluate(() => document.activeElement?.textContent?.startsWith('Заглушки')), 'ArrowDown moves to the next section');
    const counterBefore = await lightbox(page).locator('.hs-lightbox__counter').textContent();
    await page.keyboard.press('ArrowRight');
    check(await lightbox(page).locator('.hs-lightbox__counter').textContent() === counterBefore, 'Arrows inside the panel do not switch images');
    await page.keyboard.press('Escape');
    await panel.waitFor({ state: 'hidden' });
    check(await lightbox(page).count() === 1, 'Escape in the panel keeps the lightbox open');
    check(await toggle.evaluate(element => document.activeElement === element), 'Focus returns to the button');
    await page.keyboard.press('ArrowRight');
    await lightbox(page).locator('.hs-lightbox__counter', { hasText: '2 из 3' }).waitFor();
    check(true, 'After the panel closes, arrows switch images again');

    // The second image is shown through its 300px copy; the link points to the full file. Resolved by URL.
    await toggle.click();
    await panel.getByRole('button', { name: /Баннеры/ }).click();
    await panel.locator('.spqi-lbt__status', { hasText: 'Добавлено в «Баннеры».' }).waitFor();
    check(true, 'Linked resized image is added to a custom section');

    // An external / non-library HTTP image still gets the button and explains that saving imports it.
    await page.keyboard.press('Escape');
    await page.keyboard.press('ArrowRight');
    await lightbox(page).locator('.hs-lightbox__counter', { hasText: '3 из 3' }).waitFor();
    check(await lightbox(page).locator('.spqi-lbt').isVisible(), 'External HTTP image shows the SPQI button');
    await toggle.click();
    await panel.locator('.spqi-lbt__option').first().waitFor();
    check(await panel.locator('.spqi-lbt__status', { hasText: 'будет сохранена в медиатеку' }).isVisible(), 'External image panel shows import notice');
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await page.locator('dialog.hs-lightbox').waitFor({ state: 'hidden' });
    await admin.context.close();

    // Dark scheme and phone.
    const dark = await newPage(1440, 900);
    await dark.context.addInitScript(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch (_error) { /* storage blocked */ } });
    await login(dark.page, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
    await dark.page.goto(fixture.url);
    await openArticleImage(dark.page, fixture.separator);
    await lightbox(dark.page).getByRole('button', { name: 'В разделители и заглушки' }).click();
    await lightbox(dark.page).locator('.spqi-lbt__option').first().waitFor();
    check(await lightbox(dark.page).locator('[data-hs-light-style]').count() === 0, 'Dark scheme does not repaint the panel');
    await dark.page.screenshot({ path: `${shots}/lightbox-admin-panel-dark-1440.png` });
    await dark.context.close();

    const phone = await newPage(390, 844, { isMobile: true, hasTouch: true });
    await login(phone.page, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
    await phone.page.goto(fixture.url);
    await openArticleImage(phone.page, fixture.separator, { tap: true });
    const phoneToggle = lightbox(phone.page).getByRole('button', { name: 'В разделители и заглушки' });
    const toggleBox = await phoneToggle.boundingBox();
    check(toggleBox.width >= 44 && toggleBox.height >= 44, 'Phone button keeps a 44px target');
    await phoneToggle.tap();
    const phonePanel = lightbox(phone.page).locator('#spqi-lbt-panel');
    await phonePanel.locator('.spqi-lbt__option').first().waitFor();
    const phoneBox = await phonePanel.boundingBox();
    check(phoneBox.x >= 0 && phoneBox.x + phoneBox.width <= 390 && phoneBox.y + phoneBox.height <= 844, 'Panel fits the phone screen');
    const rows = await phonePanel.locator('.spqi-lbt__option').evaluateAll(list => list.map(button => button.getBoundingClientRect().height));
    check(rows.every(height => height >= 44), 'Phone rows keep 44px targets');
    check(await phone.page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'No horizontal scroll on the phone');
    await phone.page.screenshot({ path: `${shots}/lightbox-admin-panel-390.png` });
    await lightbox(phone.page).getByRole('button', { name: 'Закрыть' }).tap();
    await phone.page.locator('dialog.hs-lightbox').waitFor({ state: 'hidden' });
    await phone.context.close();

    // ---------- Editor: no button, REST refuses ----------
    const editor = await newPage(1440, 900);
    await login(editor.page, 'spqi-editor', process.env.WP_SPQI_EDITOR_PASSWORD);
    await editor.page.goto(fixture.url);
    check(await editor.page.locator('script[src*="lightbox-tools"]').count() === 0, 'Editors do not get the lightbox button script');
    await openArticleImage(editor.page, fixture.separator);
    check(await lightbox(editor.page).locator('.spqi-lbt').count() === 0, 'Editors see no button');
    const editorStatus = await editor.page.evaluate(async id => {
      const nonce = await (await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin' })).text();
      const response = await fetch('/wp-json/spqi/v1/sections/misc/items', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce.trim() }, body: JSON.stringify({ attachment_id: id }) });
      return response.status;
    }, fixture.separator);
    check(editorStatus === 403, `Editor REST add is 403 (got ${editorStatus})`);
    await editor.context.close();

    // ---------- Settings page ----------
    const settings = await newPage(1440, 1000);
    const s = settings.page;
    await login(s, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
    await s.goto(`${base}/wp-admin/tools.php?page=spqi`);
    const nav = await s.locator('.spqi-nav__link .spqi-nav__label').allTextContents();
    check(JSON.stringify(nav) === JSON.stringify(['Разделители', 'Заглушки', 'Разное', 'Превью', 'Баннеры']), `Sections listed in order: ${nav}`);
    check(await s.locator('.spqi-nav__link[aria-current="page"] .spqi-nav__label').textContent() === 'Разделители', 'First section opens by default');
    check(await s.locator('.spqi-panel__actions').count() === 0, 'Built-in sections cannot be renamed or deleted');
    await s.screenshot({ path: `${shots}/settings-separators-1440.png`, fullPage: true });

    await s.locator('.spqi-nav__link', { hasText: 'Баннеры' }).click();
    await s.waitForURL(/tab=sbanners001/);
    const tileIds = () => s.locator('#spqi-list .spqi-tile').evaluateAll(list => list.map(item => Number(item.dataset.id)));
    check(JSON.stringify(await tileIds()) === JSON.stringify([fixture.extra, fixture.art]), 'Custom section shows the image added from the lightbox');

    // Add two images from the media library.
    await s.locator('#spqi-add').click();
    const modal = s.locator('.media-modal:visible');
    await modal.locator('#menu-item-browse[aria-selected="true"], .media-router .media-menu-item.active', { hasText: /Media Library|Медиатека/ }).waitFor();
    check(true, 'The media modal opens on the library, not on upload');
    await modal.locator(`li.attachment[data-id="${fixture.separator}"]`).click();
    await modal.locator(`li.attachment[data-id="${fixture.placeholder}"]`).click();
    await modal.locator('.media-button-select').click();
    await s.locator('#spqi-status', { hasText: 'Добавлено: 2' }).waitFor();
    check(JSON.stringify(await tileIds()) === JSON.stringify([fixture.extra, fixture.art, fixture.separator, fixture.placeholder]), 'Media library selection appended in order');
    check(await s.locator('#spqi-count').textContent() === '4 изображения', 'Count updates with Russian plural');

    // Keyboard reordering and removal.
    const placeholderTile = s.locator(`#spqi-list .spqi-tile[data-id="${fixture.placeholder}"]`);
    await placeholderTile.locator('[data-spqi-move="-1"]').focus();
    await s.keyboard.press('Enter');
    check(JSON.stringify(await tileIds()) === JSON.stringify([fixture.extra, fixture.art, fixture.placeholder, fixture.separator]), 'Move back with the keyboard');
    check(await s.evaluate(() => document.activeElement?.dataset?.spqiMove === '-1'), 'Focus stays on the move button');
    await s.locator(`#spqi-list .spqi-tile[data-id="${fixture.separator}"] .spqi-tile__remove`).click();
    check(JSON.stringify(await tileIds()) === JSON.stringify([fixture.extra, fixture.art, fixture.placeholder]), 'Remove from the section');
    check(await s.locator('#spqi-set-form.is-dirty').count() === 1, 'Unsaved state is shown');
    await s.locator('#spqi-description').fill('Широкие баннеры для начала статьи.');
    await s.screenshot({ path: `${shots}/settings-custom-dirty-1440.png`, fullPage: true });
    await s.locator('.spqi-savebar .spqi-button').click();
    await s.locator('.notice-success', { hasText: 'Изменения сохранены.' }).waitFor();
    check(JSON.stringify(await tileIds()) === JSON.stringify([fixture.extra, fixture.art, fixture.placeholder]), 'Saved order survives the reload');
    check(await s.locator('#spqi-description').inputValue() === 'Широкие баннеры для начала статьи.', 'Description saved');
    await s.screenshot({ path: `${shots}/settings-custom-1440.png`, fullPage: true });

    // An image added from an article while this page is open survives the page's save (no stale overwrite).
    const addedMeanwhile = await s.evaluate(async id => {
      const nonce = await (await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin' })).text();
      const response = await fetch('/wp-json/spqi/v1/sections/sbanners001/items', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce.trim() }, body: JSON.stringify({ attachment_id: id }) });
      return response.status;
    }, fixture.separator);
    check(addedMeanwhile === 200 || addedMeanwhile === 201, `Added from elsewhere while the page is open (${addedMeanwhile})`);
    await s.locator('.spqi-savebar .spqi-button').click();
    await s.locator('.notice-warning', { hasText: 'добавили изображения' }).waitFor();
    check(JSON.stringify(await tileIds()) === JSON.stringify([fixture.extra, fixture.art, fixture.placeholder, fixture.separator]), 'A stale save keeps the image added meanwhile, at the end');
    await s.locator(`#spqi-list .spqi-tile[data-id="${fixture.separator}"] .spqi-tile__remove`).click();
    await s.locator('.spqi-savebar .spqi-button').click();
    await s.locator('.notice-success', { hasText: 'Изменения сохранены.' }).waitFor();
    check(JSON.stringify(await tileIds()) === JSON.stringify([fixture.extra, fixture.art, fixture.placeholder]), 'Removing it on the page still removes it');

    // Create, rename, reorder and delete a section.
    await s.locator('#spqi-new-section').fill('Обложки');
    await s.locator('.spqi-nav__add .button').click();
    await s.locator('.notice-success', { hasText: 'Секция добавлена' }).waitFor();
    check(await s.locator('#spqi-panel-title').textContent() === 'Обложки', 'New section opens');
    check(await s.locator('.spqi-empty-state').isVisible(), 'New section shows the empty state');
    check(await s.locator('button[form="spqi-move-down"]').isDisabled(), 'The last section cannot move down');
    await s.getByRole('button', { name: 'Переименовать' }).click();
    const renameDialog = s.locator('#spqi-rename-dialog');
    await renameDialog.waitFor();
    await renameDialog.locator('input[name="label"]').fill('Обложки статей');
    await renameDialog.getByRole('button', { name: 'Сохранить' }).click();
    await s.locator('.notice-success', { hasText: 'Секция переименована.' }).waitFor();
    await s.getByRole('button', { name: 'Выше' }).click();
    await s.locator('.notice-success', { hasText: 'Порядок секций изменён.' }).waitFor();
    const reordered = await s.locator('.spqi-nav__link .spqi-nav__label').allTextContents();
    check(JSON.stringify(reordered) === JSON.stringify(['Разделители', 'Заглушки', 'Разное', 'Превью', 'Обложки статей', 'Баннеры']), `Custom sections reorder: ${reordered}`);
    const deleteButton = s.getByRole('button', { name: 'Удалить секцию' });
    await deleteButton.click();
    const deleteDialog = s.locator('#spqi-delete-dialog');
    await deleteDialog.waitFor();
    check((await deleteDialog.textContent()).includes('В секции нет изображений'), 'Delete confirmation names what is lost for an empty section');
    check(await deleteDialog.getByRole('button', { name: 'Отмена' }).evaluate(element => document.activeElement === element), 'The safe choice has focus when the confirmation opens');
    await s.screenshot({ path: `${shots}/settings-delete-dialog-1440.png` });
    await s.keyboard.press('Escape');
    await deleteDialog.waitFor({ state: 'hidden' });
    check(await deleteButton.evaluate(element => document.activeElement === element), 'Cancel returns focus to the delete button');
    await deleteButton.click();
    await deleteDialog.getByRole('button', { name: 'Удалить секцию' }).click();
    await s.locator('.notice-success', { hasText: 'Секция удалена' }).waitFor();
    const afterDelete = await s.locator('.spqi-nav__link .spqi-nav__label').allTextContents();
    check(JSON.stringify(afterDelete) === JSON.stringify(['Разделители', 'Заглушки', 'Разное', 'Превью', 'Баннеры']), 'Deleted section is gone');
    await settings.context.close();

    // Phone layout of the settings page.
    for (const width of [782, 390]) {
      const narrow = await newPage(width, 900, width < 600 ? { isMobile: true, hasTouch: true } : {});
      await login(narrow.page, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
      await narrow.page.goto(`${base}/wp-admin/tools.php?page=spqi&tab=sbanners001`);
      check(await narrow.page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `No horizontal scroll at ${width}px`);
      const tools = await narrow.page.locator('.spqi-tile__tool').evaluateAll(list => list.map(button => button.getBoundingClientRect().width));
      if (width < 600) check(tools.every(size => size >= 40), 'Touch targets on phones');
      // Viewport captures: the save bar is sticky, a full-page capture would draw it mid-page.
      await narrow.page.screenshot({ path: `${shots}/settings-custom-${width}.png` });
      await narrow.page.locator('#spqi-list').scrollIntoViewIfNeeded();
      await narrow.page.screenshot({ path: `${shots}/settings-custom-${width}-images.png` });
      const bar = await narrow.page.locator('.spqi-savebar').boundingBox();
      check(bar && bar.y + bar.height <= (width < 600 ? 844 : 900) + 1, `Save bar stays on screen while the images are shown at ${width}px`);
      if (width < 600) {
        await narrow.page.getByRole('button', { name: 'Удалить секцию' }).tap();
        await narrow.page.locator('#spqi-delete-dialog').waitFor();
        await narrow.page.screenshot({ path: `${shots}/settings-delete-dialog-390.png` });
      }
      await narrow.context.close();
    }

    // ---------- Classic editor picker shows custom sections ----------
    const classic = await newPage(1440, 1000);
    await login(classic.page, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
    await classic.page.goto(`${base}/wp-admin/post.php?post=${fixture.post}&action=edit`);
    await classic.page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
    await classic.page.locator('.mce-i-spqi-icon').click();
    const picker = classic.page.locator('.spqi-c-overlay');
    await picker.locator('.spqi-c-tab').first().waitFor();
    const tabs = await picker.locator('.spqi-c-tab').allTextContents();
    check(JSON.stringify(tabs) === JSON.stringify(['Разделители', 'Заглушки', 'Разное', 'Превью', 'Баннеры']), `Classic picker tabs: ${tabs}`);
    check(await classic.page.evaluate(() => document.activeElement?.textContent === 'Разделители'), 'Picker focuses the first tab');
    await classic.page.keyboard.press('End');
    check(await picker.locator('.spqi-c-tab[aria-selected="true"]').textContent() === 'Баннеры', 'End selects the last tab');
    check(await picker.locator('.spqi-c-tile').count() === 3, 'Custom tab lists its images');
    check(await picker.locator('.spqi-c-desc').textContent() === 'Широкие баннеры для начала статьи.', 'Custom tab shows its hint');
    await classic.page.screenshot({ path: `${shots}/classic-picker-1440.png` });
    await picker.locator('.spqi-c-tile').first().click();
    const inserted = await classic.page.evaluate(() => window.tinymce.get('content').getContent());
    check(inserted.includes(`wp-image-${fixture.extra}`), 'Picking from a custom tab inserts the image');
    await classic.context.close();
  }
} catch (error) {
  report.errors.push(String(error?.stack || error).slice(0, 2000));
  throw error;
} finally {
  writeFileSync(`.artifacts/spqi/report-${mode}.json`, JSON.stringify(report, null, 2));
  await browser.close();
}
const failures = report.checks.filter(item => !item.ok);
if (report.errors.length || failures.length) {
  console.error(JSON.stringify({ failures, errors: report.errors }, null, 2));
  process.exit(1);
}
console.log(`SPQI browser (${mode}): ${report.checks.length} checks passed`);
