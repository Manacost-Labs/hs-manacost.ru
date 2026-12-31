import { expect, test, type Locator } from '@playwright/test';
import { readFileSync } from 'node:fs';

const mu = 'wordpress/mu-plugins/';
const styles = [
  'manacost-color-scheme/dark', 'hs-bg-games/games', 'hs-matchups/matchups', 'hs-card-library/library',
  'hs-arena-card-tiers/card-tiers', 'hs-arena-class-tiers/tiers', 'hs-arena-legendaries/legendaries',
  'hs-bg-strategies/strategies', 'hs-expansions/expansions', 'hs-expansions/patches', 'hs-soft-nav/tools',
].map(sheet => readFileSync(mu + sheet + '.css', 'utf8')).join('\n');

async function appearance(control: Locator) {
  return control.evaluate(element => {
    const s = getComputedStyle(element);
    return { fill: s.backgroundColor, text: s.color, accent: s.boxShadow, radius: s.borderRadius };
  });
}

test('All hero columns fit beside the label on a tablet', async ({ page }) => {
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <style>${styles}</style>
    <main id="hs-bg-games" style="max-width:740px;margin:auto">
      <nav class="hs-bgg-filters"><div class="hs-bgg-filter hs-bgg-filter--hero">
        <span class="hs-bgg-filter__label">Герой</span>
        <details class="hs-bgg-drop"><summary class="hs-bgg-drop__toggle">Все герои</summary>
          <ul class="hs-bgg-drop__list">
            ${['К’Тун', 'Дорнозму Освобожденный', 'Клонист Зерек'].map(hero =>
              `<li><a class="hs-bgg-opt" href="#"><span class="hs-bgg-opt__name">${hero}</span></a></li>`).join('')}
          </ul>
        </details>
      </div></nav>
    </main>`);
  await page.getByText('Все герои').press('Enter');
  for (const width of [320, 768, 1018, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    const bounds = await page.getByRole('navigation').boundingBox();
    const list = await page.getByRole('list').boundingBox();
    expect.soft(list!.x + list!.width, `${width}px`).toBeLessThanOrEqual(bounds!.x + bounds!.width);
  }
});

for (const theme of ['light', 'dark']) {
  test(`Filters, toggles and the current page match the game mode in ${theme} mode`, async ({ page, hasTouch }) => {
    await page.setContent(`<!doctype html><html data-hs-theme="${theme}" lang="ru">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <style>${styles}</style>
      <div class="td-theme-wrap"><main>
        <div class="hs-tools"><div data-hs-modes><button data-hs-mode="bg" aria-current="true">Поля сражений</button></div></div>
        <div id="hs-bg-games">
          <nav class="hs-bgg-filters">
            <details class="hs-bgg-types"><summary>Тип существ · Все типы</summary><a href="?type=pirate">Пираты</a></details>
            <div class="hs-bgg-filter hs-bgg-rating"><ul class="hs-bgg-filter__options">
              <li><a class="hs-bgg-opt is-current" aria-current="true" href="?">Любой</a></li>
              <li><a class="hs-bgg-opt" href="?rating=5000">5 000+</a></li>
            </ul></div>
          </nav>
          <nav class="hs-bgg-pager"><ul><li><a href="?page=1">1</a></li><li><span aria-current="page">2</span></li></ul></nav>
          <div class="hs-bgg-badges"><ul><li class="hs-bgg-badge hs-bgg-badge--link"><a href="?type=beast">Звери</a></li></ul></div>
          <div class="hs-bgg-card__foot"><a class="hs-bgg-button" href="#game">Путь к столу</a></div>
        </div>
        <div id="hs-matchups"><div class="hs-bar"><nav data-hs-swap-nav="rank"><strong>Ранг</strong><ul><li><a href="?rank=legend" aria-current="page">Легенда</a></li></ul></nav></div></div>
        <div id="hs-card-library"><nav class="hscl-pages"><ul><li><span aria-current="page">3</span></li></ul></nav></div>
        <div id="hs-arena-card-tiers"><fieldset class="hs-ctl-seg" data-field="cards"><legend>Карты</legend>
          <label><input type="radio" name="cards" checked><span>Все</span></label>
          <label><input type="radio" name="cards"><span>Классовые</span></label>
        </fieldset></div>
        <div id="hs-arena-class-tiers"><div class="hs-act-switch"><button aria-pressed="true">Процент побед</button></div></div>
        <div id="hs-arena-legendaries"><span class="hs-alg-order"><button aria-pressed="true">По убыванию</button></span></div>
        <div id="hs-bg-catalog"><div id="browse"><div class="topline">
          <div class="switch"><button aria-pressed="true">HSReplay</button></div>
          <div id="tiers"><button data-option="tier-S" aria-pressed="true">Тир S</button></div>
          <div id="options"><div class="foot"><button data-done>Готово</button></div></div>
        </div></div></div>
        <div id="hs-expansions"><div class="hs-tools" id="hs-patches">
          <nav class="hs-exp-years"><ul><li><a href="#year-2026" aria-current="true">2026</a></li></ul></nav>
          <div class="hp-versions"><button aria-pressed="false">Обычная</button><button aria-pressed="true">Золотая</button></div>
        </div></div>
      </main></div></html>`);
    await page.addScriptTag({ path: mu + 'manacost-color-scheme/toggle.js' });

    const mode = page.getByRole('button', { name: 'Поля сражений' });
    const selected = await appearance(mode);
    expect(selected.accent).not.toBe('none');
    for (const name of ['Любой', '2', 'Легенда', '3', 'HSReplay', 'Тир S', '2026', 'Золотая', 'Процент побед', 'По убыванию']) {
      const current = page.getByText(name, { exact: true });
      expect.soft(await appearance(current), name).toEqual(selected);
      expect.soft((await current.boundingBox())!.height, name).toBeGreaterThanOrEqual(44);
    }
    const next = await appearance(page.getByText('5 000+'));
    expect.soft(next.radius).toBe(selected.radius);
    expect.soft(next.fill).not.toBe(selected.fill);
    expect((await page.getByText('Звери').boundingBox())!.height).toBeGreaterThanOrEqual(44);
    const primary = await appearance(page.getByText('Путь к столу'));
    expect(await appearance(page.getByText('Готово'))).toEqual(primary);
    expect(primary.fill).not.toBe(selected.fill);

    const summary = page.getByText('Тип существ · Все типы');
    await mode.focus();
    await page.keyboard.press('Tab');
    await expect(summary).toBeFocused();
    const arrow = () => summary.evaluate(el => getComputedStyle(el, '::after').transform);
    const closed = await arrow();
    expect(closed).not.toBe('none');
    await page.keyboard.press('Enter');
    await expect(page.getByRole('link', { name: 'Пираты' })).toBeVisible();
    await expect.poll(arrow).not.toBe(closed);
    await page.keyboard.press('Space');
    await expect(page.getByRole('link', { name: 'Пираты' })).toBeHidden();

    const classCards = page.getByRole('radio', { name: 'Классовые' });
    if (hasTouch) await classCards.tap();
    else await page.getByRole('radio', { name: 'Все' }).press('ArrowRight');
    await expect(classCards).toBeChecked();
    expect(await appearance(page.getByText('Классовые'))).toEqual(selected);
    expect((await appearance(page.getByText('Все', { exact: true }))).fill).not.toBe(selected.fill);
  });
}

const navyStyles = ['hs-arena-class-tiers/tiers', 'hs-archetypes/archetypes', 'hs-bg-heroes/heroes', 'hs-bg-timewarp/timewarp', 'hs-meta/meta', 'hs-matchups/matchups']
  .map(sheet => readFileSync(mu + sheet + '.css', 'utf8')).join('\n');

for (const theme of ['light', 'dark']) {
  test(`The focus ring stands out on navy in ${theme} mode`, async ({ page }) => {
    const nav = '<div class="hs-bar"><nav data-hs-swap-nav="class"><ul><li><a href="#" aria-current="page">Маг</a></li></ul></nav></div>';
    const head = (name: string, tag: string) => `<table class="${name}"><thead><tr><th scope="col" aria-sort="descending">${tag}</th></tr></thead></table>`;
    await page.setContent(`<!doctype html><html data-hs-theme="${theme}" lang="ru">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <style>${navyStyles}${styles}</style>
      <div class="td-theme-wrap">
        <main id="hs-bg-heroes" class="hs-tools">${head('hs-bgh-table', '<button>Топ-4</button>')}</main>
        <main id="hs-bg-timewarp" class="hs-tools">${head('hs-bgt-table', '<button>Игр</button>')}</main>
        <main id="hs-arena-class-tiers" class="hs-tools"><div class="hs-act-head"><button>7+</button></div></main>
        <main id="hs-arena-card-tiers" class="hs-tools">${head('hs-ctl-table', '<a href="#">Винрейт</a>')}</main>
        <main id="hs-archetypes" class="hs-arch--list">
          <nav class="hs-arch-classes"><ul><li><a href="#" aria-current="page">Маг</a></li></ul></nav>
          <nav class="hs-arch-switch"><ul><li><a href="#" aria-current="page">Легенда</a></li></ul></nav>
          ${head('hs-arch-table', '<a href="#">Игр</a>')}
        </main>
        <main id="hs-card-library"><nav class="hscl-icons"><ul><li><a href="#" aria-current="page">Маг</a></li></ul></nav>
          ${head('hscl-table hscl-table--cards', '<a class="hscl-order" href="#">Винрейт</a>')}</main>
        <main id="hs-meta">${nav}${head('hm-table', '<a href="#">Игр</a>')}</main>
        <main id="hs-matchups">${nav}<div class="mu-wide">${head('', '<a href="#">Фрост Маг</a>')}</div></main>
      </div></html>`);
    const controls = await page.locator('main :is(a, button)').all();
    expect(controls).toHaveLength(13);
    await page.keyboard.press('Tab');
    for (const control of controls) {
      if (!(await control.isVisible())) {
        // Phones get the opponents of one archetype as a list instead of the matrix.
        expect(await control.evaluate(element => element.closest('main')!.id + ' ' + element.closest('.mu-wide')?.tagName)).toBe('hs-matchups DIV');
        continue;
      }
      await control.focus();
      const ring = await control.evaluate(element => {
        const rgb = (color: string) => (color.match(/[\d.]+/g) || []).map(Number);
        const light = (color: string) => rgb(color).slice(0, 3).reduce((sum, value, index) => {
          const part = value / 255;
          return sum + [.2126, .7152, .0722][index] * (part <= .04045 ? part / 12.92 : ((part + .055) / 1.055) ** 2.4);
        }, 0);
        const s = getComputedStyle(element);
        // Outside the control the ring lies on what is behind it: a header cell or the page.
        const inset = parseFloat(s.outlineOffset) < 0;
        let back: Element | null = inset ? element : element.parentElement;
        while (back && (rgb(getComputedStyle(back).backgroundColor)[3] ?? 1) === 0) back = back.parentElement;
        const page = document.documentElement.dataset.hsTheme === 'dark' ? 'rgb(21, 32, 40)' : 'rgb(255, 255, 255)';
        const [a, b] = [light(s.outlineColor), light(back ? getComputedStyle(back).backgroundColor : page)].sort((x, y) => y - x);
        return { place: element.closest('main')!.id + ' ' + element.textContent, style: s.outlineStyle, seen: [s.outlineColor, back && getComputedStyle(back).backgroundColor], contrast: (a + .05) / (b + .05) };
      });
      expect.soft(ring.style, ring.place).not.toBe('none');
      expect.soft(ring.contrast, ring.place + ' ' + ring.seen).toBeGreaterThanOrEqual(3);
    }
  });
}
