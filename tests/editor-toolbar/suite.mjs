// Shared by the browser parts of the editor toolbar suite: the fixture, a signed-in editor and the report.
// Every part is a process with a browser of its own and saves its own article.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { loginToAdmin } from '../support/integration-login.mjs';
import { oneLoginAtATime } from '../support/one-login.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { basename } from 'node:path';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
export const fixture = JSON.parse(readFileSync('.artifacts/editor-toolbar/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
export const shots = '.artifacts/editor-toolbar/screenshots';
mkdirSync(shots, { recursive: true });
export const report = { checks: [], errors: [], widths: {} };
const browser = await launchFixtureBrowser({ headless: true });

export async function openEditor(width, height = 1000, post = fixture.post) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'ru-RU', reducedMotion: 'reduce' });
  context.setDefaultTimeout(90000);
  const page = await context.newPage();
  page.on('pageerror', error => report.errors.push(`${width}: ${error.message}`.slice(0, 300)));
  await oneLoginAtATime(() => loginToAdmin(page, base, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD));
  await page.goto(`${base}/wp-admin/post.php?post=${post}&action=edit`);
  await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
  return { context, page };
}

// Presses a button of the toolbar over the selected words. WordPress hides that toolbar for 250 ms whenever the page
// scrolls or the editor changes its size (wordpress/plugin.js). A press in that pause is lost, or Playwright tries
// again and scrolls the words under the pinned buttons, where the toolbar never comes back. So the press waits until
// the toolbar has stood over the words for longer than such a pause.
export async function pressOverSelection(page, button) {
  await page.evaluate(() => { window.hsToolbarSince = 0; });
  await page.waitForFunction(node => {
    const now = performance.now();
    if (!node.offsetParent || !window.hsToolbarSince) window.hsToolbarSince = now;
    return now - window.hsToolbarSince > 300;
  }, await button.elementHandle());
  await button.click();
}

// Closes a part. ops/integration/editor-toolbar.sh joins the reports.
export async function finish() {
  await browser.close();
  assert.deepEqual(report.errors, [], 'no page errors');
  writeFileSync(`.artifacts/editor-toolbar/report-${basename(process.argv[1], '.mjs')}.json`, JSON.stringify(report, null, 2));
}
