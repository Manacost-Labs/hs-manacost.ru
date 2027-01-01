import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { expect } from '@playwright/test';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const fixture = mode => execFileSync('php', ['tests/reader-ui/analytics-fixture.php', mode], { encoding: 'utf8' });
const asset = ext => readFileSync('wordpress/mu-plugins/hs-manacost-reader/admin/analytics.' + ext, 'utf8');
const report = JSON.parse(fixture('report')).report;
report.recommendations[0].title = '<b>Заголовок</b>';
const browser = await launchFixtureBrowser({ headless: true, executablePath: process.env.READER_TEST_CHROMIUM });
try {
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  const requests = [];
  await page.route('**/*', async route => {
    const req = route.request();
    if (req.url() === 'http://localhost/') {
      return route.fulfill({ contentType: 'text/html', body: '<meta charset=utf-8><style>' + asset('css') +
        '</style>' + fixture('screen') + '<script>window.ajaxurl="/admin-ajax.php";' + asset('js') + '</script>' });
    }
    assert.equal(req.url(), 'http://localhost/admin-ajax.php');
    assert.equal(req.method(), 'POST');
    const body = new URLSearchParams(req.postData());
    assert.equal(body.get('action'), 'hs_reader_report');
    assert.equal(body.get('hs_report_nonce'), 'fixture');
    const query = body.get('query');
    assert.equal(body.get('mode'), /^\d+$/.test(query) ? 'number' : 'nickname');
    requests.push(query);
    if (query === '43') return route.fulfill({ status: 503, json: { success: false } });
    const data = { Тест: { matches: [42, 43] }, Маг: { matches: [42] }, 42: { report } }[query] || { report: null };
    await route.fulfill({ json: { success: true, data } });
  });
  await page.goto('http://localhost/');
  assert.deepEqual(requests, []);
  const field = page.getByRole('searchbox');
  const search = async text => { await page.getByRole('combobox').selectOption(/^\d+$/.test(text) ? 'number' : 'nickname'); await field.fill(text); await field.press('Enter'); };
  await search('Тест');
  await page.getByRole('button', { name: '№42' }).click();
  await expect(page.getByRole('heading', { name: 'Профиль №42' })).toBeVisible();
  await expect(page.locator('table')).toContainText('01.01.2027');
  await expect(page.locator('a')).toHaveText('<b>Заголовок</b>');
  await expect(page.locator('b')).toHaveCount(0);
  for (const width of [320, 768, 1440]) {
    await page.setViewportSize({ width, height: 850 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
  }
  await page.getByRole('combobox').selectOption('number');
  await field.fill('43');
  await expect(page.locator('table')).toHaveCount(0);
  await field.press('Enter');
  await expect(page.getByRole('status')).toContainText('Не удалось');
  await search('44');
  await expect(page.getByRole('status')).toContainText('Нет доступного');
  await search('Маг');
  await expect(page.locator('table')).toBeVisible();
  assert.deepEqual(requests, ['Тест', '42', '43', '44', 'Маг', '42']);
  assert.deepEqual(errors, []);
} finally {
  await browser.close();
}
