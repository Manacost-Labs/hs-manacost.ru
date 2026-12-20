#!/usr/bin/env node
import { chromium, devices } from '@playwright/test';
import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { collectFrontendProfile, findDetailPath, installFrontendObservers, matchesDetailPage } from './browser-frontend-profile.mjs';
import { navigateWithNetworkRecovery, classifyDiagnosticFailure } from './browser-fixture-request.mjs';

const origin = 'https://test.hs-manacost.ru';
const username = process.env.STAGING_HTTP_USER;
const password = process.env.STAGING_HTTP_PASSWORD;
if (!username || !password) throw new Error('Protected staging HTTP credentials required');
const directory = path.resolve(process.argv[2] ?? '.artifacts/admin-performance/reports');
await mkdir(directory, { recursive: true });
const browser = await chromium.launch({ headless: true,
  ...(process.env.PLAYWRIGHT_EXECUTABLE_PATH ? { executablePath: process.env.PLAYWRIGHT_EXECUTABLE_PATH } : {}),
  ...(process.env.PLAYWRIGHT_HOST_RESOLVER_RULES ? { args: [`--host-resolver-rules=${process.env.PLAYWRIGHT_HOST_RESOLVER_RULES}`] } : {}),
});
const allowed = new Set(['test.hs-manacost.ru', 'hs-manacost.ru', 'hs-manacost.com', 'fonts.googleapis.com', 'fonts.gstatic.com', 'api.kolodahs.ru', 'cards.hearthstonejson.com', 'blz-contentstack-assets.akamaized.net', 'api.hs-manacost.ru', 'art.hearthstonejson.com']);
const routes = ['/', '/page/2/', '/account/', '/library/', '/hearthstone-top-decks/'];
const details = new Map([
  ['/', ['article', '.td-module-thumb a[href], .td-module-title a[href]']],
  ['/hearthstone-top-decks/', ['deck', 'a[href*="/deck/"]']],
]);
const requiredSamples = 5 * (routes.length + details.size);
const detailKinds = new Map();
const report = { environment: 'staging', state: 'anonymous', network: { latency_ms: 150, download_bytes_second: 200000, cpu_slowdown: 4 }, samples: [], layouts: [], errors: [] };
try {
  // Append each discovered detail once so all five runs use the same content.
  for (const routePath of routes) {
    for (let sample = 1; sample <= 5; sample++) {
      const context = await browser.newContext({ ...devices['Pixel 7'], viewport: { width: 390, height: 844 }, deviceScaleFactor: 3,
        isMobile: true, hasTouch: true, locale: 'ru-RU', serviceWorkers: 'block',
        httpCredentials: { username, password, origin } });
      try {
        await context.route('**/*', async route => {
          const request = route.request(); const url = new URL(request.url());
          if (!['GET', 'HEAD'].includes(request.method()) || url.protocol !== 'https:' || !allowed.has(url.hostname)
            || /\/views\/hit|\/mca\/|manacost_monitoring|td_ajax_update.*views|\/wp-admin\/admin-ajax\.php/.test(request.url())) return route.abort();
          // Production hosts supply only static assets, never pages or APIs.
          if (url.origin !== origin && !['image', 'font', 'stylesheet', 'script'].includes(request.resourceType())) return route.abort();
          return route.continue();
        });
        await context.addInitScript(installFrontendObservers);
        const page = await context.newPage();
        const cdp = await context.newCDPSession(page);
        await cdp.send('Network.enable');
        await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 150, downloadThroughput: 200000, uploadThroughput: 75000 });
        await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
        const { response, retries } = await navigateWithNetworkRecovery(page, origin + routePath, { waitUntil: 'domcontentloaded', timeout: 90000 });
        await page.evaluate(() => Promise.race([document.fonts.ready, new Promise(resolve => setTimeout(resolve, 20000))]));
        if (routePath === '/account/') await page.waitForFunction(() => document.querySelector('.mc-reader__guest:not([hidden]) button'), undefined, { timeout: 30000 });
        await page.waitForTimeout(3000);
        if (sample === 1 && details.has(routePath)) {
          const [kind, selector] = details.get(routePath);
          const links = await page.locator(selector).evaluateAll(nodes => nodes.map(node => node.href));
          const path = findDetailPath(links, kind);
          if (path) {
            detailKinds.set(path, kind);
            routes.push(path);
          }
          else report.errors.push({ path: routePath, reason: 'missing-' + kind + '-permalink' });
        }
        const data = await page.evaluate(() => {
          const measured = window.__hsFrontend; let cls = 0, value = 0, start = 0, last = 0;
          for (const shift of measured.shifts) { if (shift.time - last < 1000 && shift.time - start < 5000) value += shift.value; else { value = shift.value; start = shift.time; } last = shift.time; cls = Math.max(cls, value); }
          const navigation = performance.getEntriesByType('navigation')[0];
          const images = [...document.images].filter(image => { const bounds = image.getBoundingClientRect(); return bounds.top < innerHeight && bounds.bottom > 0 && bounds.width > 0 && bounds.height > 0; });
          return { cls, layout_shifts: measured.shifts, lcp_ms: measured.lcp, long_tasks: measured.longTasks, ttfb_ms: navigation?.responseStart - navigation?.requestStart,
            fcp_ms: performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? null,
            overflow: document.documentElement.scrollWidth > innerWidth,
            failed_visible_images: images.filter(image => image.complete && !image.naturalWidth).length,
            pending_visible_images: images.filter(image => !image.complete).length,
            native_thumbnails: document.querySelectorAll('.manacost-native-thumbnail').length,
            fonts: [...document.fonts].filter(font => font.status === 'loaded').map(font => ({ family: font.family, weight: font.weight, style: font.style })),
            account_status_length: document.querySelector('.mc-reader__status')?.textContent?.length ?? 0,
            account_action_present: Boolean(document.querySelector('.mc-reader__guest:not([hidden]) button')) };
        });
        const headers = response?.headers() ?? {};
        const resourceProfile = await page.evaluate(collectFrontendProfile);
        const row = { ...resourceProfile, path: routePath, sample, navigation_retries: retries, status: response?.status(), robots: headers['x-robots-tag'] ?? '', cache_control: headers['cache-control'] ?? '', ...data };
        report.samples.push(row);
        // A cold failure must remain a failure even if later samples pass.
        const gates = [];
        if (detailKinds.has(routePath) && !matchesDetailPage(origin + routePath, page.url(), detailKinds.get(routePath),
          await page.evaluate(() => [...document.body.classList]))) gates.push('wrong-detail-page');
        if (row.status !== 200) gates.push('status');
        if (!/noindex/.test(row.robots)) gates.push('noindex');
        if (row.cls > 0.1) gates.push('CLS');
        if (row.overflow) gates.push('layout');
        if (row.failed_visible_images) gates.push('failed-visible-image');
        if (row.pending_visible_images) gates.push('pending-visible-image');
        if (gates.length) {
          const failure = { path: routePath, sample, reason: gates.join(', '), cls: row.cls, status: row.status };
          report.errors.push(failure);
          console.error(JSON.stringify(failure));
        }
        // Check additional widths with the already loaded assets.
        if (sample === 5) for (const width of [320, 360, 390, 412, 768, 1024, 1440]) {
          await page.setViewportSize({ width, height: 844 });
          await page.waitForTimeout(300);
          const layout = await page.evaluate(() => ({ width: innerWidth, overflow: document.documentElement.scrollWidth > innerWidth }));
          report.layouts.push({ path: routePath, ...layout });
          if (layout.overflow) report.errors.push({ path: routePath, width, reason: 'horizontal overflow' });
        }
      } catch (error) {
        // Error objects can contain request context; keep only the error class.
        report.errors.push({ path: routePath, sample, reason: classifyDiagnosticFailure(error) });
      } finally { await context.close(); }
      await writeFile(path.join(directory, 'frontend-slow-mobile.json'), JSON.stringify(report, null, 2));
    }
  }
} finally { await browser.close(); }
console.log(JSON.stringify({ samples: report.samples.length, layouts: report.layouts.length, failures: report.errors.length }));
if (report.samples.length !== requiredSamples || report.errors.length) process.exitCode = 1;
