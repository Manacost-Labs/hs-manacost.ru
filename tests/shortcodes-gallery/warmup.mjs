// The first requests after the plugins are activated set them up: schema versions, rewrite
// rules, theme settings, cron events. They run here, before the «before» database snapshot, with
// every preview request aborted, so the comparison afterwards sees only what the gallery and
// its previews write.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync } from 'node:fs';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const gallery = `${base}/wp-admin/admin.php?page=shortcodes-ultimate`;
const browser = await launchFixtureBrowser({ headless: true });
const context = await browser.newContext({ locale: 'ru-RU' });
context.setDefaultTimeout(90000);
await context.route(url => url.searchParams.has('mcs_sc_preview'), route => route.abort());
const page = await context.newPage();
await page.goto(`${base}/`);
await page.goto(`${base}/wp-login.php?redirect_to=${encodeURIComponent(gallery)}`);
await page.waitForFunction(() => document.activeElement?.id === 'user_login'); // see integration-login.mjs
await page.locator('#user_login').fill(env.WP_TEST_ADMIN_USER);
await page.locator('#user_pass').fill(env.WP_TEST_ADMIN_PASSWORD);
await page.locator('#wp-submit').click();
await page.waitForURL(/page=shortcodes-ultimate/);
await page.locator('#mcs-gallery').waitFor();
await page.waitForLoadState('networkidle');
await page.goto(`${base}/`);
await browser.close();
console.log('Shortcode gallery warm-up: front page and gallery loaded without previews');
