import assert from 'node:assert/strict';
import { expect } from '@playwright/test';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

assert.equal(process.env.HS_IP_DISPOSABLE, '1');
const post = Number(process.env.HS_IP_POST);
assert.ok(post > 0);
const base = 'http://127.0.0.1:' + Number(process.env.WP_TEST_PORT);
const browser = await launchFixtureBrowser();
try {
  const page = await browser.newPage();
  page.setDefaultTimeout(10000);
  page.on('pageerror', error => console.error(error.message));
  await page.goto(base + '/wp-login.php');
  await page.locator('#user_login').fill(process.env.WP_TEST_ADMIN_USER);
  await page.locator('#user_pass').fill(process.env.WP_TEST_ADMIN_PASSWORD);
  await page.locator('#wp-submit').click();
  await page.waitForURL('**/wp-admin/');
  await page.goto(base + '/wp-admin/post.php?post=' + post + '&action=edit');
  const panel = page.locator('#hs-ip');
  await page.locator('#indexpilot [data-tab=snippet]').click();
  await page.locator('#indexpilot_title').fill('Ручной заголовок');
  await page.locator('#indexpilot [data-tab=analysis]').click();
  const cat = slug => page.locator('#categorychecklist label').filter({ hasText: slug }).locator('input');
  await cat('top-decks-article').check();
  await expect(panel).toContainText('Колоды Hearthstone');
  await cat('volnyj-rezhim').check();
  await expect(panel).toContainText('Нет однозначной темы');
  await cat('volnyj-rezhim').uncheck();
  const tag = page.locator('#new-tag-post_tag');
  await tag.fill('Прист');
  await expect(panel).toContainText('Колоды Жреца');
  await tag.fill('');
  await expect(panel).toContainText('Колоды Hearthstone');
  await tag.fill('Прист');
  await page.locator('#tagsdiv-post_tag .tagadd').click();
  await expect(panel).toContainText('Колоды Жреца');
  await expect(panel.locator('a')).toHaveAttribute('href', '/hearthstone-top-decks/zhrec/');
  const button = name => panel.getByRole('button', { name });
  page.once('dialog', dialog => dialog.dismiss());
  await button('Взять заголовок статьи').click();
  await expect(page.locator('#indexpilot_title')).toHaveValue('Ручной заголовок');
  await button('Выбрать главный запрос').press('Enter');
  await expect(page.locator('#indexpilot_focus_keyword')).toHaveValue('колода жреца hearthstone');
  await button('Взять отрывок статьи').click();
  await expect(page.locator('#indexpilot_description')).toHaveValue('Проверенная аннотация');
  for (const width of [320, 390, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    await expect(button('Внести похожие запросы')).toBeVisible();
    assert.ok(await panel.evaluate(el => el.scrollWidth <= el.clientWidth + 1), 'panel overflow ' + width);
  }
  await Promise.all([page.waitForNavigation(), page.locator('#save-post').click()]);
  await expect(page.locator('#indexpilot_title')).toHaveValue('Ручной заголовок');
  await expect(page.locator('#indexpilot_focus_keyword')).toHaveValue('колода жреца hearthstone');
  console.log('PASS editor');
  if (process.env.HS_IP_MODULES) {
    for (const tab of ['dictionary', 'analytics', 'freshness']) {
      await page.goto(base + '/wp-admin/admin.php?page=hs-indexpilot&tab=' + tab);
      await expect(page.locator('.hs-indexpilot [aria-current=page]')).toBeVisible();
      await expect(page.locator('.hs-indexpilot form').first()).toBeVisible();
      await page.setViewportSize({ width: 320, height: 900 });
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), tab);
    }
    await page.locator('#hs-version').fill('37.0.' + post);
    await page.locator('#hs-cards').fill('Контрольный текст');
    await page.locator('button[value=scan]').click();
    await page.locator('.hs-indexpilot textarea[name=comment]').first().fill('Проверено');
    await page.locator('button[value=close]').first().click();
    await expect(page.locator('.hs-indexpilot')).toContainText('Проверено');
    await page.locator('.hs-indexpilot a.nav-tab').nth(1).click();
    await page.locator('#ipa-date').fill('2026-12-11');
    await page.locator('#ipa-version').fill('test');
    await page.locator('#ipa-csv').fill('Запрос,Клики,Показы\nколода жреца,3,12');
    await page.locator('button[value=import]').click();
    await expect(page.locator('.hs-indexpilot')).toContainText('25,00 %');
    await expect(page.locator('.hs-indexpilot')).toContainText('колода жреца — 3 из 12');
    await page.locator('.hs-indexpilot a.nav-tab').first().click();
    await page.locator('#hs-rule-categories-search').fill('top-decks-article');
    await page.locator('#hs-rule-categories').selectOption({index: 1});
    for (const [field, text] of Object.entries({topic: 'Тест словаря', intent: 'Выбор колод', format: 'Стандарт',
      hub: '/hearthstone-top-decks/', queries: 'колода хс', questions: 'Какая колода дешевле?'})) {
      await page.locator('#hs-rule-' + field).fill(text);
    }
    await page.getByText('Проверить новое правило', {exact: true}).click();
    await expect(page.locator('.hs-indexpilot')).toContainText('Добавлено');
    await page.getByText('Подтвердить замену словаря', {exact: true}).click();
    await expect(page.locator('.hs-indexpilot')).toContainText('Словарь сохранён');
    const dictionary = page.url();
    await page.goto(base + '/wp-admin/post.php?post=' + post + '&action=edit');
    await page.locator('#indexpilot [data-tab=analysis]').click();
    await expect(panel).toContainText('Тест словаря');
    await page.goto(dictionary);
    await page.getByText('Проверить отмену версии', {exact: false}).click();
    await page.getByText('Подтвердить замену словаря', {exact: true}).click();
    await expect(page.locator('#hs-dict')).toHaveValue('[]');
    console.log('PASS modules');
  }
} finally {
  await browser.close();
}
