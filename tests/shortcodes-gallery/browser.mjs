// «Шорткоды → Все шорткоды» in a real browser: every registered shortcode listed, unsafe and
// unreviewed ones never executed, every live preview rendered without errors, no unpublished or
// hidden data in the gallery or any preview, search/filters in the URL, copy, replay, a writer
// without manage_options, a subscriber refused, phone width, and the preview endpoint closed to
// guests and caches.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/shortcodes-gallery/fixture.json', 'utf8'));
const catalog = JSON.parse(readFileSync('wordpress/plugins/manacost-shortcodes/gallery/catalog.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const gallery = `${base}/wp-admin/admin.php?page=shortcodes-ultimate`;
const shots = '.artifacts/shortcodes-gallery/screenshots';
mkdirSync(shots, { recursive: true });
const report = { checks: [], consoleErrors: [], external: [], previews: {} };
const check = name => report.checks.push(name);
const browser = await launchFixtureBrowser({ headless: true });

// Requests that fail only because the disposable stack has no internet (players, maps, fonts).
// The meta charts read the public Data API from the browser; it allows only the site's own origins.
const external = text => /Failed to load resource|net::ERR_|ERR_NAME_NOT_RESOLVED|blocked by CORS policy|youtube|vimeo|google|gstatic|placehold\.co|qrserver|api\.kolodahearthstone\.com/i.test(text);
// Messages raised by third-party scripts inside a preview (the YouTube and Vimeo players warn
// about permissions of nested frames). An error without a source counts as the site's own.
const thirdParty = url => /^https?:/.test(url) && !url.startsWith(base);

// Logging in lands on the gallery, not the dashboard: the dashboard writes a Quick Draft post,
// and the suite proves that nothing is written while the gallery runs.
async function login(user, password, width = 1440, height = 1000, landing = gallery) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'ru-RU' });
  // The [video] preview loads MediaElement. Its script loader rejects without an
  // error when YouTube is offline. The gallery checks markup, not video playback.
  await context.route('https://www.youtube.com/player_api', route => route.fulfill({
    contentType: 'application/javascript', body: '/* Offline YouTube player */',
  }));
  await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });
  context.setDefaultTimeout(90000);
  const page = await context.newPage();
  page.on('console', message => {
    if (message.type() === 'error') {
      const url = message.location().url || '';
      (external(message.text()) || thirdParty(url) ? report.external : report.consoleErrors).push(`${width} ${url.slice(0, 120)}: ${message.text().slice(0, 240)}`);
    }
  });
  page.on('pageerror', error => {
    const source = (String(error.stack || '').match(/https?:\/\/[^\s)]+/) || [''])[0];
    (thirdParty(source) ? report.external : report.consoleErrors).push(`${width} pageerror: ${error.message.slice(0, 200)} at ${source.slice(0, 160) || '(no source)'}`);
  });
  await page.goto(`${base}/wp-login.php?redirect_to=${encodeURIComponent(landing)}`);
  await page.locator('#user_login').fill(user);
  await page.locator('#user_pass').fill(password);
  await page.locator('#wp-submit').click();
  await page.waitForURL(url => !url.pathname.endsWith('/wp-login.php'));
  return { context, page };
}

const card = (page, tag) => page.locator(`.mcs-card[data-tag="${tag}"]`);

