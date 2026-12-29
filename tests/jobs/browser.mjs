// Vacancies pages in a real browser: visitor views, filtering, form states, layout widths and admin editing.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { loginToAdmin } from '../support/integration-login.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/jobs/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/jobs/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [], widths: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };

const browser = await launchFixtureBrowser({ headless: true });
const visitor = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await visitor.newPage();
page.on('pageerror', e => report.errors.push(`${new URL(page.url()).pathname}: ${e.message}`));
// The views service is not part of the test stack: record each hit and answer like it does.
const hits = [];
await visitor.route('**/views/hit*', route => { hits.push(new URLSearchParams(route.request().postData() || '').get('post_id')); route.fulfill({ status: 200, contentType: 'application/json', body: '{"total":1}' }); });
const api = `${base}/wp-json/hs-jobs/v1/applications`;
const apply = (data) => page.request.post(api, { data: { name: 'Тест API', telegram: 'api_user', agree: true, elapsed: 5000, vacancy: fixture.ids.guides, ...data } });

// List page as a visitor.
let response = await page.goto(`${base}/jobs/`);
check(response.status() === 200, 'List page responds 200');
const rows = await page.locator('#mc-jobs .mcj-row').evaluateAll(els => els.map(e => e.querySelector('b').textContent));
check(rows.includes('Монтажёр YouTube и Shorts') && rows.includes('Автор гайдов по Полям сражений'), 'Open vacancies are listed');
check(!rows.some(t => /Редактор-корректор|Автор новостей|Модератор/.test(t)), 'Closed, expired and private vacancies are not listed');
check(await page.evaluate(() => window.__hsJobsXss === undefined), 'Stored markup does not execute');
check((await page.locator('.hs-cat-head__stats').textContent()).includes('4 вакансии'), 'Facts count open vacancies');
check(await page.locator('h1').count() === 1 && await page.locator('.hs-cat-head h1').textContent() === 'Вакансии', 'The masthead holds the only title');
check(await page.locator('#mc-jobs [data-group="video"] .mcj-row').count() === 1, 'Vacancies are grouped by category');
check(await page.locator('#mc-jobs .mcj-row-pay b.is-tbd').first().textContent() === 'Обсуждается', 'Empty pay reads as negotiable');

await page.locator('#mc-jobs .mcj-chip[data-cat="video"]').click();
check(await page.locator('#mc-jobs .mcj-row:visible').count() === 1, 'Category filter narrows the list');
check(await page.locator('#mc-jobs .mcj-chip[data-cat="video"]').getAttribute('aria-pressed') === 'true', 'Active filter is announced');
await page.locator('#mc-jobs .mcj-chip[data-cat="all"]').click();
await page.locator('#mc-jobs [data-input="q"]').fill('wordpress');
check(await page.locator('#mc-jobs .mcj-row:visible').count() === 1, 'Search narrows the list');
await page.locator('#mc-jobs [data-input="q"]').fill('нет такого');
check(await page.locator('#mc-jobs [data-slot="empty"]').isVisible(), 'Empty search state appears');
await page.locator('#mc-jobs [data-input="q"]').fill('');

check(hits.length === 1 && hits[0] === String(fixture.page), 'List page view is counted once with the page ID');
await page.locator('#mc-jobs .mcj-cta [data-act="open-form"]').click();
check(await page.locator('#mcj-open').isVisible(), 'Free application form opens');
check(await page.locator('#mc-jobs .mcj-cta [data-act="open-form"]').getAttribute('aria-expanded') === 'true', 'Toggle exposes expanded state');
await page.screenshot({ path: `${shots}/list-1440.png`, fullPage: true });

