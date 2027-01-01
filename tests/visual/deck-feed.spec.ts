import { expect, test, type Page } from '@playwright/test';

test('archetype pagination follows the archive link and updates embedded grids in place', async ({ page, hasTouch }) => {
  const archive = '/deck-archetype/fixture/?hs_mode=volnyj';
  const feed = '/hearthstone-top-decks/';
  const article = '/sample-article/';
  const requests: string[] = [];
  await page.route('**/fixture-deck-filter/', async route => {
    requests.push(route.request().postData() || '');
    await route.fulfill({ json: { success: true, data: { html: 'Сборки второй страницы', pagination: '', total: 17 } } });
  });
  for (const path of [feed, archive, article]) {
    const next = path === feed ? feed + '?hs_page=2' : archive + '&hs_page=2';
    const perPage = path === article ? '1' : '16';
    const start = requests.length;
    await page.route(url => url.pathname === path.split('?')[0], async route => {
      const current = new URL(route.request().url());
      const grid = `<section class="${path === feed ? 'hs-decks-container-server' : 'hs-archetype-page'}">
            <div id="decks-grid" data-server-feed="1" data-per-page="${perPage}"
              ${path === feed ? '' : 'data-mode="volnyj" data-archetype="fixture"'}>Первая страница</div>
            <div id="hs-load-more"><nav class="hs-feed-pagination-server">
              <a class="hs-page-btn" data-page="2" href="${next}">Далее</a>
            </nav></div>
          </section>`;
      const head = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">';
      const body = current.searchParams.has('hs_page')
        ? '<title>Вторая страница архива</title>Сборки второй страницы'
        : path === archive ? `<main class="hs-archetype-template">${grid}</main>` : grid;
      await route.fulfill({ contentType: 'text/html; charset=utf-8', body: head + body });
    });
    await page.goto(path);
    await page.addScriptTag({ path: '.artifacts/integration/site/wp-includes/js/jquery/jquery.js' });
    await page.addScriptTag({ content: 'window.hsDecks = { ajaxurl: "/fixture-deck-filter/" };' });
    await page.addScriptTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/js/hs-deck-picture.js' });
    await page.addScriptTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js' });
    await page.evaluate(() => new Promise<void>(resolve => {
      const { jQuery } = window as Window & { jQuery: (ready: () => void) => void };
      jQuery(() => resolve());
    }));

    const link = page.getByRole('link', { name: 'Далее' });
    if (hasTouch) await link.tap();
    else await link.press('Enter');
    await expect(page.getByText('Сборки второй страницы')).toBeVisible();
    if (path === archive) {
      await expect(page).toHaveTitle('Вторая страница архива');
      await expect(page).toHaveURL(next);
      expect(requests).toHaveLength(start);
    } else {
      expect(new URL(page.url()).pathname).toBe(path);
      await expect(page.locator('#decks-grid')).toHaveText('Сборки второй страницы');
      expect(requests).toHaveLength(start + 1);
      const params = new URLSearchParams(requests[start]);
      expect(params.get('hs_page')).toBe('2');
      expect(params.get('per_page')).toBe(perPage);
      if (path === article) {
        expect(params.get('hs_archetype')).toBe('fixture');
        expect(params.get('hs_mode')).toBe('volnyj');
      }
    }
  }
});

