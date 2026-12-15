// VIP admin screens in a real browser: «VIP» menu, every screen, the code dialog, links, the bot secret
// (masked, kept when empty, checked against the live REST auth), settings round-trip, phone layout.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { createHash } from 'node:crypto';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/vip-admin/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/vip-admin/screenshots';
mkdirSync(shots, { recursive: true });
const report = { checks: [], errors: [], console: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const SCREENS = {
  'svl-stats': 'Статистика',
  'svl-magic': 'Ссылки доступа',
  'svl-bot': 'Telegram-бот',
  'svl-settings': 'Настройки',
};
const EMOJI = /\p{Extended_Pictographic}/u;
const admin = slug => `${base}/wp-admin/admin.php?page=${slug}`;

const browser = await launchFixtureBrowser({ headless: true });

async function session(width, height = 1000) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'ru-RU', reducedMotion: 'reduce' });
  context.setDefaultTimeout(60000);
  // Keep the admin bar avatar local without suppressing resource errors.
  await context.route('https://secure.gravatar.com/avatar/**', route => route.fulfill({
    contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"/>',
  }));
  await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });
  const page = await context.newPage();
  page.on('pageerror', e => report.errors.push(`${width} ${new URL(page.url()).search}: ${e.message}`.slice(0, 300)));
  page.on('console', m => {
    if (m.type() !== 'error') return;
    const where = m.location().url || '';
    report.console.push(`${width} ${new URL(page.url()).search}: ${m.text()} @ ${where}`.slice(0, 300));
  });
  await page.goto(`${base}/wp-login.php`);
  await page.locator('#user_login').fill(env.WP_TEST_ADMIN_USER);
  await page.locator('#user_pass').fill(env.WP_TEST_ADMIN_PASSWORD);
  await page.locator('#wp-submit').click();
  await page.waitForURL(/\/wp-admin\//);
  return { context, page };
}

const bearer = async (request, secret) => (await request.get(`${base}/wp-json/vip/v1/lockers`, { headers: { Authorization: `Bearer ${secret}` } })).status();
const noOverflow = page => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const notice = page => page.locator('.svl-notice p').first().textContent().then(t => t.trim());
// A form posts back to the same screen and redirects (Post/Redirect/Get): wait for the new document.
async function submit(page, locator) {
  await Promise.all([page.waitForEvent('load'), locator.click()]);
}
const search = page => new URL(page.url()).search;

// ---------- Desktop ----------
const { context, page } = await session(1440);

await page.goto(admin('svl-stats'));
const menu = await page.evaluate(() => {
  const top = document.querySelector('#toplevel_page_svl-stats');
  return {
    name: top.querySelector('.wp-menu-name').textContent.trim(),
    icon: top.querySelector('.wp-menu-image').className,
    items: [...top.querySelectorAll('.wp-submenu li:not(.wp-submenu-head) a')].map(a => ({ text: a.textContent.trim(), href: a.getAttribute('href') })),
  };
});
check(menu.name === 'VIP', `Top-level menu is «VIP» (${menu.name})`);
check(menu.icon.includes('dashicons-lock'), 'Menu keeps the lock icon');
check(JSON.stringify(menu.items.map(i => i.text)) === JSON.stringify(Object.values(SCREENS)), `Submenu order: ${menu.items.map(i => i.text).join(' → ')}`);
check(JSON.stringify(menu.items.map(i => i.href.replace(/^.*page=/, ''))) === JSON.stringify(Object.keys(SCREENS)), 'Submenu keeps the old page slugs');
check(!EMOJI.test(JSON.stringify(menu)), 'Menu has no emoji');

// Every screen: old slug resolves, one h1, current section marked, no secret in the HTML, no emoji.
for (const [slug, title] of Object.entries(SCREENS)) {
  const response = await page.goto(admin(slug));
  check(response.status() === 200, `${slug} opens (HTTP ${response.status()})`);
  check((await page.locator('.svl-admin h1').textContent()).trim() === title, `${slug} heading is «${title}»`);
  check((await page.locator('.svl-admin__nav [aria-current="page"]').textContent()).trim() === title, `${slug} marks its section link`);
  const html = await page.content();
  check(!html.includes(fixture.bot_secret), `${slug} never prints the bot secret`);
  check(!EMOJI.test(await page.locator('.svl-admin').evaluate(root => [...root.children].filter(node => !node.matches('.notice')).map(node => node.innerText).join(' '))), `${slug} has no emoji`);
  check(await page.locator('.svl-admin .svl-button-primary').count() <= 2, `${slug} has one main action (${await page.locator('.svl-admin .svl-button-primary').count()})`);
}
check((await page.request.get(admin('svl-seo'))).status() !== 500, 'SEO slug answers without a server error while SEO output is off');

