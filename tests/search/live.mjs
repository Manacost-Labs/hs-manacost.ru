// Run with node tests/search/live.mjs. Only the search API is simulated.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import assert from 'node:assert/strict';

const browser = await launchFixtureBrowser();
try {
  for (const width of [320, 390, 600, 768, 1024, 1440]) {
    const mobile = width < 768;
    const page = await browser.newPage({ viewport: { width, height: 900 }, hasTouch: mobile });
    page.setDefaultTimeout(3000);
    const errors = [];
    page.on('pageerror', error => errors.push(error));
    const calls = new Map();
    let releaseOld;
    const old = new Promise(resolve => { releaseOld = resolve; });
    await page.route('**/suggest?*', async route => {
      const q = new URL(route.request().url()).searchParams.get('q');
      calls.set(q, (calls.get(q) || 0) + 1);
      if (q === 'медленно') await old;
      const posts = ['маг', 'пусто'].includes(q) ? [] : [{ title: 'Статья ' + q, url: '#post' }];
      const decks = ['воин', 'пусто'].includes(q) ? [] : [{ title: 'Колода ' + q, url: '#deck' }];
      const ready = q !== 'повтор' || calls.get(q) > 1;
      const json = { q, ready, used: '', all_url: '/?s=' + encodeURIComponent(q) };
      if (ready) Object.assign(json, { posts, decks, sections: [], counts: { posts: posts.length, decks: decks.length } });
      if (q === 'ошибка' && calls.get(q) === 1) json.posts = [null];
      await route.fulfill({ json });
    });
    const suffix = mobile ? '-mob' : '';
    await page.setContent(`<base href="http://127.0.0.1/"><button id="td-header-search-button${suffix}">Поиск</button>
      <div class="td-drop-down-search"><form><input id="td-header-search${suffix}" aria-label="Запрос"></form>
      <div id="td-aj-search${suffix}"></div></div>`);
    await page.addStyleTag({ path: 'wordpress/mu-plugins/hs-manacost-search/search.css' });
    await page.addScriptTag({ path: 'wordpress/mu-plugins/hs-manacost-search/search.js' });
    await page.evaluate(() => {
      document.querySelector('form').onsubmit = event => {
        event.preventDefault();
        document.title = event.target.elements[0].value;
      };
    });
    const input = page.getByRole('combobox');
    const option = name => page.getByRole('option', { name });
    await input.fill('пусто');
    await page.getByText(/Статей и колод не нашли/).first().waitFor();
    await input.fill('маг');
    await option('Колода маг').waitFor();
    assert.equal(await page.getByRole('button', { pressed: true }).isEnabled(), true);
    await input.fill('друид');
    await option('Статья друид').waitFor();
    await option('Колода друид').waitFor();
    const tab = page.getByRole('button', { name: /Колоды/ });
    if (mobile) await tab.tap();
    else await tab.press('Enter');
    assert.equal(await tab.getAttribute('aria-pressed'), 'true');
    assert.equal(await option('Статья друид').count(), 0);

    const waiting = page.waitForRequest(request => new URL(request.url()).searchParams.get('q') === 'медленно');
    await input.fill('медленно');
    await waiting;
    await input.fill('воин');
    await option('Статья воин').waitFor();
    const finished = page.waitForEvent('requestfinished', request => new URL(request.url()).searchParams.get('q') === 'медленно');
    releaseOld();
    await finished;
    await page.clock.install();
    await page.clock.runFor(50);
    assert.equal(await option('Статья воин').isVisible(), true);
    assert.equal(await option('Статья медленно').count(), 0);
    for (const delay of [0, 100, 150]) {
      await input.fill('воин');
      await page.clock.runFor(150);
      await option('Статья воин').waitFor();
      await input.press('ArrowDown');
      assert.ok(await input.getAttribute('aria-activedescendant'));
      await input.fill('новый' + delay);
      await page.clock.runFor(delay);
      assert.equal(await input.getAttribute('aria-activedescendant'), null);
      await input.press('Enter');
      assert.equal(await page.title(), 'новый' + delay);
    }

    async function repeat() {
      await input.fill('');
      await input.fill('повтор');
      await page.clock.runFor(150);
    }
    await repeat();
    await page.getByRole('link', { name: 'Искать на сайте' }).waitFor();
    await repeat();
    await option('Статья повтор').waitFor();
    await repeat();
    await option('Статья повтор').waitFor();
    assert.equal(calls.get('повтор'), 2);
    await input.press('Escape');
    await input.blur();
    await page.clock.fastForward(121000);
    await input.focus();
    await page.clock.runFor(250);
    await option('Статья повтор').waitFor();
    assert.equal(calls.get('повтор'), 3);
    await input.fill('ошибка');
    await page.clock.runFor(150);
    await page.getByRole('link', { name: 'Искать на сайте' }).waitFor();
    await input.fill('');
    await input.fill('ошибка');
    await page.clock.runFor(150);
    await option('Статья ошибка').waitFor();
    assert.deepEqual(errors, []);
    await page.close();
    console.log('Search suggestions PASS', width);
  }
} finally {
  await browser.close();
}
