// Advertising slots in a real browser: admin form, public placements, view and click counters, phone bar, showcase.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { loginToAdmin } from '../support/integration-login.mjs';
import { aside } from '../../ops/performance/side-by-side.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/ad-slots/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/ad-slots/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const watchErrors = page => page.on('pageerror', e => report.errors.push(`${new URL(page.url()).pathname}: ${e.message}`));

const browser = await launchFixtureBrowser({ headless: true });

// The same collector used by WordPress, with a carousel whose active slide is controlled by the test.
const collector = aside(async () => {
  const measurement = await browser.newPage();
  const measured = [];
  await measurement.route('https://ad-measure.test/**', async route => {
    if (route.request().method() === 'POST') {
      measured.push(...new URLSearchParams(route.request().postData()).get('ids').split(','));
      await route.fulfill({ status: 204 });
    } else if (route.request().url().endsWith('/broken.webp')) {
      await route.fulfill({ status: 404 });
    } else {
      await route.fulfill({
        contentType: 'text/html',
        body: '<div class="site-partnership" data-enhanced><div class="site-partnership__item" data-hs-ad="1">Slide</div></div>',
      });
    }
  });
  await measurement.goto('https://ad-measure.test/');
  await measurement.evaluate(() => { window.hsAdSlots = { action: 'hs_ad_view', url: '/collect', maxIds: 12 }; });
  await measurement.addScriptTag({ content: readFileSync('wordpress/mu-plugins/hs-manacost-ad-slots/public.js', 'utf8') });
  await measurement.waitForTimeout(800);
  // The page takes the slide away itself: a busy machine may run the next step of this script a second later.
  await measurement.locator('[data-hs-ad]').evaluate(slide => {
    slide.classList.add('is-active');
    setTimeout(() => slide.classList.remove('is-active'), 500);
  });
  await measurement.waitForTimeout(2200);
  check(measured.length === 0, 'A slide visible for only half a second does not count');
  const measuredRequest = measurement.waitForRequest(request => request.method() === 'POST');
  await measurement.locator('[data-hs-ad]').evaluate(slide => slide.classList.add('is-active'));
  await measuredRequest;
  await measurement.waitForTimeout(200);
  check(measured.length === 1 && measured[0] === '1', 'A full uninterrupted second counts exactly once');
  const openInPlace = () => measurement.evaluate(() => document.dispatchEvent(new CustomEvent('hs:pageview', { detail: { url: location.href, referrer: location.href } })));
  await openInPlace();
  await measurement.waitForTimeout(2800);
  check(measured.length === 1, 'A page opened in place within two minutes does not count the slide again');
  await measurement.evaluate(() => sessionStorage.setItem('hs-ad-v:1', String(Date.now() - 121000)));
  await openInPlace();
  await measurement.waitForTimeout(2800);
  check(measured.length === 2 && measured[1] === '1', 'A page opened in place later counts the visible slide once more');
  await measurement.evaluate(() => {
    for (const name of ['--mc-full-art', '--mc-compact-src']) document.body.style.setProperty(name, 'url("/broken.webp")');
    document.body.insertAdjacentHTML('beforeend', '<span style="display:block;width:144px;height:120px" data-hs-ad="2" data-hs-ad-wallpaper></span>');
  });
  await measurement.waitForTimeout(2800);
  check(!measured.includes('2'), 'A visible field whose wallpaper file fails to load produces no impression');
  await measurement.close();
});

