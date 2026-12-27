import { expect, test } from '@playwright/test';
import path from 'node:path';

test('radar issue, count and optional Russian date fit inside their cells', async ({ page }) => {
  await page.setContent(`<!doctype html><html lang="ru"><head>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>* { box-sizing: border-box } body { margin: 0 20px; font-family: Arial, sans-serif }</style>
    </head><body><div class="hs-vs-index">
    <section class="hs-vs-index-head">
      <div class="hs-vs-index-intro">Vicious Syndicate</div>
      <dl class="hs-vs-index-stats">
        <div><dt>Выпуск</dt><dd>#360</dd></div>
        <div><dt>Архетипов</dt><dd>16</dd></div>
        <div><dt>Проверено</dt><dd>24 декабря</dd></div>
      </dl>
    </section></div></body></html>`);
  await page.addStyleTag({ path: path.resolve('wordpress/plugins/hs-parses-graphs-wp/assets/css/graphs.css') });
  const stats = page.locator('dl');
  for (const date of ['24 декабря', '30 сентября', '']) {
    await stats.locator('div').last().evaluate((cell, value) => {
      if (value) cell.querySelector('dd')!.textContent = value;
      else cell.remove();
    }, date);
    for (const width of [320, 360, 390, 600, 601, 1024]) {
      await page.setViewportSize({ width, height: 800 });
      const clipped = await stats.evaluate(list => {
        const bounds = list.getBoundingClientRect();
        return [...list.querySelectorAll('dt, dd')].filter(el => {
          const cell = el.parentElement!.getBoundingClientRect();
          const text = document.createRange();
          text.selectNodeContents(el);
          const box = text.getBoundingClientRect();
          return !box.width || box.left < Math.max(cell.left, bounds.left) - 1
            || box.right > Math.min(cell.right, bounds.right) + 1;
        }).map(el => el.textContent);
      });
      expect(clipped, `Clipped radar text at ${width}px`).toEqual([]);
    }
  }
});

for (const theme of ['light', 'dark']) {
  test(`radar follows the ${theme} reading theme and allows keyboard selection`, async ({ page }) => {
    const assets = path.resolve('wordpress/plugins/hs-parses-graphs-wp/assets');
    const data = { radars: [{
      class: 'Mage', archetype: null, nodes: [{ name: 'Огненный шар', radius: 10 }], edges: [],
    }] };
    await page.route('https://radar.example/data', route => route.fulfill({ json: data }));
    await page.setContent(`<!doctype html><html data-hs-theme="${theme}"><head>
      <meta name="viewport" content="width=device-width, initial-scale=1">
      </head><body><div class="hs-vs-radar-wrapper" data-radars-url="https://radar.example/data">
        <div class="hs-vs-radar-layout"><div class="hs-vs-graph-column">
          <canvas class="hs-vs-radar-canvas" width="750" height="750"></canvas>
          <div class="hs-vs-radar-hover-info"></div></div>
          <div class="hs-vs-side-panel">
            <input type="text" class="hs-vs-radar-search">
            <div class="hs-vs-selected-card-title"></div><div class="hs-vs-selected-card-details"></div>
            <table class="hs-vs-nodes-table"><tbody></tbody></table>
            <button type="button" class="hs-vs-radar-reset-btn">Сбросить фильтры</button>
          </div>
        </div></div></body></html>`);
    await page.addStyleTag({ path: path.join(assets, 'css/graphs.css') });
    await page.addScriptTag({ path: path.join(assets, 'js/vs-radar.js') });
    await expect(page.locator('tbody')).toContainText('Огненный шар');
    await expect(page.getByRole('button', { name: 'Сбросить фильтры' })).toHaveCSS('background-color', 'rgb(9, 56, 79)');
    const background = await page.locator('.hs-vs-radar-wrapper').evaluate(
      el => Number(getComputedStyle(el).backgroundColor.match(/\d+/)![0]),
    );
    expect(background > 180).toBe(theme === 'light');
    const card = page.getByRole('button', { name: 'Огненный шар' });
    await card.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.hs-vs-selected-card-title')).toContainText('Огненный шар');
    await page.getByRole('button', { name: 'Сбросить фильтры' }).click();
    await expect(page.locator('.hs-vs-selected-card-title')).toContainText('Выберите карту');
    await page.setViewportSize({ width: 320, height: 720 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
  });
}
