#!/usr/bin/env node

import { launchFixtureBrowser } from '../../tests/support/fixture-browser.cjs';
import { fixtureContext, integrationOrigin } from './integration-fixture.mjs';
import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { collectSqlProfile } from './browser-sql-profile.mjs';
import { loginAdmin } from './browser-admin-login.mjs';
import { navigateWithNetworkRecovery } from './browser-fixture-request.mjs';
import { sideBySide } from './side-by-side.mjs';

const sampleCount = Number.parseInt(process.env.HS_ADMIN_PERF_SAMPLES ?? '5', 10);
if (!Number.isInteger(sampleCount) || sampleCount < 5 || sampleCount > 20) {
  throw new Error('HS_ADMIN_PERF_SAMPLES must be an integer from 5 to 20');
}

const baseURL = await integrationOrigin();
const outputDirectory = path.resolve(
  process.argv[2] ?? '.artifacts/admin-performance/raw',
);
const browser = await launchFixtureBrowser();

async function login(context) {
  const page = await context.newPage();
  await loginAdmin(page, baseURL);
  await page.close();
}

async function countPublishedPosts(context) {
  const page = await context.newPage();
  try {
    const { response } = await navigateWithNetworkRecovery(
      page,
      `${baseURL}/wp-json/wp/v2/posts?per_page=1&_fields=id`,
      { waitUntil: 'domcontentloaded', timeout: 30_000 },
    );
    const total = Number(response?.headers()['x-wp-total']);
    if (!response?.ok() || !Number.isSafeInteger(total) || total < 1) {
      throw new Error(`Published post count could not be measured (HTTP ${response?.status() ?? 'none'})`);
    }
    return total;
  } finally {
    await page.close();
  }
}

async function addLongTaskObserver(context) {
  await context.addInitScript(() => {
    window.__hsLongTasks = 0;
    if ('PerformanceObserver' in window) {
      try {
        const observer = new PerformanceObserver(entries => {
          window.__hsLongTasks += entries.getEntries().length;
        });
        observer.observe({ type: 'longtask', buffered: true });
      } catch {
        window.__hsLongTasks = 0;
      }
    }
  });
}

async function navigateScreen(page, screen) {
  const target = baseURL + screen.path;
  const { response, retries } = await navigateWithNetworkRecovery(page, target, { waitUntil: 'domcontentloaded', timeout: 60_000 });
  if (response?.status() !== 200 || page.url() !== target) throw new Error('Unexpected screen: ' + screen.name);
  await page.locator(screen.selector).first().waitFor({ state: 'visible' });
  return retries;
}

async function warmUp(page, screen) {
  await navigateScreen(page, screen);
  await page.waitForTimeout(150);
}

async function measure(page, screen) {
  const retries = await navigateScreen(page, screen);
  await page.waitForTimeout(150);
  const timings = await page.evaluate(() => {
    const navigation = performance.getEntriesByType('navigation')[0];
    const server = window.__hsAdminPerformance;
    if (!navigation || !server) throw new Error('Admin performance probe is unavailable');
    return {
      ttfb_ms: Math.max(0, navigation.responseStart - navigation.requestStart),
      interactive_ms: Math.max(0, navigation.domInteractive - navigation.startTime),
      sql_queries: Number(server.sql_queries),
      peak_memory_mb: Number(server.peak_memory_mb),
      long_tasks: Number(window.__hsLongTasks ?? 0),
    };
  });
  return { ...timings, navigation_retries: retries, sql_profile: await page.evaluate(collectSqlProfile) };
}

async function diagnoseSql(screens, session) {
  // Keep diagnostic overhead out of the unprofiled budget samples.
  const context = await fixtureContext(browser, baseURL, { storageState: session });
  try {
    await context.setExtraHTTPHeaders({ 'x-hs-admin-sql-profile': '1' });
    return await sideBySide(screens, async screen => {
      const page = await context.newPage();
      const samples = [];
      for (let index = 0; index < sampleCount; index++) {
        const measured = await measure(page, screen);
        if (measured.sql_profile.source !== 'request-scoped-probe' || measured.sql_profile.coverage_consistent !== true) {
          throw new Error('SQL diagnostic profile is unavailable or inconsistent');
        }
        samples.push(measured.sql_profile);
      }
      await page.close();
      return { screen: screen.name, samples };
    });
  } finally { await context.close(); }
}

async function verifyMobile(screens, session) {
  const context = await fixtureContext(browser, baseURL, {
    viewport: { width: 390, height: 844 }, storageState: session,
  });
  const page = await context.newPage();
  for (const screen of screens) {
    await navigateScreen(page, screen);
    const hasPageOverflow = await page.evaluate(() => {
      const content = document.querySelector('#wpbody-content');
      if (!content) return true;
      const bounds = content.getBoundingClientRect();
      return bounds.left < -1 || bounds.right > window.innerWidth + 1;
    });
    if (hasPageOverflow) throw new Error(`Horizontal page overflow on ${screen.name}`);
  }
  await context.close();
  return true;
}