// Admin: list, validation, media picker, saving the article banner.
const admin = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
await admin.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });
const ap = await admin.newPage();
watchErrors(ap);
await loginToAdmin(ap, base, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots`);
check(await ap.locator('h1').first().textContent() === 'Рекламные места', 'Admin list opens');
const rows = ap.locator('.hs-ad-list__row:not(.is-carousel)');
check(await rows.count() === 31 && await ap.locator('.hs-ad-list__row.is-carousel').count() === 1, 'One compact row per place and a row for the carousel');
const rowOf = text => ap.locator('.hs-ad-list__row', { hasText: text });
check((await rowOf('Слайд 2 карусели').textContent()).includes('Sirus') && (await rowOf('Слайд 2 карусели').textContent()).includes('Показывается'), 'Built-in Sirus slide shows its partner and that it is on the site');
check((await rowOf('Баннер в начале статьи').textContent()).includes('Выключено'), 'Switched-off article banner says so');
check(await rowOf('Слайд 2 карусели').locator('img.hs-ad-list__thumb').evaluate(img => img.complete ? img.naturalWidth > 0 : new Promise(done => { img.onload = () => done(true); img.onerror = () => done(false); })), 'Row shows the current picture');
check((await rowOf('Фон сайта').textContent()).includes('Запланировано') && (await rowOf('Фон сайта').textContent()).includes('Статистика встроенной рекламы'), 'The planned wallpaper is distinct from the currently measured built-in wallpaper');
check(await ap.locator('.hs-ad-list__kpis .hs-ad-cab__kpi').count() === 4, 'Totals above the list');
await ap.getByRole('link', { name: '7 дней', exact: true }).click();
await ap.waitForURL(/period=7/);
check(await ap.getByRole('link', { name: '7 дней', exact: true }).getAttribute('aria-current') === 'true', 'The board remembers the selected period in its URL');
check(await ap.getByRole('columnheader', { name: 'Показы, 7 дн.' }).count() > 0, 'The same period applies to the place totals');
await ap.getByText('Динамика по дням', { exact: true }).click();
check(await ap.getByRole('img', { name: 'Показы по дням' }).isVisible()
  && await ap.getByRole('img', { name: 'Клики по дням' }).isVisible(), 'The board compares daily impressions and clicks');
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots`);
const attention = await ap.locator('.hs-ad-list__attention').textContent();
check(attention.includes('Спонсор гайда у оглавления — закончилось') && attention.includes('Рекламная запись в списке рубрики — закончится'), 'Warning lists the ended and the soon-ending placements');
check((await rowOf('Рекламная запись в списке рубрики').locator('.hs-ad-board__pill.is-ending').textContent()).startsWith('Закончится') && (await rowOf('Рекламная запись в списке рубрики').locator('.hs-ad-list__who').textContent()).includes(' · до '), 'Soon-ending row shows its end date');
check((await ap.locator('#adminmenu a[href="admin.php?page=hs-ad-slots"] .awaiting-mod').textContent()).trim() === '2', 'Menu counts placements that need a decision');
const freeButton = ap.locator('[data-hs-filter="empty"]');
const freeCount = Number(await freeButton.locator('span').textContent());
await freeButton.click();
check(await rows.filter({ visible: true }).count() === freeCount && await ap.locator('.hs-ad-list__row:not(.is-carousel)[data-status="live"]').filter({ visible: true }).count() === 0, `Filter «Свободные» leaves ${freeCount} free places`);
await ap.locator('[data-hs-filter="all"]').click();
check(await rows.filter({ visible: true }).count() === 31, 'Filter «Все» shows every place again');
check(await ap.locator('#hs-ad-advertiser, #hs-ad-erid').count() === 0, 'No advertiser or erid fields');
check(await ap.locator('#adminmenu a[href="admin.php?page=hs-ad-slots"]').count() === 1, 'Menu item under «Реклама»');
check(await ap.locator('#adminmenu a[href="admin.php?page=hs-ad-showcase"]').count() === 1, 'Showcase menu item');
await ap.screenshot({ path: `${shots}/admin-list-managed-1280.png`, fullPage: true });
await Promise.all([ap.waitForNavigation(), rowOf('Баннер после вступления статьи').locator('.hs-ad-list__now').click()]);
check(ap.url().includes('slot=article_lead'), 'A click anywhere on a row opens the place cabinet');

