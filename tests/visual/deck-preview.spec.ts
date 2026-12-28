import { readFileSync } from 'node:fs';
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

const embedded = (value: string) => `<div class="deck-card deck-card--embed">
  <div class="deck-header"><h3 class="deck-title">Воин с пушками</h3></div>
  <a class="hs-deckview is-waiting" style="aspect-ratio:360/340"></a>
  <div class="deck-image deck-image--cards">Плитки карт</div>
  <button class="copy-code-btn" data-code="${value}">Код</button>
</div>`;

async function feed(page: Page, html: string, grid = 'data-server-feed="1"') {
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <div class="hs-decks-container hs-decks-container-server hs-view-deckview">
      <button class="hs-view-btn" data-view="deckview">Картинки</button>
      <button class="hs-view-btn" data-view="cards">Плитки</button>
      <div id="decks-grid" class="hs-decks-grid" ${grid}>${html}</div>
    </div>`);
  await page.addStyleTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css' });
  await page.addScriptTag({ path: '.artifacts/integration/site/wp-includes/js/jquery/jquery.js' });
  await page.addScriptTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js' });
  await expect(page.getByRole('button', { name: 'Картинки' })).toHaveAttribute('aria-pressed', 'true');
}

test('translated feed covers load near the reader, share a render and preserve the other views', async ({ page, hasTouch }) => {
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
  await feed(page, '<div style="height:calc(200vh + 1000px);grid-column:1/-1"></div>' +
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
  const tiles = page.getByRole('button', { name: 'Плитки' });
  if (hasTouch) await tiles.tap();
  else await tiles.press('Enter');
  await expect(first.getByText('Плитки карт')).toBeVisible();
  await expect(first.getByAltText('Оригинал')).toBeHidden();
  await page.getByRole('button', { name: 'Картинки' }).press('Enter');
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

test('the place of a picture shows neither tiles nor a jump, and the picture opens large', async ({ page }) => {
  let release: () => void;
  const ready = new Promise<void>(resolve => { release = resolve; });
  await page.route(origin + '/render**', async route => {
    await ready;
    await route.fulfill({ headers: { 'Access-Control-Allow-Origin': '*' }, json: {
      success: true, image_path: '/static/generated/full.jpg', preview_image_path: '/static/generated/small.webp',
    } });
  });
  await page.route(origin + '/static/generated/**', route =>
    route.fulfill({ contentType: 'image/svg+xml', body: picture }));
  await feed(page, embedded(code), '');
  const place = page.locator('.hs-deckview');
  await expect(place).toBeVisible();
  await expect(page.getByText('Плитки карт')).toBeHidden();
  const copyTop = () => page.getByRole('button', { name: 'Код' }).evaluate(el => el.getBoundingClientRect().top);
  const top = await copyTop();
  release!();
  await expect(place.locator('img')).toBeVisible();
  await expect(place).not.toHaveClass(/is-waiting/);
  await expect(place).toHaveAttribute('href', origin + '/static/generated/full.jpg');
  expect(Math.abs(await copyTop() - top)).toBeLessThan(1);
});

test('tiles replace the place of a picture that did not come', async ({ page }) => {
  await page.route(origin + '/render**', route => route.fulfill({ status: 503, body: '' }));
  await feed(page, embedded(code) + embedded('не код'), '');
  await expect(page.locator('.hs-deckview')).toHaveCount(0);
  await expect(page.getByText('Плитки карт')).toHaveCount(2);
  await expect(page.getByText('Плитки карт').last()).toBeVisible();
});

test('pictures are ready before the reader opens them from another view', async ({ page }) => {
  const queries: string[] = [];
  await page.route(origin + '/render**', route => {
    queries.push(route.request().url());
    return route.fulfill({ headers: { 'Access-Control-Allow-Origin': '*' }, json: {
      success: true, image_path: '/static/generated/full.jpg', preview_image_path: '/static/generated/small.webp',
    } });
  });
  await page.route(origin + '/static/generated/**', route =>
    route.fulfill({ contentType: 'image/svg+xml', body: picture }));
  // The same choice opens every page, so the tiles are open from the start.
  await page.route('https://decks.test/', route => route.fulfill({ contentType: 'text/html', body: '<!doctype html>' }));
  await page.goto('https://decks.test/');
  await page.evaluate(() => localStorage.setItem('hs-decks-view-v3', 'cards'));
  await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">
    <button class="hs-view-btn" data-view="deckview">Картинки</button>
    <div class="hs-decks-container-server hs-view-deckview"><div class="hs-decks-grid">${embedded(code)}</div></div>`);
  await page.addStyleTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css' });
  await page.addScriptTag({ path: '.artifacts/integration/site/wp-includes/js/jquery/jquery.js' });
  await page.addScriptTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js' });
  await expect(page.getByText('Плитки карт')).toBeVisible();
  const loaded = page.locator('.hs-deckview:not(.is-waiting) img');
  await expect(loaded).toHaveCount(1);
  await expect(loaded).toBeHidden();
  const shown = await page.getByRole('button', { name: 'Картинки' }).evaluate(button => {
    (button as HTMLButtonElement).click();
    const image = document.querySelector<HTMLImageElement>('.hs-deckview img')!;
    return image.complete && image.naturalWidth > 0 && image.getBoundingClientRect().height > 0;
  });
  expect(shown).toBe(true);
  expect(queries).toHaveLength(1);
  expect(await page.evaluate(() => localStorage.getItem('hs-decks-view-v3'))).toBe('deckview');
});

