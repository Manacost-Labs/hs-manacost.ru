// Roles in a real browser: the «Автор» workspace (menu, closed screens, public inventory, no deletion,
// hidden deck pool on every save path) and «Пользователи → Роли» (create, clone, rename, edit, delete, lockout).
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fx = JSON.parse(readFileSync('.artifacts/hs-roles/fixture.json', 'utf8'));
const password = process.env.WP_ROLES_PASSWORD;
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const admin = `${base}/wp-admin`;
const shots = '.artifacts/hs-roles/screenshots';
mkdirSync(shots, { recursive: true });
const report = { checks: [], errors: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };

const openPages = [];
async function login(context, user, pass) {
  const page = await context.newPage();
  page.on('pageerror', e => report.errors.push(`${new URL(page.url()).pathname}: ${e.message}`));
  await page.goto(`${base}/wp-login.php`);
  // Core focuses and selects this field on a timer. Wait before filling either field.
  await page.locator('#user_login:focus').waitFor();
  await page.locator('#user_login').fill(user);
  await page.locator('#user_pass').fill(pass);
  await Promise.all([page.waitForURL(/\/wp-admin\//), page.locator('#wp-submit').click()]);
  // Only authenticated pages belong in failure screenshots.
  openPages.push(page);
  return page;
}
const restNonce = page => page.evaluate(async url => (await fetch(url)).text(), `${admin}/admin-ajax.php?action=rest-nonce`);
const rest = (page, nonce, method, path, body) => page.evaluate(async ({ url, method, nonce, body }) => {
  const response = await fetch(url, { method, headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
  return { status: response.status, json: await response.json().catch(() => null) };
}, { url: `${base}/wp-json/wp/v2/${path}`, method, nonce, body });
const feed = async (page, ids) => page.evaluate(async url => (await fetch(url)).json(), `${admin}/admin-ajax.php?action=hs_roles_probe&ids=${ids.join(',')}`);
const listIds = page => page.locator('#the-list > tr[id^="post-"]').evaluateAll(rows => rows.map(r => Number(r.id.slice(5))).sort((a, b) => a - b));
const sorted = list => [...list].sort((a, b) => a - b);
const noPageScroll = page => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

const browser = await launchFixtureBrowser({ headless: true });
try {

// ---------- «Автор»: dashboard, menu, closed screens ----------
const authorContext = await browser.newContext({ viewport: { width: 1440, height: 900 }, permissions: ['clipboard-read', 'clipboard-write'] });
const author = await login(authorContext, 'roles-author', password);
check(new URL(author.url()).pathname.endsWith('/wp-admin/edit.php'), 'Login lands on the posts list instead of the dashboard');
const shortcodes = await author.request.get(`${admin}/admin.php?page=shortcodes-ultimate`, { maxRedirects: 0 });
check(shortcodes.status() === 200, `«Шорткоды» opens for the author (${shortcodes.status()})`);
const menuIds = await author.locator('#adminmenu > li.menu-top').evaluateAll(items => items.map(i => i.id));
const expectedMenu = ['menu-posts', 'toplevel_page_unified-hs-plugins', 'menu-media', 'toplevel_page_shortcodes-ultimate'];
check(JSON.stringify(menuIds) === JSON.stringify(expectedMenu), `Author menu is exactly ${expectedMenu.join(', ')} (got ${menuIds.join(', ')})`);
check(await author.locator('#toplevel_page_shortcodes-ultimate a[href*="shortcodes-ultimate-settings"]').count() === 0, '«Шорткоды» has no settings link for the author');
const submenu = id => author.locator(`#${id} .wp-submenu a`).evaluateAll(links => links.map(a => a.getAttribute('href')));
check(JSON.stringify(await submenu('toplevel_page_unified-hs-plugins')) === JSON.stringify(['edit.php?post_type=hs_deck', 'post-new.php?post_type=hs_deck']), 'Decks menu holds only the list and «Добавить колоду»');
check(await author.locator('#toplevel_page_unified-hs-plugins > a').getAttribute('href') === 'edit.php?post_type=hs_deck', 'Decks menu opens the list, not the plugin dashboard');
check(JSON.stringify(await submenu('menu-posts')) === JSON.stringify(['edit.php', 'post-new.php']), 'Posts menu holds the list and «Добавить»');
check(JSON.stringify(await submenu('menu-media')) === JSON.stringify(['upload.php', 'media-new.php', 'upload.php?page=hs-media-favorites']), 'Media menu holds the library, upload and «Избранное»');
const mediaFavorites = await author.request.get(`${admin}/upload.php?page=hs-media-favorites`, { maxRedirects: 0 });
check(mediaFavorites.status() === 200, `«Медиафайлы → Избранное» opens for the author (${mediaFavorites.status()})`);
check(await author.locator('#wp-admin-bar-my-account').count() === 1 && await author.locator('#wp-admin-bar-comments, #wp-admin-bar-wp-logo, #wp-admin-bar-dashboard').count() === 0, 'Admin bar keeps the profile and drops comments, dashboard and the WordPress menu');
const dashboard = await author.request.get(`${admin}/index.php`, { maxRedirects: 0 });
check(dashboard.status() === 302 && dashboard.headers().location.endsWith('/wp-admin/edit.php'), 'Dashboard redirects to the posts list');
for (const path of ['edit-comments.php', 'tools.php', 'options-general.php', 'about.php', 'edit-tags.php?taxonomy=category', 'edit.php?post_type=page',
  'admin.php?page=unified-hs-plugins', 'admin.php?page=unified-hs-stats', 'edit.php?post_type=hs_deck&page=hs-decks-help', 'users.php?page=hs-roles', 'upload.php?page=media-favorites', 'user-edit.php?user_id=1', 'admin.php?page=shortcodes-ultimate-settings', 'options.php']) {
  const response = await author.request.get(`${admin}/${path}`, { maxRedirects: 0 });
  check(response.status() === 403, `Direct URL ${path} is refused (${response.status()})`);
}
check((await author.request.get(`${admin}/profile.php`)).status() === 200, 'Profile stays reachable');
await author.goto(`${admin}/tools.php`);
check((await author.locator('body').textContent()).includes('нет доступа'), 'Refusal explains itself in Russian');

// ---------- Own and public items, no cross-author edits or deletion ----------
await author.goto(`${admin}/edit.php`);
const postIds = await listIds(author);
check(JSON.stringify(postIds) === JSON.stringify(sorted([fx.own_post, fx.own_draft, fx.other_post, fx.admin_post, fx.scheduled_post])), `Posts list includes own items and only public posts by others (got ${postIds})`);
check((await author.locator('.subsubsub .all .count').textContent()).includes('5'), '«Все» counts only visible posts');
check(await author.locator('.subsubsub .mine').count() === 1, '«Мои» view remains available');
check(await author.locator('#the-list .row-actions .trash, #the-list .submitdelete').count() === 0, 'No trash links on own posts');
check(await author.locator('#bulk-action-selector-top option[value="trash"]').count() === 0, 'No trash bulk action');
check(await author.locator('#the-list .column-comments, #the-list .column-author').count() === 0, 'No comments or author column');
check(await author.locator('.update-nag').count() === 0, 'No core update nag in the workspace');
check(await noPageScroll(author), 'Posts list fits 1440');
await author.screenshot({ path: `${shots}/author-posts-1440.png` });
const sourcePath = id => `${admin}/admin.php?page=hs-author-source&post=${id}`;
const scheduledSource = await author.request.get(sourcePath(fx.scheduled_post));
check(scheduledSource.ok() && !(await scheduledSource.text()).includes('ScheduledVisibilityCanary'), 'Source does not emit text behind an unfamiliar conditional shortcode');
await author.goto(`${admin}/edit.php?s=ScheduledVisibilityCanary`);
check((await listIds(author)).length === 0, 'Workspace search cannot infer a conditional body');
await author.goto(`${admin}/edit.php?s=Публичный+заголовок+статьи+по+расписанию`);
check((await listIds(author)).includes(fx.scheduled_post), 'Workspace search still matches public titles');
await author.goto(`${admin}/edit.php`);
for (const id of [fx.other_draft, fx.other_private, fx.other_password, fx.other_members, fx.other_legacy, fx.other_link, fx.other_hidden, fx.other_archive, fx.admin_image]) {
  check((await author.request.get(sourcePath(id), { maxRedirects: 0 })).status() === 403, 'Direct source URL does not expose a protected or unsupported item');
}
const articleRow = author.locator(`#post-${fx.other_post}`);
check(await articleRow.locator('.row-actions .edit, .row-actions .inline, .check-column input').count() === 0, 'Another author’s article has no edit or bulk selection controls');
const articleSource = articleRow.getByRole('link', { name: 'Посмотреть исходник' });
await articleSource.focus();
await articleSource.press('Enter');
const source = author.getByRole('textbox', { name: 'Исходник для чтения' });
check(await source.getAttribute('readonly') !== null && (await source.inputValue()).trim() === `[hs_deck id="${fx.admin_deck}"]\n[hs_card id="CS2_029" /]\n[hs_bg id="BG19_010" kind="dark_gift" /]`, 'Article source exposes only supported public shortcode snippets');
const sourceHtml = await author.locator('body').innerHTML();
check(!sourceHtml.includes('Секрет VIP') && !sourceHtml.includes('fixture-vip-code'), 'Article source never emits the locked VIP section or shortcode attributes');
check(await author.locator('#post, #publish').count() === 0, 'Source has no editor or save action');
for (const width of [320, 390, 768, 1024, 1440]) {
  await author.setViewportSize({ width, height: 900 });
  check(await noPageScroll(author), `Read-only source fits ${width}`);
}

await author.goto(sourcePath(fx.admin_post));
const membersSource = await author.getByRole('textbox', { name: 'Исходник для чтения' }).inputValue();
check(membersSource.trim() === '[hs_bg_game id="abcdef01"]', 'Legacy Members wrappers redact content while preserving public source');
await author.goto(`${admin}/edit.php?post_type=hs_deck`);
check(JSON.stringify(await listIds(author)) === JSON.stringify(sorted([fx.own_deck, fx.own_deck_live, fx.own_deck_quick, fx.own_deck_rest, fx.admin_deck])), 'Deck list shows own decks and other public decks, never hidden or archived decks');
check(await author.locator('#bulk-action-selector-top option[value="hs_show_in_feed"]').count() === 0, 'No «Показать в ленте» bulk action');
await author.screenshot({ path: `${shots}/author-decks-1440.png` });
const bulkNonce = await author.locator('#posts-filter #_wpnonce').inputValue();
const inlineNonce = await author.locator('#_inline_edit').inputValue();
const deckRow = author.locator(`#post-${fx.admin_deck}`);
check(await deckRow.locator('.row-actions .edit, .row-actions .inline, .check-column input').count() === 0, 'Another author’s deck has no edit or bulk selection controls');
await deckRow.getByRole('link', { name: 'Посмотреть исходник' }).focus();
await author.keyboard.press('Enter');
await author.getByRole('button', { name: 'Скопировать шорткод' }).focus();
await author.keyboard.press('Enter');
await author.getByRole('status').filter({ hasText: 'Скопировано' }).waitFor();
check((await author.evaluate(() => navigator.clipboard.readText())) === `[hs_deck id="${fx.admin_deck}"]`, 'Read-only deck shortcode copies to the clipboard');
for (const id of [fx.other_post, fx.admin_deck]) {
  check((await author.request.get(`${admin}/post.php?post=${id}&action=edit`, { maxRedirects: 0 })).status() === 403, 'Direct editor URL refuses someone else’s record');
}
check((await author.request.post(sourcePath(fx.admin_deck), { form: { post_title: 'Не сохранять' }, maxRedirects: 0 })).status() === 403, 'Source endpoint accepts reading only');

await author.goto(`${admin}/upload.php?mode=list`);
check(JSON.stringify(await listIds(author)) === JSON.stringify([fx.own_image]), 'Media list shows only own files');
const grid = await author.evaluate(async url => {
  const body = new URLSearchParams({ action: 'query-attachments', 'query[posts_per_page]': '80', 'query[author]': '1' });
  return (await (await fetch(url, { method: 'POST', body })).json()).data.map(a => a.id);
}, `${admin}/admin-ajax.php`);
check(JSON.stringify(grid) === JSON.stringify([fx.own_image]), 'Media grid and modal (AJAX) return only own files');
const nonce = await restNonce(author);
for (const path of [`posts/${fx.other_post}`, `hs_deck/${fx.admin_deck}`]) {
  check((await rest(author, nonce, 'POST', path, { title: 'Не сохранять' })).status === 403, 'REST refuses update of another author’s record');
  check((await rest(author, nonce, 'DELETE', path)).status === 403, 'REST refuses delete of another author’s record');
}
const media = await rest(author, nonce, 'GET', 'media?per_page=50&context=edit');
check(media.status === 200 && JSON.stringify(media.json.map(m => m.id)) === JSON.stringify([fx.own_image]), 'REST media returns only own files');
for (const [path, label] of [[`posts/${fx.own_post}`, 'post'], [`media/${fx.own_image}?force=true`, 'media'], [`hs_deck/${fx.own_deck}`, 'deck'], [`posts/${fx.own_draft}?force=true`, 'draft']]) {
  const response = await rest(author, nonce, 'DELETE', path);
  check(response.status === 403, `REST cannot delete own ${label} (${response.status})`);
}
const trash = await author.request.get(`${admin}/post.php?post=${fx.own_post}&action=trash&_wpnonce=0`, { maxRedirects: 0 });
check(trash.status() === 403, 'Trash link by direct request is refused');
const bulkTrash = await author.request.get(`${admin}/edit.php?action=trash&post[]=${fx.own_post}&_wpnonce=${bulkNonce}`, { maxRedirects: 0 });
check(bulkTrash.status() === 403, 'Bulk trash by direct request is refused');

// ---------- Hidden deck pool: form, bulk action, quick edit, REST ----------
await author.goto(`${admin}/post.php?post=${fx.own_deck_live}&action=edit`);
const feedBox = author.locator('#hide_from_feed');
check(await feedBox.isChecked() && await feedBox.isDisabled(), 'Feed checkbox is locked on for the author');
check((await author.locator('#hs-roles-feed-note').textContent()).includes('скрытый пул'), 'Editor explains the hidden pool');
await author.locator('#hide_from_feed').scrollIntoViewIfNeeded();
await author.screenshot({ path: `${shots}/author-deck-feed-1440.png` });
await author.evaluate(() => {
  document.querySelectorAll('input[type=hidden][name=hide_from_feed]').forEach(input => input.remove());
  const box = document.getElementById('hide_from_feed');
  box.disabled = false;
  box.checked = false;
});
await Promise.all([author.waitForURL(/message=/), author.locator('#publish').click()]);
check((await feed(author, [fx.own_deck_live]))[fx.own_deck_live] === '1', 'Forced form save of a deck shown in the feed moves it to the hidden pool');
await author.goto(`${admin}/edit.php?post_type=hs_deck&action=hs_show_in_feed&post[]=${fx.own_deck}&_wpnonce=${bulkNonce}`);
check((await feed(author, [fx.own_deck]))[fx.own_deck] === '1', 'Forced «Показать в ленте» bulk request keeps the deck hidden');
const quick = await author.evaluate(async ({ url, id, nonce }) => {
  const body = new URLSearchParams({ action: 'inline-save', post_ID: String(id), _inline_edit: nonce, post_type: 'hs_deck', screen: 'edit-hs_deck', post_title: 'Колода автора, быстрая правка', post_name: 'koloda-avtora-bystraya', _status: 'publish', hide_from_feed: '0' });
  return (await fetch(url, { method: 'POST', body })).status;
}, { url: `${admin}/admin-ajax.php`, id: fx.own_deck_quick, nonce: inlineNonce });
check(quick === 200 && (await feed(author, [fx.own_deck_quick]))[fx.own_deck_quick] === '1', 'Quick edit (AJAX) of a deck shown in the feed moves it to the hidden pool');
const restUpdate = await rest(author, nonce, 'POST', `hs_deck/${fx.own_deck_rest}`, { title: 'Колода автора, правка через REST', meta: { _hide_from_feed: '0' } });
check(restUpdate.status === 200 && (await feed(author, [fx.own_deck_rest]))[fx.own_deck_rest] === '1', 'REST update of a deck shown in the feed moves it to the hidden pool');
const restCreate = await rest(author, nonce, 'POST', 'hs_deck', { title: 'Новая колода автора', status: 'publish', meta: { _hide_from_feed: '0' } });
check(restCreate.status === 201 && (await feed(author, [restCreate.json.id]))[restCreate.json.id] === '1', 'A deck created through REST lands in the hidden pool');
report.rest_created_deck = restCreate.json.id;

// Phone width: the same workspace, no page scroll.
await author.setViewportSize({ width: 390, height: 844 });
await author.goto(`${admin}/edit.php`);
check(await noPageScroll(author), 'Posts list fits 390');
await author.screenshot({ path: `${shots}/author-posts-390.png` });
await author.locator('#wp-admin-bar-menu-toggle a').click();
await author.locator('#adminmenu').waitFor({ state: 'visible' });
await author.screenshot({ path: `${shots}/author-menu-390.png` });
await authorContext.close();

// ---------- Roles screen as an administrator ----------
const adminContext = await browser.newContext({ viewport: { width: 1440, height: 900 } });
const page = await login(adminContext, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
check(await page.locator('#toplevel_page_unified-hs-plugins > a').getAttribute('href') === 'admin.php?page=unified-hs-plugins' && await page.locator('#menu-comments, #menu-tools, #menu-settings').count() === 3, 'Administrator keeps the full menu');
check(await page.locator('#toplevel_page_shortcodes-ultimate a[href$="page=shortcodes-ultimate-settings"]').count() === 1, 'Administrator keeps the shortcodes settings');
await page.goto(`${admin}/admin.php?page=roles&action=edit&role=author`);
check(page.url().includes('users.php?page=hs-roles&role=author'), 'Old Members URL opens the own roles screen');
await page.goto(`${admin}/users.php?page=hs-roles`);
const authorRow = page.locator('#the-list tr', { has: page.locator('code', { hasText: /^author$/ }) });
check((await authorRow.locator('.row-title').textContent()) === 'Автор' && (await authorRow.locator('.column-users').textContent()).trim() === '2', '«Автор» is listed with its two users');
check(await authorRow.locator('.row-actions .delete').count() === 0, 'Built-in role has no delete action');
check(await noPageScroll(page), 'Roles list fits 1440');
await page.screenshot({ path: `${shots}/roles-list-1440.png`, fullPage: true });

// Create with a suggested identifier, then edit and rename.
await page.locator('.page-title-action', { hasText: 'Добавить роль' }).click();
await page.locator('#hs-roles-name').fill('Тестовая роль');
check(await page.locator('#hs-roles-slug').inputValue() === 'testovaya_rol', 'Identifier is suggested from the Russian name');
await page.screenshot({ path: `${shots}/roles-new-1440.png` });
await Promise.all([page.waitForURL(/notice=created/), page.getByRole('button', { name: 'Создать роль' }).click()]);
check((await page.locator('.hs-roles .notice-success').textContent()).includes('создана'), 'Role created');
await page.locator('#hs-roles-filter').fill('upload');
check(await page.locator('.hs-roles-cap:visible').count() >= 2 && (await page.locator('[data-hs-roles-count]').textContent()).startsWith('Показано прав:'), 'Filter narrows the list with a live count');
await page.locator('.hs-roles-cap:visible', { hasText: 'upload_files' }).locator('input').check();
check(await page.locator('[data-hs-roles-dirty]').isVisible(), 'Unsaved changes are shown');
await page.locator('#hs-roles-filter').fill('');
await page.locator('#hs-roles-name').fill('Проверочная роль');
await Promise.all([page.waitForURL(/notice=saved/), page.getByRole('button', { name: 'Сохранить роль' }).click()]);
check((await page.locator('.hs-roles .notice-success').textContent()).includes('Добавлено прав: 1'), 'Save reports the change');
check((await page.locator('h1').textContent()).includes('Проверочная роль'), 'Rename saved');
report.renamed_role = 'testovaya_rol';

// Keyboard: areas open and close from the keyboard with a visible focus ring.
const summary = page.locator('#hs-roles-group-admin > summary');
await summary.focus();
await page.keyboard.press('Enter');
check(await page.locator('#hs-roles-group-admin').evaluate(d => d.open), 'Area opens with Enter');
check(await summary.evaluate(el => getComputedStyle(el).outlineStyle !== 'none'), 'Focused area header shows a focus ring');
await page.keyboard.press('Enter');
await page.evaluate(() => window.scrollTo(0, 0));
await page.screenshot({ path: `${shots}/roles-edit-1440.png` });
await page.screenshot({ path: `${shots}/roles-edit-full-1440.png`, fullPage: true });
await page.setViewportSize({ width: 390, height: 844 });
await page.reload();
await page.evaluate(() => window.scrollTo(0, 0));
check(await noPageScroll(page), 'Role editor fits 390');
await page.screenshot({ path: `${shots}/roles-edit-390.png` });
await page.goto(`${admin}/users.php?page=hs-roles`);
check(await noPageScroll(page), 'Roles list fits 390');
await page.screenshot({ path: `${shots}/roles-list-390.png`, fullPage: true });
await page.setViewportSize({ width: 1440, height: 900 });

// Clone «Автор».
await page.goto(`${admin}/users.php?page=hs-roles&action=new&from=author`);
check(await page.locator('#hs-roles-name').inputValue() === 'Автор (копия)' && await page.locator('#hs-roles-slug').inputValue() === 'avtor_kopiya', 'Clone form is prefilled');
await Promise.all([page.waitForURL(/notice=created/), page.getByRole('button', { name: 'Создать роль' }).click()]);
check(await page.locator('input[value="hs_author_workspace"]').isChecked(), 'Clone carries the author workspace');
report.clone_role = 'avtor_kopiya';

// Lockout guard: administrator capabilities are locked; a crafted request is refused.
await page.goto(`${admin}/users.php?page=hs-roles&role=administrator`);
check(await page.locator('#hs-roles-group-admin input[type=checkbox][value="manage_options"]').isDisabled(), 'manage_options is locked for administrators');
await page.evaluate(() => document.querySelectorAll('.hs-roles-cap.is-locked input[type=hidden]').forEach(input => input.remove()));
await page.getByRole('button', { name: 'Сохранить роль' }).click();
await page.locator('.hs-roles .notice-error').waitFor();
check((await page.locator('.hs-roles .notice-error').textContent()).includes('нельзя снять'), 'Crafted removal of locked capabilities is refused');

// Delete: built-in and occupied roles are kept, an empty own role goes after confirmation.
for (const [role, reason] of [['author', 'Встроенную'], ['roles_manager', 'есть пользователи']]) {
  await page.goto(`${admin}/users.php?page=hs-roles&action=delete&role=${role}`);
  check((await page.locator('.hs-roles .notice-warning').textContent()).includes(reason) && await page.getByRole('button', { name: 'Удалить роль' }).count() === 0, `Delete of ${role} is refused: ${reason}`);
}
await page.goto(`${admin}/users.php?page=hs-roles`);
// Row actions appear on keyboard focus, as for core list tables.
const deleteLink = page.locator('#the-list tr', { has: page.locator('code', { hasText: /^testovaya_rol$/ }) }).locator('.row-actions .delete a');
await deleteLink.focus();
await Promise.all([page.waitForURL(/action=delete/), page.keyboard.press('Enter')]);
check((await page.locator('h1').textContent()).includes('Удалить роль «Проверочная роль»?'), 'Delete asks for confirmation with the role name');
await page.screenshot({ path: `${shots}/roles-delete-1440.png` });
// Recreate a disposable role for the delete itself, keeping the renamed one for verification.
await page.goto(`${admin}/users.php?page=hs-roles&action=new`);
await page.locator('#hs-roles-name').fill('Удаляемая роль');
await Promise.all([page.waitForURL(/notice=created/), page.getByRole('button', { name: 'Создать роль' }).click()]);
await page.goto(`${admin}/users.php?page=hs-roles&action=delete&role=udalyaemaya_rol`);
await Promise.all([page.waitForURL(/notice=deleted/), page.getByRole('button', { name: 'Удалить роль' }).click()]);
check((await page.locator('.hs-roles .notice-success').textContent()).includes('Удаляемая роль') && await page.locator('#the-list code', { hasText: /^udalyaemaya_rol$/ }).count() === 0, 'Empty own role deleted');
report.deleted_role = 'udalyaemaya_rol';

// An administrator still puts a deck in the feed, even with roles restored from before the release
// (setup removed hs_deck_publish_to_feed from administrator): manage_options is never restricted.
await page.goto(`${admin}/post.php?post=${fx.admin_deck}&action=edit`);
check(!(await page.locator('#hide_from_feed').isDisabled()) && !(await page.locator('#hide_from_feed').isChecked()), 'Administrator without the feed capability controls the feed checkbox');
await Promise.all([page.waitForURL(/message=/), page.locator('#publish').click()]);
// An ordinary save of the administrator role grants the locked feed capability back.
await page.goto(`${admin}/users.php?page=hs-roles&role=administrator`);
check(await page.locator('input[type=checkbox][value="hs_deck_publish_to_feed"]').isDisabled() && await page.locator('input[type=checkbox][value="hs_deck_publish_to_feed"]').isChecked(), 'Feed capability is locked on for administrators');
await Promise.all([page.waitForURL(/notice=saved/), page.getByRole('button', { name: 'Сохранить роль' }).click()]);
check((await page.locator('.hs-roles .notice-success').textContent()).includes('Добавлено прав: 1'), 'Saving the administrator role restores the feed capability');
await adminContext.close();

// ---------- Self-lockout: a manager cannot remove their own access ----------
const managerContext = await browser.newContext({ viewport: { width: 1440, height: 900 } });
const manager = await login(managerContext, 'roles-manager', password);
await manager.goto(`${admin}/users.php?page=hs-roles&role=roles_manager`);
await manager.locator('#hs-roles-filter').fill('manage_options');
await manager.locator('.hs-roles-cap:visible input[value="manage_options"]').uncheck();
await manager.locator('#hs-roles-filter').fill('');
await manager.getByRole('button', { name: 'Сохранить роль' }).click();
await manager.locator('.hs-roles .notice-error').waitFor();
check((await manager.locator('.hs-roles .notice-error').textContent()).includes('потеряете доступ'), 'Self-lockout is refused');
check(!(await manager.locator('input[value="manage_options"]').isChecked()), 'Refused form keeps the entered values');
await managerContext.close();
} catch (error) {
  for (const [index, open] of openPages.entries()) await open.screenshot({ path: `${shots}/failure-${index}.png`, fullPage: true }).catch(() => {});
  await browser.close();
  throw error;
}
await browser.close();
assert.deepEqual(report.errors, [], 'No page errors');
writeFileSync('.artifacts/hs-roles/browser.json', JSON.stringify(report, null, 2));
console.log(`Roles browser: PASS (${report.checks.length} checks)`);
