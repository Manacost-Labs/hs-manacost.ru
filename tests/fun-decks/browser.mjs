import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const base = 'http://127.0.0.1:' + port;
const url = base + '/fun-decks/';
const browser = await launchFixtureBrowser();
try {
    const page = await browser.newPage({ hasTouch: true, serviceWorkers: 'block' });
    page.setDefaultTimeout(6000);
    const errors = [];
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const fits = async () => {
        const metrics = await page.evaluate(() => {
            const overflow = [];
            for (const el of document.querySelectorAll('*')) {
                const r = el.getBoundingClientRect();
                if (r.width > 0 && r.right > window.innerWidth + 1) {
                    overflow.push(`${el.tagName}.${String(el.className).slice(0, 32)}@${Math.round(r.right)}`);
                    if (overflow.length >= 4) break;
                }
            }
            return {
                scrollWidth: document.documentElement.scrollWidth,
                innerWidth: window.innerWidth,
                overflow,
            };
        });
        assert(
            metrics.scrollWidth <= metrics.innerWidth + 1,
            `${page.url()} overflow: scrollWidth=${metrics.scrollWidth} > innerWidth=${metrics.innerWidth} [${metrics.overflow.join(', ')}]`
        );
    };
    const main = page.locator('#hs-fun-decks');

    for (const width of [320, 390, 600, 768, 1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(url);
        await fits();

        // Newspaper's 21px left margin must never leak into tool filter items.
        const liMargin = await page.evaluate(() => {
            const li = document.querySelector('#hs-fun-decks .hs-bar li');
            return li ? getComputedStyle(li).marginLeft : null;
        });
        assert.equal(liMargin, '0px', `Unexpected li marginLeft at ${width}px: ${liMargin}`);

        // Mark the document so soft-nav swaps prove they did not reload the page.
        await page.evaluate(() => { window.__hsFunSoftNavAlive = true; });

        // Pictures open first; the code button works in every view.
        const pictures = main.getByRole('button', { name: 'Картинки', exact: true });
        const tiles = main.getByRole('button', { name: 'Плитки', exact: true });
        if (width === 320) assert.equal(await pictures.getAttribute('aria-pressed'), 'true');
        else await pictures.click();
        // Copy button has contextual Russian label, copies code, and announces via aria-live.
        const firstCopy = main.getByRole('button', { name: /Скопировать код.*Милл Паладин/ }).filter({ visible: true }).first();
        await firstCopy.click();
        await page.waitForFunction(async () => await navigator.clipboard.readText() === 'AAECAQQBBgAA');
        await page.waitForFunction(() => {
            const live = document.querySelector('#hs-fun-decks [data-hs-fun-live]');
            return live && live.textContent.includes('Милл Паладин');
        });

        // The switch opens the list, the tiles and the pictures.
        const list = main.getByRole('button', { name: 'Список', exact: true });
        await list.click();
        assert.equal(await list.getAttribute('aria-pressed'), 'true');
        await main.locator('[data-hs-decks-embed].hs-view-list').waitFor();

        await tiles.click();
        await main.locator('[data-hs-decks-embed].hs-view-cards').waitFor();

        // Pictures cannot arrive here: the card list must stay in their place.
        await pictures.click();
        await main.locator('[data-hs-decks-embed].hs-view-deckview').waitFor();
        await main.locator('.deck-title').getByText('Милл Паладин').waitFor();
        await main.locator('.deck-image--cards').first().waitFor();

        await list.click();
        await main.locator('[data-hs-decks-embed].hs-view-list').waitFor();

        const search = main.getByRole('searchbox', { name: 'Поиск' });
        const fieldWidth = (await search.boundingBox()).width;
        await search.fill('  мИЛЛ   палА  ');
        assert.equal((await search.boundingBox()).width, fieldWidth);
        const shown = main.locator('.deck-card:visible');
        assert.equal(await shown.count(), 1);
        assert.equal(await shown.locator('.deck-list-title').textContent(), 'Милл Паладин');
        await search.fill('несуществующая карта');
        assert.equal(await shown.count(), 0);
        await main.getByText('Ничего не найдено', { exact: true }).waitFor();
        await fits();
        await search.press('Escape');
        assert.equal(await shown.count(), 2);
        assert(await search.evaluate(node => document.activeElement === node));
        await search.fill('огненный шар');
        await search.press('Enter');
        assert.equal(new URL(page.url()).search, '', 'Enter in the search must not reload the page');
        assert.equal(await shown.count(), 1);
        assert.equal(await shown.locator('.deck-list-title').textContent(), 'Маг на силе героя');
        await tiles.click();
        assert.equal(await shown.count(), 1);
        await shown.getByText('Огненный шар', { exact: true }).first().waitFor();
        await list.click();
        await search.fill('маг');

        // Sort switches in-place via soft-nav without full page reload.
        const sorting = main.getByRole('combobox', { name: 'Сортировка' });
        const weight = () => sorting.evaluate(node => getComputedStyle(node).fontWeight);
        assert.equal(await weight(), '400', 'The default order is not marked as a choice');
        await sorting.selectOption('games');
        await page.waitForURL(link => link.searchParams.get('sort') === 'games');
        assert.equal(await weight(), '700', 'A chosen order is marked');
        assert.equal(await main.locator('.deck-list-title').first().textContent(), 'Маг на силе героя');
        assert.equal(await page.evaluate(() => window.__hsFunSoftNavAlive), true, 'Expected soft-nav on sort');

        assert.equal(await search.inputValue(), 'маг');
        assert.equal(await shown.count(), 1);
        await search.press('Escape');
        assert.equal(await shown.count(), 2);

        // Format switch to Wild shows disambiguated Russian Whizbang titles and preserves list view.
        await main.locator('[data-hs-mode="wild"]').tap();
        await page.waitForURL(link => link.searchParams.get('format') === 'wild');
        await main.locator('.deck-list-title').filter({ hasText: /^Чудесный Чудастер — Маг$/ }).first().waitFor();
        await fits();

        // Keyboard class filter + Back button navigation.
        await main.getByRole('link', { name: 'Маг', exact: true }).press('Enter');
        await page.waitForURL(link => link.searchParams.get('hero') === 'mage');
        await main.locator('[data-hs-decks-embed].hs-view-list').waitFor();
        await pictures.click();
        await main.locator('[data-hs-decks-embed].hs-view-deckview').waitFor();
        await page.goBack();
        await page.waitForURL(link => !link.searchParams.has('hero'));

        // Empty class filter in Standard offers direct cross-format recovery to Wild Warrior.
        await main.locator('[data-hs-mode="standard"]').click();
        await page.waitForURL(link => !link.searchParams.has('format'));
        await main.getByRole('link', { name: 'Воин', exact: true }).click();
        await page.waitForURL(link => link.searchParams.get('hero') === 'warrior');
        await main.locator('.hs-fun-empty').waitFor();
        await fits();
        await main.getByRole('link', { name: /Смотреть в Вольном/ }).click();
        await page.waitForURL(link => link.searchParams.get('format') === 'wild' && link.searchParams.get('hero') === 'warrior');
        await main.locator('.deck-title, .deck-list-title').filter({ hasText: /Воин с Рукой мертвеца/ }).first().waitFor();
        await fits();
    }

    // Dark theme smoke check at mobile & desktop widths.
    await page.evaluate(() => document.documentElement.setAttribute('data-hs-theme', 'dark'));
    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        await fits();
    }

    // A denied storage write must not undo the current choice on an in-place filter change.
    await page.addInitScript(() => {
        Object.defineProperty(window, 'localStorage', {
            get() { throw new DOMException('Storage blocked', 'SecurityError'); },
        });
    });
    await page.goto(url);
    await main.getByRole('button', { name: 'Плитки', exact: true }).click();
    await main.getByRole('combobox', { name: 'Сортировка' }).selectOption('games');
    await page.waitForURL(link => link.searchParams.get('sort') === 'games');
    assert.equal(await main.locator('[data-view][aria-pressed="true"]').getAttribute('data-view'), 'cards',
        'Changing sort should keep the selected view when storage is blocked');
    await main.locator('[data-hs-decks-embed].hs-view-cards').waitFor();
    assert.deepEqual(errors, []);
} finally {
    await browser.close();
}