test('a long list prepares only the pictures near the screen', async ({ page }) => {
  const queries = new Set<string>();
  await page.route(origin + '/render**', route => {
    queries.add(route.request().url());
    return route.fulfill({ status: 503, body: '' });
  });
  await page.route('https://decks.test/', route => route.fulfill({ contentType: 'text/html', body: '<!doctype html>' }));
  await page.goto('https://decks.test/');
  await page.evaluate(() => localStorage.setItem('hs-decks-view-v3', 'list'));
  const rows = Array.from({ length: 60 }, (_, index) =>
    `<div style="height:90px" class="deck-card"><button class="copy-code-btn" data-code="AAECAQcAAA${String(index).padStart(2, '0')}">Код</button></div>`);
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <div class="hs-decks-container-server hs-view-list" data-hs-decks-embed>${rows.join('')}</div>`);
  await page.addScriptTag({ path: '.artifacts/integration/site/wp-includes/js/jquery/jquery.js' });
  await page.addScriptTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js' });
  await expect.poll(() => queries.size).toBeGreaterThan(8);
  await page.waitForTimeout(700);
  // 300 px below the screen, not a whole screen.
  expect(queries.size).toBeLessThanOrEqual(Math.ceil((page.viewportSize()!.height + 300) / 90) + 1);
});

test.describe('without scripts', () => {
  test.use({ javaScriptEnabled: false });
  test('the whole card list stays in place of the picture', async ({ page }) => {
    const css = readFileSync('wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css', 'utf8');
    const list = `<div class="deck-image deck-image--cards"><div style="height:1200px"></div><p>Последняя карта</p></div>`;
    await page.setContent(`<style>${css}</style><div class="hs-decks-container-server hs-view-deckview" data-hs-decks-embed>
      <div class="hs-decks-grid">${embedded(code).replace('<div class="deck-image deck-image--cards">Плитки карт</div>', list)}</div></div>`);
    await expect(page.locator('.hs-deckview')).toBeHidden();
    const image = (await page.locator('.deck-image').boundingBox())!;
    expect(image.height).toBeGreaterThan(1200);
    expect((await page.locator('.deck-card').boundingBox())!.height).toBeGreaterThan(image.height);
  });
});