test('archetype pagination keeps all seven pages and both arrows within a narrow article', async ({ page, hasTouch }) => {
  const links = Array.from({ length: 7 }, (_, index) => {
    const n = index + 1;
    return n === 4 ? '<span class="hs-page-btn active" aria-current="page">4</span>'
      : `<a class="hs-page-btn" href="#page-${n}">${n}</a>`;
  }).join('');
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <article style="padding:0 12px"><section class="hs-archetype-page"><div class="hs-decks-container-server">
      <div class="hs-load-more-container"><nav class="hs-feed-pagination hs-feed-pagination-server">
        <a class="hs-page-btn hs-page-step" href="#page-3" aria-label="Previous">‹</a>
        <span class="hs-page-numbers">${links}</span>
        <a class="hs-page-btn hs-page-step" href="#page-5" aria-label="Next">›</a>
      </nav></div>
    </div></section></article>`);
  await page.addStyleTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css' });
  for (const width of [768, 390, 320]) {
    await page.setViewportSize({ width, height: 780 });
    const outside = await page.locator('nav').evaluate(nav => {
      const area = nav.parentElement!.getBoundingClientRect();
      return [...nav.querySelectorAll('a, [aria-current]')].filter(button => {
        const rect = button.getBoundingClientRect();
        return rect.left < area.left - 1 || rect.right > area.right + 1 || rect.width < 24 || rect.height < 24;
      }).map(button => button.textContent);
    });
    expect(outside, `Clipped controls at ${width}px`).toEqual([]);
  }
  for (const [name, hash] of [['Previous', '#page-3'], ['Next', '#page-5']]) {
    const arrow = page.getByRole('link', { name });
    if (hasTouch) await arrow.tap();
    else await arrow.press('Enter');
    await expect.poll(() => new URL(page.url()).hash).toBe(hash);
  }
});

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
                <ul class="deck-list-cards" data-cells="${rows}">${portrait.repeat(rows)}</ul>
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

const cardArt = { contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"><circle cx="20" cy="20" r="20" fill="#163ecc"/></svg>' };
const face = (id: number) => `<a class="deck-list-card-face" href="#card-${id}">
  <span class="deck-list-card-art" data-cost="3">
    <img alt="Карта ${id}" src="https://art.invalid/${id}" data-fallback="https://proxy.invalid/${id}" width="40" height="40">
  </span></a>`;

async function loadDecks(page: Page) {
  await page.addStyleTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css' });
  await page.addScriptTag({ path: '.artifacts/integration/site/wp-includes/js/jquery/jquery.js' });
  await page.addScriptTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/js/hs-deck-picture.js' });
  await page.addScriptTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js' });
  await expect(page.locator('#image-modal')).toBeAttached();
}

test('portraits that failed before the feed script ran still get a retry', async ({ page }) => {
  const retries: string[] = [];
  await page.route('https://art.invalid/**', route =>
    route.request().url().endsWith('/1') ? route.fulfill(cardArt) : route.abort());
  await page.route('https://proxy.invalid/**', route => {
    const path = new URL(route.request().url()).pathname;
    retries.push(path);
    return path === '/2' ? route.fulfill({ status: 404 }) : route.fulfill(cardArt);
  });
  await page.setContent(`<div class="deck-card">${face(0)}${face(1)}${face(2)}</div>`);
  const decoded = (index: number) => page.locator('.deck-list-card-art img').nth(index)
    .evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0);
  expect(await decoded(0)).toBe(false);
  await loadDecks(page);
  await expect.poll(() => decoded(0)).toBe(true);
  await expect(page.getByRole('link', { name: 'Карта 0' })).toBeVisible();
  expect(await decoded(1)).toBe(true);
  const portraits = page.locator('.deck-list-card-art');
  const recovered = await portraits.nth(0).screenshot();
  // Compare the same pixels on devices that round fractional positions differently.
  await portraits.nth(0).locator('..').evaluate(el => { el.style.display = 'none'; });
  const direct = await portraits.nth(1).screenshot();
  expect(recovered.equals(direct), 'A recovered picture should look like a direct hit').toBe(true);
  const missing = page.locator('.deck-list-card-art').nth(2);
  await expect(missing.locator('img')).toBeHidden();
  await expect.poll(() => missing.evaluate(el => getComputedStyle(el, '::after').content)).toContain('3');
  await expect(page.getByRole('link', { name: 'Карта 2' })).toBeVisible();
  expect(retries.sort()).toEqual(['/0', '/2']);
});

function holdResponses() {
  let release!: () => void;
  const hold = new Promise<void>(resolve => { release = resolve; });
  return { hold, release };
}

async function checkPortraitQueue(page: Page) {
  const first = holdResponses();
  const failures = holdResponses();
  const successes = holdResponses();
  const count = 40;
  await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">
    <div class="deck-card"><div id="visible" style="display:grid;grid-template-columns:repeat(6,40px)"></div>
    <div id="row" style="display:grid;grid-template-columns:160px 40px;overflow:auto;width:160px">
      <span>Ещё</span><div id="more"></div>
    </div></div>`);
  await loadDecks(page);
  const requests: string[] = [];
  let current = 0;
  let peak = 0;
  await page.route('https://art.invalid/**', route => route.abort());
  await page.route('https://proxy.invalid/**', async route => {
    // Failed retries also have to free a slot for later pictures.
    const slot = requests.length;
    const fail = slot < 16;
    requests.push(new URL(route.request().url()).pathname);
    peak = Math.max(peak, ++current);
    const gate = slot === 0 ? first : fail ? failures : successes;
    await gate.hold;
    current--;
    return route.fulfill(fail ? { status: 503 } : cardArt);
  });
  await page.locator('#visible').evaluate((el, html) => { el.innerHTML = html; },
    Array.from({ length: count }, (_, n) => face(n)).join(''));
  await page.locator('#more').evaluate((el, html) => { el.innerHTML = html; }, face(count));
  try {
    await expect.poll(() => page.locator('#visible img').evaluateAll((images: HTMLImageElement[]) =>
      images.every(img => img.complete || img.src.startsWith('https://proxy.invalid/')))).toBe(true);
    // Let visibility callbacks finish before releasing the first responses.
    await page.evaluate(() => new Promise<void>(resolve =>
      requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
    const requested = page.locator('#visible img[src^="https://proxy.invalid/"]');
    await expect(requested).toHaveCount(16);
    const queued = page.locator('#visible .deck-list-card-art:has(img[data-fallback])').first();
    // A queued portrait must keep its name and show only the empty frame, without a broken-image icon.
    await expect(queued.locator('..')).toHaveAccessibleName(/^Карта \d+$/);
    const frame = await queued.screenshot();
    const empty = await queued.screenshot({ style: '#visible img {visibility:hidden!important}' });
    expect(frame.equals(empty), 'The browser must not draw a broken portrait').toBe(true);

    // Archetypes can reserve a row's space without revealing its contents.
    const row = page.locator('#visible');
    await row.evaluate(el => {
      el.style.containIntrinsicSize = 'none 320px';
      el.style.contentVisibility = 'hidden';
    });
    first.release();
    await expect(page.locator('#visible .is-broken img')).toHaveCount(1);
    await page.evaluate(() => new Promise<void>(resolve =>
      requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
    await expect(requested).toHaveCount(16);
    await row.evaluate(el => { el.style.removeProperty('content-visibility'); });
    // One finished request should let through exactly one more.
    await expect(requested).toHaveCount(17);
    await expect.poll(() => requests.length).toBe(17);
    // Hide the list in an error handler before the next visibility update.
    await page.locator('#visible').evaluate(el =>
      el.addEventListener('error', () => { el.style.display = 'none'; }, { capture: true, once: true }));
    // Keep the 17th response pending until an error has actually hidden the row.
    failures.release();
    await expect(page.locator('#visible .is-broken img')).toHaveCount(16);
    await expect(page.locator('#visible')).toBeHidden();
  } finally {
    first.release();
    failures.release();
    successes.release();
  }
  await expect.poll(() => page.locator('#visible img').evaluateAll((images: HTMLImageElement[]) =>
    images.filter(img => img.naturalWidth).length)).toBe(1);
  await expect(page.locator('#visible img[src^="https://proxy.invalid/"]')).toHaveCount(17);
  expect(requests).toHaveLength(17);
  await page.locator('#visible').evaluate(el => { el.style.display = 'grid'; });
  await expect.poll(() => page.locator('#visible img').evaluateAll((images: HTMLImageElement[]) =>
    images.filter(img => img.naturalWidth).length)).toBe(count - 16);
  expect(peak).toBeLessThanOrEqual(16);
  expect(requests).toHaveLength(count);
  // Merely touching the clip edge is not enough. Scrolling must work at 200% zoom.
  await page.locator('#row').evaluate(el => {
    el.style.zoom = '2';
    el.scrollLeft = 20;
  });
  await expect.poll(() => page.locator('#more img').evaluate((img: HTMLImageElement) => img.naturalWidth)).toBe(40);
  expect(requests).toHaveLength(count + 1);
}

test('a failed art host cannot send the whole list to PHP at once', async ({ page }) => {
  await checkPortraitQueue(page);
});

test('without IntersectionObserver the same queue and clipping limits apply', async ({ page }) => {
  await page.evaluate(() => Reflect.deleteProperty(window, 'IntersectionObserver'));
  await checkPortraitQueue(page);
});

test('a stale intersection cannot start a retry after hiding or scrolling the row', async ({ page }) => {
  const retries: string[] = [];
  await page.route('https://art.invalid/**', route => route.abort());
  await page.route('https://proxy.invalid/**', route => {
    retries.push(new URL(route.request().url()).pathname);
    return route.fulfill(cardArt);
  });
  await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">
    <div class="deck-card">
      <div id="view">${face(0)}</div>
      <div id="scroll" style="display:grid;grid-template-columns:40px 160px;width:80px;overflow:auto">
        ${face(1)}<span>Дальше</span>
      </div>
    </div>`);
  // Change the layout between the browser's real measurement and its delivery.
  await page.evaluate(() => {
    const view = document.getElementById('view')!;
    const scroll = document.getElementById('scroll')!;
    let changed = false;
    window.IntersectionObserver = class extends IntersectionObserver {
      constructor(notify: IntersectionObserverCallback, options?: IntersectionObserverInit) {
        super((entries, observer) => {
          if (!changed && entries.some(e => e.intersectionRatio > 0 && view.contains(e.target))) {
            changed = true;
            view.hidden = true;
            scroll.scrollLeft = scroll.scrollWidth;
          }
          notify(entries, observer);
        }, options);
      }
    };
  });
  await loadDecks(page);
  await expect(page.locator('#view')).toBeHidden();
  await expect(page.locator('#scroll img')).not.toBeInViewport();
  await page.evaluate(() => new Promise<void>(resolve =>
    requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
  await expect(page.locator('img[src^="https://proxy.invalid/"]')).toHaveCount(0);
  expect(retries).toEqual([]);
  await page.locator('#view').evaluate(el => { el.hidden = false; });
  await expect.poll(() => retries.slice()).toEqual(['/0']);
  await page.locator('#scroll').evaluate(el => { el.scrollLeft = 0; });
  await expect.poll(() => retries.slice()).toEqual(['/0', '/1']);
  await expect.poll(() => page.locator('img').evaluateAll((images: HTMLImageElement[]) =>
    images.filter(img => img.naturalWidth === 40).length)).toBe(2);
});

test('without IntersectionObserver early errors wait for the list and its visible rows', async ({ page }) => {
  const hits: string[] = [];
  await page.route('https://art.invalid/**', route => route.abort());
  await page.route('https://proxy.invalid/**', route => {
    hits.push(new URL(route.request().url()).pathname);
    return route.fulfill(cardArt);
  });
  await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">
    <div class="deck-card" hidden>
      <div id="top">${face(0)}</div><div style="height:200vh"></div>
      <div id="bottom">${face(1)}</div>
    </div>`);
  await page.evaluate(() => Reflect.deleteProperty(window, 'IntersectionObserver'));
  await loadDecks(page);
  await page.evaluate(() => new Promise<void>(resolve =>
    requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
  await expect(page.locator('img[src^="https://proxy.invalid/"]')).toHaveCount(0);
  await page.locator('.deck-card').evaluate(el => { el.hidden = false; });
  const width = (row: string) => page.locator(row + ' img').evaluate((img: HTMLImageElement) => img.naturalWidth);
  await expect.poll(() => width('#top')).toBe(40);
  expect(hits).toEqual(['/0']);
  await page.locator('#bottom a').focus();
  await expect.poll(() => width('#bottom')).toBe(40);
  expect(hits).toEqual(['/0', '/1']);
});

test('one popular card does not occupy all retry slots', async ({ page }) => {
  const rows = face(0).repeat(16) + face(1);
  await page.route('https://art.invalid/**', route => route.abort());
  await page.setContent(`<div class="deck-card" style="display:grid;grid-template-columns:repeat(4,40px)">${rows}</div>`);
  const { hold, release } = holdResponses();
  await page.route('https://proxy.invalid/**', async route => {
    if (route.request().url().endsWith('/0')) await hold;
    return route.fulfill(cardArt);
  });
  try {
    await loadDecks(page);
    await expect.poll(() => page.locator('img[alt="Карта 1"]').evaluate((img: HTMLImageElement) => img.naturalWidth)).toBe(40);
  } finally {
    release();
  }
  await expect.poll(() => page.locator('.deck-list-card-art img').evaluateAll((images: HTMLImageElement[]) =>
    images.every(img => img.naturalWidth === 40))).toBe(true);
});

for (const view of ['deckview', 'cards']) {
  test(`feed keeps every deck and aligns the parts of a row in ${view}`, async ({ page }) => {
    const cards = Array.from({ length: 16 }, (_, index) => {
      const height = index % 2 ? 740 : 480;
      const place = index % 7 ? [1, 18, 473, 2710, 10482][index % 5] : 0;
      const image = `<div class="deck-image deck-feed-preview${index % 4 ? '' : ' is-titled is-parchment'}"><img alt="Колода" width="460" height="${height}"
        src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='460' height='${height}'/%3E"></div>`;
      return `<div class="deck-card deck-card--legend">
        <div class="deck-header">
          ${place ? `<span class="legend-place legend-place--d${String(place).length}"><b>${place}</b></span>` : '<span class="legend-place legend-place--none"></span>'}
          <div class="legend-about"><p class="legend-caption">${place ? 'место в Легенде, ' : ''}Стандарт</p>
            <h3 class="deck-title"><a href="#deck">${index % 2 ? 'Рыцарь смерти с предсмертными хрипами' : 'Маг'}</a></h3>
            <p class="legend-who"><span class="legend-person"><a class="legend-channel" href="#channel"><svg width="20" height="20"></svg></a><a class="legend-player" href="#player">Стример</a></span><time>вчера, 21:06</time></p></div>
        </div>
        ${image}
        <div class="legend-foot">
          ${index % 2 ? '<dl class="legend-stats"><div><dt>Винрейт</dt><dd class="winrate-good">58,3%</dd></div><div><dt>Игры</dt><dd>1 204</dd></div><div><dt>Пыль</dt><dd>12 480</dd></div></dl>' : ''}
          <div class="deck-actions"><button class="copy-code-btn">Копировать код</button></div>
          ${index % 3 ? '<div class="legend-links"><a href="#archetype">Подробнее об архетипе</a></div>' : ''}
        </div>
        ${index % 3 ? pictures(12 + index % 4) : ''}
        <div class="deck-list-row">Список</div>
      </div>`;
    });
    await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
      <body class="hs-decks-feed"><div class="hs-decks-container hs-decks-container-server hs-view-${view}">
        <div class="hs-decks-grid" data-server-feed="1">${cards.join('')}</div>
      </div></body>`);
    await page.addStyleTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css' });
    await page.addStyleTag({ path: 'wordpress/mu-plugins/hs-card-tile/tile.css' });
    const grid = page.locator('.hs-decks-grid');
    for (const width of [1440, 1081, 1024, 768, 540, 390, 320]) {
      await page.setViewportSize({ width, height: 900 });
      const layout = await grid.evaluate((el, tiles) => {
        const rows = new Map<number, number[][]>();
        for (const card of el.children) {
          const box = card.getBoundingClientRect();
          const button = card.querySelector('button')!.getBoundingClientRect();
          const head = card.querySelector('.deck-header')!.getBoundingClientRect();
          const foot = card.querySelector('.legend-foot')!.getBoundingClientRect();
          const place = card.querySelector('.legend-place b');
          if (place && place.getBoundingClientRect().width > place.parentElement!.offsetWidth) throw new Error('Digits wider than the medal');
          const row = rows.get(box.top) || [];
          // In «Плитки» the result and the button are above the cards; a deck without a card list keeps them under its picture.
          const above = tiles && card.querySelector('.deck-image--cards');
          if (above && Math.abs(foot.top - head.bottom) > 1) throw new Error('Copy button below the cards');
          row.push([Math.round(box.bottom), Math.round(head.bottom), ...(tiles ? [] : [Math.round(foot.top)])]);
          rows.set(box.top, row);
          if (!button.width || button.bottom > box.bottom || button.left < box.left || button.right > box.right) {
            throw new Error('Copy button outside the deck');
          }
        }
        return { rows: [...rows.values()], overflow: el.scrollWidth - el.clientWidth };
      }, view === 'cards');
      expect(layout.overflow, String(width)).toBeLessThanOrEqual(1);
      expect(layout.rows.flat()).toHaveLength(16);
      if (width >= 1024) expect(layout.rows.every(row => row.length >= 2), String(width)).toBe(true);
      for (const row of layout.rows) {
        for (const item of row) expect(item, String(width)).toEqual(row[0]);
      }
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await grid.evaluate(el => {
      while (el.children.length > 4) el.lastElementChild!.remove();
    });
    const tops = () => grid.locator(':scope > .deck-card').evaluateAll(items => items.map(el => el.getBoundingClientRect().top));
    const [first, second, third, fourth] = await tops();
    expect([first, third]).toEqual([second, fourth]);
    expect(third).toBeGreaterThan(first);
    await grid.evaluate(el => el.children[1].insertAdjacentHTML('afterend',
      '<article class="deck-card hs-decks-ad-card">Реклама</article>'));
    const [a, b, ad, c, d] = await tops();
    expect([a, b, c]).toEqual([ad, ad, d]);
    expect(c).toBeGreaterThan(ad);

    // Engines that understand :has() can still ignore the nested part of a style rule.
    // Reproduce that parser result without changing which media queries match.
    await page.evaluate(() => {
      function dropNesting(rules: CSSRuleList) {
        for (const rule of Array.from(rules)) {
          if (rule instanceof CSSStyleRule) {
            while (rule.cssRules?.length) rule.deleteRule(0);
          } else if (rule instanceof CSSSupportsRule || rule instanceof CSSMediaRule) {
            dropNesting(rule.cssRules);
          }
        }
      }
      for (const sheet of Array.from(document.styleSheets)) dropNesting(sheet.cssRules);
    });
    for (const size of [16, 4]) {
      const layout = await grid.evaluate((el, html) => {
        el.innerHTML = html;
        const rows = new Map<number, number>();
        let bottom = 0;
        let gap = Infinity;
        for (const card of el.children) {
          const box = card.getBoundingClientRect();
          if (rows.size && !rows.has(box.top)) gap = Math.min(gap, box.top - bottom);
          rows.set(box.top, (rows.get(box.top) || 0) + 1);
          bottom = Math.max(bottom, box.bottom);
        }
        return { rowSizes: [...rows.values()], gap };
      }, cards.slice(0, size).join(''));
      expect.soft(layout.rowSizes).toEqual(size === 16 ? [3, 3, 3, 3, 2, 2] : [2, 2]);
      expect.soft(layout.gap).toBeGreaterThan(0);
    }
  });
}

test('a deck feed partner banner has neither a plate nor a frame', async ({ page }) => {
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <div class="tdc-content-wrap">
      <a href="#partner"><img class="hs-img-full" alt="Партнёр" width="729" height="90"></a>
      <div class="hs-decks-container-server"></div>
    </div>
    <article><img class="hs-img-full" alt="В статье"></article>`);
  await page.addStyleTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css' });
  await page.addStyleTag({ path: 'wordpress/mu-plugins/hs-article-image-frame/frame.css' });
  await expect(page.getByRole('link')).toHaveCSS('box-shadow', 'none');
  await expect(page.getByRole('link')).toHaveCSS('background-color', 'rgba(0, 0, 0, 0)');
  await expect(page.getByAltText('Партнёр')).toHaveCSS('box-shadow', 'none');
  await expect(page.getByAltText('В статье')).not.toHaveCSS('box-shadow', 'none');
});

test('the four modes of the feed stay inside the filter frame on every phone', async ({ page }) => {
  const mode = (slug: string, name: string) => `<label class="hs-chip"><input type="radio" name="hs_mode" value="${slug}">
    <span class="hs-chip-body" data-hs-mode="${slug}">${name}</span></label>`;
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <body style="margin:0"><div class="hs-decks-container hs-decks-container-server">
      <form class="hs-decks-filters hs-decks-filters-server" id="hs-decks-filter-form"><div class="hs-filters-panel"><div class="hs-filters-bar">
        <div class="hs-filter-chips hs-filter-chips--modes hs-tools"><div class="hs-chip-row" data-hs-modes>
          ${mode('', 'Все')}${mode('standart', 'Стандарт')}${mode('volnyj', 'Вольный')}${mode('tavern', 'Потасовка')}
        </div></div></div></div></form></div></body>`);
  await page.addStyleTag({ path: 'wordpress/mu-plugins/hs-soft-nav/tools.css' });
  await page.addStyleTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css' });
  for (const width of [320, 359, 360, 375, 389, 390, 414]) {
    await page.setViewportSize({ width, height: 700 });
    const outside = await page.locator('.hs-filters-panel').evaluate(panel => {
      const frame = panel.getBoundingClientRect();
      return Array.from(panel.querySelectorAll('.hs-chip-body')).filter(chip => {
        const text = document.createRange();
        text.selectNodeContents(chip);
        const box = text.getBoundingClientRect();
        return !box.width || box.left < frame.left || box.right > frame.right;
      }).map(chip => chip.textContent);
    });
    expect(outside, String(width)).toEqual([]);
  }
});

test('a tap on the icon or on a name of the card opens its own link', async ({ page }) => {
  const person = (id: string, name: string) => `<span class="legend-person"><a class="legend-channel" href="#channel-${id}"><svg class="deck-twitch-icon" width="14" height="14"></svg></a>
    <a class="legend-player" href="#player-${id}">${name}</a></span>`;
  const card = (who: string) => `<div class="deck-card deck-card--legend"><div class="deck-header"><span class="legend-place legend-place--d2"><b>18</b></span>
    <div class="legend-about"><p class="legend-caption">место в Легенде</p><h3 class="deck-title"><a href="#deck">Маг</a></h3><p class="legend-who">${who}<time>вчера, 21:06</time></p></div></div></div>`;
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><body style="margin:0">
    <div class="hs-decks-container hs-decks-container-server hs-view-deckview"><div class="hs-decks-grid" data-server-feed="1">
      ${card(person('a', 'VeryLongNicknameOfPlayer'))}${card(person('b', 'FirstStreamer') + person('c', 'SecondPlayerName'))}
    </div></div></body>`);
  await page.addStyleTag({ path: 'wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css' });
  for (const width of [320, 360, 390, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    const wrong = await page.locator('.legend-who a').evaluateAll(links => links.flatMap(link => {
      const target = link.querySelector('svg') || link;
      const text = document.createRange();
      text.selectNodeContents(target);
      const box = target === link ? text.getBoundingClientRect() : target.getBoundingClientRect();
      return [box.top + 1, (box.top + box.bottom) / 2, box.bottom - 1]
        .map(y => document.elementFromPoint(box.left + 3, y)?.closest('a')?.getAttribute('href'))
        .filter(href => href !== link.getAttribute('href')).map(href => `${link.getAttribute('href')} opens ${href}`);
    }));
    expect(wrong, String(width)).toEqual([]);
  }
});

const filteredFeed = '/hearthstone-top-decks/mag/?hs_tags=aggro,control&hs_tags_mode=all&hs_page=3';

async function openFilteredFeed(page: Page, address = filteredFeed) {
  await page.route(url => url.pathname === '/hearthstone-top-decks/mag/', route => route.fulfill({
    contentType: 'text/html; charset=utf-8',
    body: `<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
      <form id="hs-decks-filter-form">
        <input type="hidden" name="hs_tags" id="hs-tags-value" value="aggro,control">
        <input type="hidden" name="hs_tags_mode" id="hs-tags-mode-value" value="all">
        <input type="hidden" id="hs-page" value="3">
        <label><input type="radio" name="hs_class" value="mag" checked>Маг</label>
        <label><input type="radio" name="hs_class" value="druid">Друид</label>
        <div id="hs-advanced-filters">
          <button type="button" class="tag-filter-btn hs-style-chip active" data-tag="aggro">Агро</button>
          <button type="button" class="tag-filter-btn active" data-tag="control">Контроль</button>
          <label id="tags-logic-label"><input type="checkbox" id="tags-all-checkbox" checked>Все теги</label>
        </div>
        <div id="hs-active-filters"></div>
      </form>
      <div id="decks-grid" data-server-feed="1">Колоды мага</div>
      <div id="hs-load-more"><nav class="hs-feed-pagination-server">
        <a class="hs-page-btn" data-page="4" href="?hs_page=4">Далее</a>
      </nav></div>`,
  }));
  await page.goto(address);
  await page.addScriptTag({ content: 'window.hsDecks = { ajaxurl: "/fixture-deck-filter/" };' });
  await loadDecks(page);
}

test('deck filters keep results and URL on failure and let the reader retry', async ({ page }) => {
  const failures = [
    { status: 503, body: 'Unavailable' },
    { json: { success: false } },
    { contentType: 'application/json', body: '{' },
    { json: { success: true, data: {} } },
  ];
  await page.route('**/fixture-deck-filter/', route => route.fulfill(failures.shift() ?? {
    json: { success: true, data: { html: 'Колоды друида', pagination: '', total: 1 } },
  }));
  await openFilteredFeed(page);
  await page.getByLabel('Друид').check();
  for (let attempt = 0; attempt < 4; attempt++) {
    await expect(page.getByRole('status')).toContainText('Не удалось');
    await expect(page).toHaveURL(filteredFeed);
    await expect(page.locator('#decks-grid')).toHaveText('Колоды мага');
    await expect(page.getByLabel('Друид')).toBeChecked();
    await page.getByRole('button', { name: 'Повторить' }).press('Enter');
  }
  await expect(page.locator('#decks-grid')).toHaveText('Колоды друида');
  await expect(page).toHaveURL(/\/hearthstone-top-decks\/druid\//);
  await expect(page.getByRole('button', { name: 'Повторить' })).toBeHidden();
});

test('deck filters restore tags, logic and page when going back and forward', async ({ page }) => {
  await page.route('**/fixture-deck-filter/', route => {
    const params = new URLSearchParams(route.request().postData() || '');
    const html = ['hs_tags', 'hs_tags_mode', 'hs_page'].map(key => params.get(key)).join(' ');
    return route.fulfill({ json: { success: true, data: { html, pagination: '', total: 1 } } });
  });
  await openFilteredFeed(page);
  const grid = page.locator('#decks-grid');
  await page.getByRole('link', { name: 'Далее' }).click();
  await expect(grid).toHaveText('aggro,control all 4');
  await page.getByRole('button', { name: 'Контроль', exact: true }).click();
  await expect(grid).toHaveText('aggro any 1');
  await page.goBack();
  await expect(grid).toHaveText('aggro,control all 3');
  await expect(page).toHaveURL(filteredFeed);
  await expect(page.getByLabel('Все теги')).toBeChecked();
  await expect(page.getByRole('button', { name: 'Контроль', exact: true })).toHaveAttribute('aria-pressed', 'true');
  await page.goForward();
  await expect(grid).toHaveText('aggro any 1');
  await expect(page.locator('#tags-all-checkbox')).not.toBeChecked();
  await expect(page.getByRole('button', { name: 'Контроль', exact: true })).toHaveAttribute('aria-pressed', 'false');
});

test('deck copy toast follows clipboard success and keeps the demo independent', async ({ page }) => {
  await page.route('**/fixture-copy/', route => route.fulfill({ contentType: 'text/html', body: '<meta charset="utf-8">' }));
  await page.goto('/fixture-copy/');
  await page.setContent(`<div class="deck-code-field">
    <input class="deck-code-input" value="AAECA">
    <button class="copy-code-btn" data-code="AAECA">Копировать</button>
    <button class="copy-code-btn" data-code="">Пустой код</button>
    <button class="hs-ad-trial__copy">Пример</button>
    <div class="hs-ad--toast" role="status" hidden>Код колоды скопирован.</div>
  </div>`);
  await page.addScriptTag({ content: 'window.hsAdSlots = {url: "/fixture/", action: "view"};' });
  await page.addScriptTag({ path: 'wordpress/mu-plugins/hs-manacost-ad-slots/public.js' });
  await loadDecks(page);
  await page.evaluate(() => {
    Object.defineProperty(navigator, 'clipboard', { value: { writeText: () => Promise.reject(new Error('Denied')) } });
    document.execCommand = () => false;
  });
  expect(await page.evaluate(() => window.isSecureContext)).toBe(true);
  const button = page.getByRole('button', { name: 'Копировать' });
  const toast = page.locator('.hs-ad--toast');
  await button.click();
  await expect(page.getByRole('textbox')).toBeFocused();
  await expect(toast).toBeHidden();
  await page.evaluate(() => { document.execCommand = () => true; });
  await button.click();
  await expect(toast).toBeVisible();
  await page.getByRole('button', { name: 'Пустой код' }).click();
  await expect(toast).toBeHidden();
  await page.getByRole('button', { name: 'Пример' }).click();
  await expect(toast).toBeVisible();
});

test('deck filters ignore a superseded request and report a timeout for the latest one', async ({ page }) => {
  const endpoint = '**/fixture-deck-filter/';
  await page.route(endpoint, () => { /* Keep both requests in flight until the browser cancels them. */ });
  await openFilteredFeed(page);
  await page.clock.install();
  const first = page.waitForRequest(endpoint);
  await page.getByLabel('Друид').check();
  await first;
  const second = page.waitForRequest(endpoint);
  await page.getByLabel('Маг').check();
  await second;
  await expect(page.getByRole('status')).toBeEmpty();
  await expect(page).toHaveURL(filteredFeed);
  await page.clock.fastForward(16000);
  await expect(page.getByRole('status')).toContainText('Не удалось');
  await expect(page.locator('#decks-grid')).toHaveText('Колоды мага');
  await expect(page.locator('#decks-grid')).not.toHaveAttribute('aria-busy', 'true');
  await expect(page).toHaveURL(filteredFeed);
});

test('deck pagination retries a failed history traversal without adding another entry', async ({ page }) => {
  let fail = true;
  await page.route('**/fixture-deck-filter/', route => {
    const pageNumber = new URLSearchParams(route.request().postData() || '').get('hs_page');
    return route.fulfill(fail ? { status: 503 } : {
      json: { success: true, data: { html: 'Страница ' + pageNumber, pagination: '', total: 45 } },
    });
  });
  await openFilteredFeed(page);
  const grid = page.locator('#decks-grid');
  await grid.evaluate(el => { el.style.minHeight = '300vh'; });
  await page.getByRole('link', { name: 'Далее' }).click();
  const retry = page.getByRole('button', { name: 'Повторить' });
  await expect(retry).toBeInViewport();
  await expect(page).toHaveURL(filteredFeed);
  fail = false;
  await retry.click();
  await expect(grid).toHaveText('Страница 4');
  const next = page.url();
  await page.addScriptTag({ path: 'wordpress/mu-plugins/hs-smooth-loading/failed.js' });
  fail = true;
  await page.goBack();
  await expect(page.getByRole('status')).toContainText('прежние результаты');
  await expect(grid).toHaveText('Страница 4');
  await expect(page).toHaveURL(filteredFeed);
  fail = false;
  await page.getByRole('button', { name: 'Повторить' }).click();
  await expect(grid).toHaveText('Страница 3');
  await page.goForward();
  await expect(page).toHaveURL(next);
  await expect(grid).toHaveText('Страница 4');
});

test('removing tags clears legacy array arguments from the retry and successful URLs', async ({ page }) => {
  let fail = true;
  await page.route('**/fixture-deck-filter/', route => route.fulfill(fail ? { status: 503 } : {
    json: { success: true, data: { html: 'Все колоды', pagination: '', total: 45 } },
  }));
  await openFilteredFeed(page, '/hearthstone-top-decks/mag/?hs_tags[]=aggro&hs_tags[1]=control&from=menu');
  await page.addScriptTag({ path: 'wordpress/mu-plugins/hs-smooth-loading/failed.js' });
  await page.getByRole('button', { name: 'Контроль', exact: true }).click();
  const link = page.getByRole('link', { name: 'Повторить' });
  await expect(link).toBeVisible();
  const retryUrl = new URL(await link.evaluate((a: HTMLAnchorElement) => a.href));
  expect(retryUrl.searchParams.get('hs_tags')).toBe('aggro');
  expect([...retryUrl.searchParams.keys()].filter(k => k.startsWith('hs_tags['))).toEqual([]);
  fail = false;
  await page.getByRole('button', { name: 'Агро', exact: true }).click();
  await expect(page.locator('#decks-grid')).toHaveText('Все колоды');
  expect([...new URL(page.url()).searchParams.keys()].filter(k => /^hs_tags(?:\[|$)/.test(k))).toEqual([]);
  expect(new URL(page.url()).searchParams.get('from')).toBe('menu');
});
