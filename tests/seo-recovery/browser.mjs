// Run with the project's disposable WordPress core for its bundled jQuery. No external requests.
import { chromium } from 'playwright';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM || undefined });
const page = await browser.newPage({ hasTouch: true });
page.setDefaultTimeout(4500);
const errors = [];
page.on('pageerror', e => errors.push(e.message));
const card = '<div class="deck-card" data-deck-id="42" data-mode="standart" data-class="mag"><button class="copy-code-btn" data-code="PRIVATE">Копировать</button></div>';
const html = `<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<aside class="hs-season-note" data-post-id="123"><a data-tool="heroes" href="#heroes">Рейтинг</a>
<a data-tool="strategies" href="#builds">Стратегии</a><a data-tool="PRIVATE" href="#other">Прочее</a></aside>
<div class="svl-wrapper" data-post-id="123" data-index="2"><a class="svl-subscribe-cta" href="#PRIVATE">Подписка</a></div>
<section class="hs-decks-picks"><a data-pick-id="42" data-patch="37.2" href="#deck">Маг</a></section>
${card}
<main class="td-main-content">
  <div class="td-page-header"><h1 class="td-page-title"><span>Топ колоды Hearthstone</span></h1></div>
  <div class="td-page-content">
    <header class="hs-decks-class-header"></header>
    <form id="hs-decks-filter-form"><input type="radio" name="hs_class" value="mag"></form>
    <div id="decks-grid" data-server-feed="1"></div>
    <nav class="hs-decks-class-nav"><a data-feed-class="mag" data-heading="Топ колоды Мага Hearthstone"></a></nav>
  </div>
</main></html>`;
try {
    await page.route('**/*', route => route.request().isNavigationRequest()
        ? route.fulfill({ contentType: 'text/html', body: html })
        : route.fulfill({ json: { success: true, data: { html: 'Сетка обновлена' } } }));
    await page.goto('https://example.test/hearthstone-top-decks/?hs_search=PRIVATE');
    await page.evaluate(() => {
        window.events = [];
        window.hsDecks = { ajaxurl: '/ajax', nonce: 'PRIVATE' };
        window.plausible = (name, data) => window.events.push({ name, ...data });
        Object.defineProperty(navigator, 'clipboard', { value: { writeText: async () => {} } });
        window.alert = () => {};
        document.execCommand = () => false;
    });
    for (const file of [
        '.artifacts/integration/site/wp-includes/js/jquery/jquery.js',
        'wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js',
        'wordpress/mu-plugins/hs-manacost-seo-audit/events.js',
    ]) await page.addScriptTag({ content: readFileSync(file, 'utf8') });
    const copy = page.locator('.copy-code-btn');
    await page.waitForFunction(() => window.events.length, null, {timeout: 3000});
    await page.getByText('Рейтинг').press('Enter');
    await page.getByText('Подписка').tap();
    await page.getByText('Маг').click();
    await copy.click();
    await page.waitForFunction(() => document.querySelector('.copy-success'), null, {timeout: 2500});
    await page.evaluate(() => {
        navigator.clipboard.writeText = () => Promise.reject(new Error('blocked'));
        document.dispatchEvent(new CustomEvent('hs-bgg:content'));
        document.dispatchEvent(new CustomEvent('hs-bgg:content', { detail: {filter: 'type', found: 5} }));
    });
    await copy.click();
    const events = await page.evaluate(() => window.events);
    assert.deepEqual(events.map(e => e.name), ['archive_notice_view', 'archive_tool_click', 'vip_cta_click',
        'meta_to_deck', 'deck_copy_success', 'bg_filter_apply', 'deck_copy_error']);
    assert.equal(events[1].props.target, 'heroes');
    assert.equal(events[4].props.deck_id, '42');
    assert.equal(events[4].props.class, 'mag');
    assert.equal(events[5].props.sample, '3-9');
    assert.ok(!JSON.stringify(events).includes('PRIVATE'));
    await page.getByText('Стратегии').press('Enter');
    await page.getByText('Прочее').click();
    const strategyClicks = await page.evaluate(() => window.events.slice(7));
    assert.deepEqual(strategyClicks.map(e => [e.name, e.props.target, e.props.source_post_id, e.props.viewed]),
        [['archive_tool_click', 'strategies', '123', 'yes']]);
    // Newly rendered cards may have several legacy tags or no class in the filter.
    await page.evaluate(() => {
        navigator.clipboard.writeText = async () => {};
        document.querySelector('#decks-grid').innerHTML = `
            <div class="deck-card" data-deck-id="51" data-class="voin,standart" data-copy-class="voin" data-mode="standart">
                <button class="copy-code-btn" data-code="PRIVATE">Из ленты</button></div>
            <div class="deck-card" data-deck-id="52" data-class="" data-copy-class="mag" data-mode="volnyj">
                <button class="copy-code-btn" data-code="PRIVATE">Без метки</button></div>`;
    });
    await page.getByText('Из ленты').tap();
    await page.getByText('Без метки').click();
    await page.waitForFunction(() => window.events.length >= 10);
    await page.evaluate(() => {
        navigator.clipboard.writeText = () => Promise.reject(new Error('blocked'));
        document.querySelector('#decks-grid').innerHTML = `
            <div class="hs-deck-group-card" data-deck-id="53" data-copy-class="druid" data-mode="standart">
                <button class="copy-code-btn" data-code="PRIVATE">В группе</button></div>`;
    });
    await page.getByText('В группе').press('Enter');
    await page.waitForFunction(() => window.events.length >= 11);
    const copies = await page.evaluate(() => window.events.slice(8));
    assert.deepEqual(copies.map(e => [e.name, e.props.deck_id, e.props.class, e.props.mode]), [
        ['deck_copy_success', '51', 'voin', 'standart'],
        ['deck_copy_success', '52', 'mag', 'volnyj'],
        ['deck_copy_error', '53', 'druid', 'standart'],
    ]);
    assert.ok(!JSON.stringify(copies).includes('PRIVATE'));
    await page.locator('#decks-grid').evaluate(grid => grid.replaceChildren());
    await page.evaluate(() => {
        delete window.plausible;
        navigator.clipboard.writeText = async () => {};
        document.querySelector('.copy-code-btn').classList.remove('copy-success');
    });
    await copy.click();
    assert.ok(await copy.evaluate(button => button.classList.contains('copy-success')));
    // Newspaper's no_sidebar layout has no td-ss-main-content wrapper.
    await page.locator('input[name=hs_class]').check();
    await page.getByText('Сетка обновлена').waitFor();
    assert.equal(await page.locator('h1').innerText(), 'Топ колоды Мага Hearthstone');
    // The full-width banner is lifted above the partner ad, outside the content next to the grid.
    const lifted = `<!doctype html><html lang="ru"><meta charset="utf-8">
<section class="hs-decks-top td-container-wrap"><h1 class="hs-decks-class-heading">Топ колоды Hearthstone</h1>
<ul class="hs-decks-context"><li>Счётчики</li></ul></section>
<aside class="site-partnership">Реклама</aside>
<main class="td-main-content"><div class="td-page-content">
  <div class="hs-decks-class-header hs-decks-head"><section class="hs-decks-picks">Что взять в ладдер</section></div>
  <form id="hs-decks-filter-form"><input type="radio" name="hs_class" value="mag"></form>
  <div id="decks-grid" data-server-feed="1"></div>
  <nav class="hs-decks-class-nav"><a data-feed-class="mag" data-heading="Топ колоды Мага Hearthstone"></a></nav>
</div></main></html>`;
    await page.unroute('**/*');
    await page.route('**/*', route => route.request().isNavigationRequest()
        ? route.fulfill({ contentType: 'text/html', body: lifted })
        : route.fulfill({ json: { success: true, data: { html: 'Сетка обновлена' } } }));
    await page.goto('https://example.test/hearthstone-top-decks/');
    await page.evaluate(() => { window.hsDecks = { ajaxurl: '/ajax', nonce: 'PRIVATE' }; });
    for (const file of [
        '.artifacts/integration/site/wp-includes/js/jquery/jquery.js',
        'wordpress/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js',
    ]) await page.addScriptTag({ content: readFileSync(file, 'utf8') });
    await page.locator('input[name=hs_class]').check();
    await page.getByText('Сетка обновлена').waitFor();
    assert.equal(await page.locator('.hs-decks-top h1').innerText(), 'Топ колоды Мага Hearthstone');
    assert.ok(await page.locator('.hs-decks-context').isHidden(), 'banner counters follow the filters');
    assert.ok(await page.locator('.hs-decks-picks').isHidden(), 'picks only on the default feed');
    assert.deepEqual(errors, []);
    console.log('SEO events, clipboard fallback and lifted banner PASS');
} finally {
    await browser.close();
}
