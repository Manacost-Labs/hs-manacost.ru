// «Пользователи → HearthPulse» in a real browser: list, search, filters, sorting, pagination, detail,
// keyboard, phone widths, no secrets in the page, granting and revoking full access (bulk and from the
// card), and the editor refusal. Fixture: tests/hearthpulse-users/fixture-db.php; the database state
// after this run is checked by tests/hearthpulse-users/verify-db.php.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const admin = `${base}/wp-admin`;
const screen = `${admin}/users.php?page=hs-hearthpulse-users`;
const shots = '.artifacts/hearthpulse-users/screenshots';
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
  openPages.push(page);
  return page;
}
const isoDay = days => new Date(Date.now() + days * 86400000).toISOString().slice(0, 10);
const ruDay = day => day.split('-').reverse().join('.');
const notice = page => page.locator('.hs-hp-users .notice').first().textContent().then(text => text.trim());
// Submit a form and wait for the page after its redirect.
const submit = async (page, name) => {
  await Promise.all([page.waitForEvent('framenavigated', frame => frame === page.mainFrame()), page.getByRole('button', { name, exact: true }).click()]);
  await page.waitForLoadState();
};
const noPageScroll = page => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const rowTitles = page => page.locator('#the-list .row-title').allTextContents();
const noSecrets = async (page, where) => {
  const html = await page.content();
  check(!/SECRET|password_hash|token_hash|_json/.test(html), `${where}: no hashes, tokens or raw JSON in the page`);
};