// ---------- Statistics ----------
await page.goto(admin('svl-stats'));
const kpis = await page.locator('.svl-admin > .svl-kpis .svl-kpi__value').allTextContents();
check(kpis[0].replace(/\s/g, '') === '66' && kpis[1].replace(/\s/g, '') === '9', `Key numbers: ${kpis.join(' | ')}`);
check(await page.locator('#svl-codes tbody tr').count() === 4, 'Four codes in the table');
check((await page.locator('#svl-codes tbody tr').first().locator('code').textContent()) === 'T6aHd', 'Most used code first');
check(await page.locator('#svl-codes tbody tr').first().getByRole('link', { name: 'Гайд по Охотнику на демонов' }).count() === 1, 'Code row links its article');
check(await page.locator('.svl-chart__day').count() === 30, 'Activity chart has 30 days');
check(await page.locator('.svl-chart__bar.is-ok').count() > 5, 'Activity chart shows unlock days');
await page.screenshot({ path: `${shots}/stats-1440.png`, fullPage: true });

// Code dialog by keyboard: Enter opens, content is escaped, Escape closes, focus returns.
const codeButton = page.locator('#svl-codes .svl-code-button').first();
await codeButton.focus();
await page.keyboard.press('Enter');
const dialog = page.locator('#svl-code-dialog');
await dialog.waitFor({ state: 'visible' });
check(await dialog.evaluate(d => d.open), 'Code details open as a modal dialog');
check((await page.locator('#svl-code-dialog-title').textContent()) === 'T6aHd', 'Dialog names the code');
const dialogText = await dialog.innerText();
check(dialogText.includes('Гайд по Охотнику на демонов') && dialogText.includes('Россия') && dialogText.includes('Telegram'), 'Dialog lists article, countries and sources');
check(dialogText.includes('<img src=x onerror="window.__svlXss=1">'), 'Hostile wrong input is shown as text');
check(await page.evaluate(() => window.__svlXss === undefined), 'Hostile wrong input never runs');
await page.screenshot({ path: `${shots}/stats-dialog-1440.png` });
await page.keyboard.press('Escape');
await dialog.waitFor({ state: 'hidden' });
check(await page.evaluate(() => document.activeElement?.classList.contains('svl-code-button')), 'Focus returns to the code after closing');

// A dismissed confirmation keeps the journal.
page.once('dialog', d => d.dismiss());
await page.locator('#svl-fails button[name="svl_reset_fails"]').click();
await page.waitForTimeout(300);
check((await page.locator('.svl-admin > .svl-kpis .svl-kpi__value').nth(1).textContent()).replace(/\s/g, '') === '9', 'Cancelled «Очистить журнал» changes nothing');
check(!(await page.locator('.svl-more').first().evaluate(d => d.open)), '«Дополнительно» starts collapsed');

// Rescan: Post/Redirect/Get with a readable result.
await submit(page, page.locator('button[name="svl_rescan"]'));
check(search(page) === '?page=svl-stats', 'Rescan redirects back to the screen');
check((await notice(page)).startsWith('Привязки обновлены: 3 кода в 3 статьях'), `Rescan reports its result (${await notice(page)})`);
await page.reload();
check(await page.locator('.svl-notice').count() === 0, 'Reload after rescan neither repeats it nor its notice');

// Focus is visible on the section links and the main button.
await page.locator('.svl-admin__nav a').first().focus();
check(await page.locator('.svl-admin__nav a').first().evaluate(a => getComputedStyle(a).boxShadow !== 'none'), 'Section link shows focus');
await page.locator('.svl-button-primary').first().focus();
check(await page.locator('.svl-button-primary').first().evaluate(b => getComputedStyle(b).boxShadow !== 'none'), 'Main button shows focus');

