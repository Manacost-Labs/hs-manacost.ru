import { expect, test } from '@playwright/test';

const mu = 'wordpress/mu-plugins/';

test('a long Cyrillic headline leaves the artwork visible in the small home grid', async ({ page }) => {
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
      .td-big-grid-flex-post { width: 25%; height: 160px; float: left; }
      .td-module-meta-info { padding: 20px; }
      .td-module-title { margin: 8px 0 0; font: 24px/28px sans-serif; }
      .td-post-category { display: inline-block; font: 10px/18px sans-serif; }
    </style>
    <body class="home"><div class="tdc-content-wrap"><div class="vc_row tdc-element-style">
      <div class="tdc-row-divider"></div>
      <div class="td-big-grid-flex td_block_big_grid_flex_1"><div class="td_block_inner">
      ${`<div class="td-big-grid-flex-post"><div class="td-module-container"><div class="td-module-meta-info">
        <a class="td-post-category">Гайды по героям</a>
        <div class="tdb-module-title-wrap"><h3 class="entry-title td-module-title">
          <a>Тир-лист лучших и худших героев Полей сражений с Хронормалиями</a>
        </h3></div>
      </div></div></div>`.repeat(4)}
      </div></div>
    </div></div></body>`);
  await page.addStyleTag({ path: mu + 'hs-page-feeds/home.css' });
  for (const width of [767, 768, 820, 1024, 1100]) {
    await page.setViewportSize({ width, height: 844 });
    const coverage = await page.locator('.td-module-meta-info').first().evaluate(meta =>
      meta.getBoundingClientRect().height / meta.closest('.td-big-grid-flex-post')!.getBoundingClientRect().height);
    expect(coverage).toBeLessThan(0.8);
  }
  await expect(page.locator('.tdc-row-divider')).toBeHidden();
});

test('the current rubric is readable on entry and after rotation without moving the page', async ({ page }) => {
  const rubrics = ['Все', 'Интересные и Фан-колоды', 'Арена', 'Анти-гайды', 'Раздел новичка',
    'Гайды по стратегиям', 'Гайды по героям', 'Прочие статьи и гайды', 'Классический режим', 'Положение класса в мете'];
  await page.setViewportSize({ width: 390, height: 844 });
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <div style="height:600px"></div>
    <nav class="hs-cat"><div class="hs-cat-tabs__scroll">
      ${rubrics.map(label => `<a class="hs-cat-tab" href="#rubric"
        ${label === 'Классический режим' ? 'aria-current="page"' : ''}>${label}</a>`).join('')}
    </div></nav><div data-hs-cat-list style="height:1500px"></div>
    <button class="hs-cat-more__btn" hidden>Показать ещё</button>`);
  await page.addStyleTag({ path: mu + 'hs-manacost-category-archive/category-archive.css' });
  await page.addScriptTag({ path: mu + 'hs-manacost-category-archive/category-archive.js' });
  await expect(page.getByRole('button', { name: 'Показать ещё' })).toBeVisible();
  const active = page.locator('[aria-current]');
  for (const width of [390, 768, 1440, 320]) {
    await page.setViewportSize({ width, height: 844 });
    await expect(active).toBeInViewport({ ratio: 1 });
    expect(await page.evaluate(() => [scrollY, document.documentElement.scrollWidth - innerWidth])).toEqual([0, 0]);
    if (width >= 768) await expect(page.getByRole('link').last()).toBeInViewport({ ratio: 1 });
  }
  await active.focus();
  await page.keyboard.press('Tab');
  await expect(page.getByRole('link').last()).toBeInViewport({ ratio: 1 });
});

test('a mobile archive separates widgets without leaving space for an empty sidebar', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width">
    <div class="hs-cat-body"><main>Статьи</main>
      <aside class="td-main-sidebar"><div class="td-ss-main-sidebar"> </div></aside>
    </div><footer>Подвал</footer>`);
  await page.addStyleTag({ path: mu + 'hs-manacost-category-archive/category-archive.css' });
  const gap = () => page.evaluate(() =>
    document.querySelector('footer')!.getBoundingClientRect().top - document.querySelector('main')!.getBoundingClientRect().bottom);
  expect(await gap()).toEqual(0);
  await page.locator('.td-ss-main-sidebar').evaluate(node => {
    node.innerHTML = '<section style="height:100px">Последние статьи</section>';
  });
  expect(await gap()).toEqual(132);
});

test('the partner masthead leaves room for both menu rows directly below the artwork', async ({ page }) => {
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
      body { margin: 0; --mc-masthead-center: 99px; --mc-wing-height: 128px; }
      .td-header-wrap { position: relative; }
      .td-header-menu-wrap-full { position: absolute; bottom: 0; height: 96px; }
      @media(max-width:1164px) { body { --mc-masthead-center: 74px; --mc-wing-height: 76px; } }
      @media(max-width:1018px) { .td-header-menu-wrap-full { height: 101px; } }
    </style>
    <body class="hs-hdr2"><div id="td-outer-wrap">
      <div class="site-partnership"></div><div class="tdc-header-wrap">
        <div class="td-header-wrap td-header-style-1"><div class="td-header-menu-wrap-full">Меню</div></div>
      </div>
    </div></body>`);
  await page.addStyleTag({ path: mu + 'hs-manacost-site-header/site-header.css' });
  for (const width of [768, 820, 1024, 1100, 1440]) {
    await page.setViewportSize({ width, height: 844 });
    const gap = await page.getByText('Меню').evaluate(menu => {
      const style = getComputedStyle(document.body);
      return menu.getBoundingClientRect().top - parseFloat(style.getPropertyValue('--mc-masthead-center'))
        - parseFloat(style.getPropertyValue('--mc-wing-height')) / 2;
    });
    expect(gap).toBeGreaterThanOrEqual(0);
    expect(gap).toBeLessThanOrEqual(16);
  }
});

test('day heading, category picker and view controls fit the narrow feed', async ({ page }) => {
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <style>body{margin:0 20px}</style>
    <div id="hs-site-feed"><div class="hs-sf-bt hs-sf-bt--feed">
      <h2 tabindex="-1"><span>По дням</span></h2>
      <div class="hs-sf-bt__tools">
        <details class="hs-sf-cats"><summary><span>Гайды по стратегиям Hearthstone</span><svg></svg></summary></details>
        <div class="hs-sf-views"><button aria-label="С описанием"></button><button aria-label="Компактно"></button></div>
      </div>
    </div></div>`);
  await page.addStyleTag({ path: mu + 'hs-manacost-site-feed/feed.css' });
  for (const width of [320, 390, 768, 1440]) {
    await page.setViewportSize({ width, height: 680 });
    const [title, picker, full, compact] = await page.locator('h2,summary,button').evaluateAll(nodes =>
      nodes.map(el => el.getBoundingClientRect().toJSON()));
    expect(title.height).toBeLessThanOrEqual(44);
    expect(title.right).toBeLessThanOrEqual(picker.left);
    expect(picker.right).toBeLessThanOrEqual(full.left);
    expect(compact.right).toBeLessThanOrEqual(width - 20);
  }
  await page.locator('summary').focus();
  await page.keyboard.press('Enter');
  await expect(page.locator('details')).toHaveAttribute('open', '');
});
