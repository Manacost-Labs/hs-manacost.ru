import { expect, test } from '@playwright/test';

const rows = 15;
const portrait = '<li class="deck-list-card"><a class="deck-list-card-face hs-card-tooltip" href="#card">Карта</a></li>';
const tile = '<li class="hs-card-tooltip"><a class="hs-alg-tile" href="#card">Карта</a></li>';
const pictures = (count: number) => `<div class="deck-image deck-image--cards" data-tile-rows="${count}">
  <ul class="hs-alg-tiles hs-arch-tiles">${tile.repeat(count)}</ul></div>`;

for (const view of ['list', 'cards']) {
  test(`only the phone feed defers offscreen ${view} without moving the ad`, async ({ page, hasTouch }) => {
    await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
      <body class="hs-decks-feed"><div style="height:600vh"></div>
        <div class="hs-decks-container-server hs-view-${view}">
          <div class="hs-decks-grid" data-server-feed="1">
            <div class="deck-card">${pictures(1)}</div>
            <div class="deck-card">
              ${pictures(rows)}
              <div class="deck-list-row">
                <ul class="deck-list-cards">${portrait.repeat(rows)}</ul>
              </div>
            </div>
            <div class="deck-card hs-decks-ad-card">Реклама</div>
          </div>
        </div></body>`);
    await page.addStyleTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css' });
    await page.addStyleTag({ path: 'wordpress/mu-plugins/hs-card-tile/tile.css' });
    await page.addStyleTag({ path: 'wordpress/plugins/hs-tooltip/assets/hs-tooltip.css' });

    const list = page.locator(view === 'list' ? '.deck-list-cards' : '.hs-alg-tiles').last();
    const rendered = () => list.evaluate(el => el.firstElementChild!.checkVisibility({ contentVisibilityAuto: true }));
    const layout = () => list.evaluate(el => ({
      height: el.clientHeight,
      ad: document.querySelector<HTMLElement>('.hs-decks-ad-card')!.offsetTop,
      page: document.documentElement.scrollHeight,
    }));
    await expect.poll(rendered).toBe(!hasTouch);
    if (view === 'cards') await expect(page.locator('.hs-alg-tiles').first()).toHaveCSS('content-visibility', 'visible');
    const before = await layout();
    await page.evaluate(() => scrollTo(0, document.documentElement.scrollHeight));
    await expect.poll(rendered).toBe(true);
    expect(await layout()).toEqual(before);

    const last = list.getByRole('link').last();
    await last.focus();
    await expect(last).toBeInViewport();
    await expect(list).toHaveCSS('content-visibility', 'visible');

    await last.blur();
    await page.evaluate(() => {
      scrollTo(0, 0);
      document.body.classList.remove('hs-decks-feed');
    });
    await expect(list).toHaveCSS('content-visibility', 'visible');
    await page.setViewportSize({ width: hasTouch ? 768 : 390, height: 844 });
    await page.evaluate(() => document.body.classList.add('hs-decks-feed'));
    await expect(list).toHaveCSS('content-visibility', 'visible');

    if (view === 'cards' && hasTouch) {
      // Older cached markup has no row count. The browser must measure it normally.
      await page.locator('.deck-image--cards').last().evaluate(el => el.removeAttribute('data-tile-rows'));
      await page.setViewportSize({ width: 390, height: 844 });
      await expect(list).toHaveCSS('content-visibility', 'visible');
    }
  });
}