// ---------- Links ----------
await page.goto(admin('svl-magic'));
const views = await page.locator('.svl-views a').allTextContents();
check(views.map(v => v.replace(/\s+/g, ' ').trim()).join('|') === 'Все (5)|Активные (3)|Использованные (1)|Истёкшие (1)', `Status views: ${views.join(' | ')}`);
check((await page.locator('.svl-links-table').innerText()).includes('Стример <b>Х</b>'), 'Notes are shown as text');
check((await page.locator('.svl-links-table').innerText()).includes('пользователь 777000111'), 'Bot links show who received them');
// Server-side validation keeps the typed values.
await page.locator('#svl-link-note').fill('integration');
await page.locator('#svl-link-code').evaluate(input => input.removeAttribute('required'));
await submit(page, page.locator('button[name="svl_magic_create"]'));
check((await notice(page)) === 'Ссылки не созданы: укажите код доступа.', 'Empty code is refused with a clear message');
check((await page.locator('#svl-link-note').inputValue()) === 'integration', 'Refused form keeps the note');
// Create two links.
await page.locator('#svl-link-code').fill('winter-2026');
await page.locator('#svl-link-days').fill('14');
await page.locator('#svl-link-count').fill('2');
await submit(page, page.locator('button[name="svl_magic_create"]'));
check(search(page) === '?page=svl-magic', 'Creation redirects back to the list');
check((await notice(page)) === 'Создано 2 ссылки для кода winter-2026.', `Creation notice (${await notice(page)})`);
const fresh = (await page.locator('#svl-new-links').inputValue()).split('\n');
check(fresh.length === 2 && fresh.every(u => new RegExp(`^${base.replace(/[.]/g, '\\.')}/\\?vip_token=[a-f0-9]{32}$`).test(u)), 'Both new links are ready to copy');
await page.locator('#svl-new button[data-svl-copy-target="svl-new-links"]').click();
check((await page.evaluate(() => navigator.clipboard.readText())) === fresh.join('\n'), '«Скопировать все» copies the new links');
await page.screenshot({ path: `${shots}/links-1440.png`, fullPage: true });
await page.reload();
check(await page.locator('#svl-new').count() === 0 && (await page.locator('.svl-views a').first().textContent()).includes('(7)'), 'Reload neither shows nor creates the links again');
// Copy one active link from the table.
const firstRow = page.locator('.svl-links-table tbody tr').first();
await firstRow.locator('button[data-svl-copy-target]').click();
check(fresh.includes(await page.evaluate(() => navigator.clipboard.readText())), 'Row «Копировать» copies that link');
// Remove one of them.
page.once('dialog', d => d.accept());
await submit(page, firstRow.locator('button[name="svl_magic_revoke"]'));
check((await notice(page)) === 'Ссылка удалена.' && (await page.locator('.svl-views a').first().textContent()).includes('(6)'), 'Link removed after confirmation');
await page.getByRole('link', { name: /^Использованные/ }).click();
await page.waitForURL(/status=used/);
check(await page.locator('.svl-links-table tbody tr').count() === 1 && (await page.locator('.svl-links-table .svl-status').textContent()) === 'Использована', 'Status filter lives in the URL');

// ---------- Telegram bot ----------
await page.goto(admin('svl-bot'));
const secretField = page.locator('#svl_bot_secret');
check((await secretField.inputValue()) === '' && (await secretField.getAttribute('type')) === 'password', 'Secret field starts empty and masked');
check((await page.locator('.svl-state').textContent()).includes('Бот подключён'), 'Bot shows as connected');
check((await page.locator('#svl-bot-state .svl-kpi__value').first().textContent()).trim() === '2', 'Bot link count');
check(await bearer(page.request, fixture.bot_secret) === 200, 'Bot API accepts the stored secret');
await page.screenshot({ path: `${shots}/bot-1440.png`, fullPage: true });
// Save with an empty secret: lifetime changes, the secret stays.
await page.locator('#svl_bot_token_ttl').fill('1200');
await submit(page, page.getByRole('button', { name: 'Сохранить настройки бота' }));
check(await page.locator('#setting-error-settings_updated').count() === 1, 'Bot form confirms the save');
check(await bearer(page.request, fixture.bot_secret) === 200, 'Empty secret field keeps the stored secret');
check((await page.locator('#svl_bot_token_ttl').inputValue()) === '1200' && (await page.locator('#svl-bot-ttl-help').textContent()).includes('20 минут'), 'Lifetime saved and explained');
// Show / hide and generate in the browser.
const toggle = page.locator('[data-svl-secret-toggle]');
await toggle.click();
check((await secretField.getAttribute('type')) === 'text' && (await toggle.getAttribute('aria-pressed')) === 'true', '«Показать» reveals what was typed');
await toggle.click();
check((await secretField.getAttribute('type')) === 'password', '«Скрыть» masks it again');
await page.locator('[data-svl-secret-generate]').click();
const generated = await secretField.inputValue();
check(/^[a-f0-9]{64}$/.test(generated) && (await secretField.getAttribute('type')) === 'text', 'New secret is generated locally (64 hex) and shown once');
await page.locator('#svl-bot-settings button[data-svl-copy-target="svl_bot_secret"]').click();
check((await page.evaluate(() => navigator.clipboard.readText())) === generated, 'Generated secret can be copied for the bot');
await submit(page, page.getByRole('button', { name: 'Сохранить настройки бота' }));
check(await bearer(page.request, fixture.bot_secret) === 401 && await bearer(page.request, generated) === 200, 'Saved secret replaces the old one for the bot API');
check(!(await page.content()).includes(generated) && (await secretField.inputValue()) === '', 'New secret is not printed back');
report.generated_secret_sha256 = createHash('sha256').update(generated).digest('hex');
// Switch the bot off.
await page.locator('.svl-more > summary').click();
page.once('dialog', d => d.accept());
await submit(page, page.locator('button[name="svl_bot_disable"]'));
check((await page.locator('.svl-state').textContent()).includes('Бот отключён') && await bearer(page.request, generated) === 503, '«Отключить бота» removes the secret (API answers 503)');

