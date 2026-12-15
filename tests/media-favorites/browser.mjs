// Shared media favourites in a real browser: star on tiles, «Избранное» tab, keyboard, second account, phone.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/media-favorites/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/media-favorites/screenshots';
mkdirSync(shots, { recursive: true });
const report = { checks: [], errors: [] };
const browser = await launchFixtureBrowser({ headless: true });

async function session(user, password, options = {}) {
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, reducedMotion: 'reduce', ...options });
  context.setDefaultTimeout(60000);
  const page = await context.newPage();
  page.on('pageerror', error => report.errors.push(`${user}: ${error.message}`.slice(0, 300)));
  await page.goto(`${base}/wp-login.php`);
  await page.locator('#user_login').fill(user);
  await page.locator('#user_pass').fill(password);
  await page.locator('#wp-submit').click();
  await page.waitForURL(/\/wp-admin\//);
  return { context, page };
}

const tile = (scope, id) => scope.locator(`li.attachment[data-id="${id}"]`);
const star = (scope, id) => tile(scope, id).locator('.hs-media-fav');
const pressed = async (scope, id) => (await star(scope, id).getAttribute('aria-pressed')) === 'true';
const opacity = (scope, id) => star(scope, id).evaluate(node => Number(getComputedStyle(node).opacity));

// The second account opens a new article: the admin still holds the edit lock on the fixture post.
async function openModal(page, url = `post.php?post=${fixture.post}&action=edit`) {
  await page.goto(`${base}/wp-admin/${url}`);
  await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
  await page.locator('#insert-media-button').click();
  const modal = page.locator('.media-modal:visible');
  await modal.waitFor();
  return modal;
}

async function showTab(modal, id) {
  await modal.locator(`#menu-item-${id}`).click();
  await modal.locator(`#menu-item-${id}[aria-selected="true"], #menu-item-${id}.active`).first().waitFor();
}

