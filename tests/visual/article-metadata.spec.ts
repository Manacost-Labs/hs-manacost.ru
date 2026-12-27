import { expect, test } from '@playwright/test';
import path from 'node:path';

test('article view label formats cached and refreshed totals without making a hit', async ({ page }) => {
  const calls: string[] = [];
  await page.route('**/*', route => {
    calls.push(route.request().url());
    return route.abort();
  });
  await page.setContent(`<header class="td-post-title">
    <div class="td-post-views"><span class="td-nr-views-123">12119</span></div>
    </header><span class="td-nr-views-456">33134</span>`);
  await page.addScriptTag({ path: path.resolve('wordpress/mu-plugins/hs-manacost-seo-audit/count-label.js') });
  const label = page.locator('.td-nr-views-123');
  await expect(label).toHaveText('12 119');
  await label.evaluate(node => { node.textContent = '1024131'; });
  await expect(label).toHaveText('1 024 131');
  await expect(page.locator('.td-nr-views-456')).toHaveText('33134');
  expect(calls).toEqual([]);
});
