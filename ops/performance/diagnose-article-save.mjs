#!/usr/bin/env node

import { chromium } from '@playwright/test';
import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { performance } from 'node:perf_hooks';
import { collectSqlProfile } from './browser-sql-profile.mjs';
import { finishAdminLogin } from './browser-admin-login.mjs';
import { profileEditorHtml } from './editor-html-profile.mjs';
import { measureEditorMedia } from './editor-media-series.mjs';
import { deleteArticleFixture } from './delete-article-fixture.mjs';
import { createBrowserFixtureRequest, classifyDiagnosticFailure, observePost } from './browser-fixture-request.mjs';

const baseURL = process.env.WP_TEST_BASE_URL;
if (!baseURL || new URL(baseURL).hostname !== 'test.hs-manacost.ru') {
  throw new Error('Article save diagnosis is restricted to staging');
}

const username = process.env.WP_TEST_ADMIN_USER;
const password = process.env.WP_TEST_ADMIN_PASSWORD;
const httpUsername = process.env.STAGING_HTTP_USER;
const httpPassword = process.env.STAGING_HTTP_PASSWORD;
if (!username || !password || !httpUsername || !httpPassword) {
  throw new Error('Protected staging credentials are required');
}

const outputDirectory = path.resolve(process.argv[2] ?? '.artifacts/admin-performance/reports');
const browserExecutable = process.env.PLAYWRIGHT_EXECUTABLE_PATH?.trim();
const hostResolverRules = process.env.PLAYWRIGHT_HOST_RESOLVER_RULES?.trim();
const browser = await chromium.launch({
  headless: true,
  ...(browserExecutable ? { executablePath: browserExecutable } : {}),
  ...(hostResolverRules ? { args: [`--host-resolver-rules=${hostResolverRules}`] } : {}),
});
const context = await browser.newContext({
  viewport: { width: 1440, height: 900 },
  locale: 'ru-RU',
  httpCredentials: { username: httpUsername, password: httpPassword },
});
await context.addInitScript(() => {
  window.__hsLongTasks = 0;
  try {
    new PerformanceObserver(entries => {
      window.__hsLongTasks += entries.getEntries().length;
    }).observe({ type: 'longtask', buffered: true });
  } catch {
    // Older browsers may not expose long tasks.
  }
});
const page = await context.newPage();
const pendingRequests = new Map();
let mainResponseStatus = null;
page.on('request', request => pendingRequests.set(request, {
  resource_type: request.resourceType(),
  origin_class: new URL(request.url()).origin === new URL(baseURL).origin ? 'staging' : 'external',
}));
page.on('response', response => {
  if (response.request().isNavigationRequest()
      && response.request().frame() === page.mainFrame()) mainResponseStatus = response.status();
});
page.on('requestfinished', request => pendingRequests.delete(request));
page.on('requestfailed', request => pendingRequests.delete(request));
const samples = [];
const openSamples = [];
const mediaSamples = [];
const includeMedia = process.env.HS_STAGING_EDITOR_MEDIA === 'true';
const batchOnly = includeMedia && process.env.HS_STAGING_EDITOR_BATCH_ONLY === 'true';
const fixtureTitle = `Admin performance probe ${Date.now()}`;
let postId;
let cleaned = false;
let savedContent = '';
let stage = 'login';
let failure = null;

let saveTrace;
async function submitPublishButton() {
  stage = 'article-save';
  saveTrace = { phase: 'ready', initial: !savedContent };
  mainResponseStatus = null;
  const publish = page.locator('#publish');
  if (!savedContent) await publish.click({ trial: true });
  saveTrace.phase = 'submit';
  const started = performance.now();
  let responseMs;
  const [, response] = await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 60_000 }),
    observePost(page, `${new URL(baseURL).origin}/wp-admin/post.php`,
      () => publish.click({ noWaitAfter: true }), saveTrace, () => {
        responseMs = performance.now() - started;
        saveTrace.phase = 'redirect';
      }),
  ]);
  if (response.status() !== 302) {
    throw new Error(`Article save returned HTTP ${response.status()}`);
  }
  saveTrace.phase = 'editor';
  await page.locator('#title').waitFor({ state: 'visible' });
  const qmTime = response.headers()['x-qm-overview-time-taken'];
  return {
    response_ms: Math.round(responseMs),
    ready_ms: Math.round(performance.now() - started),
    qm_wp_time_ms: qmTime ? Math.round(Number.parseFloat(qmTime.replace(',', '.')) * 1000) : null,
  };
}