const browser = await launchFixtureBrowser({ headless: true });
try {
  // ---------- Administrator: list ----------
  const adminContext = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await login(adminContext, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
  check(await page.locator('#menu-users .wp-submenu a[href="users.php?page=hs-hearthpulse-users"]').count() === 1, '«Пользователи → HearthPulse» is in the menu');
  await page.goto(screen);
  check((await page.locator('.hs-hp-users h1').textContent()).trim() === 'Пользователи HearthPulse', 'Heading');
  check(await page.locator('link[href*="hs-hearthpulse-users/admin.css"]').count() === 1, 'Screen stylesheet is loaded on the screen');
  const facts = await page.locator('.hs-hp-users-facts').textContent();
  check(facts.includes('Новых за 7 дней: 2') && facts.includes('Подписка через Boosty: 1') && facts.includes('Подписка выдана вручную: 1'), 'Summary line');
  check((await page.locator('.subsubsub .all').textContent()).includes('(64)') && (await page.locator('.subsubsub .paid').textContent()).includes('(2)'), 'Views carry totals');
  check(await page.locator('#the-list > tr').count() === 50, 'First page has 50 rows');
  check((await rowTitles(page))[0] === 'АннаНик', 'Newest account first, nickname shown');
  const anna = page.locator('#the-list > tr').first();
  check((await anna.locator('.column-subscription').textContent()).includes('Есть · Boosty, Telegram') && (await anna.locator('.column-providers').textContent()).includes('Почта, Telegram'), 'Subscription and login methods in words');
  check(await anna.locator('a[href="https://hearthpulse.net/id/77"][target="_blank"][rel~="noopener"]').count() === 1, 'Link to the public HearthPulse profile');
  check(await noPageScroll(page), 'List fits 1440');
  await noSecrets(page, 'List');
  await page.screenshot({ path: `${shots}/list-1440.png` });

  // Admin stylesheet stays on its screen.
  await page.goto(`${admin}/users.php`);
  check(await page.locator('link[href*="hs-hearthpulse-users/admin.css"]').count() === 0, 'Stylesheet is not loaded on other screens');

  // ---------- Search, filters, sorting, pagination: all in the URL ----------
  await page.goto(screen);
  await page.locator('#hs-hp-users-search-search-input').fill('@anna_tg');
  await Promise.all([page.waitForURL(/[?&]s=/), page.locator('#hs-hp-users-search-search-input').press('Enter')]);
  check(JSON.stringify(await rowTitles(page)) === JSON.stringify(['АннаНик']), 'Search by Telegram username');
  await page.reload();
  check(JSON.stringify(await rowTitles(page)) === JSON.stringify(['АннаНик']) && await page.locator('#hs-hp-users-search-search-input').inputValue() === '@anna_tg', 'Search survives reload');
  await page.goto(`${screen}&s=${encodeURIComponent('нет-такого')}`);
  check((await page.locator('#the-list').textContent()).includes('Никого не нашли'), 'Empty search explains the next step');

  await page.goto(screen);
  await page.locator('#hs-hp-source').selectOption('manual');
  await Promise.all([page.waitForURL(/source=manual/), page.locator('#hs-hp-filter').click()]);
  check(JSON.stringify(await rowTitles(page)) === JSON.stringify(['Подарок']), 'Manual grant filter');
  check(await page.locator('#hs-hp-source').inputValue() === 'manual', 'Filter keeps its value');
  await Promise.all([page.waitForURL(url => !url.search.includes('source=')), page.locator('.hs-hp-users-reset').click()]);
  check(await page.locator('#the-list > tr').count() === 50, 'Reset returns the full list');

  await page.goto(`${screen}&view=admins`);
  check((await page.locator('#the-list > tr').first().textContent()).includes('администратор, заблокирован'), 'Admin and block are spelled out');
  await page.goto(`${screen}&provider=google_oauth`);
  check(JSON.stringify(await rowTitles(page)) === JSON.stringify(['Boss']), 'Login method filter');

  await page.goto(screen);
  await Promise.all([page.waitForURL(/orderby=seen/), page.locator('thead th.column-seen a').click()]);
  const seen = await rowTitles(page);
  check(seen[0] === 'АннаНик' && seen[1] === 'Читатель 5', 'Sorting by last sign-in');

  await page.goto(screen);
  await Promise.all([page.waitForURL(/paged=2/), page.locator('.tablenav.top .next-page').click()]);
  check(await page.locator('#the-list > tr').count() === 14 && (await rowTitles(page)).at(-1) === 'Boss', 'Second page holds the rest');

  // ---------- Detail, opened from the keyboard ----------
  await page.goto(screen);
  const more = page.locator('#the-list > tr').first().locator('.row-actions .view a');
  await more.focus();
  await Promise.all([page.waitForURL(/hp_user=anna_1f2e/), page.keyboard.press('Enter')]);
  check((await page.locator('.hs-hp-users h1').textContent()).trim() === 'АннаНик', 'Detail heading');
  const headings = await page.locator('.hs-hp-users h2').allTextContents();
  check(JSON.stringify(headings) === JSON.stringify(['Аккаунт', 'Контакты в профиле', 'Подписка', 'Полный доступ', 'Способы входа', 'Подписка, выданная вручную', 'Сессии', 'Последние проверки подписки', 'Активность в трекере']), 'Detail sections');
  const detail = await page.locator('.hs-hp-users').textContent();
  check(detail.includes('Chrome · Windows') && detail.includes('anna_tg') && detail.includes('match_finished') && detail.includes('Подписка активна'), 'Detail content');
  await noSecrets(page, 'Detail');
  check(await noPageScroll(page), 'Detail fits 1440');
  await page.screenshot({ path: `${shots}/detail-1440.png`, fullPage: true });
  await page.goto(`${screen}&hp_user=${encodeURIComponent('../etc/passwd')}`);
  check((await page.locator('.hs-hp-users h1').textContent()).includes('Пользователь не найден'), 'Unknown id shows a clear state');

  // ---------- Widths ----------
  for (const width of [320, 390, 768, 1024]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto(screen);
    check(await noPageScroll(page), `List fits ${width}`);
    await page.goto(`${screen}&hp_user=anna_1f2e`);
    check(await noPageScroll(page), `Detail fits ${width}`);
    if (width === 390) {
      await page.screenshot({ path: `${shots}/detail-390.png`, fullPage: true });
      await page.goto(screen);
      const toggle = page.locator('#the-list > tr').first().locator('button.toggle-row');
      await toggle.click();
      check(await page.locator('#the-list > tr').first().locator('.column-subscription').isVisible(), 'Row details open on a phone');
      await page.screenshot({ path: `${shots}/list-390.png` });
    }
  }
  // ---------- Full access: bulk grant with a confirmation ----------
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(screen);
  check(await page.locator('#the-list input[name="users[]"]').count() === 50, 'Every row has a checkbox');
  await page.getByLabel('Выбрать Читатель 1', { exact: true }).check();
  await page.getByLabel('Выбрать Читатель 2', { exact: true }).check();
  await page.locator('#bulk-action-selector-top').selectOption('hp-grant');
  await Promise.all([page.waitForURL(/action=hp-grant/), page.locator('#doaction').click()]);
  check((await page.locator('.hs-hp-users h1').textContent()).trim() === 'Выдать полный доступ', 'Bulk grant opens a confirmation');
  check(JSON.stringify(await page.locator('.hs-hp-users-picked li strong').allTextContents()) === JSON.stringify(['Читатель 1', 'Читатель 2']), 'Confirmation names the picked accounts');
  check(await page.locator('input[name="hp_term"][value="30"]').isChecked(), '30 days is preselected');
  await page.getByLabel('90 дней').check();
  await page.getByLabel('Комментарий, необязательно').fill('Победители конкурса');
  await noSecrets(page, 'Confirmation');
  await page.screenshot({ path: `${shots}/confirm-1440.png`, fullPage: true });
  await submit(page, 'Выдать доступ');
  check((await notice(page)) === 'Доступ выдан: 2.', 'Result notice after the bulk grant');
  check(!page.url().includes('hp_done'), 'Result arguments leave the address bar');
  const until90 = ruDay(isoDay(90));
  const reader1 = page.locator('#the-list > tr', { has: page.getByLabel('Выбрать Читатель 1', { exact: true }) });
  const subscription1 = await reader1.locator('.column-subscription').textContent();
  check(subscription1.includes('выдана вручную до ') && (subscription1.includes(until90) || subscription1.includes(ruDay(isoDay(91)))), 'The list shows the new end date');
  check((await page.locator('.subsubsub .manual').textContent()).includes('(3)'), '«Доступ выдан вручную» counts the new grants');

  // ---------- Revoke from the card ----------
  await page.goto(`${screen}&hp_user=user1`);
  check((await page.locator('.hs-hp-users-state').textContent()).startsWith('Доступ выдан вручную до '), 'Card shows the running access');
  await Promise.all([page.waitForURL(/action=hp-revoke/), page.locator('.hs-hp-users-revoke').click()]);
  check((await page.locator('.hs-hp-users h1').textContent()).trim() === 'Отозвать доступ, выданный вручную', 'Revoke asks first');
  await submit(page, 'Отозвать доступ');
  check((await notice(page)) === 'Доступ отозван: 1.' && (await page.locator('.hs-hp-users-state').textContent()) === 'Доступа, выданного вручную, нет', 'Revoked, and the card says so');
  check((await page.locator('.hs-hp-users').textContent()).includes('Отозвана'), 'History keeps the revoked grant');

  // ---------- Grant until a date from the card; a missing date is explained ----------
  await page.goto(`${screen}&hp_user=user3`);
  await page.getByLabel('До даты', { exact: true }).check();
  await submit(page, 'Выдать доступ');
  check((await notice(page)).startsWith('Укажите дату окончания'), 'A missing date is explained and nothing is granted');
  check((await page.locator('.hs-hp-users-state').textContent()) === 'Доступа, выданного вручную, нет', 'Still no access after the refusal');
  const end = isoDay(5);
  await page.getByLabel('До даты', { exact: true }).check();
  await page.getByLabel('Дата окончания для «До даты»').fill(end);
  await submit(page, 'Выдать доступ');
  check((await notice(page)) === 'Доступ выдан: 1.' && (await page.locator('.hs-hp-users-state').textContent()).includes(ruDay(end)), 'Granted until the chosen day');
  check(await page.getByRole('button', { name: 'Продлить доступ' }).count() === 1, 'The card now offers to extend');
  await page.goto(`${screen}&view=expiring`);
  check((await rowTitles(page)).includes('Читатель 3'), '«Истекает за 7 дней» lists the short grant');

  // ---------- Access screens on a phone ----------
  await page.setViewportSize({ width: 390, height: 900 });
  await page.goto(`${screen}&hp_user=user3`);
  check(await noPageScroll(page), 'Card with the access form fits 390');
  await page.locator('#hp-access').scrollIntoViewIfNeeded();
  await page.screenshot({ path: `${shots}/access-390.png` });
  await page.goto(`${screen}&action=hp-revoke&users%5B0%5D=user2&users%5B1%5D=user5`);
  check(await noPageScroll(page) && (await page.locator('.hs-hp-users-access').textContent()).includes('пропадёт у 1'), 'Revoke confirmation fits 390 and counts who loses access');
  await page.goto(`${screen}&action=hp-grant&users%5B0%5D=user5`);
  check(await noPageScroll(page), 'Grant confirmation fits 390');
  await adminContext.close();

  // ---------- Editor is refused ----------
  const editorContext = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const editor = await login(editorContext, 'hp-editor', process.env.WP_HP_USERS_PASSWORD);
  check(await editor.locator('a[href="users.php?page=hs-hearthpulse-users"]').count() === 0, 'Editor has no menu item');
  const refused = await editor.request.get(screen, { maxRedirects: 0 });
  const refusedBody = await refused.text();
  check(refused.status() === 403 && !refusedBody.includes('@example.test'), `Editor is refused without data (${refused.status()})`);
  const forged = await editor.request.post(screen, { form: { hp_access: 'grant', 'users[]': 'user9', hp_term: 'forever' }, maxRedirects: 0 });
  check(forged.status() === 403, `Editor cannot grant access (${forged.status()})`);
  await editorContext.close();
} catch (error) {
  for (const [index, open] of openPages.entries()) await open.screenshot({ path: `${shots}/failure-${index}.png`, fullPage: true }).catch(() => {});
  await browser.close();
  throw error;
}
await browser.close();
assert.deepEqual(report.errors, [], 'No page errors');
writeFileSync('.artifacts/hearthpulse-users/browser.json', JSON.stringify(report, null, 2));
console.log(`HearthPulse users browser: PASS (${report.checks.length} checks)`);