// Carousel cabinet: slides in order with their links, and the delay setting.
await Promise.all([ap.waitForNavigation(), ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots`)]);
await Promise.all([ap.waitForNavigation(), ap.locator('.hs-ad-list__row.is-carousel .button').click()]);
check(ap.url().includes('view=carousel') && await ap.locator('h1').first().textContent() === 'Карусель в шапке', 'Carousel has its own cabinet');
check(await ap.locator('.hs-ad-list__row').count() === 3, 'Carousel cabinet lists its three slides');
const carousel = ap.locator('[data-hs-carousel]');
check(await carousel.locator('.hs-ad-board__slide').count() === 3 && await carousel.getAttribute('data-interval') === '6000', 'Carousel preview shows the three slides and the 6-second delay');
check((await carousel.locator('.hs-ad-board__order').textContent()).includes('sirus.cc/hsmanacost'), 'Carousel preview lists the slide links');
check((await carousel.textContent()).includes('каждый виден 6 с, полный круг 18 с'), 'Carousel preview explains the timing in words');
await carousel.locator('.hs-ad-board__order button').nth(1).click();
check(await carousel.locator('.hs-ad-board__slide').nth(1).evaluate(img => img.classList.contains('is-active')), 'Clicking a slide number shows that slide');
await ap.locator('#hs-ad-seconds').fill('4');
await Promise.all([ap.waitForNavigation(), ap.locator('.hs-ad-board__speed button').click()]);
check(ap.url().includes('view=carousel') && (await ap.locator('.notice').allTextContents()).join(' ').includes('Скорость карусели сохранена') && await ap.locator('[data-hs-carousel]').getAttribute('data-interval') === '4000', 'New delay is saved and the carousel cabinet stays open');

await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots&slot=header_2`);
check((await ap.locator('#hs-ad-link').inputValue()).includes('sirus.cc'), 'Built-in partner link prefills the form');
check(await ap.locator('[data-hs-media][data-size="1458×180"] [data-hs-media-warn][hidden]').count() === 1, 'Banner form knows the exact size to warn about bars');
check(await ap.locator('[data-hs-media-preview] img').evaluate(img => img.complete && Math.abs(img.naturalWidth / img.naturalHeight - 8.1) < 0.05), 'Sirus picture has the exact banner proportions');
check(await ap.locator('.hs-ad-edit__preview img').evaluate(img => img.complete && img.naturalWidth > 0), 'Current Sirus picture is shown large in the form');
check(await ap.locator('#hs-ad-advertiser, #hs-ad-erid, #hs-ad-alt').count() === 0, 'The form has no advertiser, erid or description fields');
check(await ap.locator('.hs-ad-cab__tabs .nav-tab').count() === 4 && await ap.locator('.hs-ad-cab__tabs .nav-tab-active').textContent() === 'Реклама', 'Cabinet has four tabs and opens on «Реклама»');
await ap.screenshot({ path: `${shots}/admin-partner-1280.png`, fullPage: true });
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots&slot=article_lead`);
// WordPress strips the notice from the address about 100 ms after the page arrives, so start looking before the click.
await Promise.all([ap.waitForURL(/hs-ad-slots=error/), ap.getByRole('button', { name: 'Сохранить и показать' }).click()]);
check(await ap.locator('#hs-ad-link').getAttribute('aria-invalid') === 'true', 'Missing link is marked');
check((await ap.locator('.hs-ad-slots-admin__error').allTextContents()).some(t => t.includes('медиатеке')), 'Missing image is explained');
await ap.locator('[data-hs-media-pick]').click();
await ap.locator('.media-modal').waitFor({ state: 'visible' });
check(true, 'Media library opens');
await ap.keyboard.press('Escape');
await ap.locator('#hs-ad-link').fill(fixture.landing);
await ap.locator('[data-hs-media-id]').evaluate((el, id) => { el.value = String(id); }, fixture.attachment);
await Promise.all([ap.waitForURL(/hs-ad-slots=saved/), ap.getByRole('button', { name: 'Сохранить и показать' }).click()]);
check((await ap.locator('.hs-ad-slots-admin .notice[role=status]').textContent()).includes('Сохранено'), 'Saving confirms');
check(await ap.locator('.hs-ad-edit__preview img').count() === 1, 'Saved image is previewed');
await ap.screenshot({ path: `${shots}/admin-edit-1280.png`, fullPage: true });

// «Скопировать для рекламодателя» in the cabinet puts a description of the place on the clipboard.
const copyLead = ap.locator('.hs-ad-cab__actions .hs-ad-board__copy');
await copyLead.click();
const copied = await ap.evaluate(() => navigator.clipboard.readText());
check(copied.startsWith('Рекламное место на 127.0.0.1: Баннер после вступления статьи') && copied.includes('\nУстройства: телефон и компьютер') && copied.includes('/reklama-na-sajte/mesta/#mesto-11'), `Copied text describes the place: ${copied}`);
check(await copyLead.textContent() === 'Скопировано ✓', 'Copy button confirms');

// Cabinet tabs: charts with a period switch, advertiser tools, history.
await ap.locator('.hs-ad-cab__tabs .nav-tab', { hasText: 'Статистика' }).click();
await ap.waitForURL(/tab=stats/);
check(await ap.locator('.hs-ad-cab__kpis .hs-ad-cab__kpi').count() === 4 && await ap.locator('.hs-ad-chart').count() === 2, 'Statistics tab has numbers and two charts');
check(await ap.locator('.hs-ad-chart').first().locator('.hs-ad-chart__day').count() === 30, 'Charts show 30 days by default');
await ap.locator('.hs-ad-cab__periods a', { hasText: '7 дней' }).click();
await ap.waitForURL(/period=7/);
check(await ap.locator('.hs-ad-chart').first().locator('.hs-ad-chart__day').count() === 7, 'Period switch redraws the charts for 7 days');
await ap.locator('.hs-ad-chart').first().locator('.hs-ad-chart__day').last().hover();
check(await ap.locator('.hs-ad-chart__tip').first().isVisible() && (await ap.locator('.hs-ad-chart__tip').first().textContent()).includes('показов'), 'Hovering a day shows its numbers');
check(await ap.getByRole('link', { name: 'Скачать CSV', exact: true }).count() === 1, 'Statistics tab offers a CSV file');
await ap.screenshot({ path: `${shots}/admin-stats-1280.png`, fullPage: true });
const statsUrl = ap.url();
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots&slot=guide_sponsor&tab=stats`);
check((await ap.locator('.hs-ad-cab__hint').textContent()).includes('размещение закончилось'), 'Ended placement explains why its period is empty');
check((await ap.locator('.hs-ad-cab__head .hs-ad-board__pill').textContent()) === 'Закончилось', 'Cabinet of an ended placement says so');
await ap.goto(statsUrl);
await ap.locator('.hs-ad-cab__tabs .nav-tab', { hasText: 'Для рекламодателя' }).click();
await ap.waitForURL(/tab=client/);
check(/\/reklama-otchet\/[a-f0-9]{24}\/$/.test(await ap.locator('#hs-ad-report-url').inputValue()) && (await ap.locator('#hs-ad-place-text').inputValue()).includes('Размер картинки: 1400×360'), 'Advertiser tab has the report link and the place description');
await ap.screenshot({ path: `${shots}/admin-client-1280.png`, fullPage: true });
await ap.locator('.hs-ad-cab__tabs .nav-tab', { hasText: 'История' }).click();
await ap.waitForURL(/tab=history/);
check(await ap.locator('.hs-ad-cab__history tbody tr').count() === 1 && (await ap.locator('.hs-ad-cab__history').textContent()).includes('Показывается'), 'History tab lists the placement with its state');
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots`);
check((await rowOf('Баннер после вступления статьи').textContent()).includes('Показывается'), 'List shows the live state');
await ap.setViewportSize({ width: 390, height: 900 });
const wideOnPhone = await ap.evaluate(() => {
  const limit = document.documentElement.clientWidth;
  return [...document.querySelectorAll('#wpbody-content *')].filter(el => el.getBoundingClientRect().right > limit + 1 && getComputedStyle(el).position !== 'fixed')
    .slice(0, 6).map(el => `${el.tagName.toLowerCase()}.${String(el.className).split(' ')[0]} ${Math.round(el.getBoundingClientRect().right)}`);
});
check(wideOnPhone.length === 0, `Place list fits a phone: ${wideOnPhone.join(', ')}`);
await ap.screenshot({ path: `${shots}/admin-list-390.png`, fullPage: true });
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-showcase`);
await ap.setViewportSize({ width: 1280, height: 1000 });
const scCards = ap.locator('.hs-ad-sc-admin__card');
check(await scCards.count() === 29, 'Admin showcase lists every place');
check((await scCards.filter({ hasText: 'Баннер после вступления статьи' }).textContent()).includes('1400×360') && (await scCards.filter({ hasText: 'Баннер после вступления статьи' }).textContent()).includes('За 30 дней'), 'Showcase card has the size and the numbers');
await ap.locator('[data-hs-sc-group="articles"]').click();
check(await scCards.filter({ visible: true }).count() > 0 && await ap.locator('.hs-ad-sc-admin__card:not([data-group="articles"])').filter({ visible: true }).count() === 0, 'Section filter keeps only article places');
await ap.locator('[data-hs-sc-state]').selectOption('free');
check(await ap.locator('.hs-ad-sc-admin__card[data-state="busy"]').filter({ visible: true }).count() === 0, 'State filter keeps only free places');
await ap.locator('[data-hs-sc-state]').selectOption('');
await ap.locator('[data-hs-sc-group=""]').click();
check(await ap.locator('[data-hs-proposal]').isHidden(), 'Proposal bar waits for a ticked place');
await scCards.nth(0).locator('[data-hs-pick]').check();
await scCards.nth(3).locator('[data-hs-pick]').check();
check((await ap.locator('[data-hs-proposal-count]').textContent()) === 'Отмечено мест: 2', 'Proposal bar counts the ticked places');
await ap.locator('[data-hs-proposal-copy]').click();
const proposal = await ap.evaluate(() => navigator.clipboard.readText());
check(proposal.startsWith('Здравствуйте!') && proposal.includes('\n1. Рекламное место') && proposal.includes('\n2. Рекламное место') && proposal.includes('Связь: ad@hs-manacost.ru'), 'Proposal lists the ticked places with contacts');
await ap.screenshot({ path: `${shots}/admin-showcase-1280.png`, fullPage: false });
// The owner previews saved creatives on the trial page, without counters.
await ap.setViewportSize({ width: 1280, height: 1000 });
await ap.goto(`${base}/reklama-na-sajte/primer/`);
check(await ap.locator('#mesto-article_lead img[src*="hs-ad-slot-test"]').count() === 1, 'Trial page shows the owner the saved creative');
check(await ap.locator('[data-hs-ad]').count() === 0, 'Trial page has no counters for the owner');