// Vacancy page.
response = await page.goto(`${base}/jobs/avtor-gajdov/`);
check(response.status() === 200, 'Vacancy page responds 200');
check(await page.locator('h1').count() === 1 && (await page.locator('.hs-cat-head h1').textContent()) === 'Автор гайдов по Полям сражений', 'Vacancy title renders');
check(await page.locator('#mc-jobs .mcj-checks li').count() >= 6, 'Description sections render');
check(await page.locator('.td-main-sidebar').count() === 0, 'Vacancy page is full width');
check((await page.locator('#mc-jobs .mcj-rows .mcj-row').count()) === 2, 'Similar vacancies are offered');
check(hits.length === 2 && hits[1] === String(fixture.ids.guides), 'Vacancy view is counted once with the vacancy ID (no second counter from the theme)');
const form = page.locator('#mc-jobs .mcj-form form');
check(await page.locator('#mc-jobs .mcj-note').count() === 0 || !(await page.locator('#mc-jobs .mcj-note').isVisible()), 'No «not connected» warning any more');
check(await form.locator('input[name=name]').isEnabled(), 'Script unlocks the form');
check(await form.locator('input[name=website]').evaluate(el => el.getBoundingClientRect().right <= 0 && el.closest('[aria-hidden="true"]') !== null && el.tabIndex === -1), 'Honeypot is off-screen, hidden from assistive tech and out of the tab order');
await form.locator('button[type=submit]').click();
check(await form.locator('[aria-invalid="true"]').count() === 3 && await form.locator('.mcj-agree.is-bad').count() === 1, 'Required fields and consent are flagged');
check(await form.locator('.mcj-error[role=alert]').isVisible(), 'Validation error is announced');
await form.locator('[name=name]').fill('Тест Браузер');
await form.locator('[name=telegram]').fill('https://t.me/test_user');
await form.locator('[name=email]').fill('candidate@example.test');
await form.locator('[name=portfolio]').fill('https://example.org/portfolio');
await form.locator('[name=about]').fill('Пишу гайды по Полям сражений.\nРейтинг 9 000.');
await form.locator('[name=agree]').check();
await page.waitForTimeout(2600);
const sent = [];
page.on('request', r => { if (r.method() !== 'GET' && !r.url().includes('/views/hit')) sent.push(r.url()); });
const posted = page.waitForResponse(r => r.url().includes('/wp-json/hs-jobs/v1/applications'));
await form.locator('button[type=submit]').click();
check((await posted).status() === 201, 'Application is accepted by the endpoint');
await page.locator('#mc-jobs .mcj-ok').waitFor();
check(sent.length === 1 && sent[0].startsWith(`${base}/wp-json/hs-jobs/v1/applications`), 'Exactly one request carries the application, to our own host');
check((await page.locator('#mc-jobs .mcj-ok b').textContent()) === 'Отклик отправлен', 'Success message is shown');
check(await page.evaluate(() => document.activeElement?.classList.contains('mcj-ok')), 'Focus moves to the result note');
check(!page.url().includes('test_user') && !page.url().includes('candidate'), 'Personal data never enters the URL');

// Endpoint rules.
check((await apply({ telegram: 'test_user', name: 'Повтор' })).status() === 201, 'A quick repeat to the same vacancy is answered as accepted');
check((await apply({ telegram: 'bot_user', website: 'http://spam.test' })).status() === 201, 'Honeypot submissions look accepted (kept as spam)');
check((await apply({ telegram: 'fast_user', elapsed: 300 })).status() === 201, 'Instant submissions look accepted (kept as spam)');
check((await apply({ telegram: 'x', website: 'http://spam.test' })).status() === 201, 'Invalid bot submissions get no field hints');
let res = await apply({ telegram: 'ab', email: 'nope', agree: false });
let body = await res.json();
check(res.status() === 400 && ['telegram', 'email', 'agree'].every(f => body.data.fields.includes(f)), 'Invalid fields are rejected with their names');
res = await apply({ vacancy: fixture.ids.closed, telegram: 'closed_user' });
check(res.status() === 409, 'Closed vacancy refuses applications');
check((await apply({ vacancy: fixture.ids.expired, telegram: 'late_user' })).status() === 409, 'Expired vacancy refuses applications');
check((await apply({ vacancy: fixture.ids.private, telegram: 'priv_user' })).status() === 404, 'Visitors cannot apply to a hidden vacancy');
check((await apply({ vacancy: fixture.ids.password, telegram: 'pass_user' })).status() === 404, 'Password-protected vacancy is not a target');
check((await apply({ vacancy: 'open', telegram: 'free_user', name: 'Свободный' })).status() === 201, 'Free application is accepted');
const statuses = [];
for (const n of [1, 2, 3, 4]) statuses.push((await apply({ vacancy: fixture.ids.wp, telegram: `rate_user_${n}` })).status());
check(statuses.join(',') === '201,429,429,429', `Per-address hourly limit applies after 5 stored applications, spam included (${statuses})`);
check((await page.request.get(api)).status() === 404, 'The route accepts only POST');
const nojs = await browser.newContext({ javaScriptEnabled: false });
const np = await nojs.newPage();
await np.goto(`${base}/jobs/avtor-gajdov/`);
check(await np.locator('#mc-jobs .mcj-form input[name=name]').isDisabled() && await np.locator('#mc-jobs .mcj-form button[type=submit]').isDisabled(), 'Without JavaScript the form stays locked');
await nojs.close();
await page.screenshot({ path: `${shots}/vacancy-1440.png`, fullPage: true });

