import { expect, test } from '@playwright/test';

test('A shared urgency notice follows the search results', async ({ page }) => {
  await page.setContent(`<!doctype html><div id="mc-jobs">
    <input type="search" data-input="q">
    <div data-slot="groups"><p class="mcj-priority">Все вакансии срочные</p>
      <section data-group="edit"><a class="mcj-row" data-search="автор">Автор</a></section></div>
    <div data-slot="empty" hidden>Ничего не нашли</div>
  </div>`);
  await page.addStyleTag({ path: 'wordpress/mu-plugins/hs-manacost-jobs/jobs.css' });
  await page.addScriptTag({ path: 'wordpress/mu-plugins/hs-manacost-jobs/jobs.js' });
  const search = page.getByRole('searchbox');
  await search.fill('монтаж');
  await expect(page.getByText('Ничего не нашли')).toBeVisible();
  await expect(page.getByText('Все вакансии срочные')).toBeHidden({ timeout: 500 });
  await search.fill('автор');
  await expect(page.getByText('Все вакансии срочные')).toBeVisible();
});

for (const theme of ['light', 'dark']) {
  test(`Primary job and feedback actions remain readable in ${theme} mode`, async ({ page }) => {
    await page.setContent(`<!doctype html><html ${theme === 'dark' ? 'data-hs-theme="dark"' : ''}><meta name="viewport" content="width=device-width">
      <main class="td-main-content-wrap"><div class="td-page-content">
        <div id="mc-jobs"><a class="mcj-btn" href="#mcj-list">Смотреть вакансии</a>
          <form><button class="mcj-btn" type="submit">Откликнуться</button></form></div>
        <div id="mc-feedback"><form><button class="mcf-btn" type="submit">Отправить</button></form></div>
      </div></main></html>`);
    for (const sheet of ['hs-manacost-jobs/jobs', 'hs-manacost-feedback/feedback', 'manacost-color-scheme/dark']) {
      await page.addStyleTag({ path: `wordpress/mu-plugins/${sheet}.css` });
    }
    await page.addScriptTag({ path: 'wordpress/mu-plugins/manacost-color-scheme/toggle.js' });
    for (const action of await page.locator('.mcj-btn, .mcf-btn').all()) {
      for (const state of ['normal', 'hover']) {
        if (state === 'hover') await action.hover();
        const ratio = await action.evaluate(async element => {
          const style = getComputedStyle(element);
          await Promise.all(element.getAnimations().map(animation => animation.finished));
          const light = (color: string) => {
            const [r, g, b] = color.match(/[\d.]+/g)!.map(Number).map(c => c / 255)
              .map(v => v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
          };
          const a = light(style.color), b = light(style.backgroundColor);
          return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        });
        expect.soft(ratio, `${await action.textContent()} (${state})`).toBeGreaterThanOrEqual(4.5);
      }
    }
  });
}