// Editor: «Вставить → Рекламное место», the visual placeholder and the «Реклама в статье» panel.
await ap.goto(`${base}/wp-admin/post.php?post=${fixture.manual_id}&action=edit`);
const panel = ap.locator('#hs-ad-slots-article');
check(await panel.locator('input[name="hs_ad_on[]"]:checked').count() === 5, 'Article panel lists five automatic places, all on');
check((await panel.textContent()).includes('Вставлено вручную: Баннер после вступления статьи'), 'Article panel names the place put by hand');
await ap.waitForFunction(() => window.tinymce && window.tinymce.get('content') && window.tinymce.get('content').initialized);
const views = () => ap.frameLocator('#content_ifr').locator('.wpview[data-wpview-type="hs_ad"]');
check(await views().count() === 1 && (await views().first().textContent()).includes('Реклама · Баннер после вступления статьи'), 'Visual editor shows the shortcode as a labelled block');
await ap.evaluate(() => { const ed = window.tinymce.get('content'); ed.focus(); ed.selection.select(ed.getBody().lastChild, true); ed.selection.collapse(false); });
const insertToggle = ap.locator('#hs-editor-toolbar-insert-toggle');
if (await insertToggle.count()) await insertToggle.click();
await ap.locator('.hs-ad-pick-open').click();
const pick = ap.locator('dialog.hs-ad-pick');
check(await pick.evaluate(d => d.open) && await pick.locator('.hs-ad-pick__item').count() === 10, 'Picker lists the ten places that go inside an article');
check((await pick.locator('.hs-ad-pick__item', { hasText: 'Баннер после вступления статьи' }).textContent()).includes('Показывается: 127.0.0.1'), 'Picker shows which places are live');
await pick.screenshot({ path: `${shots}/editor-picker-1280.png` });
await pick.locator('.hs-ad-pick__item', { hasText: 'Промокод для читателей' }).getByRole('button', { name: 'Вставить сюда' }).click();
check(!(await pick.evaluate(d => d.open)) && (await ap.evaluate(() => window.tinymce.get('content').getContent())).includes('[hs_ad slot="promo_code"]'), 'Picker inserts the shortcode at the cursor');
check(await views().count() === 2, 'Inserted place appears as a block in the visual editor');
await panel.locator('input[value="article_end"]').uncheck();
await Promise.all([ap.waitForNavigation(), ap.locator('#publish').click()]);
check(await ap.locator('#hs-ad-slots-article input[value="article_end"]:checked').count() === 0 && await ap.locator('#hs-ad-slots-article input[value="article_lead"]:checked').count() === 1, 'Panel keeps the switched-off place after saving');
await ap.screenshot({ path: `${shots}/editor-1280.png` });

