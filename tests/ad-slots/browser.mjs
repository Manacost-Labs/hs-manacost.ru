// Advertising slots in a real browser: admin form, public placements, view and click counters, phone bar, showcase.
import { chromium } from 'playwright';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/ad-slots/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/ad-slots/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const watchErrors = page => page.on('pageerror', e => report.errors.push(`${new URL(page.url()).pathname}: ${e.message}`));

const browser = await chromium.launch({ headless: true });

// Admin: list, validation, media picker, saving the article banner.
const admin = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
const ap = await admin.newPage();
watchErrors(ap);
await ap.goto(`${base}/wp-login.php`);
await ap.locator('#user_login').fill(env.WP_TEST_ADMIN_USER);
await ap.locator('#user_pass').fill(env.WP_TEST_ADMIN_PASSWORD);
await ap.locator('#wp-submit').click();
await ap.waitForURL(/wp-admin/);
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots`);
check(await ap.locator('h1').first().textContent() === 'Рекламные места', 'Admin list opens');
check(await ap.locator('.hs-ad-slots-admin__table tbody tr').count() === 10, 'Ten places work on the site');
check(await ap.locator('.hs-ad-slots-admin__upcoming li').count() === 18, 'Eighteen upcoming places');
check(await ap.locator('#adminmenu a[href="admin.php?page=hs-ad-slots"]').count() === 1, 'Menu item under «Реклама»');
check(await ap.locator('#adminmenu a[href="admin.php?page=hs-ad-showcase"]').count() === 1, 'Showcase menu item');
await ap.screenshot({ path: `${shots}/admin-list-1280.png`, fullPage: true });

await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots&slot=article_lead`);
await ap.getByRole('button', { name: 'Поставить рекламу' }).click();
await ap.waitForURL(/hs-ad-slots=error/);
check(await ap.locator('#hs-ad-advertiser').getAttribute('aria-invalid') === 'true', 'Missing advertiser is marked');
check((await ap.locator('.hs-ad-slots-admin__error').allTextContents()).some(t => t.includes('медиатеке')), 'Missing image is explained');
await ap.locator('[data-hs-media-pick]').click();
await ap.locator('.media-modal').waitFor({ state: 'visible' });
check(true, 'Media library opens');
await ap.keyboard.press('Escape');
await ap.locator('#hs-ad-advertiser').fill('Acme Games');
await ap.locator('#hs-ad-link').fill(fixture.landing);
await ap.locator('[data-hs-media-id]').evaluate((el, id) => { el.value = String(id); }, fixture.attachment);
await ap.locator('#hs-ad-alt').fill('Баннер Acme');
await ap.getByRole('button', { name: 'Поставить рекламу' }).click();
await ap.waitForURL(/hs-ad-slots=saved-no-erid/);
check((await ap.locator('.hs-ad-slots-admin .notice[role=status]').textContent()).includes('без erid'), 'Saving without erid warns about the law');
check(await ap.locator('.hs-ad-slots-admin__preview img').count() === 1, 'Saved image is previewed');
await ap.screenshot({ path: `${shots}/admin-edit-1280.png`, fullPage: true });
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots`);
check((await ap.locator('.hs-ad-slots-admin__table').textContent()).includes('Показывается'), 'List shows the live state');
await ap.setViewportSize({ width: 390, height: 900 });
await ap.screenshot({ path: `${shots}/admin-list-390.png`, fullPage: true });
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-showcase`);
check(await ap.locator('.hs-ad-sc-card').count() === 28, 'Admin showcase lists every place');
check(await ap.locator('.hs-ad-sc-status.is-on').count() === 10, 'Admin showcase marks wired places');
await admin.close();

