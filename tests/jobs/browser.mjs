// Vacancies pages in a real browser: visitor views, filtering, form states, layout widths and admin editing.
import { chromium } from 'playwright';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/jobs/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/jobs/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [], widths: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };

const browser = await chromium.launch({ headless: true });
const visitor = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await visitor.newPage();
page.on('pageerror', e => report.errors.push(`${new URL(page.url()).pathname}: ${e.message}`));

// List page as a visitor.
let response = await page.goto(`${base}/jobs/`);
check(response.status() === 200, 'List page responds 200');
const rows = await page.locator('#mc-jobs .mcj-row').evaluateAll(els => els.map(e => e.querySelector('b').textContent));
check(rows.includes('Монтажёр YouTube и Shorts') && rows.includes('Автор гайдов по Полям сражений'), 'Open vacancies are listed');
check(!rows.some(t => /Редактор-корректор|Автор новостей|Модератор/.test(t)), 'Closed, expired and private vacancies are not listed');
check(await page.evaluate(() => window.__hsJobsXss === undefined), 'Stored markup does not execute');
check((await page.locator('#mc-jobs .mcj-facts').textContent()).includes('4 вакансии'), 'Facts count open vacancies');
check(await page.locator('.td-page-header').isHidden(), 'Theme page title is replaced by the banner');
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

await page.locator('#mc-jobs .mcj-cta [data-act="open-form"]').click();
check(await page.locator('#mcj-open').isVisible(), 'Free application form opens');
check(await page.locator('#mc-jobs .mcj-cta [data-act="open-form"]').getAttribute('aria-expanded') === 'true', 'Toggle exposes expanded state');
await page.screenshot({ path: `${shots}/list-1440.png`, fullPage: true });

// Vacancy page.
response = await page.goto(`${base}/jobs/avtor-gajdov/`);
check(response.status() === 200, 'Vacancy page responds 200');
check((await page.locator('#mc-jobs h1').textContent()) === 'Автор гайдов по Полям сражений', 'Vacancy title renders');
check(await page.locator('#mc-jobs .mcj-checks li').count() >= 6, 'Description sections render');
check(await page.locator('.td-main-sidebar').count() === 0, 'Vacancy page is full width');
check((await page.locator('#mc-jobs .mcj-rows .mcj-row').count()) === 2, 'Similar vacancies are offered');
const form = page.locator('#mc-jobs .mcj-form form');
check(await page.locator('#mc-jobs .mcj-note').isVisible(), 'Form warns upfront that sending is not connected');
check(await form.locator('input[name=name]').isEnabled(), 'Script unlocks the form');
await form.locator('button[type=submit]').click();
check(await form.locator('[aria-invalid="true"]').count() === 3 && await form.locator('.mcj-agree.is-bad').count() === 1, 'Required fields and consent are flagged');
check(await form.locator('.mcj-error[role=alert]').isVisible(), 'Validation error is announced');
await form.locator('[name=name]').fill('Тест');
await form.locator('[name=telegram]').fill('@test_user');
await form.locator('[name=agree]').check();
const sent = [];
page.on('request', r => { if (r.method() !== 'GET') sent.push(r.url()); });
await form.locator('button[type=submit]').click();
check(await page.locator('#mc-jobs .mcj-ok').isVisible() && sent.length === 0, 'Valid form shows the honest «not connected yet» note and sends nothing');
check(await page.evaluate(() => document.activeElement?.classList.contains('mcj-ok')), 'Focus moves to the result note');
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
await ap.goto(`${base}/wp-login.php`);
await ap.locator('#user_login').fill(env.WP_TEST_ADMIN_USER);
await ap.locator('#user_pass').fill(env.WP_TEST_ADMIN_PASSWORD);
await ap.locator('#wp-submit').click();
await ap.waitForURL(/\/wp-admin\//);

await ap.goto(`${base}/wp-admin/edit.php?post_type=hs_vacancy`);
check(await ap.locator('.hs-jobs-state.is-open').count() >= 3 && await ap.locator('.hs-jobs-state.is-closed').count() >= 2, 'List table shows open and closed states');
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