const wallpaperArticle = new URL(fixture.article);
wallpaperArticle.searchParams.set('integration-neverest', '1');

// Visitor on a phone: bottom bar, dismissal for a day.
const phones = aside(async () => {
  const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 });
  const pp = await phone.newPage();
  watchErrors(pp);
  const phoneBeacons = [];
  pp.on('request', r => { if (r.url().includes('admin-ajax.php') && (r.postData() || '').includes('action=hs_ad_view')) phoneBeacons.push(new URLSearchParams(r.postData())); });
  await pp.goto(wallpaperArticle.href);
  const bar = pp.locator('.hs-ad--sticky');
  await bar.waitFor({ state: 'visible' });
  check(true, 'Phone bar is shown');
  const overflow = await pp.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  check(overflow <= 1, `No horizontal scroll on a phone (${overflow})`);
  await pp.screenshot({ path: `${shots}/article-390.png` });
  await pp.locator('.hs-ad--article_lead').scrollIntoViewIfNeeded();
  await pp.screenshot({ path: `${shots}/article-lead-390.png` });
  await bar.getByRole('button', { name: 'Закрыть рекламу' }).click();
  check(await bar.isHidden(), 'Phone bar closes');
  await pp.reload();
  await pp.waitForTimeout(2800);
  const hiddenIds = await pp.locator('a.mc-wallpaper-link [data-hs-ad-wallpaper]').evaluateAll(nodes => [...new Set(nodes.map(node => node.getAttribute('data-hs-ad')))]);
  check(hiddenIds.length === 1 && await pp.locator('a.mc-wallpaper-link').isHidden() && !phoneBeacons.some(params => (params.get('ids') || '').split(',').includes(hiddenIds[0])), 'An invisible phone wallpaper produces no impression');
  check(await pp.locator('.hs-ad--sticky').isHidden(), 'Closed bar stays hidden after reload');

  // Trial page: every place with a demo creative inside the site theme, nothing counted.
  const trialBeacons = [];
  pp.on('request', r => { if (r.url().includes('admin-ajax.php') && (r.postData() || '').includes('action=hs_ad_view')) trialBeacons.push(r.postData()); });
  await pp.evaluate(() => localStorage.clear());
  const trial = await pp.goto(`${base}/reklama-na-sajte/primer/`);
  check(trial.status() === 200 && (trial.headers()['x-robots-tag'] || '').includes('noindex') && (trial.headers()['cache-control'] || '').includes('no-store'), 'Trial page is public, noindex and never cached');
  check(await pp.locator('.hs-ad-trial__place').count() === 29, 'Trial page shows every place');
  const empty = await pp.locator('.hs-ad-trial__place').evaluateAll(places => places.filter(p => p.children.length < 2).map(p => p.id));
  check(empty.length === 0, `Every trial place has a block (${empty.join(',')})`);
  check(await pp.locator('.hs-ad-trial .hs-ad').count() >= 24, 'Demo blocks render');
  check(await pp.locator('[data-hs-ad]').count() === 0, 'Trial page has no counters');
  check(await pp.locator('.site-partnership__items .hs-ad-header').count() === 1, 'Demo slide joins the carousel on the trial page');
  await pp.locator('.hs-ad--sticky').waitFor({ state: 'visible' });
  check(true, 'Demo phone bar is shown');
  await pp.locator('.hs-ad-trial__copy').click();
  check(await pp.locator('.hs-ad--toast').isVisible(), 'Copy message appears after «Скопировать код»');
  const trialOverflow = await pp.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  check(trialOverflow <= 1, `Trial page has no horizontal scroll (${trialOverflow})`);
  const imgs = await pp.locator('.hs-ad-trial img').evaluateAll(list => list.map(i => { i.loading = 'eager'; return i.src; }));
  await pp.waitForTimeout(1500);
  const broken = await pp.locator('.hs-ad-trial img').evaluateAll(list => list.filter(i => !(i.complete && i.naturalWidth > 0)).map(i => i.src));
  check(imgs.length > 10 && broken.length === 0, `Demo pictures load (${broken.join(',')})`);
  await pp.screenshot({ path: `${shots}/trial-390.png`, fullPage: true });
  await pp.waitForTimeout(2000);
  check(trialBeacons.length === 0, 'Trial page sends no view beacons');

  // Showcase for advertisers.
  const showcase = await pp.goto(`${base}/reklama-na-sajte/mesta/`);
  check(showcase.status() === 200 && (showcase.headers()['x-robots-tag'] || '').includes('noindex'), 'Showcase is public and noindex');
  check(await pp.locator('.hs-ad-sc-card').count() === 29, 'Showcase lists every place');
  check(await pp.locator('a[href$="/reklama-na-sajte/primer/"]').count() >= 1, 'Showcase links to the trial page');
  check(await pp.locator('.hs-ad-sc-status').count() === 0, 'Showcase hides the wiring status');
  await pp.locator('#mesto-11 img').first().scrollIntoViewIfNeeded();
  await pp.waitForTimeout(500);
  check(await pp.locator('#mesto-11 img').first().evaluate(img => img.complete && img.naturalWidth > 0), 'Showcase screenshots load');
  const showOverflow = await pp.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  check(showOverflow <= 1, `Showcase has no horizontal scroll (${showOverflow})`);
  await pp.screenshot({ path: `${shots}/showcase-390.png`, fullPage: false });
  await phone.close();
  const wide = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
  await wide.goto(`${base}/reklama-na-sajte/mesta/`);
  await wide.screenshot({ path: `${shots}/showcase-1440.png`, fullPage: true });
  await wide.goto(`${base}/reklama-na-sajte/primer/`);
  await wide.screenshot({ path: `${shots}/trial-1440.png`, fullPage: true });
});