response = await page.goto(`${base}/jobs/redaktor/`);
check(response.status() === 200 && (await page.locator('#mc-jobs .mcj-form.is-closed').count()) === 1 && (await page.locator('#mc-jobs form').count()) === 0, 'Closed vacancy shows «Набор закрыт» without a form');
check(/noindex/.test(await page.locator('meta[name=robots]').getAttribute('content')), 'Closed vacancy is noindex');
response = await page.goto(`${base}/jobs/moderator/`);
check(response.status() === 404, 'Private vacancy is not public');
await page.goto(`${base}/jobs/parol/`);
check(await page.locator('form.post-password-form').count() === 1 && !(await page.content()).includes('Секретное описание'), 'Password-protected vacancy asks for the password');

// Layout widths: no horizontal scroll.
for (const width of [320, 390, 768, 1024, 1440]) {
  for (const path of ['/jobs/', '/jobs/montazher/']) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto(`${base}${path}`);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    report.widths.push({ width, path, overflow });
    check(overflow <= 0, `No horizontal scroll at ${width}px on ${path}`);
    if (width === 390) await page.screenshot({ path: `${shots}/mobile${path.replace(/\//g, '-')}390.png`, fullPage: true });
  }
}

// Admin editing.
const admin = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
const ap = await admin.newPage();
ap.on('pageerror', e => report.errors.push(`admin ${new URL(ap.url()).pathname}: ${e.message}`));
await loginToAdmin(ap, base, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);

await ap.goto(`${base}/wp-admin/edit.php?post_type=hs_vacancy`);
check(await ap.locator('.hs-jobs-state.is-open').count() >= 3 && await ap.locator('.hs-jobs-state.is-closed').count() >= 2, 'List table shows open and closed states');
check((await ap.locator(`#post-${fixture.ids.guides} .column-hs_apps`).textContent()).includes('1') && (await ap.locator(`#post-${fixture.ids.guides} .column-hs_apps`).textContent()).includes('новый'), 'Vacancy list shows applications with new ones');
check((await ap.locator(`#post-${fixture.ids.guides} .column-hs_views`).textContent()).trim() === '42', 'Vacancy list shows the views counter');
check((await ap.locator('#menu-posts-hs_vacancy .wp-menu-name .pending-count').first().textContent()) === '3', 'Menu shows the number of new applications');