async function measureEditorOpen(id) {
  stage = 'editor-open';
  mainResponseStatus = null;
  const started = performance.now();
  const response = await page.goto(
    `${baseURL}/wp-admin/post.php?post=${id}&action=edit`,
    { waitUntil: 'domcontentloaded', timeout: 60_000 },
  );
  if (!response || response.status() !== 200) {
    throw new Error(`Article editor returned HTTP ${response?.status() ?? 'none'}`);
  }
  await page.locator('#content-html').waitFor({ state: 'visible' });
  const editorReadyMs = Math.round(performance.now() - started);
  const timings = await page.evaluate(() => {
    const navigation = performance.getEntriesByType('navigation')[0];
    const server = window.__hsAdminPerformance;
    if (!navigation || !server) throw new Error('Editor performance probe is unavailable');
    const resources = performance.getEntriesByType('resource');
    const scripts = resources.filter(resource => resource.initiatorType === 'script');
    const styles = resources.filter(resource => resource.initiatorType === 'link');
    const assetGroups = new Map();
    for (const resource of [...scripts, ...styles]) {
      const resourceURL = new URL(resource.name);
      const pathname = resourceURL.pathname;
      const parts = pathname.split('/');
      let owner = 'other';
      if (resourceURL.origin !== location.origin) {
        owner = 'external';
      } else if (pathname.startsWith('/wp-includes/') || pathname.startsWith('/wp-admin/')) {
        owner = 'wordpress-core';
      } else if (pathname.startsWith('/wp-content/plugins/')) {
        owner = /^[a-z0-9_-]{1,64}$/i.test(parts[3]) ? `plugin:${parts[3]}` : 'plugin:other';
      } else if (pathname.startsWith('/wp-content/mu-plugins/')) {
        owner = 'mu-plugins';
      } else if (pathname.startsWith('/wp-content/themes/')) {
        owner = 'theme';
      }
      const group = assetGroups.get(owner) ?? {
        owner, script_count: 0, style_count: 0,
        transfer_bytes: 0, encoded_body_bytes: 0, latest_end_ms: 0,
      };
      group[resource.initiatorType === 'script' ? 'script_count' : 'style_count'] += 1;
      group.transfer_bytes += resource.transferSize;
      group.encoded_body_bytes += resource.encodedBodySize;
      group.latest_end_ms = Math.max(group.latest_end_ms, Math.round(resource.responseEnd));
      assetGroups.set(owner, group);
    }
    return {
      html_encoded_bytes: navigation.encodedBodySize,
      html_decoded_bytes: navigation.decodedBodySize,
      html_transfer_bytes: navigation.transferSize,
      ttfb_ms: Math.round(navigation.responseStart - navigation.requestStart),
      dom_interactive_ms: Math.round(navigation.domInteractive - navigation.startTime),
      sql_queries: Number(server.sql_queries),
      peak_memory_mb: Number(server.peak_memory_mb),
      long_tasks: Number(window.__hsLongTasks ?? 0),
      script_count: scripts.length,
      script_transfer_bytes: scripts.reduce((sum, resource) => sum + resource.transferSize, 0),
      style_count: styles.length,
      asset_groups: [...assetGroups.values()]
        .sort((left, right) => right.latest_end_ms - left.latest_end_ms)
        .slice(0, 12),
    };
  });
  const sqlProfile = await page.evaluate(collectSqlProfile);
  const html = await page.evaluate(profileEditorHtml);
  return { ...timings, html, content_encoding: (await response.headerValue('content-encoding')) || 'identity',
    sql_profile: sqlProfile, editor_ready_ms: editorReadyMs };
}

async function removeFixture() {
  let cleanupPage;
  try {
    cleanupPage = await context.newPage();
    const request = await createBrowserFixtureRequest(cleanupPage, baseURL);
    return await deleteArticleFixture(request, baseURL, postId, fixtureTitle);
  } catch {
    return false;
  } finally {
    if (cleanupPage) await cleanupPage.close().catch(() => {});
  }
}