// Visitor on a desktop: placements, label, view beacon, click redirect.
const visitor = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const vp = await visitor.newPage();
watchErrors(vp);
const beacons = [];
vp.on('request', r => { if (r.url().includes('admin-ajax.php') && (r.postData() || '').includes('action=hs_ad_view')) beacons.push(r.postData()); });
await visitor.route('**/neverest_manacost_wallpaper_2400x1500*.webp', route => route.fulfill({
  contentType: 'image/webp',
  path: 'wordpress/mu-plugins/hs-manacost-ad-slots/demo/wallpaper.webp',
}));
await vp.goto(wallpaperArticle.href);
const lead = vp.locator('.td-post-content .hs-ad--article_lead');
check(await lead.count() === 1, 'Article banner renders once');
check(await vp.locator('.td-post-content p').first().evaluate(p => p.nextElementSibling && p.nextElementSibling.matches('.hs-ad--article_lead')), 'Banner follows the first paragraph');
check((await lead.locator('.hs-ad__label').textContent()) === 'Реклама', 'Visible mark is «Реклама»');
check(await vp.locator('.hs-ad--promo .hs-ad__code').textContent() === 'MANACOST10', 'Promo shortcode renders');
check(await vp.locator('.hs-ad--article_end').count() === 1, 'End card renders');
check(!(await vp.locator('body').textContent()).includes('erid'), 'No erid on the page');
check(await vp.locator('.site-partnership__items .hs-ad-header').count() === 1, 'Header carousel has the extra slide');
check(await vp.locator('.site-partnership').getAttribute('data-interval') === '4000', 'Site carousel uses the delay from the admin');
const activeSlide = () => vp.locator('.site-partnership__items .site-partnership__item').evaluateAll(items => items.findIndex(item => item.classList.contains('is-active')));
const startSlide = await activeSlide();
await vp.waitForFunction(start => [...document.querySelectorAll('.site-partnership__items .site-partnership__item')].findIndex(item => item.classList.contains('is-active')) !== start, startSlide, { timeout: 6000 });
check(await activeSlide() !== startSlide, 'Site carousel switches to the next slide within the delay');
const firstSlide = vp.locator('.site-partnership__items .site-partnership__item').first();
check(/\/ad-go\/[0-9]+\/$/.test(await firstSlide.getAttribute('href')) && await firstSlide.getAttribute('data-hs-ad') === String(fixture.ids.header_1), 'Managed creative replaces slide 1 and is counted');
check(await firstSlide.locator('.site-partnership__erid').count() === 0, 'Managed slide has no extra caption');
check(await firstSlide.locator('img').evaluate(img => img.complete && img.naturalWidth > 0 && img.src.includes('/site-media/mark/')), 'Managed slide picture loads from the site address');
const secondSlide = vp.locator('.site-partnership__items .site-partnership__item').nth(1);
check(/\/ad-go\/[0-9]+\/$/.test(await secondSlide.getAttribute('href')) && await secondSlide.getAttribute('data-hs-ad') !== await firstSlide.getAttribute('data-hs-ad'), 'Built-in Sirus and a managed slide have separate counters');
check(await vp.locator('.site-opening-note').count() === 0, 'Switched-off article banner hides Sirus at the article start');
check((await vp.locator('.hs-ad--inline').textContent()).includes('(Реклама)'), 'Text link is inline with its mark');
check(await vp.locator('.hs-ad--tip .hs-ad__brand').textContent() === 'Совет партнёра', 'Partner tip renders');
check(await vp.locator('.hs-ad--guide_sponsor').count() === 0, 'Ended creative is not shown');
check(await vp.locator('.hs-ad--sticky').isHidden(), 'Phone bar stays hidden on a desktop');
await lead.scrollIntoViewIfNeeded();
await vp.waitForTimeout(3500);
check(beacons.length >= 1 && beacons.some(b => /ids=[0-9,%C]+/.test(b)), 'View beacon is sent for visible blocks');
const wallpaper = vp.locator('a.mc-wallpaper-link');
const wallpaperIds = await wallpaper.locator('[data-hs-ad-wallpaper]').evaluateAll(nodes => [...new Set(nodes.map(node => node.getAttribute('data-hs-ad')))]);
check(wallpaperIds.length === 1 && beacons.flatMap(body => (new URLSearchParams(body).get('ids') || '').split(',')).filter(id => id === wallpaperIds[0]).length === 1, 'Visible desktop wallpaper counts once for all its panels');
const wallpaperClick = await visitor.request.get(new URL(await wallpaper.getAttribute('href'), base).href, { maxRedirects: 0 });
check(wallpaperClick.status() === 302 && wallpaperClick.headers().location === 'https://sirus.cc/hsmanacost', 'Built-in wallpaper click counts and uses the Sirus landing page');
await vp.screenshot({ path: `${shots}/article-1440.png`, fullPage: true });
const href = await lead.locator('a').first().getAttribute('href');
const prefetch = await visitor.request.get(href, { headers: { 'Sec-Purpose': 'prefetch' }, maxRedirects: 0 });
check(prefetch.status() === 302 && prefetch.headers().location === fixture.landing, 'Prefetch redirects normally');
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots`);
check((await rowOf('Баннер после вступления статьи').locator('.num').nth(1).textContent()).trim() === '0', 'Prefetch does not increment the click total');
const builtinHref = await secondSlide.getAttribute('href');
const builtinClick = await visitor.request.get(new URL(builtinHref, base).href, { maxRedirects: 0 });
check(builtinClick.status() === 302 && builtinClick.headers().location === 'https://sirus.cc/hsmanacost', 'Built-in Sirus click keeps its landing page');

check(/\/ad-go\/[0-9]+\/$/.test(href), 'Banner links through the click route');
const landing = await visitor.request.get(href, { maxRedirects: 0 });
check(landing.status() === 302 && landing.headers().location === fixture.landing, 'Click redirects to the advertiser');
check((landing.headers()['cache-control'] || '').includes('no-store'), 'Click redirect is not cacheable');
const slideClick = await visitor.request.get(await firstSlide.getAttribute('href'), { maxRedirects: 0 });
check(slideClick.status() === 302 && slideClick.headers().location === fixture.landing, 'Managed slide click reaches the advertiser');
const missing = await visitor.request.get(`${base}/ad-go/99999/`, { maxRedirects: 0 });
check(missing.status() === 302 && missing.headers().location === `${base}/`, 'Unknown creative goes to the home page');

// The article with the hand-placed banner and its end card switched off.
await vp.goto(fixture.manual);
const manualLead = vp.locator('.td-post-content .hs-ad--article_lead');
check(await manualLead.count() === 1 && await manualLead.evaluate(node => (node.previousElementSibling?.textContent || '').trim() === 'Три.'), 'Hand-placed banner stands after the third paragraph, not after the first');
check(await vp.locator('.td-post-content .hs-ad--promo').count() === 1, 'Place inserted from the picker is on the page');
check(await vp.locator('.hs-ad--article_end').count() === 0, 'End card switched off in the panel is not shown');

// Advertiser report: secret link from the place form, opens without an account.
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots&slot=article_lead&tab=client`);
const reportUrl = await ap.locator('#hs-ad-report-url').inputValue();
check(/\/reklama-otchet\/[a-f0-9]{24}\/$/.test(reportUrl), `Place form gives a report link: ${reportUrl}`);
const guest = await browser.newPage({ viewport: { width: 1280, height: 900 } });
watchErrors(guest);
const reportPage = await guest.goto(reportUrl);
check(reportPage.status() === 200 && (reportPage.headers()['cache-control'] || '').includes('no-store'), 'Report opens for a guest and is never cached');
check(await guest.locator('h1').textContent() === 'Отчёт о размещении' && (await guest.locator('.hs-ad-sc-report__place').textContent()).includes('Баннер после вступления статьи'), 'Report names the place');
check(await guest.locator('.hs-ad-sc-report__tile').count() === 2 && await guest.locator('.hs-ad-sc-report__days tbody tr').count() === 30, 'Report has totals and 30 days');
check((await guest.locator('meta[name="robots"]').getAttribute('content')).includes('noindex'), 'Report is hidden from search');
await guest.screenshot({ path: `${shots}/report-1280.png`, fullPage: true });
const csvFile = await guest.request.get(`${reportUrl}?csv=1`);
const csvText = await csvFile.text();
check((csvFile.headers()['content-type'] || '').startsWith('text/csv') && (csvFile.headers()['content-disposition'] || '').includes('reklama-article_lead-') && csvText.replace(/^\uFEFF/, '').startsWith('Дата;Показы;Клики;CTR'), 'Report gives the numbers as a CSV file');
check(await guest.locator('.hs-ad-sc-report__csv').count() === 1, 'Report links the CSV file');
const missingReport = await guest.goto(`${base}/reklama-otchet/${'0'.repeat(24)}/`);
check(missingReport.status() === 404, 'Unknown report link is a 404');
await guest.close();

