import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { expect } from '@playwright/test';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const fixture = mode => execFileSync('php', ['tests/reader-ui/analytics-fixture.php', mode], { encoding: 'utf8' });
const asset = ext => readFileSync('wordpress/mu-plugins/hs-manacost-reader/admin/analytics.' + ext, 'utf8');
const report = JSON.parse(fixture('report')).report;
report.recommendations[0].title = '<b>Заголовок</b>';
for (let index = 3; index <= 11; index++) report.reading.push({ ...report.reading[0], title: 'Материал ' + index });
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
    if (body.get('mode') === 'directory') {
      requests.push(query);
      const data = JSON.parse(fixture('directory'));
      data.more = query === '1::45:recent';
      if (query.startsWith('2:')) data.readers[0].nickname = 'Второй';
      if (query.includes('druid')) data.readers = [];
      return route.fulfill({ json: { success: true, data } });
    }
    assert.equal(body.get('mode'), /^\d+$/.test(query) ? 'number' : 'nickname');
    requests.push(query);
    if (query === '43') return route.fulfill({ status: 503, json: { success: false } });
    const data = { Тест: { matches: [42, 43] }, Маг: { matches: [42] }, 42: { report } }[query] || { report: null };
    await route.fulfill({ json: { success: true, data } });
  });
  await page.goto('http://localhost/');
  await expect(page.getByRole('button', { name: 'Игрок №42' })).toBeVisible();
  await expect(page.locator('.hs-report-directory')).toContainText('1 ч 2 мин');
  for (const width of [320, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 850 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
  }
  await page.getByRole('button', { name: 'Дальше' }).click();
  await page.getByRole('button', { name: 'Второй №42' }).press('Enter');
  await expect(page.locator('.hs-report-stats')).toContainText('1 ч 2 мин');
  await expect(page.locator('tbody tr').first()).toContainText('02.01.2027');
  await expect(page.locator('tbody tr').first()).toContainText('2 мин 5 с');
  await expect(page.getByRole('link', { name: 'Статья 10' })).toBeVisible();
  await expect(page.getByText(/Статья недоступна/)).toBeVisible();
  await expect(page.getByText('Материал 11')).toBeHidden();
  await page.getByRole('button', { name: 'Все статьи (11)' }).click();
  await expect(page.getByText('Материал 11')).toBeVisible();
  await page.getByRole('button', { name: 'К списку читателей' }).click();
  await expect(page.getByRole('button', { name: 'Второй №42' })).toBeVisible();
  await page.getByLabel('Любимый класс').selectOption('druid');
  await expect(page.getByRole('status')).toContainText('Нет читателей');
  await page.getByLabel('Любимый класс').selectOption('mage');
  await page.getByLabel('Последнее чтение').selectOption('7');
  await page.getByLabel('Сортировка').selectOption('saved');
  await expect(page.getByRole('button', { name: 'Игрок №42' })).toBeVisible();
  assert.deepEqual(requests.slice(0, 5), ['1::45:recent', '2::45:recent', '42', '2::45:recent', '1:druid:45:recent']);
  assert.equal(requests.at(-1), '1:mage:7:saved');
  requests.length = 0;
  const field = page.getByRole('searchbox');
  const search = async text => { await page.getByRole('combobox', { name: 'Искать по' }).selectOption(/^\d+$/.test(text) ? 'number' : 'nickname'); await field.fill(text); await field.press('Enter'); };
  await search('Тест');
  await page.getByRole('button', { name: '№42' }).click();
  await expect(page.getByRole('heading', { name: 'Профиль №42' })).toBeVisible();
  await expect(page.locator('table')).toContainText('01.01.2027');
  await expect(page.locator('.hs-report-pick a')).toHaveText('<b>Заголовок</b>');
  await expect(page.locator('b')).toHaveCount(0);
  for (const width of [320, 768, 1440]) {
    await page.setViewportSize({ width, height: 850 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
  }
  await page.getByRole('combobox', { name: 'Искать по' }).selectOption('number');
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