// Applications screen.
await ap.goto(`${base}/wp-admin/edit.php?post_type=hs_vacancy&page=hs-jobs-applications`);
check(await ap.locator('#the-list tr').count() === 4, 'Applications list shows every stored application except spam');
check(await ap.evaluate(() => window.__hsJobsXss === undefined) && (await ap.locator('#the-list').textContent()).includes('<img src=x'), 'Stored markup is shown as text in the list');
check(await ap.locator('#the-list a[href^="javascript"]').count() === 0, 'Unsafe stored links are not clickable');
check(await ap.locator('#the-list').getByText('Свободный отклик').count() === 1, 'Free application is labelled');
await ap.screenshot({ path: `${shots}/admin-applications.png`, fullPage: true });
await ap.locator('#the-list tr', { hasText: 'Тест Браузер' }).locator('a.row-title').click();
check(await ap.locator('h1 .hs-jobs-state.is-review').count() === 1, 'Opening a new application marks it «На рассмотрении»');
check(await ap.locator('a[href="https://t.me/test_user"]').count() === 1 && await ap.locator('a[href="mailto:candidate@example.test"]').count() === 1, 'Card links Telegram and e-mail');
check((await ap.locator('.hs-jobs-app-main').textContent()).includes('Рейтинг 9 000'), 'Card shows the full text');
await ap.locator('#hs-jobs-status').selectOption('test');
await ap.locator('#hs-jobs-note').fill('Дали тестовое: гайд по Рено');
await ap.locator('.hs-jobs-app-side input[type=submit]').click();
await ap.waitForSelector('.notice-success');
check(await ap.locator('#hs-jobs-status').inputValue() === 'test' && await ap.locator('#hs-jobs-note').inputValue() === 'Дали тестовое: гайд по Рено', 'Status and note are saved');
await ap.screenshot({ path: `${shots}/admin-application.png`, fullPage: true });
await ap.goto(`${base}/wp-admin/edit.php?post_type=hs_vacancy&page=hs-jobs-applications&s=${encodeURIComponent('Рено')}`);
check(await ap.locator('#the-list tr').count() === 1, 'Search finds applications by the team note');
await ap.goto(`${base}/wp-admin/edit.php?post_type=hs_vacancy&page=hs-jobs-applications`);
await ap.locator('#the-list tr', { hasText: 'rate_user_1' }).locator('input[type=checkbox]').check();
await ap.locator('#bulk-action-selector-top').selectOption('status_spam');
await ap.locator('#doaction').click();
await ap.waitForSelector('.notice-success');
check(await ap.locator('#the-list tr').count() === 3 && (await ap.locator('.subsubsub a', { hasText: 'Спам' }).textContent()).includes('(3)'), 'Bulk «spam» hides the row from «Все»');
await ap.locator('#the-list tr', { hasText: 'Тест Браузер' }).locator('input[type=checkbox]').check();
await ap.locator('#bulk-action-selector-top').selectOption('delete');
await ap.locator('#hs-jobs-vacancy-filter').selectOption('0');
await ap.locator('input[name=filter_action]').click();
await ap.waitForLoadState();
await ap.goto(`${base}/wp-admin/edit.php?post_type=hs_vacancy&page=hs-jobs-applications`);
check(await ap.locator('#the-list tr', { hasText: 'Тест Браузер' }).count() === 1, 'Filtering never runs a selected bulk action');
await ap.goto(`${base}/wp-admin/edit.php?post_type=hs_vacancy&page=hs-jobs-applications&application=${await ap.locator('#the-list tr', { hasText: 'Икс' }).locator('input[type=checkbox]').getAttribute('value')}`);
check(await ap.evaluate(() => window.__hsJobsXss === undefined) && await ap.locator('a[href^="javascript"]').count() === 0, 'Stored markup is inert on the card');
await ap.goto(`${base}/wp-admin/edit.php?post_type=hs_vacancy&page=hs-jobs-applications`);
await ap.locator('#hs-jobs-vacancy-filter').selectOption('0');
await ap.locator('#post-query-submit, input[name=filter_action]').first().click();
check(await ap.locator('#the-list tr').count() === 1, 'Vacancy filter narrows to free applications');
await ap.goto(`${base}/wp-admin/edit.php?post_type=hs_vacancy&page=hs-jobs-applications`);
await ap.locator('#hs-jobs-notify-email').fill('team@example.test');
await ap.locator('.hs-jobs-notify input[type=submit]').click();
await ap.waitForSelector('.notice-success');
check(await ap.locator('#hs-jobs-notify-email').inputValue() === 'team@example.test', 'Alert e-mail is saved');
ap.once('dialog', d => d.accept());
await ap.goto(`${base}/wp-admin/edit.php?post_type=hs_vacancy&page=hs-jobs-applications`);
await ap.locator('#the-list tr', { hasText: 'Свободный' }).locator('a.row-title').click();
await ap.locator('.hs-jobs-app-delete button').click();
await ap.waitForSelector('.notice-success');
check(await ap.locator('#the-list').getByText('Свободный отклик').count() === 0, 'Card deletes an application after confirmation');