// 1. Admin: star a file in the library, see it in «Избранное», insert it from there.
{
  const { context, page } = await session(env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
  const modal = await openModal(page);
  const tabs = await modal.locator('.media-router .media-menu-item').allTextContents();
  assert.equal(tabs.at(-1).trim(), 'Избранное', `«Избранное» follows the library tab: ${tabs.join(' | ')}`);
  await showTab(modal, 'browse');
  await tile(modal, fixture.star).waitFor();
  assert.equal(await pressed(modal, fixture.star), false, 'nothing is starred yet');
  assert.equal(await opacity(modal, fixture.plain), 0, 'an empty star stays hidden until hover');
  await tile(modal, fixture.star).hover();
  assert.equal(await opacity(modal, fixture.star), 1, 'hover reveals the star');
  const box = await star(modal, fixture.star).boundingBox();
  const tileBox = await tile(modal, fixture.star).boundingBox();
  assert.ok(box.x + box.width > tileBox.x + tileBox.width - 20 && box.y + box.height > tileBox.y + tileBox.height - 20, 'star sits in the bottom-right corner');
  await star(modal, fixture.star).click();
  await modal.locator(`li.attachment[data-id="${fixture.star}"] .hs-media-fav[aria-pressed="true"]`).waitFor();
  assert.equal(await tile(modal, fixture.star).getAttribute('aria-checked'), 'false', 'the star does not select the file');
  await page.mouse.move(5, 5);
  assert.equal(await opacity(modal, fixture.star), 1, 'a favourite stays visible');
  await page.screenshot({ path: `${shots}/modal-library.png` });
  report.checks.push('star-in-library');

  // Keyboard: focus shows the star, Enter toggles it, selection stays untouched.
  await star(modal, fixture.plain).focus();
  assert.equal(await opacity(modal, fixture.plain), 1, 'focus reveals the star');
  await page.keyboard.press('Enter');
  await modal.locator(`li.attachment[data-id="${fixture.plain}"] .hs-media-fav[aria-pressed="true"]`).waitFor();
  await star(modal, fixture.plain).focus();
  await page.keyboard.press('Enter');
  await modal.locator(`li.attachment[data-id="${fixture.plain}"] .hs-media-fav[aria-pressed="false"]`).waitFor();
  assert.equal(await tile(modal, fixture.plain).getAttribute('aria-checked'), 'false', 'keyboard toggle does not select');
  report.checks.push('keyboard');

  await showTab(modal, 'hs-favorites');
  await tile(modal, fixture.star).waitFor();
  await page.waitForTimeout(300);
  assert.equal(await tile(modal, fixture.plain).count(), 0, '«Избранное» lists favourites only');
  await page.screenshot({ path: `${shots}/modal-favorites.png` });
  await tile(modal, fixture.star).click();
  await modal.locator('.media-button-insert:not([disabled])').click();
  await modal.waitFor({ state: 'hidden' });
  // Core sends the attachment through admin-ajax first, then inserts the markup.
  await page.waitForFunction(() => /hs-fav-star/.test(window.tinymce.get('content').getContent()), null, { timeout: 15000 });
  report.checks.push('insert-from-favorites');
  await context.close();
}

// 2. Another account sees the same favourites, removes one in the tab and stars it again.
{
  const { context, page } = await session(fixture.editor, fixture.password);
  await page.goto(`${base}/wp-admin/upload.php?mode=grid`);
  await tile(page, fixture.star).waitFor();
  assert.equal(await pressed(page, fixture.star), true, 'the favourite is shared with every account');
  assert.equal(await pressed(page, fixture.plain), false);
  await page.screenshot({ path: `${shots}/grid-editor.png` });
  report.checks.push('shared-in-grid');

  const modal = await openModal(page, 'post-new.php');
  await showTab(modal, 'hs-favorites');
  await tile(modal, fixture.star).waitFor();
  await star(modal, fixture.star).click();
  await tile(modal, fixture.star).waitFor({ state: 'detached' });
  report.checks.push('unstar-leaves-tab');
  await showTab(modal, 'browse');
  await tile(modal, fixture.star).hover();
  assert.equal(await pressed(modal, fixture.star), false, 'the library shows the removed star');
  await star(modal, fixture.star).click();
  await modal.locator(`li.attachment[data-id="${fixture.star}"] .hs-media-fav[aria-pressed="true"]`).waitFor();
  await showTab(modal, 'hs-favorites');
  await tile(modal, fixture.star).waitFor();
  report.checks.push('restar-shows-in-tab');

  // Submenu «Медиафайлы → Избранное» lists shared favourites, supports filter/search and removal.
  await page.goto(`${base}/wp-admin/upload.php?page=hs-media-favorites`);
  assert.equal(await page.locator('#menu-media a[href="upload.php?page=hs-media-favorites"]').count(), 1, '«Избранное» submenu link is under Медиафайлы');
  await page.locator(`.hs-media-fav-card[data-id="${fixture.star}"]`).waitFor();
  assert.equal(await page.locator(`.hs-media-fav-card[data-id="${fixture.plain}"]`).count(), 0, 'submenu page shows favourites only');
  await page.locator(`.hs-media-fav-card[data-id="${fixture.star}"] [data-hs-fav-remove]`).click();
  await page.locator(`.hs-media-fav-card[data-id="${fixture.star}"]`).waitFor({ state: 'detached' });
  await page.locator('[data-hs-fav-empty]:not([hidden])').waitFor();
  report.checks.push('submenu-page');
  await context.close();
}

// 3. Phone: no hover, so every star is visible and tappable.
{
  const { context, page } = await session(env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD, { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
  await page.goto(`${base}/wp-admin/upload.php?mode=grid`);
  await tile(page, fixture.plain).waitFor();
  assert.equal(await opacity(page, fixture.plain), 1, 'touch screens always show the star');
  const size = await star(page, fixture.plain).boundingBox();
  assert.ok(size.width >= 28 && size.height >= 28, 'touch target is at least 28px');
  await page.screenshot({ path: `${shots}/grid-phone.png` });
  await page.goto(`${base}/wp-admin/upload.php?page=hs-media-favorites`);
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'submenu page fits 390px without horizontal overflow');
  report.checks.push('phone');
  await context.close();
}

await browser.close();
assert.deepEqual(report.errors, [], 'no page errors');
writeFileSync('.artifacts/media-favorites/report.json', JSON.stringify(report, null, 2));
console.log(JSON.stringify(report));
