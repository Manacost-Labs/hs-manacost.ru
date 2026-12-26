import { expect, test, type Page } from '@playwright/test';

const script = 'wordpress/mu-plugins/hs-manacost-category-archive/category-archive.js';
const root = '/__archive/';
function archive(n: number) {
  return `<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Новости ${n}</title>
    <div data-hs-cat-list><article class="hs-cat-row"><span class="hs-cat-row__title">
      <a href="/news/${n}">Статья ${n}</a></span></article></div>
    <div class="hs-cat-more"><button class="hs-cat-more__btn" data-next="${root}${n + 1}" hidden>Показать ещё</button>
      <p class="hs-cat-more__status" role="status"></p></div>
    <nav class="hs-cat-pages"><a class="page-numbers" href="${root}2">2</a>
      <a class="page-numbers" href="${root}3">3</a></nav>`;
}

test.beforeEach(async ({ page }) => {
  await page.route('**/__archive/*', route => route.fulfill({
    contentType: 'text/html', body: archive(Number(route.request().url().split('/').pop())),
  }));
  await page.goto(root + '1');
  await page.evaluate(() => {
    // Resolve each request on demand, including prefetches started by keyboard or touch.
    window.fetch = url => new Promise(resolve => {
      const path = new URL(String(url)).pathname;
      window.addEventListener(path, event => {
        const { body, status } = (event as CustomEvent).detail;
        resolve(new Response(body, { status }));
      }, { once: true });
    });
    const hits: string[] = [];
    Object.assign(window, { hits, yaCounter1: { hit: (url: string) => hits.push(new URL(url).pathname) } });
  });
  await page.addScriptTag({ path: script });
});

async function reply(page: Page, n: number, status = 200) {
  await page.evaluate(async ({ path, body, status }) => {
    window.dispatchEvent(new CustomEvent(path, { detail: { body, status } }));
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
  }, { path: root + n, body: archive(n), status });
}

for (const first of ['more', 'page']) {
  for (const status of [200, 503]) {
    test(`late ${status} from ${first} leaves the selected page and its focus intact`, async ({ page }) => {
      const firstControl = first === 'more' ? page.getByRole('button') : page.getByRole('link', { name: '2' });
      await firstControl.click();
      await page.getByRole('link', { name: '3' }).press('Enter');
      await reply(page, 3);
      await expect(page).toHaveTitle('Новости 3');
      await reply(page, 2, status);
      expect(new URL(page.url()).pathname).toBe(root + '3');
      await expect(page.locator('article')).toHaveText(['Статья 3']);
      await expect(page.getByRole('link', { name: 'Статья 3' })).toBeFocused();
      await expect(page.getByRole('status')).toBeEmpty();
      expect(await page.evaluate(() => Reflect.get(window, 'hits'))).toEqual([root + '3']);
    });
  }
}

test('a later append keeps the current page and ignores a pending jump', async ({ page }) => {
  await page.getByRole('link', { name: '3' }).click();
  await page.getByRole('button').click();
  await reply(page, 2);
  await reply(page, 3);
  await expect(page.locator('article')).toHaveText(['Статья 1', 'Статья 2']);
  await expect(page.locator('html')).not.toHaveClass(/hs-cat-loading/);
  expect(new URL(page.url()).pathname).toBe(root + '1');
});

test('failure of the selected page still falls back to native navigation', async ({ page }) => {
  await page.getByRole('link', { name: '2' }).click();
  await page.evaluate(path => window.dispatchEvent(new CustomEvent(path, {
    detail: { body: '', status: 503 },
  })), root + '2');
  await expect(page).toHaveTitle('Новости 2');
  await expect(page.getByRole('link', { name: 'Статья 2' })).toBeVisible();
});

test('a failed append can be retried and Back cancels the next pending append', async ({ page }) => {
  await page.getByRole('link', { name: '2' }).click();
  await reply(page, 2);
  const more = page.getByRole('button');
  await more.click();
  await reply(page, 3, 503);
  await expect(page.getByRole('status')).toContainText('Не получилось');
  await more.click();
  await reply(page, 3);
  await expect(page.getByRole('link', { name: 'Статья 3' })).toBeFocused();
  await more.click();
  await page.goBack();
  await reply(page, 1);
  await expect(page).toHaveTitle('Новости 1');
  await reply(page, 4);
  await expect(page.locator('article')).toHaveText(['Статья 1']);
});