// Category sidebar on a desktop.
await vp.goto(fixture.category);
const sidebarCard = vp.locator('.td-ss-main-sidebar > .hs-ad--category_sidebar');
report.sidebar = await sidebarCard.count();
check(report.sidebar === 1, 'Category sidebar card renders at the top of the sidebar');
check(await vp.locator('.hs-cat-head .hs-ad--category_head').count() === 1, 'Category sponsor line in the category head');
check(await vp.locator('.hs-cat-tabs .hs-ad--tab').count() === 1, 'Partner tab next to the category tabs');
check(await vp.locator('.hs-cat-list .hs-ad--category_row').evaluate(row => [...row.parentElement.children].filter(e => e.matches('article.hs-cat-row')).indexOf(row.previousElementSibling) === 1), 'Partner row is third in the category list');
await vp.locator('.hs-cat-tabs .hs-ad--tab').scrollIntoViewIfNeeded();
await vp.waitForTimeout(2500);
if (report.sidebar) await vp.screenshot({ path: `${shots}/category-1440.png`, fullPage: true });

// Dark theme.
await vp.evaluate(() => localStorage.setItem('hs-color-scheme', 'dark'));
await vp.goto(fixture.article);
await vp.locator('.hs-ad--article_end').scrollIntoViewIfNeeded();
await vp.screenshot({ path: `${shots}/article-dark-1440.png` });
await visitor.close();