// Visitor on a desktop: placements, label, view beacon, click redirect.
const visitor = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const vp = await visitor.newPage();
watchErrors(vp);
const beacons = [];
vp.on('request', r => { if (r.url().includes('admin-ajax.php') && (r.postData() || '').includes('action=hs_ad_view')) beacons.push(r.postData()); });
await vp.goto(fixture.article);
const lead = vp.locator('.td-post-content .hs-ad--article_lead');
check(await lead.count() === 1, 'Article banner renders once (shortcode for an automatic place is ignored)');
check(await vp.locator('.td-post-content p').first().evaluate(p => p.nextElementSibling && p.nextElementSibling.matches('.hs-ad--article_lead')), 'Banner follows the first paragraph');
check((await lead.locator('.hs-ad__label').textContent()) === 'Реклама · Acme Games', 'Visible label without erid');
check(await vp.locator('.hs-ad--promo .hs-ad__code').textContent() === 'MANACOST10', 'Promo shortcode renders');
check(await vp.locator('.hs-ad--article_end').count() === 1, 'End card renders');
check((await vp.locator('.hs-ad--article_end .hs-ad__label').textContent()).includes('erid: 2VtzqTEST'), 'erid is visible');
check(await vp.locator('.site-partnership__items .hs-ad-header').count() === 1, 'Header carousel has the extra slide');
check(await vp.locator('.hs-ad--guide_sponsor').count() === 0, 'Ended creative is not shown');
check(await vp.locator('.hs-ad--sticky').isHidden(), 'Phone bar stays hidden on a desktop');
await lead.scrollIntoViewIfNeeded();
await vp.waitForTimeout(3500);
check(beacons.length >= 1 && beacons.some(b => /ids=[0-9,%C]+/.test(b)), 'View beacon is sent for visible blocks');
await vp.screenshot({ path: `${shots}/article-1440.png`, fullPage: true });
const href = await lead.locator('a').first().getAttribute('href');
check(/\/ad-go\/[0-9]+\/$/.test(href), 'Banner links through the click route');
const landing = await visitor.request.get(href, { maxRedirects: 0 });
check(landing.status() === 302 && landing.headers().location === fixture.landing, 'Click redirects to the advertiser');
check((landing.headers()['cache-control'] || '').includes('no-store'), 'Click redirect is not cacheable');
const missing = await visitor.request.get(`${base}/ad-go/99999/`, { maxRedirects: 0 });
check(missing.status() === 302 && missing.headers().location === `${base}/`, 'Unknown creative goes to the home page');

// Category sidebar on a desktop.
await vp.goto(fixture.category);
const sidebarCard = vp.locator('.td-ss-main-sidebar > .hs-ad--category_sidebar');
report.sidebar = await sidebarCard.count();
check(report.sidebar === 1, 'Category sidebar card renders at the top of the sidebar');
if (report.sidebar) await vp.screenshot({ path: `${shots}/category-1440.png`, fullPage: true });

// Dark theme.
await vp.evaluate(() => localStorage.setItem('hs-color-scheme', 'dark'));
await vp.goto(fixture.article);
await vp.locator('.hs-ad--article_end').scrollIntoViewIfNeeded();
await vp.screenshot({ path: `${shots}/article-dark-1440.png` });
await visitor.close();

// Visitor on a phone: bottom bar, dismissal for a day.
const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 });
const pp = await phone.newPage();
watchErrors(pp);
await pp.goto(fixture.article);
const bar = pp.locator('.hs-ad--sticky');
await bar.waitFor({ state: 'visible' });
check(true, 'Phone bar is shown');
const overflow = await pp.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
check(overflow <= 1, `No horizontal scroll on a phone (${overflow})`);
await pp.screenshot({ path: `${shots}/article-390.png` });
await pp.locator('.hs-ad--article_lead').scrollIntoViewIfNeeded();
await pp.screenshot({ path: `${shots}/article-lead-390.png` });
await bar.getByRole('button', { name: 'Закрыть рекламу' }).click();
check(await bar.isHidden(), 'Phone bar closes');
await pp.reload();
await pp.waitForTimeout(800);
check(await pp.locator('.hs-ad--sticky').isHidden(), 'Closed bar stays hidden after reload');

// Showcase for advertisers.
const showcase = await pp.goto(`${base}/reklama-na-sajte/mesta/`);
check(showcase.status() === 200 && (showcase.headers()['x-robots-tag'] || '').includes('noindex'), 'Showcase is public and noindex');
check(await pp.locator('.hs-ad-sc-card').count() === 28, 'Showcase lists every place');
check(await pp.locator('.hs-ad-sc-status').count() === 0, 'Showcase hides the wiring status');
await pp.locator('#mesto-11 img').first().scrollIntoViewIfNeeded();
await pp.waitForTimeout(500);
check(await pp.locator('#mesto-11 img').first().evaluate(img => img.complete && img.naturalWidth > 0), 'Showcase screenshots load');
const showOverflow = await pp.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
check(showOverflow <= 1, `Showcase has no horizontal scroll (${showOverflow})`);
await pp.screenshot({ path: `${shots}/showcase-390.png`, fullPage: false });
await phone.close();
const wide = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
await wide.goto(`${base}/reklama-na-sajte/mesta/`);
await wide.screenshot({ path: `${shots}/showcase-1440.png`, fullPage: true });
await browser.close();

check(report.errors.length === 0, `No page errors: ${report.errors.join('; ')}`);
writeFileSync('.artifacts/ad-slots/browser-report.json', JSON.stringify(report, null, 2));
console.log(`ad-slots browser: ${report.checks.length} checks passed, sidebar=${report.sidebar}`);
