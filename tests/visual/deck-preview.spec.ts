import { expect, test, type Page } from '@playwright/test';

const origin = 'https://api.decks.hs-manacost.ru';
const code = 'AAECAQcAAAAA';
const picture = '<svg xmlns="http://www.w3.org/2000/svg" width="360" height="340"><text x="5" y="25">Блок щитом</text></svg>';
const stored = `data:image/svg+xml,${encodeURIComponent(picture.replace('Блок щитом', 'Cannon Warrior').replace('340', '375'))}`;
const preview = (value: string, translated = true) => `<div class="deck-card">
  <div class="deck-header"><h3 class="deck-title">Воин с пушками</h3></div>
  <div class="deck-image deck-feed-preview">
    <img tabindex="0" alt="Оригинал" src="${stored}" ${translated ? 'data-deckview-ru="1"' : ''}>
  </div>
  <div class="deck-image deck-image--cards">Плитки карт</div>
  <button class="copy-code-btn" data-code="${value}">Код</button>
</div>`;

async function feed(page: Page, html: string) {
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <div class="hs-decks-container hs-decks-container-server hs-view-deckview">
      <button class="hs-view-btn" data-view="deckview">Deckview</button>
      <button class="hs-view-btn" data-view="cards">Картинки</button>
      <div id="decks-grid" class="hs-decks-grid" data-server-feed="1">${html}</div>
    </div>`);
  await page.addStyleTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css' });
  await page.addScriptTag({ path: '.artifacts/integration/site/wp-includes/js/jquery/jquery.js' });
  await page.addScriptTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js' });
  await expect(page.getByRole('button', { name: 'Deckview' })).toHaveAttribute('aria-pressed', 'true');
}

test('translated feed covers load on demand, share a render and preserve the other views', async ({ page, hasTouch }) => {
  const queries: string[] = [];
  await page.route(origin + '/render**', route => {
    queries.push(route.request().url());
    return route.fulfill({ headers: { 'Access-Control-Allow-Origin': '*' }, json: {
      success: true, lang: 'ru', deck_code: code, image_style: 'parchment',
      image_path: '/static/generated/full.jpg', preview_image_path: '/static/generated/small.webp',
    } });
  });
  await page.route(origin + '/static/generated/**', route =>
    route.fulfill({ contentType: 'image/svg+xml', body: picture }));
  await feed(page, '<div style="height:200vh;grid-column:1/-1"></div>' +
    preview(code) + preview(code) + preview('AAECAQcAAAAB', false));
  const cards = page.locator('.deck-card');
  const first = cards.first();
  await expect(first.getByAltText('Оригинал')).toBeVisible();
  expect(queries).toEqual([]);
  for (const card of [first, cards.nth(1)]) {
    await card.scrollIntoViewIfNeeded();
    const zoom = card.getByRole('link', { name: 'Состав колоды Воин с пушками' });
    await expect(zoom).toBeVisible();
    await expect(zoom).toHaveAttribute('href', origin + '/static/generated/full.jpg');
    await expect(zoom.locator('img')).toHaveAttribute('src', origin + '/static/generated/small.webp');
    await expect(card.getByAltText('Оригинал')).toBeHidden();
  }
  await cards.last().scrollIntoViewIfNeeded();
  await expect(cards.last().getByAltText('Оригинал')).toBeVisible();
  const pictures = page.getByRole('button', { name: 'Картинки' });
  if (hasTouch) await pictures.tap();
  else await pictures.press('Enter');
  await expect(first.getByText('Плитки карт')).toBeVisible();
  await expect(first.getByAltText('Оригинал')).toBeHidden();
  await page.getByRole('button', { name: 'Deckview' }).press('Enter');
  await expect(first.getByRole('link')).toBeVisible();
  expect(queries).toEqual([origin + '/render?deck_code=' + code + '&image_style=parchment']);
});

for (const result of [{ status: 401 }, { status: 429 }, { status: 503 }, { lang: 'en' }, { deck_code: 'AAECAQcAAAAB' }]) {
  test(`an unusable render keeps the original available ${JSON.stringify(result)}`, async ({ page }) => {
    const pictures: string[] = [];
    await page.route(origin + '/render**', route => route.fulfill({
      status: result.status ?? 200, headers: { 'Access-Control-Allow-Origin': '*' },
      json: { success: true, image_path: '/static/generated/wrong.jpg', ...result },
    }));
    await page.route(origin + '/static/generated/**', route => {
      pictures.push(route.request().url());
      return route.fulfill({ contentType: 'image/svg+xml', body: picture });
    });
    const response = page.waitForResponse(origin + '/render**');
    await feed(page, preview(code));
    await response;
    await expect(page.locator('.deck-card')).not.toHaveAttribute('data-deckview-busy', '1');
    await expect(page.getByAltText('Оригинал')).toBeVisible();
    await expect(page.getByAltText('Оригинал')).toHaveAttribute('src', stored);
    expect(pictures).toEqual([]);
  });
}

test('a late picture preserves the keyboard focus and the position of the copy button', async ({ page }) => {
  let release: () => void;
  const ready = new Promise<void>(resolve => { release = resolve; });
  await page.route(origin + '/render**', route => route.fulfill({
    headers: { 'Access-Control-Allow-Origin': '*' },
    json: { success: true, image_path: '/static/generated/ready.jpg', lang: 'ru' },
  }));
  await page.route(origin + '/static/generated/**', async route => {
    await ready;
    await route.fulfill({ contentType: 'image/svg+xml', body: picture });
  });
  const loading = page.waitForRequest(origin + '/static/generated/**');
  await feed(page, preview(code));
  await loading;
  const original = page.getByAltText('Оригинал');
  await original.focus();
  await expect(original).toBeVisible();
  const copyTop = () => page.getByRole('button', { name: 'Код' }).evaluate(el => el.getBoundingClientRect().top);
  const top = await copyTop();
  release!();
  await expect(page.getByRole('link')).toBeFocused();
  expect(Math.abs(await copyTop() - top)).toBeLessThan(1);
});
