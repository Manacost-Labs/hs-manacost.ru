// /avtory/ in a real browser: content, metadata, layout widths, dark theme and the card on the tag screen.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { loginToAdmin } from '../support/integration-login.mjs';
import { readFileSync, writeFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const { tags } = JSON.parse(readFileSync('.artifacts/authors/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/authors/screenshots';
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };

const browser = await launchFixtureBrowser({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));

const response = await page.goto(`${base}/avtory`);
check(response.status() === 200 && new URL(page.url()).pathname === '/avtory/', 'The address without a slash leads to the page');
check(await page.locator('h1').count() === 1 && (await page.locator('.hs-cat-head h1').textContent()).trim() === 'Авторы Манакоста', 'The masthead holds the only title');
check((await page.locator('#hs-authors .hs-au-guests h2').allTextContents()).join() === 'Гость Два,Гость Один,Гость Третий', 'Guests go by their latest article');
check(await page.evaluate(() => window.__hsAuthorsXss === undefined) && await page.locator('#hs-authors script').count() === 0, 'Stored markup does not execute');
const one = page.locator('#hs-authors .hs-au-guests > li', { hasText: 'Гость Один' });
check(await one.locator('.hs-au-more a').first().textContent() === 'Все 2 статьи', 'The count agrees with its word');
check(await one.locator('.hs-au-more a[target=_blank]').count() === 3 && await one.locator('.hs-au-more a[aria-label="Гость Один — Telegram"]').count() === 1, 'Channels have names');
check((await one.locator('.hs-cover').getAttribute('href')).includes('/tag/'), 'The cover leads to the tag');
check(await page.locator('#hs-authors .hs-au-staff li', { hasText: 'Статья редактора, новая' }).count() === 1, 'Staff show their own article');
check(!(await page.locator('#hs-authors').innerText()).includes('только по ссылке'), 'A link-only article is not listed');
check(await page.locator('#hs-authors .hs-au-guests > li', { hasText: 'Гость Третий' }).locator('.hs-au-more a').first().textContent() === '1 статья', 'A link-only article is not counted');
check(await page.locator('.hs-footer a[href$="/avtory/"]').count() === 1, 'The footer links to the page');
check(await page.locator('meta[name=robots][content*=noindex]').count() === 0, 'A page with authors is open for search');
check(await page.locator('meta[property="og:url"]').getAttribute('content') === 'https://hs-manacost.ru/avtory/', 'Social tags carry the main address');
check((await page.title()).startsWith('Авторы Манакоста'), 'The page has its own title');

const layout = () => page.evaluate(() => {
	const rows = {};
	for (const card of document.querySelectorAll('#hs-authors .hs-au-guests > li')) {
		const box = card.getBoundingClientRect();
		(rows[Math.round(box.top)] ||= []).push(Math.round(box.width));
	}
	const small = [...document.querySelectorAll('#hs-authors .hs-au-more a')].filter(a => a.getBoundingClientRect().height < 44).length;
	return { rows: Object.values(rows), over: document.documentElement.scrollWidth - innerWidth, small };
});
const expected = { 1440: [3], 1140: [3], 1019: [3], 800: [2, 1], 390: [1, 1, 1], 320: [1, 1, 1] };
for (const [width, rows] of Object.entries(expected)) {
	await page.setViewportSize({ width: +width, height: 900 });
	const seen = await layout();
	check(JSON.stringify(seen.rows.map(r => r.length)) === JSON.stringify(rows), `Rows at ${width}: ${JSON.stringify(seen.rows)}`);
	check(seen.over <= 0, `No sideways scroll at ${width}`);
	check(seen.small === 0, `Touch targets at ${width}`);
	if ([1440, 800, 390].includes(+width)) await page.screenshot({ path: `${shots}/light-${width}.png`, fullPage: true });
}
await page.setViewportSize({ width: 1440, height: 900 });
// Any number of cards fills its last row with at least two.
for (const extra of [4, 5, 7, 9]) {
	const last = await page.evaluate(total => {
		const list = document.querySelector('#hs-authors .hs-au-guests');
		while (list.children.length < total) list.append(list.children[0].cloneNode(true));
		const tops = [...list.children].map(c => Math.round(c.getBoundingClientRect().top));
		return tops.filter(t => t === tops.at(-1)).length;
	}, extra);
	check(last >= 2, `${extra} cards end with a row of ${last}`);
}
await page.evaluate(() => localStorage.setItem('hs-color-scheme', 'dark'));
await page.reload();
await page.waitForTimeout(600);
check(await page.evaluate(() => document.documentElement.dataset.hsTheme) === 'dark', 'The dark theme is on');
await page.screenshot({ path: `${shots}/dark-1440.png`, fullPage: true });

const admin = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
const ap = await admin.newPage();
await loginToAdmin(ap, base, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
const edit = `${base}/wp-admin/term.php?taxonomy=post_tag&post_type=post&tag_ID=${tags.plain}`;
const save = async () => { await Promise.all([ap.waitForNavigation(), ap.locator('#edittag input[type=submit]').click()]); };
await ap.goto(edit);
const field = name => ap.locator(`[name="hs_author_card${name}"]`);
await field('[enabled]').check();
await field('[title]').fill('Автор "кавычек" и C:\\пути');
await field('[bio]').fill('Первая строка');
await field('[links][telegram]').fill('https://example.com/not-telegram');
await save();
check((await ap.locator('.notice-error').first().textContent()).includes('Telegram'), 'A wrong channel is refused with a reason');
await ap.goto(edit);
check(!(await field('[enabled]').isChecked()), 'A refused card stays as it was');
await field('[enabled]').check();
await field('[title]').fill('Автор "кавычек" и C:\\пути');
await field('[links][telegram]').fill('https://t.me/fixture_new');
await field('[art]').selectOption('class-rogue');
await save();
await ap.goto(edit);
check(await field('[enabled]').isChecked() && await field('[title]').inputValue() === 'Автор "кавычек" и C:\\пути' && await field('[art]').inputValue() === 'class-rogue', 'The card is saved as typed');
await ap.locator('[data-pick]').click();
check(await ap.locator('.media-modal').isVisible(), 'The photo comes from the media library');
await ap.keyboard.press('Escape');
await ap.screenshot({ path: `${shots}/admin-tag.png`, fullPage: true });
await page.goto(`${base}/avtory/`);
check(await page.locator('#hs-authors .hs-au-guests h2', { hasText: 'Обычная метка' }).count() === 1, 'A new author appears on the page');
await field('[enabled]').uncheck();
await save();
await ap.goto(edit);
check(await field('[title]').inputValue() !== '', 'A switched off card keeps its text');
await page.goto(`${base}/avtory/`);
check(await page.locator('#hs-authors .hs-au-guests h2', { hasText: 'Обычная метка' }).count() === 0, 'A switched off author leaves the page');

check(report.errors.length === 0, `No JavaScript errors: ${report.errors.join('; ')}`);
writeFileSync('.artifacts/authors/report.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`authors browser: ${report.checks.length} checks passed`);