await phones();

// «Вернуть прежнего партнёра» brings Playerok back to slide 1.
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots&slot=header_1`);
ap.once('dialog', dialog => dialog.accept());
await Promise.all([ap.waitForNavigation(), ap.locator('.hs-ad-edit__remove button').click()]);
check((await ap.locator('.notice').allTextContents()).join(' ').includes('Реклама снята'), 'Removal is confirmed');
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots`);
const first = ap.locator('.hs-ad-list__row', { hasText: 'Слайд 1 карусели' });
check((await first.textContent()).includes('Playerok'), 'Slide 1 shows Playerok again after «Вернуть прежнего партнёра»');
check((await rowOf('Слайд 2 карусели').locator('.num').nth(1).textContent()).trim() === '1', 'Board displays the built-in Sirus click total');
const wallpaperRow = rowOf('Фон сайта');
check(Number((await wallpaperRow.locator('.num').first().textContent()).trim()) >= 1 && (await wallpaperRow.locator('.num').nth(1).textContent()).trim() === '1', 'Board displays built-in wallpaper views and clicks');
await ap.screenshot({ path: `${shots}/admin-list-1280.png`, fullPage: true });
await wallpaperRow.getByRole('link', { name: 'Статистика — Брендирование: фон сайта', exact: true }).click();
check(await ap.getByRole('img', { name: 'Показы по дням' }).isVisible(), 'Wallpaper has a full statistics cabinet');
check((await ap.locator('.hs-ad-cab__hint').allTextContents()).some(text => text.includes('статистика встроенной рекламы')), 'Wallpaper cabinet still reports the live background until the scheduled start');
await ap.goto(`${base}/wp-admin/admin.php?page=hs-ad-slots&slot=header_2&tab=stats`);
check((await ap.locator('.hs-ad-cab__kpi', { hasText: 'Клики' }).first().locator('strong').textContent()).trim() === '1', 'Built-in Sirus cabinet displays the same total');
await admin.close();
await collector();
await browser.close();

check(report.errors.length === 0, `No page errors: ${report.errors.join('; ')}`);
writeFileSync('.artifacts/ad-slots/browser-report.json', JSON.stringify(report, null, 2));
console.log(`ad-slots browser: ${report.checks.length} checks passed, sidebar=${report.sidebar}`);