// Administrators can test a hidden vacancy end to end (REST nonce on uncached pages only).
await ap.goto(`${base}/jobs/moderator/`);
const adminForm = ap.locator('#mc-jobs .mcj-form form');
check(!!(await adminForm.getAttribute('data-nonce')), 'Logged-in page carries a REST nonce');
await adminForm.locator('[name=name]').fill('Проверка админа');
await adminForm.locator('[name=telegram]').fill('admin_check');
await adminForm.locator('[name=agree]').check();
await ap.waitForTimeout(2600);
const adminPosted = ap.waitForResponse(r => r.url().includes('/wp-json/hs-jobs/v1/applications'));
await adminForm.locator('button[type=submit]').click();
check((await adminPosted).status() === 201, 'Administrator can apply to a hidden vacancy for a check');
await ap.goto(`${base}/wp-admin/post.php?post=${fixture.ids.editable}&action=edit`);
await ap.locator('#hs-vacancy-summary').fill('Новая короткая строка C:\\path');
await ap.locator('#hs-vacancy-pay').fill('от 3 000 ₽');
await ap.locator('#hs-vacancy-tags').fill('Удалённо, Гибкий график');
await ap.locator('#hs-vacancy-tasks').fill('Первый пункт\n\nВторой пункт');
await ap.locator('input[name="hs_vacancy[hot]"]').check();
await ap.locator('#publish').click();
await ap.waitForSelector('#message.updated');
check(await ap.locator('#hs-vacancy-summary').inputValue() === 'Новая короткая строка C:\\path', 'Saved fields keep backslashes');
check(await ap.locator('#hs-vacancy-tasks').inputValue() === 'Первый пункт\nВторой пункт', 'List fields drop empty lines');
await ap.goto(`${base}/jobs/`);
check(await ap.locator('#mc-jobs .mcj-row', { hasText: 'Вакансия для правки' }).count() === 1, 'Published vacancy appears in the list');
check(await ap.locator('#mc-jobs .mcj-row', { hasText: 'Модератор Discord' }).locator('.mcj-private').count() === 1, 'Administrators see hidden vacancies marked «Скрыта»');

await ap.goto(`${base}/wp-admin/edit-tags.php?taxonomy=hs_vacancy_cat&post_type=hs_vacancy`);
await ap.locator('#tag-name').fill('Дизайн');
await ap.locator('#hs-vacancy-color').selectOption('purple');
await ap.locator('#hs-vacancy-icon').selectOption('design');
await ap.locator('#submit').click();
await ap.waitForSelector('#the-list tr:has-text("Дизайн")');
await ap.locator('#the-list tr:has-text("Дизайн") a.row-title').click();
check(await ap.locator('#hs-vacancy-color').inputValue() === 'purple' && await ap.locator('#hs-vacancy-icon').inputValue() === 'design', 'Category style is saved');
await ap.screenshot({ path: `${shots}/admin-category.png`, fullPage: true });
await ap.goto(`${base}/wp-admin/post.php?post=${fixture.ids.guides}&action=edit`);
await ap.screenshot({ path: `${shots}/admin-vacancy.png`, fullPage: true });

check(report.errors.length === 0, 'No JavaScript errors');
writeFileSync('.artifacts/jobs/browser.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`jobs browser: ${report.checks.length} checks passed`);
