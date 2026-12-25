// Shared by the browser parts of the shortcode gallery suite: the fixture, logins, previews and the report.
// Every part is a process with a browser of its own.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { oneLoginAtATime } from '../support/one-login.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { basename } from 'node:path';
import assert from 'node:assert/strict';

export const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
export const fixture = JSON.parse(readFileSync('.artifacts/shortcodes-gallery/fixture.json', 'utf8'));
const catalog = JSON.parse(readFileSync('wordpress/plugins/manacost-shortcodes/gallery/catalog.json', 'utf8'));
export const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
export const gallery = `${base}/wp-admin/admin.php?page=shortcodes-ultimate`;
export const shots = '.artifacts/shortcodes-gallery/screenshots';
mkdirSync(shots, { recursive: true });
export const report = { checks: [], consoleErrors: [], external: [], previews: {} };
export const check = name => report.checks.push(name);
export const browser = await launchFixtureBrowser({ headless: true });

// Requests that fail only because the disposable stack has no internet (players, maps, fonts).
// The meta charts read the public Data API from the browser; it allows only the site's own origins.
const external = text => /Failed to load resource|net::ERR_|ERR_NAME_NOT_RESOLVED|blocked by CORS policy|youtube|vimeo|google|gstatic|placehold\.co|qrserver|api\.kolodahearthstone\.com/i.test(text);
// Messages raised by third-party scripts inside a preview (the YouTube and Vimeo players warn
// about permissions of nested frames). An error without a source counts as the site's own.
const thirdParty = url => /^https?:/.test(url) && !url.startsWith(base);

// Errors of a watched tab fail its part, see finish().
export function watch(page, width) {
  page.on('console', message => {
    if (message.type() === 'error') {
      const url = message.location().url || '';
      (external(message.text()) || thirdParty(url) ? report.external : report.consoleErrors).push(`${width} ${url.slice(0, 120)}: ${message.text().slice(0, 240)}`);
    }
  });
  page.on('pageerror', error => {
    const source = (String(error.stack || '').match(/https?:\/\/[^\s)]+/) || [''])[0];
    (thirdParty(source) ? report.external : report.consoleErrors).push(`${width} pageerror: ${error.message.slice(0, 200)} at ${source.slice(0, 160) || '(no source)'}`);
  });
  return page;
}

// Logging in lands on the gallery, not the dashboard: the dashboard writes a Quick Draft post,
// and the suite proves that nothing is written while the gallery runs.
export async function login(user, password, width = 1440, height = 1000, landing = gallery) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'ru-RU' });
  // The [video] preview loads MediaElement. Its script loader rejects without an
  // error when YouTube is offline. The gallery checks markup, not video playback.
  await context.route('https://www.youtube.com/player_api', route => route.fulfill({
    contentType: 'application/javascript', body: '/* Offline YouTube player */',
  }));
  await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });
  context.setDefaultTimeout(90000);
  const page = watch(await context.newPage(), width);
  await page.goto(`${base}/wp-login.php?redirect_to=${encodeURIComponent(landing)}`);
  await page.waitForFunction(() => document.activeElement?.id === 'user_login'); // see integration-login.mjs
  await page.locator('#user_login').fill(user);
  await page.locator('#user_pass').fill(password);
  await oneLoginAtATime(async () => {
    await page.locator('#wp-submit').click();
    await page.waitForURL(url => !url.pathname.endsWith('/wp-login.php'));
  });
  return { context, page };
}

export const card = (page, tag) => page.locator(`.mcs-card[data-tag="${tag}"]`);

// Files, codes and texts of drafts, scheduled and private posts, a paid part, a hidden deck and a
// menu no location shows: none may reach an example or a preview.
const secrets = fixture.secrets;
assert.ok(secrets.files.length >= 4 && secrets.ids.length >= 4 && secrets.texts.length >= 3, 'Secret fixture missing');
export function assertNoSecrets(html, where) {
  for (const marker of [...secrets.files, ...secrets.texts]) {
    assert.ok(!html.includes(marker), `${where} shows «${marker}» from unpublished or hidden data`);
  }
}
// IDs as examples use them: ids="…", source="media: …", image="…", attachment_…, id="…", p="…".
export function assertNoSecretIds(code, where) {
  for (const match of code.matchAll(/(?:\b(?:ids|image|image_id|id|p)="|media:\s*|attachment_)([\d,\s]+)/g)) {
    for (const id of match[1].split(',').map(value => Number(value.trim())).filter(Boolean)) {
      assert.ok(!secrets.ids.includes(id), `${where} uses ID ${id} of unpublished or hidden data`);
    }
  }
}

// Presentation screenshots without the disposable stack's licence, update and plugin notices.
export async function shot(page, path, target = page) {
  const style = await page.addStyleTag({ content: '#wpbody-content > :not(#mcs-gallery):not(.clear), #mcs-gallery .notice, #mcs-gallery .updated, #mcs-gallery .error { display: none !important; }' });
  await page.waitForTimeout(150);
  await target.screenshot({ path });
  await style.evaluate(node => node.remove());
}

export async function waitPreview(page, tag) {
  const item = card(page, tag);
  await item.scrollIntoViewIfNeeded();
  await page.waitForFunction(selector => {
    const frame = document.querySelector(selector);
    return frame && ['ready', 'empty', 'error'].includes(frame.dataset.state);
  }, `.mcs-card[data-tag="${tag}"] .mcs-frame`, { timeout: 60000 });
  const state = await item.locator('.mcs-frame').getAttribute('data-state');
  const status = await item.locator('.mcs-frame__status').textContent({ timeout: 1000 }).catch(() => '');
  report.previews[tag] = state;
  assert.notEqual(state, 'error', `Preview of [${tag}] failed: ${status}`);
  return state;
}

// Unsafe shortcodes from the catalog that are registered in this stack.
export const registered = new Set(fixture.tags);
export const unsafe = [
  ...Object.entries(catalog.tags).filter(([, spec]) => spec.mode === 'static').map(([tag]) => tag),
  ...Object.entries(catalog.su).filter(([, spec]) => spec.mode === 'static').map(([id]) => `su_${id}`),
].filter(tag => registered.has(tag));

// Closes a part. ops/integration/shortcodes-gallery.sh joins the reports.
export async function finish() {
  await browser.close();
  writeFileSync(`.artifacts/shortcodes-gallery/report-${basename(process.argv[1], '.mjs')}.json`, JSON.stringify(report, null, 2));
  assert.deepEqual(report.consoleErrors, [], `Console errors:\n${report.consoleErrors.join('\n')}`);
}
