import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const base = 'http://127.0.0.1:' + port;
const browser = await launchFixtureBrowser();
try {
    for (const width of [320, 390, 768, 1024, 1440]) {
        const page = await browser.newPage({ viewport: { width, height: 900 }, hasTouch: width < 768 });
        await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
        await page.route('https://api.kolodahearthstone.com/uploads/*.png', route =>
            route.fulfill({ path: 'public/pwa-icons/icon-192.png', contentType: 'image/png' }));
        if (width === 390) await page.addInitScript(() => localStorage.setItem('hs-color-scheme', 'dark'));
        const fit = async () => assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), page.url() + ' at ' + width);
        await page.goto(base + '/cosmetics/');
        await fit();
        const main = page.getByRole('main');

        // Verify filter controls alignment, equal heights, no overlap, and covers filled with art.
        const geom = await page.evaluate(() => {
            const root = document.getElementById('hs-cosmetics');
            const navLi = root.querySelector('[data-hs-swap-nav="kind"] li');
            const search = root.querySelector('input[type="search"]');
            const selects = [...root.querySelectorAll('form select')];
            const controls = [search, ...selects].map(el => el.getBoundingClientRect());
            const cards = [...root.querySelectorAll('.hsc-skins .hsc-skin')].map(card => ({
                card: card.getBoundingClientRect(),
                art: card.querySelector('img').getBoundingClientRect(),
                text: card.querySelector('.hs-cover__text').getBoundingClientRect(),
            }));
            return {
                navMarginLeft: navLi ? parseFloat(getComputedStyle(navLi).marginLeft) : 0,
                controls,
                cards,
            };
        });
        assert.equal(geom.navMarginLeft, 0, 'Collection tabs must reset theme li margin at ' + width);
        for (const rect of geom.controls) {
            assert.ok(Math.abs(rect.height - geom.controls[0].height) <= 1, `Equal filter control heights at ${width}: ${rect.height} vs ${geom.controls[0].height}`);
            assert.ok(rect.height >= 43.5, `Minimum 44px touch target at ${width}: ${rect.height}`);
        }
        for (let i = 0; i < geom.controls.length - 1; i++) {
            const a = geom.controls[i];
            const b = geom.controls[i + 1];
            if (Math.abs(a.top - b.top) < 5) {
                assert.ok(a.right <= b.left + 1, `Filter controls must not overlap at ${width}: ${a.right} > ${b.left}`);
            }
        }
        if (geom.cards.length >= 2 && Math.abs(geom.cards[0].card.top - geom.cards[1].card.top) <= 1) {
            assert.ok(Math.abs(geom.cards[0].card.height - geom.cards[1].card.height) <= 1, `Equal cover height at ${width}`);
        }
        for (const { card, art, text } of geom.cards) {
            assert.ok(art.width >= card.width - 1 && art.height >= card.height - 1, `The picture fills the cover at ${width}`);
            assert.ok(text.top >= card.top && text.bottom <= card.bottom + 1, `The name stays on the cover at ${width}`);
        }

        // Unfiltered page omits inert reset link; a class crest applies immediately and shows reset.
        assert.equal(await main.getByRole('link', { name: 'Сбросить' }).count(), 0);
        await main.getByRole('link', { name: 'Маг', exact: true }).click();
        await page.waitForURL(/\?class=mage/);
        await main.getByRole('link', { name: 'Сбросить' }).click();
        await page.waitForURL(/\/cosmetics\/$/);

        await main.getByRole('searchbox').fill('джай');
        await main.getByRole('searchbox').press('Enter');
        await page.waitForURL(/\?q=/);
        await main.getByRole('link', { name: /Джайна/ }).waitFor();
        assert.equal(await main.getByRole('link', { name: /Медив/ }).count(), 0);
        await main.getByRole('link', { name: /Джайна/ }).click();
        await main.getByRole('button', { name: 'Приветствие' }).waitFor();
        await main.getByRole('button', { name: 'Открыть изображение: Джайна' }).click();
        await page.locator('.hs-lightbox__close').waitFor();
        await page.keyboard.press('Escape');
        await page.locator('.hs-lightbox__close').waitFor({ state: 'hidden' });
        await fit();
        // From the top: a shorter collection would clamp the scroll right under the next click.
        await page.evaluate(() => scrollTo(0, 0));
        await main.getByRole('link', { name: 'Монеты', exact: true }).click();
        await page.waitForURL(/\/cosmetics\/coins\//);
        await main.getByText('Карты, которые дают монетку').click();
        await main.getByText('Торговец').waitFor();
        await fit();
        await main.getByRole('link', { name: 'Питомцы', exact: true }).click();
        await page.waitForURL(/\/cosmetics\/pets\//);
        await main.getByRole('link', { name: /Вариант 1/ }).click();
        await main.getByRole('link', { name: /Вариант 2/ }).waitFor();
        await fit();
        await page.close();
    }
} finally {
    await browser.close();
}