// Files, codes and texts of drafts, scheduled and private posts, a paid part, a hidden deck and a
// menu no location shows: none may reach an example or a preview.
const secrets = fixture.secrets;
assert.ok(secrets.files.length >= 4 && secrets.ids.length >= 4 && secrets.texts.length >= 3, 'Secret fixture missing');
function assertNoSecrets(html, where) {
  for (const marker of [...secrets.files, ...secrets.texts]) {
    assert.ok(!html.includes(marker), `${where} shows «${marker}» from unpublished or hidden data`);
  }
}
// IDs as examples use them: ids="…", source="media: …", image="…", attachment_…, id="…", p="…".
function assertNoSecretIds(code, where) {
  for (const match of code.matchAll(/(?:\b(?:ids|image|image_id|id|p)="|media:\s*|attachment_)([\d,\s]+)/g)) {
    for (const id of match[1].split(',').map(value => Number(value.trim())).filter(Boolean)) {
      assert.ok(!secrets.ids.includes(id), `${where} uses ID ${id} of unpublished or hidden data`);
    }
  }
}

// Presentation screenshots without the disposable stack's licence, update and plugin notices.
async function shot(page, path, target = page) {
  const style = await page.addStyleTag({ content: '#wpbody-content > :not(#mcs-gallery):not(.clear), #mcs-gallery .notice, #mcs-gallery .updated, #mcs-gallery .error { display: none !important; }' });
  await page.waitForTimeout(150);
  await target.screenshot({ path });
  await style.evaluate(node => node.remove());
}

async function waitPreview(page, tag) {
  const item = card(page, tag);
  await item.scrollIntoViewIfNeeded();
  await page.waitForFunction(selector => {
    const frame = document.querySelector(selector);
    return frame && ['ready', 'empty', 'error'].includes(frame.dataset.state);
  }, `.mcs-card[data-tag="${tag}"] .mcs-frame`, { timeout: 60000 });
  const state = await item.locator('.mcs-frame').getAttribute('data-state');
  const status = await item.locator('.mcs-frame__status').textContent({ timeout: 1000 }).catch(() => '');
  report.previews[tag] = state;
  assert.notEqual(state, 'error', `Preview of [${tag}] failed: ${status}`);
  return state;
}

// Unsafe shortcodes from the catalog that are registered in this stack.
const registered = new Set(fixture.tags);
const unsafe = [
  ...Object.entries(catalog.tags).filter(([, spec]) => spec.mode === 'static').map(([tag]) => tag),
  ...Object.entries(catalog.su).filter(([, spec]) => spec.mode === 'static').map(([id]) => `su_${id}`),
].filter(tag => registered.has(tag));

// ---------- Administrator, desktop ----------
{
  const { context, page } = await login(env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
  const started = Date.now();
  const response = await page.goto(gallery);
  report.galleryMs = Date.now() - started;
  assert.equal(response.status(), 200);
  const html = await page.content();
  assert.doesNotMatch(html, /Fatal error|Warning:|Parse error/, 'PHP error on the gallery page');
  assert.ok(!html.includes('AAECAZ8FBPaidSecret'), 'A code behind a VIP lock became an example');
  assertNoSecrets(html, 'Gallery page');
  for (const code of await page.$$eval('.mcs-card__code', nodes => nodes.map(node => node.textContent))) {
    assertNoSecretIds(code, `Example ${code.slice(0, 60)}`);
  }
  for (const id of fixture.images) {
    assert.match(html, new RegExp(`(?:ids|image)="[^"]*\\b${id}\\b|media: [^"]*\\b${id}\\b`), `Public picture ${id} is not used by any example`);
  }
  check('gallery page renders without PHP errors, paid content or unpublished/hidden files, decks and menus');
  if (registered.has('su_menu') && await card(page, 'su_menu').getAttribute('data-mode') === 'live') {
    assert.match(await card(page, 'su_menu').locator('.mcs-card__code').textContent(), new RegExp(`name="${fixture.menu}"`));
    check('[su_menu] uses the menu the theme shows');
  }

  // Every registered shortcode has exactly one card.
  const tags = await page.$$eval('.mcs-card', cards => cards.map(node => node.dataset.tag));
  const activeTags = await page.$$eval('.mcs-card[data-deprecated="0"]', cards => cards.map(node => node.dataset.tag));
  const deprecatedTags = await page.$$eval('.mcs-card[data-deprecated="1"]', cards => cards.map(node => node.dataset.tag));
  const missing = fixture.tags.filter(tag => !tags.includes(tag));
  assert.deepEqual(missing, [], `Registered shortcodes missing from the gallery: ${missing.join(', ')}`);
  assert.equal(tags.length, new Set(tags).size, 'A shortcode has two cards');
  assert.equal(tags.length, fixture.tags.length);
  assert.ok(deprecatedTags.includes('su_screenr') && deprecatedTags.includes('su_dailymotion'), 'Expected deprecated cards');
  assert.equal(await page.locator('.mcs-card:not([hidden])').count(), activeTags.length, 'Deprecated cards must be hidden by default');
  check(`all ${tags.length} registered shortcodes listed once (${deprecatedTags.length} deprecated hidden by default)`);

  // The page itself rendered no shortcode: no iframe before scrolling, no preview markup inline.
  assert.equal(await page.locator('.mcs-card__info .su-spoiler, .mcs-card__info .su-tabs').count(), 0);

  // Unsafe shortcodes are documented, never previewed.
  assert.ok(unsafe.length >= 5, `Too few unsafe shortcodes registered: ${unsafe.join(', ')}`);
  for (const tag of unsafe) {
    assert.equal(await card(page, tag).getAttribute('data-mode'), 'static', `[${tag}] must be static`);
    assert.equal(await card(page, tag).locator('.mcs-frame, iframe').count(), 0, `[${tag}] has a preview`);
    assert.ok((await card(page, tag).locator('.mcs-card__reason').textContent()).trim().length > 10, `[${tag}] has no reason`);
  }
  check(`unsafe shortcodes static with a reason: ${unsafe.join(', ')}`);

  // A shortcode nobody reviewed is described, never run.
  const probe = card(page, 'mcs_unreviewed_probe');
  assert.equal(await probe.getAttribute('data-mode'), 'static', 'An unreviewed shortcode is live');
  assert.equal(await probe.locator('.mcs-frame, iframe').count(), 0);
  assert.match(await probe.locator('.mcs-card__reason').textContent(), /Ещё не проверен — показан без запуска/);
  check('unreviewed shortcode: static with «Ещё не проверен — показан без запуска»');
  // The fixture fills the Arena feed, so its card runs and the sweep proves it only reads.
  for (const tag of ['hs_arena_decks', 'manacost_arena_decks'].filter(name => registered.has(name))) {
    assert.equal(await card(page, tag).getAttribute('data-mode'), 'live', `[${tag}] is static although the Arena feed has decks`);
  }
  const vip = await card(page, 'vip_locker').locator('.mcs-card__code').textContent();
  assert.match(vip, /Демонстрационный текст/, 'VIP example must hold a dummy body');
  check('vip_locker example holds only a dummy body');

  await shot(page, `${shots}/gallery-1440.png`);

  // A spoiler opens inside its preview with the site's own script.
  await waitPreview(page, 'su_spoiler');
  const spoilerFrame = page.frameLocator('.mcs-card[data-tag="su_spoiler"] iframe');
  await spoilerFrame.locator('.su-spoiler-title').click();
  await assert.doesNotReject(spoilerFrame.locator('.su-spoiler:not(.su-spoiler-closed)').waitFor({ timeout: 10000 }));
  await card(page, 'su_spoiler').scrollIntoViewIfNeeded();
  await page.waitForTimeout(400);
  await shot(page, `${shots}/card-su-spoiler-1440.png`, card(page, 'su_spoiler'));
  check('spoiler opens inside the preview');

  // Preview uses a clean white article surface without theme wallpaper bleed.
  const spoilerSurface = await spoilerFrame.locator('body').evaluate(body => {
    const style = getComputedStyle(body);
    const frameStyle = getComputedStyle(document.getElementById('mcs-preview'));
    return {
      bodyBg: style.backgroundColor,
      bodyBgImg: style.backgroundImage,
      frameBg: frameStyle.backgroundColor,
      frameColor: frameStyle.color,
    };
  });
  assert.equal(spoilerSurface.bodyBg, 'rgb(255, 255, 255)');
  assert.equal(spoilerSurface.bodyBgImg, 'none');
  assert.equal(spoilerSurface.frameBg, 'rgb(255, 255, 255)');
  assert.equal(spoilerSurface.frameColor, 'rgb(31, 41, 55)');
  check('preview uses solid white surface and readable dark text');

  // YouTube, audio and pricing table cards render cleanly without empty/error boxes.
  for (const tag of ['su_youtube', 'su_youtube_advanced', 'su_audio', 'su_pricing_table', 'su_plan']) {
    assert.equal(await card(page, tag).getAttribute('data-mode'), 'live', `[${tag}] must be live`);
    await waitPreview(page, tag);
  }
  const planHtml = await (await card(page, 'su_plan').locator('iframe').elementHandle()).contentFrame().then(f => f.content());
  assert.doesNotMatch(planHtml, /Pricing Table:|арифные планы|тарифные планы в эту таблицу/);
  const audioCode = await card(page, 'su_audio').locator('.mcs-card__code').textContent();
  assert.match(audioCode, /demo-audio\.mp3|\.mp3|\.ogg/);
  check('YouTube, audio fallback and pricing table/plan previews render cleanly');

  // Replay: an animated preview reloads; a static heading offers no replay.
  await waitPreview(page, 'su_progress_bar');
  const replay = card(page, 'su_progress_bar').locator('.mcs-replay');
  await replay.waitFor({ state: 'visible' });
  await replay.click();
  await page.waitForFunction(() => document.querySelector('.mcs-card[data-tag="su_progress_bar"] .mcs-frame').dataset.state === 'ready', null, { timeout: 60000 });
  await waitPreview(page, 'su_heading');
  assert.equal(await card(page, 'su_heading').locator('.mcs-replay').isVisible(), false, 'A heading without animation offers «Повторить анимацию»');
  check('«Повторить анимацию» reloads animated previews only');

  // Copy by keyboard.
  const copy = card(page, 'su_tabs').locator('.mcs-copy');
  await copy.scrollIntoViewIfNeeded();
  await copy.focus();
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.querySelector('.mcs-card[data-tag="su_tabs"] .mcs-copy').textContent === 'Скопировано');
  const clipboard = await page.evaluate(() => navigator.clipboard.readText());
  assert.equal(clipboard, (await card(page, 'su_tabs').locator('.mcs-card__code').textContent()));
  assert.match(clipboard, /^\[su_tabs\]/);
  check('copy button copies the example (keyboard)');

  // Search, group and mode filters with the state in the URL.
  await page.locator('#mcs-search').fill('спойлер');
  await page.waitForFunction(() => /s=/.test(location.search));
  const found = await page.$$eval('.mcs-card:not([hidden])', cards => cards.map(node => node.dataset.tag));
  assert.ok(found.includes('su_spoiler') && found.includes('spoiler'), `Search missed spoilers: ${found}`);
  assert.match(await page.locator('#mcs-count').textContent(), new RegExp(`Показано: ${found.length} из ${tags.length}`));
  await page.locator('#mcs-reset').click();
  await page.locator('#mcs-group').selectOption('vip');
  assert.deepEqual(await page.$$eval('.mcs-card:not([hidden])', cards => cards.map(node => node.dataset.tag)), ['vip_locker']);
  assert.match(page.url(), /group=vip/);
  await page.locator('#mcs-group').selectOption('');
  await page.locator('#mcs-show').selectOption('static');
  const modes = await page.$$eval('.mcs-card:not([hidden])', cards => [...new Set(cards.map(node => node.dataset.mode))]);
  assert.deepEqual(modes, ['static']);
  await page.locator('#mcs-search').fill('несуществующий-шорткод');
  await page.locator('#mcs-empty').waitFor({ state: 'visible' });
  await page.goto(`${gallery}&group=hearthstone`);
  assert.equal(await page.locator('#mcs-group').inputValue(), 'hearthstone');
  assert.equal(await page.locator('.mcs-group[data-group="su"]').isHidden(), true);
  await page.locator('#mcs-reset').click();
  assert.equal(await page.locator('.mcs-card:not([hidden])').count(), activeTags.length);
  await page.locator('#mcs-show').selectOption('deprecated');
  assert.equal(await page.locator('.mcs-card:not([hidden])').count(), deprecatedTags.length);
  await page.locator('#mcs-show').selectOption('all');
  assert.equal(await page.locator('.mcs-card:not([hidden])').count(), tags.length);
  await page.locator('#mcs-reset').click();
  await page.locator('#mcs-search').fill('screenr');
  await page.waitForFunction(() => /s=screenr/.test(location.search));
  assert.deepEqual(await page.$$eval('.mcs-card:not([hidden])', cards => cards.map(node => node.dataset.tag)), ['su_screenr']);
  await page.locator('#mcs-reset').click();
  check('search, group and mode filters work and live in the URL');

  await page.locator('.mcs-group[data-group="hearthstone"]').scrollIntoViewIfNeeded();
  await page.locator('.mcs-group[data-group="hearthstone"] .mcs-group__head').evaluate(node => window.scrollBy(0, node.getBoundingClientRect().top - 120));
  await waitPreview(page, 'hs_card');
  await page.waitForTimeout(600);
  await shot(page, `${shots}/gallery-hearthstone-1440.png`);
  for (const tag of ['su_progress_bar', 'hs_deck', unsafe.includes('hs_ad') ? 'hs_ad' : unsafe[0]]) {
    if (await card(page, tag).getAttribute('data-mode') === 'live') {
      await waitPreview(page, tag);
    }
    await card(page, tag).scrollIntoViewIfNeeded();
    await page.waitForTimeout(500);
    await shot(page, `${shots}/card-${tag}-1440.png`, card(page, tag));
  }

  // Preview endpoint for the administrator: no cache, no index, no admin bar, no trackers.
  const previewUrl = await card(page, 'su_spoiler').locator('.mcs-frame').getAttribute('data-src');
  const direct = await page.request.get(previewUrl);
  assert.equal(direct.status(), 200);
  const headers = direct.headers();
  assert.match(headers['cache-control'], /no-store/);
  assert.match(headers['cache-control'], /private/);
  assert.match(headers['x-robots-tag'], /noindex/);
  assert.match(headers['content-security-policy'] || '', /form-action 'none'/);
  const body = await direct.text();
  assert.ok(body.includes('mcs-preview-guard') && body.includes('su-spoiler'));
  assert.ok(!body.includes('id="wpadminbar"'), 'Admin bar in the preview');
  assert.doesNotMatch(body, /\/mc[av]\/script|mc\.yandex|googlesyndication|serviceWorker\.register/);
  assert.match(body, /<meta name=['"]robots['"] content=['"][^'"]*noindex/);
  const badNonce = await page.request.get(previewUrl.replace(/mcs_nonce=[^&]+/, 'mcs_nonce=0000000000'));
  assert.equal(badNonce.status(), 403);
  const staticTag = registered.has('su_feed') ? 'su_feed' : unsafe[0];
  const staticPreview = await page.request.get(previewUrl.replace(/mcs_sc_preview=[^&]+/, `mcs_sc_preview=${staticTag}`));
  assert.equal(staticPreview.status(), 403);
  assert.match(await staticPreview.text(), /Предпросмотр отключён/);
  const unknown = await page.request.get(previewUrl.replace(/mcs_sc_preview=[^&]+/, 'mcs_sc_preview=no_such_tag_here'));
  assert.equal(unknown.status(), 404);
  const unreviewed = await page.request.get(previewUrl.replace(/mcs_sc_preview=[^&]+/, 'mcs_sc_preview=mcs_unreviewed_probe'));
  assert.equal(unreviewed.status(), 403);
  const unreviewedBody = await unreviewed.text();
  assert.match(unreviewedBody, /Ещё не проверен — показан без запуска/);
  assert.ok(!unreviewedBody.includes('mcs-unreviewed-probe-output'), 'The unreviewed shortcode ran');
  check('preview endpoint: no-store/private, noindex, CSP, no admin bar or trackers; bad nonce 403, static 403, unreviewed 403 with reason, unknown 404');

  // Inside a preview, a vote is not sent and a link does not navigate.
  if (registered.has('khs_poll')) {
    const pollUrl = previewUrl.replace(/mcs_sc_preview=[^&]+/, 'mcs_sc_preview=khs_poll');
    const poll = await context.newPage();
    const writes = [];
    poll.on('request', request => {
      if (request.method() !== 'GET' && request.method() !== 'HEAD') {
        writes.push(`${request.method()} ${request.url()}`);
      }
    });
    await poll.goto(pollUrl);
    await poll.locator('.khs-poll-option').first().click();
    await poll.waitForTimeout(1500);
    assert.deepEqual(writes, [], `A preview sent data: ${writes.join(', ')}`);
    await poll.locator('.mcs-preview__notice').waitFor({ state: 'visible' });
    await poll.close();
    check('a vote inside a preview is blocked before it leaves the browser');
  }
  if (registered.has('banner')) {
    const bannerPage = await context.newPage();
    const bannerUrl = previewUrl.replace(/mcs_sc_preview=[^&]+/, 'mcs_sc_preview=banner');
    await bannerPage.goto(bannerUrl);
    await bannerPage.locator('.mcs-preview__content a[href]').first().click();
    await bannerPage.waitForTimeout(800);
    assert.equal(bannerPage.url(), bannerUrl, 'A link inside a preview navigated away');
    await bannerPage.close();
    check('a link inside a preview does not navigate');
  }

  // Every live card renders in its preview without an error and shows no unpublished or hidden
  // data. A checked preview is unloaded, so hundreds of theme pages do not pile up in memory.
  await page.goto(`${gallery}&show=all`);
  const live = await page.$$eval('.mcs-group', sections => sections.map(section => ({
    group: section.dataset.group,
    tags: [...section.querySelectorAll('.mcs-card[data-mode="live"]')].map(node => node.dataset.tag),
  })));
  const sweepStarted = Date.now();
  for (const { group, tags: groupTags } of live) {
    for (const tag of groupTags) {
      await waitPreview(page, tag);
      const frame = await (await card(page, tag).locator('iframe').elementHandle()).contentFrame();
      assertNoSecrets(await frame.content(), `Preview of [${tag}]`);
      await card(page, tag).locator('iframe').evaluate(node => { node.src = 'about:blank'; });
    }
    check(`group ${group}: all ${groupTags.length} live previews rendered without errors or hidden data`);
  }
  const rendered = Object.keys(report.previews).length;
  assert.equal(rendered, live.reduce((sum, entry) => sum + entry.tags.length, 0));
  report.sweepMs = Date.now() - sweepStarted;
  check(`every live preview rendered: ${rendered} in ${Math.round(report.sweepMs / 1000)} s`);

  // Performance of the gallery page: five warm samples of the server answer.
  const samples = [];
  for (let index = 0; index < 5; index++) {
    const t = Date.now();
    const answer = await page.request.get(gallery);
    await answer.body();
    samples.push(Date.now() - t);
  }
  report.galleryServerMs = samples;
  report.galleryBytes = (await (await page.request.get(gallery)).body()).length;
  await context.close();
}

// ---------- Guest: the endpoint is closed ----------
{
  const context = await browser.newContext();
  const page = await context.newPage();
  const anyUrl = `${base}/?mcs_sc_preview=su_spoiler&mcs_nonce=0123456789`;
  const answer = await page.request.get(anyUrl);
  assert.equal(answer.status(), 403);
  assert.match(answer.headers()['cache-control'], /no-store/);
  assert.match(answer.headers()['x-robots-tag'], /noindex/);
  assert.ok(!(await answer.text()).includes('su-spoiler'));
  const admin = await page.goto(gallery);
  assert.match(page.url(), /wp-login\.php/, `Guest reached the gallery: ${admin.status()}`);
  check('guest: preview 403 with no-store/noindex, gallery redirects to login');
  await context.close();
}

// ---------- Subscriber: logged in, still refused ----------
{
  assert.ok(fixture.subscriber.password, 'Subscriber fixture missing');
  // Lands on the front page: any wp-admin screen would let Shortcodes Ultimate switch its unsafe
  // features off for the whole site (its own admin_init rule for users who cannot insert
  // shortcodes), a write the gallery has nothing to do with.
  const { context, page } = await login(fixture.subscriber.login, fixture.subscriber.password, 1440, 1000, `${base}/`);
  const answer = await page.request.get(`${base}/?mcs_sc_preview=su_spoiler&mcs_nonce=0123456789`);
  assert.equal(answer.status(), 403);
  const body = await answer.text();
  assert.match(body, /Нет доступа/, 'The subscriber was refused for another reason than the capability');
  assert.ok(!body.includes('su-spoiler'));
  assert.match(answer.headers()['cache-control'], /no-store/);
  check('subscriber: preview 403 «Нет доступа»');
  await context.close();
}

// ---------- Writer with edit_posts only ----------
{
  assert.ok(fixture.writer.password, 'Writer fixture missing');
  const { context, page } = await login(fixture.writer.login, fixture.writer.password);
  const answer = await page.goto(gallery);
  assert.equal(answer.status(), 200);
  await page.locator('#mcs-gallery').waitFor();
  assert.equal(await page.locator('.mcs-gallery__lead a[href*="shortcodes-ultimate-settings"]').count(), 0, 'Writer sees the settings link');
  assert.equal(await page.locator('#adminmenu a[href*="shortcodes-ultimate-settings"]').count(), 0, 'Writer sees the settings menu');
  assert.equal(await page.locator('#adminmenu a[href$="page=shortcodes-ultimate"]').count() > 0, true, 'Writer has no «Шорткоды» menu');
  await waitPreview(page, 'su_spoiler');
  await waitPreview(page, 'su_note');
  const settings = await page.goto(`${base}/wp-admin/admin.php?page=shortcodes-ultimate-settings`);
  assert.ok(settings.status() === 403 || /not allowed|недостаточно прав/i.test(await page.content()), 'Writer opened the settings');
  check('writer (edit_posts): gallery and previews yes, settings no');
  await context.close();
}

// ---------- Phone width ----------
{
  const { context, page } = await login(env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD, 390, 844);
  await page.goto(gallery);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  assert.ok(overflow <= 0, `Horizontal scroll at 390px: ${overflow}px`);
  await shot(page, `${shots}/gallery-390.png`);
  await waitPreview(page, 'su_tabs');
  await card(page, 'su_tabs').evaluate(node => window.scrollBy(0, node.getBoundingClientRect().top - 140));
  await page.waitForTimeout(500);
  await shot(page, `${shots}/card-su-tabs-390.png`);
  const cardOverflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  assert.ok(cardOverflow <= 0, `Horizontal scroll at 390px after previews: ${cardOverflow}px`);
  check('390px: no horizontal scroll, previews load');
  await context.close();
}

await browser.close();
writeFileSync('.artifacts/shortcodes-gallery/report.json', JSON.stringify(report, null, 2));
assert.deepEqual(report.consoleErrors, [], `Console errors:\n${report.consoleErrors.join('\n')}`);
console.log(`Shortcode gallery browser: ${report.checks.length} checks passed; gallery ${report.galleryServerMs.join('/')} ms, ${report.galleryBytes} bytes`);
