#!/usr/bin/env node
import { devices } from '@playwright/test';
import { writeFileSync } from 'node:fs';
import { mkdir } from 'node:fs/promises';
import path from 'node:path';
import { collectFrontendProfile, findDetailPath, installFrontendObservers, layoutShiftScore, matchesDetailPage } from './browser-frontend-profile.mjs';
import { navigateWithNetworkRecovery, classifyDiagnosticFailure } from './browser-fixture-request.mjs';

import { launchFixtureBrowser } from '../../tests/support/fixture-browser.cjs';
import { integrationOrigin, fixtureContext } from './integration-fixture.mjs';
import { stubArt } from '../../tests/card-library/support.mjs';

const origin = await integrationOrigin();
const directory = path.resolve(process.argv[2] ?? '.artifacts/admin-performance/reports');
await mkdir(directory, { recursive: true });
const browser = await launchFixtureBrowser();
const routes = ['/', '/page/2/', '/account/', '/library/', '/hearthstone-top-decks/'];
const details = new Map([
  ['/', ['article', 'a[href$="/integration-article/"]']],
  ['/hearthstone-top-decks/', ['deck', 'a[href*="/deck/"]']],
]);
const requiredSamples = 5 * (routes.length + details.size);
const detailKinds = new Map();
const report = { environment: 'integration', state: 'anonymous', network: { latency_ms: 150, download_bytes_second: 200000, cpu_slowdown: 4 }, samples: [], layouts: [], errors: [] };
const loads = [];
const plan = routePath => { for (let sample = 1; sample <= 5; sample++) loads.push([routePath, sample]); };
routes.forEach(plan);

function writeReport() {
  const place = row => routes.indexOf(row.path) * 10 + (row.sample ?? 0);
  for (const rows of [report.samples, report.layouts, report.errors]) rows.sort((one, other) => place(one) - place(other));
  writeFileSync(path.join(directory, 'frontend-slow-mobile.json'), JSON.stringify(report, null, 2));
}

async function measure(routePath, sample) {
  const context = await fixtureContext(browser, origin, { ...devices['Pixel 7'],
    viewport: { width: 390, height: 844 }, deviceScaleFactor: 3, reducedMotion: 'no-preference' });
  try {
    await stubArt(context, origin + '/');
    await context.route('**/*', async route => {
      const request = route.request();
      const url = new URL(request.url());
      if (!['GET', 'HEAD'].includes(request.method())
        || /\/views\/hit|\/mca\/|manacost_monitoring|td_ajax_update.*views|\/wp-admin\/admin-ajax\.php/.test(request.url())) return route.abort();
      if (request.resourceType() === 'image') {
        // Same synthetic uploads and ad dimensions as the visual suite.
        if (url.hostname === 'secure.gravatar.com' && url.pathname.startsWith('/avatar/')) {
          return route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"/>' });
        }
        const logo = url.pathname.endsWith('/wp-content/uploads/2026/01/unnamed.png');
        if (logo || /\/(site-media\/(primary|secondary)-mark\/|728x90.jpg.webp|728h90.png.webp)$/.test(url.pathname)) {
          return route.fulfill({ contentType: 'image/svg+xml', body: logo
            ? '<svg xmlns="http://www.w3.org/2000/svg" width="321" height="234"/>'
            : '<svg xmlns="http://www.w3.org/2000/svg" width="729" height="90"/>' });
        }
        if (url.origin !== origin) return route.fallback();
      }
      if (url.origin !== origin) return route.abort();
      if (/^\/reader-api\/v1\/(bootstrap|me)$/.test(url.pathname)) return route.fulfill({ status: 401, json: {} });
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
    await page.waitForLoadState('load');
    await page.waitForTimeout(500);
    if (sample === 1 && details.has(routePath)) {
      const [kind, selector] = details.get(routePath);
      const links = await page.locator(selector).evaluateAll(nodes => nodes.map(node => node.href));
      const path = findDetailPath(links, kind, origin);
      if (path) {
        // Plan each discovered detail once so all five runs use the same content.
        detailKinds.set(path, kind);
        routes.push(path);
        plan(path);
      }
      else report.errors.push({ path: routePath, reason: 'missing-' + kind + '-permalink' });
    }
    const data = await page.evaluate(() => {
      const measured = window.__hsFrontend;
      const navigation = performance.getEntriesByType('navigation')[0];
      const images = [...document.images].filter(image => { const bounds = image.getBoundingClientRect(); return bounds.top < innerHeight && bounds.bottom > 0 && bounds.width > 0 && bounds.height > 0; });
      return { layout_shifts: measured.shifts, lcp_ms: measured.lcp, long_tasks: measured.longTasks, ttfb_ms: navigation?.responseStart - navigation?.requestStart,
        fcp_ms: performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? null,
        overflow: document.documentElement.scrollWidth > innerWidth,
        failed_visible_images: images.filter(image => image.complete && !image.naturalWidth).length,
        pending_visible_images: images.filter(image => !image.complete).length,
        native_thumbnails: document.querySelectorAll('.manacost-native-thumbnail').length,
        fonts: [...document.fonts].filter(font => font.status === 'loaded').map(font => ({ family: font.family, weight: font.weight, style: font.style })),
        account_status_length: document.querySelector('.mc-reader__status')?.textContent?.length ?? 0,
        account_action_present: Boolean(document.querySelector('.mc-reader__guest:not([hidden]) button')) };
    });
    data.cls = layoutShiftScore(data.layout_shifts);
    const headers = response?.headers() ?? {};
    const resourceProfile = await page.evaluate(collectFrontendProfile);
    const row = { ...resourceProfile, path: routePath, sample, navigation_retries: retries, status: response?.status(), robots: headers['x-robots-tag'] ?? await page.locator('meta[name=robots]').first().getAttribute('content', { timeout: 1000 }), cache_control: headers['cache-control'] ?? '', ...data };
    report.samples.push(row);
    // A cold failure must remain a failure even if later samples pass.
    const gates = [];
    if (detailKinds.has(routePath) && !matchesDetailPage(origin + routePath, page.url(), detailKinds.get(routePath),
      await page.evaluate(() => [...document.body.classList]))) gates.push('wrong-detail-page');
    if (page.url() !== origin + routePath) gates.push('wrong-route');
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
  writeReport();
}

// HS_BROWSER_JOBS page loads at once, each in a context of its own. One, the default, keeps them from slowing
// each other down where the times matter. The report has the same order either way.
const running = new Set();
try {
  while (loads.length || running.size) {
    while (loads.length && running.size < Number(process.env.HS_BROWSER_JOBS || 1)) {
      const load = measure(...loads.shift()).finally(() => running.delete(load));
      running.add(load);
    }
    await Promise.race(running);
  }
} finally { await browser.close(); }
console.log(JSON.stringify({ samples: report.samples.length, layouts: report.layouts.length, failures: report.errors.length }));
if (report.samples.length !== requiredSamples || report.errors.length) process.exitCode = 1;
