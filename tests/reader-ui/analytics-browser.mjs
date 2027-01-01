import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { expect } from '@playwright/test';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const fixture = mode => execFileSync('php', ['tests/reader-ui/analytics-fixture.php', mode], { encoding: 'utf8' });
const asset = name => readFileSync('wordpress/mu-plugins/hs-manacost-reader/admin/' + name, 'utf8');
const report = JSON.parse(fixture('report')).report;
report.recommendations[0].title = '<b>Заголовок</b>';
for (let index = 3; index <= 11; index++) report.reading.push({ ...report.reading[0], title: 'Материал ' + index });
const body = '<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><style>.screen-reader-text{position:absolute;clip-path:inset(50%)}'
  + asset('analytics.css') + '</style>' + fixture('screen') + '<script>window.ajaxurl="/admin-ajax.php";' + asset('analytics-card.js') + asset('analytics.js') + '</script></html>';
const browser = await launchFixtureBrowser({ headless: true, executablePath: process.env.READER_TEST_CHROMIUM });
try {
  const page = await browser.newPage({ viewport: { width: 1440, height: 850 }, locale: 'ru-RU' });
  await page.clock.setFixedTime('2027-01-02T12:00:00Z');
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  let requests = [];
  let failing = null;
  let delay = 0;
  await page.route('**/*', async route => {
    const req = route.request();
    const { pathname } = new URL(req.url());
    if (pathname === '/') return route.fulfill({ contentType: 'text/html', body });
    if (pathname !== '/admin-ajax.php') return route.fulfill({ status: 404 });
    assert.equal(req.method(), 'POST');
    const { action, hs_report_nonce: nonce, ...fields } = Object.fromEntries(new URLSearchParams(req.postData()));
    assert.deepEqual([action, nonce], ['hs_reader_report', 'fixture']);
    requests.push(fields);
    if (delay) await new Promise(done => setTimeout(done, delay));
    if (failing) return route.fulfill(failing);
    if (fields.number) return route.fulfill({ json: { success: true, data: { report: fields.number === '42' ? report : null } } });
    const data = JSON.parse(fixture('directory'));
    if (fields.page === '2') data.readers[0].nickname = 'Второй';
    data.readers[0].avatarVersion = 'v'.repeat(32);
    if (fields.search === 'никто' || (fields.search && fields.page === '2')) Object.assign(data, { readers: [], total: 0 });
    return route.fulfill({ json: { success: true, data } });
  });
  const list = { page: '1', hero: '', days: '45', sort: 'recent', search: '' };
  const narrow = async () => {
    for (const width of [320, 390, 768, 820, 1024, 1440]) {
      await page.setViewportSize({ width, height: 850 });
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
    }
  };
  const reader = name => page.getByRole('link', { name });

  await page.goto('http://localhost/');
  await expect(reader('Игрок')).toBeVisible();
  await expect(page.locator('tbody tr')).toContainText('1 ч 2 мин');
  await expect(page.locator('tbody tr')).toContainText('вчера');
  await expect(page.getByRole('navigation')).toContainText('1–20 из 21');
  await expect(page.getByRole('columnheader', { name: 'Последнее чтение' })).toHaveAttribute('aria-sort', 'descending');
  // A picture under moderation or already replaced answers 404.
  await expect(page.locator('tbody img').first()).toHaveAttribute('src', '/reader/default-avatar.webp');
  await narrow();

  await page.getByRole('button', { name: 'На сайте' }).click();
  await expect(page.getByRole('columnheader', { name: 'На сайте' })).toHaveAttribute('aria-sort', 'descending');
  await expect(page.getByRole('button', { name: 'На сайте' })).toBeFocused();
  await page.getByRole('button', { name: 'Следующая страница' }).click();
  await expect(reader('Второй')).toBeVisible();
  await expect(page.getByRole('table')).toBeFocused();
  assert.deepEqual(requests, [list, { ...list, sort: 'time' }, { ...list, sort: 'time', page: '2' }]);

  // Opening a reader is ordinary navigation: Back returns to the same page and row, reload keeps the report.
  await reader('Второй').press('Enter');
  const title = page.getByRole('heading', { level: 2, name: 'Игрок' });
  await expect(title).toBeFocused();
  await expect(page.getByRole('searchbox')).toBeHidden();
  await page.goBack();
  await expect(reader('Второй')).toBeFocused();
  await page.goForward();
  await expect(title).toBeVisible();
  await page.reload();
  await expect(title).toBeVisible();
  assert.deepEqual(requests.at(-1), { number: '42' });

  await expect(page.locator('dl')).toContainText('1 ч 2 мин');
  await expect(page.getByRole('link', { name: 'Статья 10' })).toHaveAttribute('href', 'http://localhost/guide-10/');
  await expect(page.getByText('Статья недоступна')).toBeVisible();
  await expect(reader('<b>Заголовок</b>')).toBeVisible();
  await expect(page.getByText('Материал 11')).toBeHidden();
  await page.getByRole('button', { name: 'Показать все 11' }).click();
  await expect(page.getByText('Материал 11')).toBeVisible();
  await page.locator('.hs-report-chart').hover();
  await expect(page.locator('.hs-report-tip')).toContainText('На сайте');
  await page.getByText('Показать таблицей').click();
  // The second of January has time on the site and no articles.
  await expect(page.locator('tbody tr').first()).toHaveText(/02\.01\.20272 мин000/);
  await expect(page.locator('tbody tr').last()).toHaveText(/01\.01\.20271 ч211/);
  await narrow();

  await page.getByRole('link', { name: 'Все читатели' }).click();
  await expect(reader('Игрок')).toBeVisible();
  requests = [];
  const search = page.getByRole('searchbox');
  // Four keystrokes in one go: a slow machine must not stretch them past the pause before the request.
  await search.evaluate(field => {
    for (const value of ['i', 'id', 'id4', 'id42']) {
      field.value = value;
      field.dispatchEvent(new Event('input', { bubbles: true }));
    }
  });
  await expect.poll(() => requests).toEqual([{ ...list, search: 'id42' }]);
  assert.equal(page.url().includes('id42'), false);
  await page.getByLabel('Любимый класс').selectOption('mage');
  await page.getByLabel('Последнее чтение').first().selectOption('7');
  await expect.poll(() => requests.at(-1)).toEqual({ ...list, hero: 'mage', days: '7', search: 'id42' });
  await search.fill('никто');
  await expect(page.getByText('Никого не нашли. Измените ник, номер или фильтры.').first()).toBeVisible();
  await page.getByRole('button', { name: 'Сбросить' }).click();
  await expect(reader('Игрок')).toBeVisible();
  assert.deepEqual(requests.at(-1), list);
  await expect(page.getByRole('button', { name: 'Сбросить' })).toBeHidden();

  // The search stays in its field, so Back to the second page may find nothing there. It must not trap the browser.
  await page.getByRole('button', { name: 'Статьи' }).click();
  await expect(page.getByRole('columnheader', { name: 'Статьи' })).toHaveAttribute('aria-sort', 'descending');
  await page.getByRole('button', { name: 'Следующая страница' }).click();
  await expect(reader('Второй')).toBeVisible();
  await search.fill('игр');
  await expect(reader('Игрок')).toBeVisible();
  requests = [];
  await page.goBack();
  await expect.poll(() => requests.map(fields => fields.page)).toEqual(['2', '1']);
  for (const order of ['articles', 'recent']) {
    await page.goBack();
    await expect.poll(() => requests.at(-1)).toEqual({ ...list, sort: order, search: 'игр' });
  }

  // A search still waiting for its timer does not close the report that was just opened, or take the focus back.
  await search.fill('игро');
  await reader('Игрок').click();
  await expect(title).toBeVisible();
  await page.waitForTimeout(400);
  await expect(title).toBeVisible();
  delay = 500;
  await page.goBack();
  await search.focus();
  await expect(reader('Игрок')).toBeVisible();
  await expect(search).toBeFocused();
  delay = 0;
  await search.fill(' ник\tиз  таблицы ');
  await expect.poll(() => requests.at(-1).search).toBe('ник из  таблицы');
  await page.getByRole('button', { name: 'Сбросить' }).click();
  await expect.poll(() => requests.at(-1)).toEqual(list);

  failing = { status: 503, json: { success: false } };
  await page.getByLabel('Любимый класс').selectOption('priest');
  await expect(page.locator('.notice-error')).toContainText('Не удалось загрузить данные.');
  failing = null;
  await page.getByRole('button', { name: 'Повторить' }).click();
  await expect(reader('Игрок')).toBeVisible();
  // WordPress answers a signed-out browser with a bare zero.
  for (const answer of [{ status: 400, body: '0' }, { status: 403, body: '-1' }]) {
    failing = answer;
    await page.getByLabel('Любимый класс').selectOption(answer.body === '0' ? 'mage' : 'priest');
    await expect(page.locator('.notice-error')).toContainText('Сеанс истёк');
  }
  failing = { status: 503, json: { success: false } };
  await page.goto('http://localhost/#reader=42');
  await expect(page.locator('.notice-error')).toContainText('Не удалось загрузить данные.');
  failing = null;
  await page.getByRole('link', { name: 'Все читатели' }).click();
  await expect(reader('Игрок')).toBeVisible();
  await page.goto('http://localhost/#reader=44');
  await expect(page.getByText('Отчёта нет.').first()).toBeVisible();
  await page.goto('http://localhost/#reader=0&page=-1&sort=unknown&days=3');
  await expect(reader('Игрок')).toBeVisible();
  assert.deepEqual(requests.at(-1), list);
  assert.deepEqual(errors, []);
} finally {
  await browser.close();
}
