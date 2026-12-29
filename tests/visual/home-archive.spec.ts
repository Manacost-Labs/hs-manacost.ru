import { expect, test } from '@playwright/test';

const mu = 'wordpress/mu-plugins/';

test('home sections keep the theme decorations and article sidebars keep their own style', async ({ page }) => {
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
      .td-block-title > span { color: #234567; text-transform: uppercase; }
      .td_block_separator span { border-bottom: 2px solid #123456; }
    </style>
    <body class="home"><div class="tdc-content-wrap">
      ${['Потасовка недели', 'Новости', 'Колоды', 'Аналитика Hearthstone'].map((title, i) =>
        `<div class="td_block_wrap td_block_template_${i === 3 ? 2 : 8}">
          <h3 class="td-block-title"><span>${title}</span></h3>
        </div><div class="td_block_separator"><span></span></div>`).join('')}
    </div></body>`);
  await page.addStyleTag({ path: mu + 'manacost-shared-theme-styles/critical-td-standard-pack-framework-front-style.css' });
  const headings = page.locator('.td-block-title > span');
  const appearance = () => headings.evaluateAll(nodes => nodes.map(node => {
    const title = getComputedStyle(node.parentElement!);
    const label = getComputedStyle(node);
    const line = getComputedStyle(node, '::before');
    const separator = node.closest('.td_block_wrap')!.nextElementSibling!.firstElementChild!;
    return [title.backgroundImage, title.textAlign, label.textTransform, label.color, line.content,
      line.backgroundImage, getComputedStyle(separator).borderBottomColor];
  }));
  const original = await appearance();
  expect(await headings.first().evaluate(node => getComputedStyle(node, '::before').height)).toBe('4px');
  await page.addStyleTag({ path: mu + 'manacost-smart-sidebar.css' });
  await page.addStyleTag({ path: mu + 'manacost-color-scheme/dark.css' });
  for (const theme of ['light', 'dark']) {
    await page.evaluate(value => document.documentElement.dataset.hsTheme = value, theme);
    expect(await appearance()).toEqual(original);
  }
  await page.evaluate(() => {
    document.body.className = 'single-post';
    document.querySelector('.tdc-content-wrap')!.className = 'td-main-sidebar';
  });
  await expect(page.locator('.td-block-title').first()).toHaveCSS('background-image', /linear-gradient/);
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
    await expect.poll(() => page.evaluate(() => innerWidth)).toBe(width);
    const gap = await page.getByText('Меню').evaluate(menu => {
      const style = getComputedStyle(document.body);
      return menu.getBoundingClientRect().top - parseFloat(style.getPropertyValue('--mc-masthead-center'))
        - parseFloat(style.getPropertyValue('--mc-wing-height')) / 2;
    });
    expect(gap).toBeGreaterThanOrEqual(0);
    expect(gap).toBeLessThanOrEqual(16);
    await page.evaluate(() => document.body.classList.add('home'));
    await expect(page.locator('.td-header-wrap')).toHaveCSS('min-height', '270px');
    await page.evaluate(() => document.body.classList.remove('home'));
  }
});

test('the homepage keeps its original banner shadow without changing article placements', async ({ page }) => {
  await page.setContent('<body class="home"><div class="site-partnership"><a class="site-partnership__item">Баннер</a></div>');
  await page.addStyleTag({ path: mu + 'manacost-partner-placements/partner-placements.css' });
  const banner = page.locator('.site-partnership__item');
  await expect(banner).toHaveCSS('box-shadow', /0px 10px 28px/);
  await page.evaluate(() => document.body.classList.remove('home'));
  await expect(banner).toHaveCSS('box-shadow', /0px 2px 8px/);
});

test('day heading, category picker and view controls fit the narrow feed', async ({ page }) => {
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <style>body{margin:0 20px}</style>
    <div id="hs-site-feed"><div class="hs-article-component hs-v-section hs-sf-bt hs-sf-bt--feed">
      <h2 tabindex="-1">По дням</h2>
      <div class="hs-sf-bt__tools">
        <details class="hs-sf-cats"><summary><span>Гайды по стратегиям Hearthstone</span><svg></svg></summary></details>
        <div class="hs-sf-views"><button aria-label="С описанием"></button><button aria-label="Компактно"></button></div>
      </div>
    </div></div>`);
  await page.addStyleTag({ path: mu + 'hs-article-cards/components.css' });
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
