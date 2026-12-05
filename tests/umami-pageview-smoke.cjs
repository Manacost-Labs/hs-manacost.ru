const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFile } = require('node:fs/promises');
const path = require('node:path');
const { chromium } = require('@playwright/test');

const origin = 'https://hs-manacost.ru';
const tracker = origin + '/mcv/script.js';
const pageUrl = origin + '/__umami_probe__/?token=fixture#fragment';
const website = 'abffad81-3558-4aa0-b264-3e605c7c1465';

async function main() {
  const html = execFileSync('python3', [
    '-B', '-c', [
      'from runpy import run_path; from pathlib import Path; import os, sys',
      'fixture = run_path(sys.argv[1])',
      'plugin = Path(os.environ.get("UMAMI_VIEWS_TEST_PLUGIN", fixture["PLUGIN"]))',
      'print(fixture["render"](plugin))',
    ].join('; '),
    path.join(__dirname, 'test_umami_views.py'),
  ], { encoding: 'utf8' });
  const scriptBody = process.env.UMAMI_VIEWS_TEST_SCRIPT
    ? await readFile(process.env.UMAMI_VIEWS_TEST_SCRIPT, 'utf8')
    : await loadTracker();
  const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_EXECUTABLE_PATH || undefined });
  try {
    for (const prerendered of [false, true]) {
      await checkPageview(browser, html, scriptBody, prerendered);
    }
    console.log('Umami Chromium smoke: one regular or activated pageview, zero before activation; no production writes');
  } finally {
    await browser.close();
  }
}

async function checkPageview(browser, html, scriptBody, prerendered) {
  const page = await browser.newPage({ serviceWorkers: 'block' });
  try {
    await page.addInitScript(active => {
      window.umamiProbePrerendering = active;
      Object.defineProperty(document, 'prerendering', { get: () => window.umamiProbePrerendering });
    }, prerendered);
    const writes = [];
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
      const request = route.request();
      if (request.method() === 'GET' && request.isNavigationRequest()) {
        return route.fulfill({ contentType: 'text/html', body: '<!doctype html><head>' + html + '</head>' });
      }
      if (request.method() === 'GET' && request.url() === tracker) {
        return route.fulfill({ contentType: 'application/javascript', body: scriptBody });
      }
      if (request.method() === 'POST') {
        writes.push({ url: request.url(), data: request.postDataJSON() });
        return route.fulfill({ json: {} });
      }
      return route.abort();
    });
    await page.goto(pageUrl, { waitUntil: 'networkidle', timeout: 10000 });
    if (prerendered) {
      assert.equal(writes.length, 0, 'a page that was not opened must not count');
      const sent = page.waitForResponse(origin + '/mcv/api/send', { timeout: 2000 });
      await page.evaluate(() => {
        window.umamiProbePrerendering = false;
        document.dispatchEvent(new Event('prerenderingchange'));
        document.dispatchEvent(new Event('prerenderingchange'));
      });
      await sent;
      await page.waitForLoadState('networkidle');
    }
    assert.deepEqual(errors, []);
    assert.equal(writes.length, 1, 'one pageview without interacting with the page');
    assert.equal(writes[0].url, origin + '/mcv/api/send');
    assert.equal(writes[0].data.type, 'event');
    assert.equal(writes[0].data.payload.website, website);
    assert.equal(writes[0].data.payload.url, origin + '/__umami_probe__/');
    assert.equal(writes[0].data.payload.name, undefined);
  } finally {
    await page.close();
  }
}

async function loadTracker() {
  const script = await fetch(tracker, { signal: AbortSignal.timeout(10000), redirect: 'error' });
  assert.equal(script.status, 200);
  return script.text();
}

main().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