try {
  await page.goto(`${baseURL}/wp-login.php`, { waitUntil: 'domcontentloaded' });
  // Core's delayed autofocus must finish before either credential is entered.
  await page.waitForFunction(() => document.activeElement?.id === 'user_login');
  await page.waitForTimeout(250);
  await page.getByLabel(/Username|Email|Имя пользователя/i).fill(username);
  await page.locator('#user_pass').fill(password);
  await page.getByRole('button', { name: /Log In|Войти/i }).click();
  await finishAdminLogin(page, baseURL);

  await page.goto(`${baseURL}/wp-admin/post-new.php`, { waitUntil: 'domcontentloaded' });
  // Keep the auto-draft ID if the publish redirect is lost. Cleanup still
  // verifies the author, exact probe title and synthetic content before DELETE.
  postId = Number(await page.locator('#post_ID').inputValue());
  if (!Number.isSafeInteger(postId) || postId < 1) throw new Error('Invalid auto-draft ID');
  await page.locator('#title').fill(fixtureTitle);
  await page.locator('#content-html').click();
  await page.locator('#content').fill('Synthetic staging performance content. '.repeat(1750));
  await submitPublishButton();
  if (Number(new URL(page.url()).searchParams.get('post')) !== postId) {
    throw new Error('Published fixture ID is unavailable');
  }
  savedContent = await page.locator('#content').inputValue();
  if (!savedContent.includes('Synthetic staging performance content.')) {
    throw new Error('Published article content did not round-trip');
  }

  for (let sample = 0; sample < 5; sample += 1) {
    openSamples.push(await measureEditorOpen(postId));
    if (await page.locator('#content').inputValue() !== savedContent) {
      throw new Error('Article content changed while opening the editor');
    }
  }

  for (let sample = 0; sample < 5; sample += 1) {
    const title = `${fixtureTitle} ${sample}`;
    await page.locator('#title').fill(title);
    samples.push(await submitPublishButton());
    if (await page.locator('#title').inputValue() !== title) {
      throw new Error('Saved title did not round-trip');
    }
    if (await page.locator('#content').inputValue() !== savedContent) {
      throw new Error('Unchanged article content was modified during save');
    }
  }
  if (includeMedia) {
    stage = 'editor-media';
    for (let sample = 0; sample < (batchOnly ? 1 : 5); sample++) {
      for (const scenario of batchOnly ? ['batch'] : ['single1', 'single5', 'batch']) {
        mediaSamples.push(await measureEditorMedia(page, postId, scenario));
      }
    }
  }
} catch (error) {
  failure = {
    stage,
    failure_code: classifyDiagnosticFailure(error),
    ...(error.mediaDiagnostic ? {media: error.mediaDiagnostic} : {}),
    ...(stage === 'editor-media' && /^hs-media-probe-[a-f0-9-]{36}$/.test(error.fixturePrefix || '')
      ? { fixture_prefix: error.fixturePrefix } : {}),
    error_type: ['TimeoutError', 'AbortError', 'TypeError', 'Error'].includes(error.name)
      ? error.name : 'Error',
    main_response_status: mainResponseStatus,
    ...(stage === 'article-save' ? { save_trace: saveTrace } : {}),
    pending_requests: [...pendingRequests.values()].slice(0, 20),
  };
} finally {
  if (!postId) postId = Number(new URL(page.url()).searchParams.get('post')) || undefined;
  try {
    cleaned = await removeFixture();
  } finally {
    await mkdir(outputDirectory, { recursive: true });
    await writeFile(path.join(outputDirectory, 'save-article-diagnostic.json'), `${JSON.stringify({
      environment: 'staging',
      screen: 'published-article-save',
      authenticated_role: 'administrator',
      cache_state: 'warm',
      viewport: 'desktop-1440',
      samples,
      target_p95_ms: 1500,
      fixture_post_id: postId ?? null,
      fixture_cleaned: cleaned,
      failure,
    }, null, 2)}\n`);
    if (includeMedia) {
      await writeFile(path.join(outputDirectory, 'editor-media-series.json'), JSON.stringify({
        environment: 'staging', role: 'administrator', mbps: 10, latency_ms: 100,
        samples: mediaSamples, fixture_cleaned: cleaned, failure,
      }, null, 2) + '\n');
    }
    await writeFile(path.join(outputDirectory, 'open-article-diagnostic.json'), `${JSON.stringify({
      environment: 'staging',
      screen: 'published-article-open',
      authenticated_role: 'administrator',
      cache_state: 'warm',
      viewport: 'desktop-1440',
      fixture_bytes: Buffer.byteLength(savedContent ?? '', 'utf8'),
      samples: openSamples,
      fixture_cleaned: cleaned,
      failure,
    }, null, 2)}\n`);
    await context.close();
    await browser.close();
  }
}

if (failure || (includeMedia && mediaSamples.length !== (batchOnly ? 1 : 15)) || !cleaned || samples.length !== 5 || openSamples.length !== 5) {
  throw new Error('Article save diagnosis was incomplete or fixture cleanup failed');
}
const responses = samples.map(sample => sample.response_ms).sort((a, b) => a - b);
process.stdout.write(`Article save response: median ${responses[2]} ms, p95 ${responses[4]} ms; fixture cleaned\n`);
if (responses[4] > 1500) {
  throw new Error(`Article save p95 ${responses[4]} ms exceeds the 1500 ms budget`);
}