// ---------- Settings ----------
await page.goto(admin('svl-settings'));
check((await page.locator('#svl_default_code').inputValue()) === '12345' && (await page.locator('#svl_cookie_days').inputValue()) === '7', 'Settings show the stored values');
check(await page.locator('input[name="svl_theme"]:checked').getAttribute('value') === 'cream', 'Stored theme is selected');
check(!(await page.locator('.svl-more').evaluate(d => d.open)), 'Legacy fields wait under «Дополнительно»');
await page.screenshot({ path: `${shots}/settings-1440.png`, fullPage: true });
await page.locator('.svl-more > summary').click();
check(await page.locator('#svl_default_banner').isVisible() && await page.locator('#svl_telegram_url').isVisible(), '«Дополнительно» keeps every old field');
await page.screenshot({ path: `${shots}/settings-more-1440.png`, fullPage: true });
await page.locator('#svl_cookie_days').fill('9');
await submit(page, page.getByRole('button', { name: 'Сохранить настройки', exact: true }));
check(search(page) === '?page=svl-settings', 'Settings save redirects back to the screen');
check((await notice(page)) === 'Настройки сохранены.' && (await page.locator('#svl_cookie_days').inputValue()) === '9', 'Settings save round-trip');

// ---------- Dashboard widget ----------
await page.goto(`${base}/wp-admin/`);
const widget = page.locator('#svl_dashboard_widget');
check((await widget.locator('h2').textContent()).trim() === 'VIP — кратко', 'Dashboard widget title');
check((await widget.locator('dd').first().textContent()).trim() === '66', 'Dashboard widget numbers');
check(!(await widget.innerHTML()).includes('svl-seo'), 'Dashboard widget no longer links the hidden SEO screen');
await widget.screenshot({ path: `${shots}/widget-1440.png` });
await context.close();

// ---------- Tablet and phone ----------
for (const width of [782, 390]) {
  const { context: mobile, page: phone } = await session(width, 900);
  for (const slug of Object.keys(SCREENS)) {
    await phone.goto(admin(slug));
    check(await noOverflow(phone), `${width}px ${slug}: no horizontal page scroll`);
    if (width === 390) await phone.screenshot({ path: `${shots}/${slug.replace('svl-', '')}-390.png`, fullPage: true });
  }
  await phone.goto(admin('svl-stats'));
  check(await phone.locator('#svl-codes tbody td').nth(1).evaluate(td => getComputedStyle(td, '::before').content.includes('Статьи')), `${width}px: table rows are stacked with labels`);
  await phone.locator('#svl-codes .svl-code-button').first().click();
  const box = await phone.locator('#svl-code-dialog').boundingBox();
  check(box && box.x >= 0 && box.x + box.width <= width, `${width}px: dialog fits the screen`);
  if (width === 390) await phone.screenshot({ path: `${shots}/stats-dialog-390.png` });
  await phone.keyboard.press('Escape');
  await mobile.close();
}

check(report.errors.length === 0, 'No JavaScript errors: ' + report.errors.join('; '));
check(report.console.length === 0, 'No console errors: ' + report.console.join('; '));
writeFileSync('.artifacts/vip-admin/browser.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`VIP admin browser: ${report.checks.length} checks passed`);
