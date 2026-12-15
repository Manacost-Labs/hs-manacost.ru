// Faster wp-admin switches. 1) The PWA service worker leaves wp-admin alone: admin page switches
// never wait for the worker, while public pages keep the offline fallback. With HS_SW_BASELINE it
// also measures another worker version, the worker stopped before each switch as after idling.
// 2) Safe admin screens are prefetched on hover; editor, new-article and action links never are.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, copyFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const site = '.artifacts/integration/site';
mkdirSync('.artifacts/admin-navigation', { recursive: true });
const variants = [['current', 'public/service-worker.js']];
if (process.env.HS_SW_BASELINE) variants.unshift(['baseline', process.env.HS_SW_BASELINE]);
const samples = Number(process.env.HS_SW_SAMPLES || 8);
const report = { samples, variants: {}, errors: [] };
const browser = await launchFixtureBrowser({ headless: true });
const median = values => [...values].sort((a, b) => a - b)[Math.floor(values.length / 2)];

for (const [name, file] of variants) {
  copyFileSync(file, `${site}/service-worker.js`);
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  context.setDefaultTimeout(60000);
  const page = await context.newPage();
  page.on('pageerror', error => report.errors.push(`${name}: ${error.message}`.slice(0, 200)));
  await page.goto(`${base}/wp-login.php`);
  await page.locator('#user_login').fill(env.WP_TEST_ADMIN_USER);
  await page.locator('#user_pass').fill(env.WP_TEST_ADMIN_PASSWORD);
  await page.locator('#wp-submit').click();
  await page.waitForURL(/\/wp-admin\//);
  // Register the root-scoped worker the way the public site does, then let it take control.
  await page.goto(`${base}/offline.html`);
  await page.evaluate(async () => {
    await navigator.serviceWorker.register('/service-worker.js', { scope: '/', updateViaCache: 'none' });
    await navigator.serviceWorker.ready;
  });
  await page.reload();
  assert.ok(await page.evaluate(() => !!navigator.serviceWorker.controller), `${name}: the worker controls the site`);
  const cdp = await context.newCDPSession(page);
  await cdp.send('ServiceWorker.enable');
  const timings = [];
  for (let i = 0; i < samples; i++) {
    await cdp.send('ServiceWorker.stopAllWorkers');
    await page.goto(`${base}/wp-admin/${i % 2 ? 'upload.php' : 'edit.php'}`);
    timings.push(await page.evaluate(() => {
      const nav = performance.getEntriesByType('navigation')[0];
      return { worker: nav.workerStart > 0, ttfb: nav.responseStart - nav.startTime, controlled: !!navigator.serviceWorker.controller };
    }));
  }
  report.variants[name] = {
    through_worker: timings.filter(item => item.worker).length,
    controlled: timings.filter(item => item.controlled).length,
    ttfb_median_ms: Math.round(median(timings.map(item => item.ttfb))),
  };
  if (name === 'current') {
    assert.equal(report.variants.current.through_worker, 0, 'admin switches never go through the worker');
    // Public pages still go through the worker and fall back to the offline page.
    await cdp.send('ServiceWorker.stopAllWorkers');
    await page.goto(`${base}/?p=1`);
    assert.ok(await page.evaluate(() => performance.getEntriesByType('navigation')[0].workerStart > 0), 'public pages still use the worker');
    await context.setOffline(true);
    await page.goto(`${base}/some-public-page/`).catch(() => {});
    assert.match(await page.content(), /offline|офлайн|нет соединения|нет подключения/i, 'offline fallback still works for readers');
    await context.setOffline(false);
  }
  await context.close();
}

{
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  context.setDefaultTimeout(60000);
  const page = await context.newPage();
  page.on('pageerror', error => report.errors.push(`prefetch: ${error.message}`.slice(0, 200)));
  const ahead = [];
  page.on('request', request => {
    if ((request.headers()['sec-purpose'] || '').includes('prefetch')) ahead.push(new URL(request.url()).pathname + new URL(request.url()).search);
  });
  await page.goto(`${base}/wp-login.php`);
  await page.locator('#user_login').fill(env.WP_TEST_ADMIN_USER);
  await page.locator('#user_pass').fill(env.WP_TEST_ADMIN_PASSWORD);
  await page.locator('#wp-submit').click();
  await page.waitForURL(/\/wp-admin\//);
  await page.goto(`${base}/wp-admin/edit.php`);
  assert.equal(await page.locator('script[type="speculationrules"]').count(), 1, 'rules are printed once');
  // Opening an article locks it for other editors and could show stale text; trash acts.
  await page.locator('#the-list a.row-title').first().hover();
  await page.waitForTimeout(800);
  await page.locator('#the-list tr').first().hover();
  await page.locator('#the-list .row-actions .trash a').first().hover();
  await page.waitForTimeout(800);
  await page.locator('#wp-admin-bar-new-content > a').hover();
  await page.waitForTimeout(800);
  assert.deepEqual(ahead, [], `editor, new-article and action links are never fetched ahead: ${ahead.join(', ')}`);
  await page.locator('#menu-media > a').hover();
  await page.waitForTimeout(800);
  assert.ok(ahead.some(path => path.startsWith('/wp-admin/upload.php')), `hovering Media fetches it ahead: ${ahead.join(', ')}`);
  await page.locator('#menu-media > a').click();
  await page.waitForURL(/upload\.php/);
  const nav = await page.evaluate(() => { const entry = performance.getEntriesByType('navigation')[0]; return { type: entry.deliveryType, ttfb: Math.round(entry.responseStart - entry.startTime) }; });
  assert.equal(nav.type, 'navigational-prefetch', 'the click uses the prefetched page');
  report.prefetch = { ...nav, fetched_ahead: ahead };
  await context.close();
}

await browser.close();
assert.deepEqual(report.errors, [], 'no page errors');
writeFileSync('.artifacts/admin-navigation/report.json', JSON.stringify(report, null, 2));
console.log(JSON.stringify(report));