async function verifyPermissionBoundary(screen) {
  const context = await fixtureContext(browser, baseURL);
  const page = await context.newPage();
  await navigateWithNetworkRecovery(page, `${baseURL}${screen.path}`, { waitUntil: 'domcontentloaded' });
  const redirectedToLogin = /\/wp-login\.php/.test(page.url());
  await context.close();
  if (!redirectedToLogin) throw new Error('Unauthenticated admin request was not rejected');
  return true;
}

async function verifyErrorPath(session) {
  const context = await fixtureContext(browser, baseURL, { storageState: session });
  const page = await context.newPage();
  const { response } = await navigateWithNetworkRecovery(
    page,
    `${baseURL}/wp-admin/admin.php?page=hs-performance-probe-missing`,
    { waitUntil: 'domcontentloaded' },
  );
  const visibleText = (await page.locator('body').innerText()).trim();
  await context.close();
  if (!response || visibleText.length < 10) throw new Error('Admin error path is blank');
  return true;
}

try {
  await mkdir(outputDirectory, { recursive: true });
  const context = await fixtureContext(browser, baseURL);
  await addLongTaskObserver(context);
  await login(context);
  const datasetSize = await countPublishedPosts(context);
  const editorPath = `/wp-admin/post.php?post=${process.env.WP_TEST_POST_ID}&action=edit`;
  const screens = [
    { name: 'dashboard', path: '/wp-admin/index.php', selector: '#wpbody-content' },
    { name: 'posts-list', path: '/wp-admin/edit.php', selector: '.wp-list-table' },
    { name: 'media-library', path: '/wp-admin/upload.php', selector: '#wpbody-content' },
    { name: 'post-editor', path: editorPath, selector: '#post' },
    ...(process.env.HS_ADMIN_PERF_EXTRA_SCREENS === '1' ? [
      { name: 'diagnostic-plugins', path: '/wp-admin/plugins.php', selector: '.wp-list-table' },
      { name: 'diagnostic-users', path: '/wp-admin/users.php', selector: '.wp-list-table' },
      { name: 'diagnostic-settings', path: '/wp-admin/options-general.php', selector: '#wpbody-content' },
    ] : []),
  ];
  const measurements = new Map(screens.map(screen => [screen.name, []]));
  // Keep warm-up and samples in the same renderer. Release its memory between screens.
  await sideBySide(screens, async screen => {
    const page = await context.newPage();
    try {
      await warmUp(page, screen);
      for (let sample = 0; sample < sampleCount; sample += 1) {
        measurements.get(screen.name).push(await measure(page, screen));
      }
    } finally {
      await page.close();
    }
  });
  // One login for all: WordPress loses sessions of a user who signs in twice at the same moment.
  const session = await context.storageState();
  await context.close();

  const [mobile, permissions, errorPath] = await sideBySide([
    () => verifyMobile(screens, session),
    () => verifyPermissionBoundary(screens[0]),
    () => verifyErrorPath(session),
  ], check => check());
  for (const screen of screens) {
    const report = {
      schema_version: 1,
      environment: 'integration',
      screen: screen.name,
      authenticated_role: 'administrator',
      dataset_size: datasetSize,
      dataset_kind: 'published_posts',
      cache_state: 'warm',
      viewport: 'desktop-1440',
      samples: measurements.get(screen.name),
      functional_checks: {
        behavior: true,
        permissions,
        desktop: true,
        mobile,
        error_path: errorPath,
      },
    };
    await writeFile(
      path.join(outputDirectory, `${screen.name}.json`),
      `${JSON.stringify(report, null, 2)}\n`,
      'utf8',
    );
  }
  const profiles = process.env.HS_ADMIN_PERF_EXTRA_SCREENS === '1'
    ? await diagnoseSql(screens, session) : screens.map(screen => ({
    screen: screen.name,
    samples: measurements.get(screen.name).map(sample => sample.sql_profile),
  }));
  if (profiles.some(profile => profile.samples.some(sample => sample.available))) {
    await writeFile(
      path.join(outputDirectory, 'diagnostic-sql-callers.json'),
      `${JSON.stringify({
        schema_version: 1,
        environment: 'integration',
        authenticated_role: 'administrator',
        dataset_size: datasetSize,
        cache_state: 'warm',
        diagnostic_only: true,
        profiling_starts: 'admin_init to footer; bootstrap/plugin/init queries excluded',
        profiles,
      }, null, 2)}\n`,
      'utf8',
    );
  }
  process.stdout.write(`Admin performance evidence: ${screens.length} screen(s)\n`);
} finally {
  await browser.close();
}
