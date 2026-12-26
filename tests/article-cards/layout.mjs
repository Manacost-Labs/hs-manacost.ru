import assert from 'node:assert/strict';
import { readFileSync, mkdirSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

// The WordPress 6.9 constrained-layout rule has the same specificity as our
// base wrappers. Reproduce Blocksy's wide article shell, not a pre-sized div.
const core = `.is-layout-constrained > :where(:not(.alignleft):not(.alignright):not(.alignfull)) {
  max-width: var(--wp--style--global--content-size); margin-left:auto!important; margin-right:auto!important;
}`;
const theme = `body { margin:0; font:16px/1.6 Arial; }
article { --wp--style--global--content-size:740px; --theme-block-width:90%; }
.is-layout-constrained > :where(:not(.alignleft):not(.alignright):not(.alignfull)) { width:var(--theme-block-width); }
.hs-v-author { background:#f7f1e5; }`;
const css = ['manacost-tokens.css', 'components.css', 'card.css'].map(name => readFileSync(`wordpress/mu-plugins/hs-article-cards/${name}`, 'utf8')).join('\n');
const types = ['alert', 'spoiler', 'quote', 'tabs', 'table', 'author', 'divider', 'icon-list', 'steps', 'callout', 'section', 'button'];
const author = '<span class="hs-v-initials" aria-hidden="true">МА</span><div><p class="hs-v-author-name">Автор материала</p><p>Большой разбор Hearthstone: решения, наблюдения и советы для следующей игры.</p><a class="hs-v-social" href="https://example.org/author">Подписаться</a></div>';
const components = types.map(type => `<div class="hs-article-component hs-v-${type}" data-width="full">${type === 'author' ? author : 'Содержимое статьи'}</div>`).join('');
const cards = '<div class="hs-article-card">Отдельная карточка</div><div class="hs-article-cards"><div class="hs-article-card">Карточка подборки</div></div>';
const browser = await launchFixtureBrowser({ headless:true, ...(process.env.PLAYWRIGHT_EXECUTABLE_PATH ? { executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH } : {}) });
const page = await browser.newPage();
mkdirSync('.artifacts/article-cards/screenshots', { recursive:true });
try {
  for (const order of ['plugin-last', 'theme-last']) {
    await page.setContent(`<style>${order === 'plugin-last' ? core + theme + css : css + core + theme}</style><article><div class="entry-content is-layout-constrained"><p id="measure">Обычный абзац статьи</p>${components}${cards}<div class="hs-article-component hs-v-alert" data-width="narrow">Узкий блок</div><div class="hs-article-cards hs-article-cards--width-narrow">Узкая подборка</div><div id="nested" style="max-width:400px"><div class="hs-article-component">Вложенный блок</div></div></div></article>`);
    for (const width of [320,390,480,768,900,1024,1440,1920]) {
      await page.setViewportSize({ width, height:1000 });
      for (const zoom of [1,2]) {
        await page.evaluate(zoom => { document.body.style.zoom = String(zoom); }, zoom);
        const result = await page.evaluate(() => {
          const bounds = element => { const r=element.getBoundingClientRect(); return { x:r.x,width:r.width,right:r.right }; };
          const content = document.querySelector('.entry-content');
          return { measure:bounds(document.querySelector('#measure')), blocks:[...content.querySelectorAll(':scope > .hs-article-component[data-width="full"], :scope > .hs-article-card, :scope > .hs-article-cards:not(.hs-article-cards--width-narrow)')].map(bounds), narrow:[...content.querySelectorAll(':scope > [data-width="narrow"], :scope > .hs-article-cards--width-narrow')].map(bounds), nested:bounds(document.querySelector('#nested .hs-article-component')), parent:bounds(document.querySelector('#nested')), overflow:document.documentElement.scrollWidth > innerWidth + 1 };
        });
        for (const block of result.blocks) {
          assert.ok(Math.abs(block.width-result.measure.width)<1, `${order}, ${width}px, zoom ${zoom}: component ${block.width}px differs from article ${result.measure.width}px`);
          assert.ok(Math.abs(block.x-result.measure.x)<1, 'Component aligns with article text');
        }
        for (const block of result.narrow) assert.ok(block.width <= Math.min(result.measure.width,560*zoom)+1, 'Narrow stays inside article');
        assert.ok(result.nested.width<=result.parent.width+1,'Nested stays inside its own container');
        assert.equal(result.overflow,false,'No page overflow');
      }
      await page.evaluate(()=>{document.body.style.zoom='';});
      if (order==='plugin-last' && [390,1440].includes(width)) {
        await page.locator('.hs-v-author').screenshot({ path:`.artifacts/article-cards/screenshots/width-author-${width}.png` });
      }
    }
  }
  // Newspaper/Classic editor have no constrained layout or global width token.
  await page.setContent(`<style>${css}</style><div style="width:300px">${components}</div>`);
  for (const block of await page.locator('.hs-article-component').all()) assert.ok((await block.boundingBox()).width<=300,'Classic container preserved');
  // A table wider than the phone scrolls inside its frame up to the last column, and no column gets narrower than its longest word.
  await page.setViewportSize({ width:320, height:800 });
  const row = cells => `<tr>${cells.map(cell => `<td>${cell}</td>`).join('')}</tr>`;
  const table = `<table>${row(['Компонент', 'Лучше всего подходит', 'Предупреждение', 'Оформление'])}</table>`;
  await page.setContent(`<style>${css}${readFileSync('wordpress/mu-plugins/manacost-mobile-layout/mobile-layout.css', 'utf8')} table{width:100%;border-collapse:collapse}</style>
    <div class="td-theme-wrap" style="overflow:hidden"><div class="td-post-content" style="padding:0 20px"><div class="hs-table-scroll">${table}</div>
    <div class="hs-article-component hs-v-table"><div class="hs-table-scroll">${table}</div></div><div class="hs-table-scroll"><table>${row(['Да', 'Нет'])}</table></div></div></div>`);
  const frames = await page.evaluate(() => [...document.querySelectorAll('.td-post-content > *')].map(frame => {
    frame.scrollLeft = 1e4;
    const cells = [...frame.querySelectorAll('td')], word = document.createRange();
    word.selectNodeContents(cells.at(-2));
    return { scrolls:frame.scrollLeft > 0, inside:frame.getBoundingClientRect().right <= innerWidth, last:cells.at(-1).getBoundingClientRect().right <= innerWidth, lines:word.getClientRects().length };
  }));
  assert.deepEqual(frames, [true, true, false].map(scrolls => ({ scrolls, inside:true, last:true, lines:1 })), 'Wide tables scroll to the last column with whole words, a table that fits does not');
  // The section title and the button keep their colours under the theme's heavier article rules and the dark colour pass.
  const scheme = name => readFileSync(`wordpress/mu-plugins/manacost-color-scheme/${name}`, 'utf8');
  const article = `<div class="td-theme-wrap"><div class="td-main-content-wrap"><div class="td-post-content tagdiv-type">
    <p id="control" style="color:#222">Обычный абзац</p><h2 class="hs-article-component hs-v-section">Раздел</h2>
    <div class="hs-article-component hs-v-button"><a href="#gold">Золотая <strong>кнопка</strong></a></div>
    <div class="hs-article-component hs-v-button" data-tone="navy"><a href="#navy">Синяя</a></div></div></div></div>`;
  const newspaper = '.td-post-content h2{font-size:27px;line-height:38px;margin:30px 0 20px} .td-post-content a{color:#4db2ec} .tagdiv-type a:hover{text-decoration:underline}';
  const paint = () => page.evaluate(() => {
    const style = selector => getComputedStyle(document.querySelector(selector));
    const button = selector => { const { backgroundColor, backgroundImage, color, textDecorationLine } = style(selector); return [backgroundColor, backgroundImage.includes(backgroundColor), color, textDecorationLine]; };
    return { title: [style('.hs-v-section').fontSize, style('.hs-v-section').color], line: style('.hs-v-section').backgroundImage, gold: button('.hs-v-button:not([data-tone]) a'), navy: button('.hs-v-button[data-tone] a'), bold: style('.hs-v-button strong').color };
  });
  const gold = ['rgb(226, 172, 64)', true, 'rgb(27, 20, 6)', 'none'];
  await page.setContent(`<style>${css}${newspaper}</style>${article}`);
  let seen = await paint();
  assert.deepEqual([seen.title, seen.gold, seen.navy], [['20px', 'rgb(19, 35, 45)'], gold, ['rgb(11, 58, 82)', true, 'rgb(255, 255, 255)', 'none']], 'Light section title and buttons');
  assert.match(seen.line, /rgb\(226, 172, 64\) 56px, rgb\(11, 58, 82\) 56px/);
  await page.locator('.hs-v-button a').first().hover();
  assert.deepEqual((await paint()).gold, ['rgb(236, 187, 85)', true, 'rgb(27, 20, 6)', 'none'], 'Hover brightens the fill without an underline');
  await page.mouse.move(0, 0);
  await page.setContent(`<style>${css}${newspaper}${scheme('dark.css')}</style>${article}`);
  await page.evaluate(() => document.documentElement.setAttribute('data-hs-theme', 'dark'));
  await page.addScriptTag({ content: scheme('toggle.js') });
  assert.ok(await page.locator('#control[data-hs-light-style]').count(), 'The colour pass ran');
  seen = await paint();
  assert.deepEqual([seen.title[1], seen.gold, seen.navy], ['rgb(231, 234, 236)', gold, gold], 'Dark section title is light, both buttons are gold with dark text');
  assert.match(seen.line, /rgba\(255, 255, 255, 0\.16\) 56px/);
  assert.equal(seen.bold, 'rgb(27, 20, 6)', 'Bold text on the button stays dark');
  await page.locator('.hs-v-button a').first().hover();
  assert.deepEqual((await paint()).gold, ['rgb(236, 187, 85)', true, 'rgb(27, 20, 6)', 'none'], 'Dark hover keeps dark text on gold');
  // The dark pass repaints light boxes. A gold button or a chosen item with readable text is not a box: it lost its fill and
  // looked switched off (archetypes «Далее», the current page of a list). An unreadable pair is still repaired.
  await page.setContent(`<style>${scheme('dark.css')} .gold{background:#e2ac40;color:#12384e}
    #own{background:#fff;transition:background 9s}html[data-hs-theme="dark"] #own{background:#0f3b50;color:#fff}</style><div class="td-theme-wrap"><div class="td-main-content-wrap">
    <a class="gold" id="next">Далее</a><button class="gold" id="find">Найти</button><span class="gold" id="page" aria-current="page">1</span>
    <a class="gold" id="faded" style="color:#fff">Белое на золоте</a><div class="gold" id="box">Плашка</div><button id="plain" style="background:#fff;color:#111">Обычная</button>
    <button id="slow" style="background:#fff;color:#0d3c5b;transition:background .15s">Отклик</button><div id="mixed" style="background:color-mix(in srgb,#dd8500 12%,#fff);color:#5a3a00">Смесь</div><div id="own">Свои тёмные цвета</div></div></div>`);
  await page.evaluate(() => document.documentElement.setAttribute('data-hs-theme', 'dark'));
  await page.addScriptTag({ content: scheme('toggle.js') });
  await page.waitForTimeout(300);
  const fills = await page.evaluate(() => Object.fromEntries([...document.querySelectorAll('.td-main-content-wrap > *')].map(node => [node.id, [getComputedStyle(node).backgroundColor, getComputedStyle(node).color]])));
  for (const id of ['next', 'find', 'page']) assert.deepEqual(fills[id], ['rgb(226, 172, 64)', 'rgb(18, 56, 78)'], `The dark pass leaves the control alone: ${id}`);
  for (const id of ['faded', 'box', 'plain', 'slow', 'mixed']) assert.equal(fills[id][0], 'rgb(35, 40, 44)', `The dark pass still repaints: ${id}`);
  assert.equal(fills.own[0], 'rgb(15, 59, 80)', 'A box that is still fading into its own dark colour keeps it');
  // A box with a slow background still answered "white" while its text was being checked, so the text stayed dark on dark.
  for (const id of ['plain', 'slow', 'mixed']) {
    const [r, g, b] = fills[id][1].match(/[\d.]+/g).map(Number);
    assert.ok(Math.min(r, g, b) > 90, `The dark pass lifts the text of a repainted box: ${id} ${fills[id][1]}`);
  }
  console.log('Constrained layout: 12 components, single/group cards, narrow/nested, both stylesheet orders, 8 widths and 200% zoom PASS');
} finally { await browser.close(); }
