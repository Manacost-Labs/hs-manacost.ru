import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { expect } from '@playwright/test';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

// One address, two views: /account/id<number>/ is the whole account for its owner and a public profile for others.
// Synthetic service on loopback only; never use a live site.
const root = new URL('../../', import.meta.url).pathname;
const base = '/wp-content/mu-plugins/hs-manacost-reader/', plugin = `${root}wordpress/mu-plugins/hs-manacost-reader/`;
const render = call => execFileSync('php', ['-r', String.raw`define('ABSPATH','/fixture/'); function wp_json_encode($v,$f=0){return json_encode($v,$f);} 
function hs_reader_comments_enabled(){return true;} function hs_manacost_reader_is_account_request(){return true;}
function hs_manacost_reader_default_avatar_url(){return '${base}default-avatar.webp?ver=a1b2c3d4e5f6';}
function esc_attr($s){return htmlspecialchars($s,ENT_QUOTES,'UTF-8');} function esc_html($s){return esc_attr($s);} function esc_html__($s,$d=''){return esc_attr($s);}
require $argv[1].'public-profile.php'; require $argv[1].'account.php'; echo ${call};`, plugin], { encoding: 'utf8' });
const shells = new Map([['/account/', render('hs_manacost_reader_account_shell()')]]);
for (const number of [12, 7, 8, 9, 404]) shells.set(`/account/id${number}/`, render(`hs_reader_profile_page(${number})`));
const styles = ['ui.css', 'profile.css', 'reader.css', 'reader-email.css'];
const scripts = ['bootstrap.js', 'profile-look.js', 'profile-picker.js', 'reader-email.js', 'public-profile.js', 'image-fit.js', 'profile-editor.js', 'reader.js'];
const types = { css: 'text/css', js: 'text/javascript', webp: 'image/webp', svg: 'image/svg+xml', png: 'image/png' };

const uuid = '123e4567-e89b-42d3-a456-426614174000', csrf = 'synthetic-only';
const plain = { cover: null, frame: null, nick: null, title: null, phrase: null, tone: null, effect: null, cards: [] };
const library = ['Рагнарос', 'Изера', 'Рено Джексон', 'Доктор Бум', 'Лирой Дженкинс'].map((name, index) => {
  const picture = width => `https://api.hs-manacost.ru/v1/renders/CARD_${index}/normal_${width}.webp?v=0123456789ab`;
  return { id: `CARD_${index}`, name, image: picture(256), full: picture(512) };
});
let signedIn, own, hold, writes, synced, meStatus, meRequests, publicReads, subscriber, cardsDown, cardReads, readerHold, readerFault, administrator, roleHold, roleStatus, roleReads, meHold, avatars, avatarHold;
const reset = (changes = {}) => {
  signedIn = true; hold = null; writes = []; synced = 0; meStatus = 0; meRequests = 0; publicReads = 0; subscriber = false; cardsDown = false; cardReads = 0; readerHold = null;
  readerFault = 0; administrator = false; roleHold = null; roleStatus = 200; roleReads = 0; meHold = null; avatars = []; avatarHold = null;
  own = { id: uuid, number: 12, displayName: 'Алиса', bio: 'Играю арену', favoriteClass: 'mage', twitchUrl: null, youtubeUrl: null,
    avatarUrl: null, ...plain, version: 1, ...changes };
};
const others = {
  12: () => ({ name: own.displayName, bio: own.bio, favoriteClass: own.favoriteClass, ...Object.fromEntries(Object.keys(plain).map(key => [key, own[key]])) }),
  7: () => ({ name: 'Борис', bio: '', favoriteClass: null, cover: 'ragnaros', frame: 'fire', nick: 'golden', title: 'collector', phrase: 'well-played', tone: 'oak', effect: 'ember', cards: ['CARD_1', 'GONE'] }),
  // A service of the first release and values that this version of the site does not know.
  8: () => ({ name: 'Глеб', bio: '', favoriteClass: null, cover: null, frame: null }),
  9: () => ({ name: 'Дина', bio: '', favoriteClass: null, ...plain, title: 'not-a-title', phrase: 'constructor', nick: '"><b>', tone: 'Red;', cards: ['../x', 5] }),
};
const server = createServer(async (request, response) => {
  const { pathname } = new URL(request.url, 'http://fixture');
  const json = (status, value) => {
    response.writeHead(status, { 'content-type': 'application/json', ...(request.headers['x-reader-profile'] ? { 'X-Reader-Profile': request.headers['x-reader-profile'] } : {}) });
    response.end(value === undefined ? undefined : JSON.stringify(value));
  };
  const chunks = []; for await (const chunk of request) chunks.push(chunk);
  const bytes = Buffer.concat(chunks), text = bytes.toString();
  if (shells.has(pathname)) {
    response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
    response.end(`<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Профиль</title>
      ${styles.map(name => `<link rel="stylesheet" href="${base}${name}">`).join('')}<link rel="stylesheet" href="/dark.css">
      <body style="margin:0"><div class="td-theme-wrap"><style>main{margin:auto}@media(min-width:1181px){main{max-width:1164px}}</style><main class="td-main-content-wrap mc-reader-page"><div class="td-page-content" style="max-width:1068px;margin:auto;padding:0 20px">${shells.get(pathname)}</div></main></div>
      ${scripts.map(name => `<script src="${base}${name}"></script>`).join('')}`);
    return;
  }
  if (pathname === '/dark.css') { response.writeHead(200, { 'content-type': 'text/css' }); response.end(readFileSync(`${root}wordpress/mu-plugins/manacost-color-scheme/dark.css`)); return; }
  if (pathname.startsWith('/wp-content/mu-plugins/') && !pathname.includes('..')) {
    const file = root + pathname.replace('/wp-content/', 'wordpress/');
    if (existsSync(file)) { response.writeHead(200, { 'content-type': types[pathname.split('.').at(-1)] || 'application/octet-stream' }); response.end(readFileSync(file)); return; }
  }
  if (pathname === '/wp-json/manacost-reader/v1/favorite-cards') {
    cardReads++;
    if (cardsDown) return json(500, { code: 'down' });
    const query = new URL(request.url, 'http://fixture').searchParams, ids = query.get('ids')?.split(','), text = query.get('q')?.toLowerCase();
    return json(200, { items: library.filter(card => ids ? ids.includes(card.id) : !text || card.name.toLowerCase().includes(text)) });
  }
  const reader = /^\/reader-api\/v1\/readers\/(\d+)$/.exec(pathname)?.[1];
  if (reader) {
    publicReads++; if (readerHold) await readerHold.promise;
    if (readerFault === 'drop') { request.socket.destroy(); return; }
    if (readerFault) { response.writeHead(readerFault, { 'content-type': 'text/html' }); response.end('<h1>Bad gateway</h1>'); return; }
    const profile = others[reader]?.();
    return json(profile ? 200 : 404, profile ? { profile: { id: uuid, number: Number(reader), profileUrl: `/user/${reader}/`, avatarVersion: null, avatarUrl: null,
      paidSubscriber: false, administrator: false, siteAuthor: true, twitchUrl: null, youtubeUrl: null, comments: 0, ...profile }, recent: [] } : { error: 'not_found' });
  }
  if (pathname === '/reader-auth/logout') { signedIn = false; return json(204); }
  if (pathname === '/reader-api/v1/profile' && request.method === 'PATCH') {
    if (!signedIn) return json(401, { error: 'not_authenticated' });
    const body = JSON.parse(text); writes.push(body);
    if (hold) await hold.promise;
    if (body.version !== own.version) return json(409, { error: 'version_conflict' });
    own = { ...own, ...body, version: own.version + 1 };
    return json(200, { profile: own });
  }
  if (pathname === '/reader-api/v1/profile/avatar') {
    if (request.method !== 'PUT') { response.writeHead(200, { 'content-type': 'image/webp' }); response.end(readFileSync(`${plugin}default-avatar.webp`)); return; }
    avatars.push({ type: request.headers['content-type'], bytes });
    if (avatarHold) await avatarHold.promise;
    own = { ...own, avatarUrl: `/reader-api/v1/profile/avatar?v=${avatars.length}`, version: own.version + 1 };
    return json(200, { profile: own });
  }
  if (pathname === '/reader-api/v1/community/profile' && request.method === 'PUT') {
    const { profileVersion } = JSON.parse(text);
    await new Promise(resolve => setTimeout(resolve, 100)); // The session check behind this write is slower than the look save.
    if (profileVersion !== own.version) return json(409, { error: 'profile_version_conflict' });
    synced = profileVersion;
    return json(200, {});
  }
  if (pathname === '/reader-api/v1/bootstrap' || pathname === '/reader-api/v1/me') {
    meRequests++; if (meHold) await meHold.promise;
    if (meStatus) return json(meStatus, { error: 'identity_unavailable' });
    return signedIn ? json(200, { user: { displayName: own.displayName }, profile: own, csrfToken: csrf }) : json(401, { error: 'not_authenticated' });
  }
  if (pathname === '/reader-api/v1/reading-history' && request.headers['x-reader-interests'] === 'v1') return json(200, { enabled: true, weights: {} });
  if (pathname === '/reader-api/v1/reading-history') return json(200, { items: [], nextOffset: null });
  if (pathname === '/reader-api/v1/favorites') return json(200, { items: [], nextCursor: null });
  if (pathname === '/reader-api/v1/community/activity') return json(200, { totals: { comments: 0, reactions: 0 }, comments: [], replies: [] });
  if (pathname === '/reader-api/v1/community/me') {
    roleReads++; if (roleHold) await roleHold.promise;
    if (roleStatus !== 200) return json(roleStatus, { error: 'unavailable' });
  }
  if (pathname === '/reader-api/v1/community/me') return json(200, { canModerateComments: administrator, paidSubscriber: subscriber, siteAuthor: true, commentingBlocked: false });
  return json(404, { error: 'not_found' });
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
let browser;
try {
  browser = await launchFixtureBrowser({ headless: true, ...(process.env.READER_TEST_CHROMIUM ? { executablePath: process.env.READER_TEST_CHROMIUM } : {}) });
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, serviceWorkers: 'block' });
  const page = await context.newPage();
  const errors = []; page.on('pageerror', error => errors.push(error.message));
  const remember = () => context.addCookies([{ name: 'mc_reader_signed_in', value: '1', url: origin }]);
  const path = value => expect.poll(() => new URL(page.url()).pathname).toBe(value);
  const account = page.locator('[data-mc-reader-root]'), publicView = page.locator('[data-mc-public-profile]');
  const ownHeading = account.getByRole('heading', { level: 1 }), visitorHeading = publicView.getByRole('heading', { level: 1 });

  const history = page.getByRole('tabpanel', { name: 'История' });
  const interests = history.getByRole('button', { name: /отчёт|Проверить настройку/ });
  const historyUrl = '**/reader-api/v1/reading-history';
  const changes = [], pending = Promise.withResolvers();
  let enabled = true, fault = 'owner';
  await page.route(historyUrl, async route => {
    const request = route.request(), headers = request.headers();
    if (!headers['x-reader-interests']) return route.continue();
    assert.equal(headers['x-reader-interests'], 'v1');
    assert.equal(headers['x-reader-profile'], uuid);
    if (request.method() === 'PUT') {
      assert.equal(headers['x-reader-csrf'], csrf);
      changes.push(request.postDataJSON());
      await pending.promise;
      if (fault === 'save') return route.fulfill({ status: 503 });
      enabled = changes.at(-1).enabled;
    }
    await route.fulfill({ headers: { 'X-Reader-Profile': fault === 'owner' ? 'other' : uuid }, json: { enabled: enabled, weights: {} } });
  });
  reset(); await remember(); await page.goto(origin + '/account/');
  await page.getByRole('tab', { name: 'Настройки' }).click();
  await expect(page.getByText('Учитывать мои интересы')).toHaveCount(0);
  await page.getByRole('tab', { name: 'История' }).click();
  await expect(history.getByText(/по умолчанию.*даже если раньше/i)).toBeVisible();
  await expect(history.getByText('Нет доступных статей в истории чтения.')).toBeVisible();
  const retryInterest = page.getByRole('button', { name: 'Проверить настройку' });
  await expect(retryInterest).toBeEnabled();
  await expect(history.getByText(/Не удалось подтвердить/)).toBeVisible();
  fault = null;
  await retryInterest.press('Enter');
  await expect(interests).toHaveAccessibleName('Отключить отчёт');
  await expect(interests).toBeFocused();
  await expect(history.getByText('Отчёт включён.')).toBeVisible();
  await expect(interests).toHaveAccessibleDescription(/Администраторы.*нику или номеру профиля.*по дням.*названия.*класс.*тем.*15 и 60 секунд.*закладк.*45 дней.*активное время.*минуту без действий.*удал.*новые чтения/i);
  assert.deepEqual(changes, []);
  await interests.press('Space');
  await expect(interests).toBeDisabled();
  await expect.poll(() => changes).toEqual([{ enabled: false }]);
  pending.resolve();
  await expect(interests).toHaveAccessibleName('Включить отчёт');
  await expect(history.getByText('Отчёт отключён.')).toBeVisible();
  fault = 'save';
  await interests.press('Space');
  await expect(retryInterest).toBeFocused();
  await expect(page.getByText(/Не удалось подтвердить/)).toBeVisible();
  fault = null;
  await retryInterest.click();
  await expect(interests).toHaveAccessibleName('Включить отчёт');
  await interests.press('Space');
  await expect(interests).toHaveAccessibleName('Отключить отчёт');
  assert.deepEqual(changes, [{ enabled: false }, { enabled: true }, { enabled: true }]);
  await page.unroute(historyUrl);

  // A slow write from the previous account cannot change the new owner's report setting.
  const lateWrite = Promise.withResolvers();
  await page.route(historyUrl, async route => {
    if (!route.request().headers()['x-reader-interests']) return route.continue();
    const owner = route.request().headers()['x-reader-profile'];
    if (route.request().method() === 'PUT') {
      await lateWrite.promise;
      return route.fulfill({ json: { enabled: false, weights: {} } }).catch(() => {});
    }
    assert.equal(owner, own.id);
    return route.fulfill({ headers: { 'X-Reader-Profile': owner }, json: { enabled: true, weights: {} } });
  });
  await Promise.all([page.waitForRequest(request => request.method() === 'PUT' && request.headers()['x-reader-interests'] === 'v1'), interests.press('Space')]);
  own = { ...own, id: '223e4567-e89b-42d3-a456-426614174001', displayName: 'Борис' };
  await page.evaluate(() => dispatchEvent(new Event('focus')));
  await expect(ownHeading).toHaveText('Борис');
  await expect(interests).toBeEnabled();
  lateWrite.resolve();
  await page.waitForLoadState('networkidle');
  await expect(interests).toHaveAccessibleName('Отключить отчёт');
  await page.evaluate(() => dispatchEvent(new Event('pagehide')));
  await expect(page.locator('[data-reading-interests]')).toBeDisabled();
  await expect(page.locator('[data-interests-status]')).toBeEmpty();
  await page.unroute(historyUrl);

  // The owner: /account/ opens at the numbered address and keeps working there.
  reset(); await remember();
  await page.goto(`${origin}/account/?from=header`); await path('/account/id12/');
  await expect(ownHeading).toHaveText('Алиса');
  await expect(account).toContainText('ID 12');
  assert.equal(await page.getByText('Публичный профиль').count(), 0);
  await page.reload(); await expect(ownHeading).toHaveText('Алиса');
  await expect(publicView).toBeHidden();
  await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
  assert.deepEqual(await page.getByRole('tab').evaluateAll(tabs => tabs.map(tab => tab.dataset.readerTab)), ['favorites', 'history', 'comments', 'settings']);
  const recent = { postId: 51, title: 'История мага', path: '/mage/' };
  const bookmark = { ...recent, id: uuid, createdAt: Date.now() };
  let saved = false;
  await page.route('**/reader-api/v1/reading-history', route => {
    if (route.request().headers()['x-reader-interests']) return route.continue();
    assert.equal(route.request().headers()['x-reader-profile'], uuid);
    return route.fulfill({ headers: { 'X-Reader-Profile': uuid }, json: { items: [{ ...recent, saved }], nextOffset: null } });
  });
  await page.route('**/reader-api/v1/favorites/51', route => {
    assert.equal(route.request().method(), 'PUT');
    assert.equal(route.request().headers()['x-reader-csrf'], csrf);
    saved = true;
    return route.fulfill({ status: 201, json: { saved, favorite: bookmark } });
  });
  await page.route('**/reader-api/v1/favorites', route => {
    const query = decodeURIComponent(route.request().headers()['x-reader-favorites-search'] || '');
    return route.fulfill({ headers: { 'X-Reader-Profile': uuid }, json: { items: query === 'Паладин' ? [{ ...bookmark, title: 'Паладин' }] : saved && !query ? [bookmark] : [], nextCursor: null } });
  });
  await page.getByRole('tab', { name: 'Закладки' }).press('ArrowRight');
  const historyPanel = page.getByRole('tabpanel', { name: /История/ });
  await expect(historyPanel.getByRole('link', { name: recent.title })).toHaveAttribute('href', '/mage/');
  for (const width of [320, 390, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth), 0);
  }
  await page.setViewportSize({ width: 1280, height: 900 });
  await historyPanel.getByRole('button', { name: /Сохранить/ }).press('Enter');
  await expect(historyPanel.getByText('В закладках')).toBeVisible();
  await page.getByRole('tab', { name: 'Закладки' }).click();
  await expect(page.getByRole('link', { name: recent.title })).toBeVisible();
  await page.getByRole('searchbox', { name: 'Поиск по закладкам' }).fill('Паладин');
  await expect(page.getByRole('link', { name: 'Паладин' })).toBeVisible();
  await page.unroute('**/reader-api/v1/favorites');

  await expect(page.locator('[data-reader-site-author]')).toBeVisible(); await expect(page.locator('[data-reader-administrator]')).toBeHidden();
  // Covers and frames show at once, save alone and never lose a click made during another save.
  await page.getByRole('tab', { name: 'Настройки' }).click();
  const art = account.locator('[data-profile-art]'), frame = account.locator('[data-profile-frame]');
  await expect(art).toHaveAttribute('src', /banners\/class-mage-[a-f0-9]{8}\.webp$/); await expect(frame).toBeHidden();
  await page.locator('[data-reader-display-name]').fill('Черновик имени');
  hold = Promise.withResolvers();
  await page.getByRole('button', { name: 'Рагнарос', exact: true }).click();
  await expect(art).toHaveAttribute('src', /banners\/ragnaros-[a-f0-9]{8}\.webp$/);
  await expect.poll(() => writes.length).toBe(1);
  const choose = async (tab, name) => { await page.getByRole('tab', { name: tab, exact: true }).click(); await page.getByRole('tabpanel', { name: tab, exact: true }).getByRole('button', { name, exact: true }).click(); };
  await choose('Рамка', 'Пламя');
  await expect(frame).toHaveAttribute('src', /frames\/fire-[a-f0-9]{8}\.webp$/);
  hold.resolve(); hold = null;
  await expect.poll(() => writes.length).toBe(2);
  assert.deepEqual(writes, [{ version: 1, ...plain, cover: 'ragnaros' }, { version: 2, ...plain, cover: 'ragnaros', frame: 'fire' }]);
  await expect(page.locator('[data-reader-editor-status]')).toHaveText('Оформление сохранено.');
  await page.getByRole('tab', { name: 'Обложка', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Рагнарос', exact: true })).toHaveAttribute('aria-pressed', 'true');
  await expect(page.locator('[data-reader-display-name]')).toHaveValue('Черновик имени');
  await page.getByRole('button', { name: 'По любимому классу', exact: true }).click();
  await expect.poll(() => own.cover).toBe(null);
  await expect(art).toHaveAttribute('src', /banners\/class-mage-[a-f0-9]{8}\.webp$/);

  // Name, title, phrase, colour and effect: seen in the header at once, stored as keys only.
  const hero = account.locator('[data-profile-hero]');
  await choose('Ник', 'Черновик имени Пламя'); await expect(ownHeading).toHaveAttribute('data-nick', 'fire');
  await choose('Звание', 'Завсегдатай таверны'); await expect(hero.locator('[data-profile-title]')).toHaveText('Завсегдатай таверны');
  await choose('Фраза', 'Приветствую!'); await expect(hero.locator('[data-profile-phrase]')).toHaveText('Приветствую!');
  await choose('Цвет', 'Дубовый'); await expect(hero).toHaveCSS('background-color', 'rgb(51, 32, 15)');
  await choose('Эффект', 'Снег'); await expect(hero.locator('[data-profile-effect] i')).toHaveCount(18);
  await expect.poll(() => own.effect).toBe('snow');
  assert.deepEqual({ ...plain, ...Object.fromEntries(Object.keys(plain).map(key => [key, own[key]])) }, { ...plain, frame: 'fire', nick: 'fire', title: 'tavern-regular', phrase: 'greetings', tone: 'oak', effect: 'snow' });
  await choose('Фраза', 'Без фразы'); await expect(hero.locator('[data-profile-phrase]')).toBeHidden();
  await expect.poll(() => own.phrase).toBe(null);
  assert.equal(await page.locator('[data-reader-subscriber-nicks] button:enabled').count(), 0, 'name styles of subscribers are closed without the subscription');

  // The tabs of the look work from the keyboard.
  await page.getByRole('tab', { name: 'Обложка', exact: true }).focus();
  await page.keyboard.press('ArrowLeft');
  await expect(page.getByRole('tab', { name: 'Карты', exact: true })).toBeFocused();
  await expect(page.getByRole('tabpanel', { name: 'Карты', exact: true })).toBeVisible();

  // Favourite cards: three places, search by name, a fourth card is refused with words.
  const found = page.locator('[data-reader-cards-found]'), chosen = page.locator('[data-reader-cards-chosen]'), cardsStatus = page.locator('[data-reader-cards-status]');
  await expect(found.getByRole('button')).toHaveCount(5);
  for (const name of ['Рагнарос', 'Изера', 'Доктор Бум']) await found.getByRole('button', { name }).click();
  await expect(chosen.getByRole('button')).toHaveCount(3);
  await expect.poll(() => own.cards).toEqual(['CARD_0', 'CARD_1', 'CARD_3']);
  await found.getByRole('button', { name: 'Рено Джексон' }).click();
  await expect(cardsStatus).toHaveText('Уже выбраны три карты. Уберите одну, чтобы добавить эту.');
  await chosen.getByRole('button', { name: 'Изера' }).focus(); await page.keyboard.press('Enter');
  await expect(chosen.getByRole('button')).toHaveCount(2); await expect(chosen.locator('li')).toHaveCount(3);
  await expect(chosen.getByRole('button', { name: 'Доктор Бум' })).toBeFocused();
  await expect.poll(() => own.cards).toEqual(['CARD_0', 'CARD_3']);
  await page.getByRole('searchbox', { name: 'Найти карту' }).fill('рено'); await expect(found.getByRole('button')).toHaveCount(1);
  await page.getByRole('searchbox', { name: 'Найти карту' }).fill('нет такой'); await expect(cardsStatus).toHaveText('Таких карт нет.');
  cardsDown = true; await page.getByRole('searchbox', { name: 'Найти карту' }).fill('бум'); await expect(cardsStatus).toContainText('Не удалось загрузить карты');
  cardsDown = false; await page.keyboard.press('Enter'); await expect(found.getByRole('button', { name: 'Доктор Бум' })).toHaveAttribute('aria-pressed', 'true');
  const cardsRow = account.locator('[data-profile-cards]'); await expect(cardsRow).toBeHidden();
  await page.getByRole('tab', { name: 'Закладки' }).click();
  await expect(cardsRow.getByRole('link')).toHaveCount(2);
  await expect(cardsRow.getByRole('link', { name: 'Рагнарос' })).toHaveAttribute('href', library[0].full);
  await page.getByRole('tab', { name: 'Настройки' }).click();

  // A random look fills everything except the cards and never takes a closed name style.
  await page.getByRole('button', { name: 'Случайный образ' }).click();
  await expect.poll(() => own.phrase).not.toBe(null);
  for (const key of ['cover', 'frame', 'nick', 'title', 'tone', 'effect']) assert.equal(typeof own[key], 'string', key);
  assert.ok(!['golden', 'diamond', 'rainbow', 'arcane', 'void'].includes(own.nick)); assert.deepEqual(own.cards, ['CARD_0', 'CARD_3']);
  await page.getByRole('tab', { name: 'Обложка', exact: true }).click();

  // A look chosen while the name is being saved must not leave the former name under the comments.
  hold = Promise.withResolvers();
  await page.locator('[data-reader-display-name]').fill('Алиса Новая');
  await page.locator('[data-reader-save-profile]').click();
  await expect.poll(() => writes.at(-1).displayName).toBe('Алиса Новая');
  await page.getByRole('button', { name: 'Диабло, Владыка Ужаса', exact: true }).click();
  hold.resolve(); hold = null;
  await expect.poll(() => own.cover).toBe('diablo');
  await expect.poll(() => synced).toBe(own.version);

  // Leaving the account shows the login form at /account/ without a reload.
  await page.getByRole('button', { name: 'Выйти', exact: true }).click();
  await path('/account/'); await expect(page.locator('[data-reader-guest]')).toBeVisible();
  await expect(publicView).toHaveCount(1); await expect(publicView).toBeHidden();
  await expect(account.locator('[data-reader-identity]')).toHaveText('');

  assert.equal(await page.title(), 'Личный кабинет', 'the login form is not titled with the former name');
  reset(); readerHold = Promise.withResolvers(); await remember(); await page.goto(`${origin}/account/id12/`);
  await page.getByRole('button', { name: 'Выйти', exact: true }).click(); await path('/account/');
  const late = page.waitForResponse(/readers\/12$/); readerHold.resolve(); await (await late).finished();
  await expect(publicView.locator('[data-public-profile-name]')).toHaveText('Алиса');
  assert.equal(await page.title(), 'Личный кабинет', 'nor by an answer that came after the logout');

  // Another reader signs in after the logout: the tab does not take the title from the number opened before.
  reset(); readerHold = Promise.withResolvers(); await remember(); await page.goto(`${origin}/account/id12/`);
  await page.getByRole('button', { name: 'Выйти', exact: true }).click(); await path('/account/');
  signedIn = true; own = { ...own, id: '223e4567-e89b-42d3-a456-426614174000', number: 9, displayName: 'Вера' };
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await path('/account/id9/'); await expect(ownHeading).toHaveText('Вера');
  const former = page.waitForResponse(/readers\/12$/); readerHold.resolve(); await (await former).finished();
  await expect(publicView.locator('[data-public-profile-name]')).not.toHaveText('');
  assert.equal(await page.title(), 'Личный кабинет', 'the answer about number 12 does not title the account number 9');

  // An expired session clears the account; another account in the same tab sees this address as a visitor.
  reset(); await remember();
  await page.goto(`${origin}/account/id12/`); await expect(ownHeading).toHaveText('Алиса');
  own = { ...own, id: '223e4567-e89b-42d3-a456-426614174000', number: 9, displayName: 'Вера' };
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect(visitorHeading).toBeVisible(); await expect(account).toBeHidden();
  await expect(account.locator('[data-reader-identity]')).toHaveText('');
  await path('/account/id12/');
  reset(); await page.goto(`${origin}/account/id12/`); await expect(ownHeading).toHaveText('Алиса');
  signedIn = false; await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await path('/account/'); await expect(page.locator('[data-reader-guest]')).toBeVisible();
  await expect(account.locator('[data-reader-identity]')).toHaveText('');

  // When the identity service is down the owner sees the public view, and the account opens on the next focus.
  reset(); meStatus = 503; await remember();
  await page.goto(`${origin}/account/id12/`); await expect(visitorHeading).toHaveText('Алиса');
  meStatus = 0; await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect(ownHeading).toHaveText('Алиса'); await expect(publicView).toBeHidden();

  // A subscriber may wear the closed name styles; when the subscription ends the owner sees what others see.
  reset({ nick: 'golden' }); subscriber = true; await remember();
  await page.goto(`${origin}/account/`); await expect(ownHeading).toHaveAttribute('data-nick', 'golden');
  await page.getByRole('tab', { name: 'Настройки' }).click();
  await expect(page.locator('[data-reader-subscriber-nicks] button:enabled')).toHaveCount(5);
  await choose('Ник', 'Алиса Бездна'); await expect.poll(() => own.nick).toBe('void');
  subscriber = false; await page.reload(); await expect(page.locator('[data-reader-nick="void"]')).toBeDisabled();
  await expect(ownHeading).not.toHaveAttribute('data-nick');

  // A service of the first release stores a cover and a frame: the rest is not offered and not sent.
  reset(); for (const key of ['nick', 'title', 'phrase', 'tone', 'effect', 'cards']) delete own[key];
  await page.goto(`${origin}/account/`); await path('/account/id12/');
  await page.getByRole('tab', { name: 'Настройки' }).click();
  await expect(page.locator('[data-reader-look-tab]:visible')).toHaveText(['Обложка', 'Рамка']);
  await expect(page.getByRole('button', { name: 'Случайный образ' })).toBeHidden();
  await choose('Рамка', 'Лёд'); await expect.poll(() => own.frame).toBe('frost');
  assert.deepEqual(writes, [{ version: 1, cover: null, frame: 'frost' }]);

  // A service without the look fields hides the pickers instead of offering a choice it cannot save.
  reset(); own = Object.fromEntries(Object.entries(own).filter(([key]) => !['cover', 'frame'].includes(key))); await remember();
  await page.goto(`${origin}/account/`); await path('/account/id12/');
  await page.getByRole('tab', { name: 'Настройки' }).click();
  await expect(page.locator('[data-reader-save-profile]')).toBeVisible(); await expect(page.locator('[data-reader-look]')).toBeHidden();

  // An older service without numbers keeps the account at /account/.
  reset({ number: undefined }); await remember();
  await page.goto(`${origin}/account/`); await expect(ownHeading).toHaveText('Алиса'); await path('/account/');

  // A chosen card that left the library holds no place, and a failed answer is not asked for again on every letter.
  reset({ cards: ['CARD_0', 'CARD_1', 'GONE'] }); await remember(); await page.goto(`${origin}/account/id12/`);
  await page.getByRole('tab', { name: 'Настройки' }).click(); await page.getByRole('tab', { name: 'Карты', exact: true }).click();
  await expect(chosen.getByRole('button')).toHaveCount(2);
  await found.getByRole('button', { name: 'Доктор Бум' }).click();
  await expect.poll(() => own.cards).toEqual(['CARD_0', 'CARD_1', 'CARD_3']);
  reset({ cards: ['CARD_0'] }); cardsDown = true; await page.goto(`${origin}/account/id12/`);
  await page.getByRole('tab', { name: 'Настройки' }).click();
  await page.waitForLoadState('networkidle'); const asked = cardReads; assert.ok(asked > 0);
  await account.locator('[data-reader-bio]').pressSequentially('Играю', { delay: 60 }); assert.equal(cardReads, asked);

  // Another reader's address: public view for a signed-in visitor, and nothing private is in it.
  reset(); await remember();
  await page.goto(`${origin}/account/id7/`); await expect(visitorHeading).toHaveText('Борис');
  await expect(account).toBeHidden(); await path('/account/id7/');
  await expect(page.getByRole('tab')).toHaveCount(0);
  await expect(page.getByRole('button', { name: /Изменить профиль|Выйти/ })).toHaveCount(0);
  await expect(publicView.locator('[data-profile-art]')).toHaveAttribute('src', /banners\/ragnaros-[a-f0-9]{8}\.webp$/);
  await expect(publicView.locator('[data-profile-frame]')).toHaveAttribute('src', /frames\/fire-[a-f0-9]{8}\.webp$/);
  await expect(publicView.locator('[data-public-profile-site-author]')).toHaveText('Автор'); await expect(publicView.locator('[data-public-profile-site-author]')).toBeVisible();
  await expect(publicView.locator('[data-public-profile-administrator]')).toBeHidden();
  await expect(visitorHeading).toHaveAttribute('data-nick', 'golden');
  await expect(publicView.locator('[data-profile-title]')).toHaveText('Коллекционер');
  await expect(publicView.locator('[data-profile-phrase]')).toHaveText('Хорошо сыграно!');
  await expect(publicView.locator('[data-profile-hero]')).toHaveCSS('background-color', 'rgb(51, 32, 15)');
  await expect(publicView.locator('[data-profile-cards] li')).toHaveCount(1); // The library does not have the second card any more.
  assert.equal(await page.title(), 'Борис — профиль читателя');
  // The site's viewer opens a favourite card and nothing of the header.
  await page.route('https://api.hs-manacost.ru/**', route => route.fulfill({ contentType: 'image/png', body: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64') }));
  await page.addStyleTag({ path: `${root}wordpress/mu-plugins/hs-manacost-lightbox/lightbox.css` });
  await page.addScriptTag({ path: `${root}wordpress/mu-plugins/hs-manacost-lightbox/lightbox.js` });
  await publicView.locator('.mc-profile__avatar').click({ force: true }); await expect(page.getByRole('dialog')).toHaveCount(0);
  const favoriteCard = publicView.locator('[data-profile-cards]').getByRole('link', { name: 'Изера' });
  await favoriteCard.click(); await expect(page.getByRole('dialog').getByRole('img', { name: 'Изера' })).toHaveAttribute('src', library[1].full);
  await page.keyboard.press('Escape'); await expect(page.getByRole('dialog')).toHaveCount(0); await expect(favoriteCard).toBeFocused();
  const reads = meRequests;
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect(visitorHeading).toHaveText('Борис');
  assert.equal(meRequests, reads, 'somebody else\'s profile does not ask for the account again');

  // A visitor who is not signed in sees the same address as a public profile, never the login form.
  reset(); signedIn = false; await context.clearCookies();
  await page.goto(`${origin}/account/id12/`); await expect(visitorHeading).toHaveText('Алиса');
  await expect(page.locator('[data-reader-guest]')).toBeHidden(); await path('/account/id12/');
  await page.goto(`${origin}/account/id404/`); await expect(publicView).toContainText('Такого профиля нет');
  assert.ok(publicReads >= 2);

  // The first service and unknown values give a plain profile, not a broken one.
  for (const [number, name] of [[8, 'Глеб'], [9, 'Дина']]) {
    await page.goto(`${origin}/account/id${number}/`); await expect(visitorHeading).toHaveText(name);
    await expect(visitorHeading).not.toHaveAttribute('data-nick');
    for (const part of ['title', 'phrase', 'effect', 'cards', 'frame']) await expect(publicView.locator(`[data-profile-${part}]`)).toBeHidden();
    await expect(publicView.locator('[data-profile-hero]')).toHaveCSS('background-color', 'rgb(7, 32, 53)');
  }

  // The dark theme script, which lightens dark letters, leaves the parchment bubble alone.
  await context.addInitScript(() => localStorage.setItem('hs-color-scheme', 'dark'));
  await page.goto(`${origin}/account/id7/`); await page.evaluate(() => { document.documentElement.dataset.hsTheme = 'dark'; });
  await page.addScriptTag({ path: `${root}wordpress/mu-plugins/manacost-color-scheme/toggle.js` });
  await page.evaluate(() => { const probe = document.createElement('p'); probe.dataset.readerProbe = ''; probe.style.color = '#2b1a0c'; probe.textContent = 'x'; document.querySelector('[data-public-profile-feed]').append(probe); });
  await expect(page.locator('[data-reader-probe]')).not.toHaveCSS('color', 'rgb(43, 26, 12)');
  await expect(publicView.locator('[data-profile-phrase]')).toHaveCSS('color', 'rgb(43, 26, 12)');
  await expect(publicView.locator('[data-profile-title]')).toHaveCSS('color', 'rgb(240, 196, 98)');

  // Without motion the marks stand still and nothing turns.
  await page.emulateMedia({ reducedMotion: 'reduce' }); await page.goto(`${origin}/account/id7/`);
  await expect(visitorHeading).toHaveCSS('animation-name', 'none');
  await expect(publicView.locator('[data-profile-effect] i').first()).toHaveCSS('animation-name', 'none');
  await expect(publicView.locator('[data-profile-effect] i').first()).toHaveCSS('opacity', '0.7');
  await page.emulateMedia({ reducedMotion: null });

  // Every settings tab fits a phone, and the phrases stay fingers apart from each other.
  reset({ displayName: 'Самое длинное имя читателя без обрезки', frame: 'dragon', nick: 'card', title: 'control-player', phrase: 'well-played', cards: ['CARD_0', 'CARD_1', 'CARD_3'] }); await remember();
  await page.goto(`${origin}/account/`); await page.getByRole('tab', { name: 'Настройки' }).click();
  for (const width of [320, 390, 560, 700, 768, 1280]) {
    await page.setViewportSize({ width, height: 900 });
    for (const tab of await page.locator('[data-reader-look-tab]').all()) {
      await tab.click();
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth), 0, `${await tab.textContent()} fits ${width}px`);
    }
    await page.getByRole('tab', { name: 'Фраза', exact: true }).click();
    const boxes = await page.locator('.mc-reader__emotes button').evaluateAll(nodes => nodes.map(node => node.getBoundingClientRect().toJSON()));
    assert.ok(boxes.every(box => box.height >= 44), `phrases are easy to press at ${width}px`);
    for (const [index, box] of boxes.entries()) for (const other of boxes.slice(index + 1)) {
      assert.ok(box.right <= other.left || other.right <= box.left || box.bottom <= other.top || other.bottom <= box.top, `phrases do not overlap at ${width}px`);
    }
  }
  await page.setViewportSize({ width: 1280, height: 900 });

  // The header takes the white field from edge to edge right under the site menu, and the art has no bars beside or above it.
  for (const width of [320, 390, 768, 1019, 1180, 1181, 1280]) {
    await page.setViewportSize({ width, height: 900 });
    const [field, block, picture] = await Promise.all([page.locator('main'), hero, art].map(node => node.boundingBox()));
    for (const [name, box] of [['header', block], ['art', picture]]) {
      assert.ok(Math.abs(box.x - field.x) < 1 && Math.abs(box.width - field.width) < 1 && Math.abs(box.y - field.y) < 1, `the ${name} leaves no white around it at ${width}px`);
    }
    // On a phone the art stands above the text, on wider screens behind it.
    assert.ok(width < 701 ? picture.height === 300 : Math.abs(picture.height - block.height) < 1, `the art has its height at ${width}px`);
  }
  // Below the header the look stays in sight over the pinned tabs, and a choice made there is seen at once.
  const strip = page.locator('[data-reader-live]');
  await page.getByRole('tab', { name: 'Рамка', exact: true }).click(); await page.evaluate(() => scrollTo(0, 0)); await expect(strip).toBeHidden();
  await page.setViewportSize({ width: 1280, height: 600 });
  await page.locator('[data-reader-frame="winter"]').scrollIntoViewIfNeeded(); await page.mouse.move(640, 300); await page.mouse.wheel(0, 120);
  await expect(strip).toBeVisible(); await expect(page.getByRole('tab', { name: 'Рамка', exact: true })).toBeInViewport();
  await page.locator('[data-reader-frame="winter"]').click();
  await expect(strip.locator('.mc-profile__frame')).toHaveAttribute('src', /frames\/winter-[a-f0-9]{8}\.webp$/);
  await expect(strip.locator('.mc-profile__name')).toHaveText('Самое длинное имя читателя без обрезки');
  assert.equal(await strip.locator('a,button,h1,[id]').count(), 0, 'the strip repeats the look and adds nothing to press or read twice');
  await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
  // Another list opens from its first row, not from the place where the longer one was left.
  await page.getByRole('tab', { name: 'Звание', exact: true }).click();
  await expect(page.locator('[data-reader-title=""]')).toBeInViewport({ ratio: 1 });
  assert.ok(await page.evaluate(() => document.querySelector('[data-reader-look-bar]').getBoundingClientRect().bottom <= document.querySelector('[data-reader-title]').getBoundingClientRect().top), 'the pinned tabs do not cover the first row');
  await page.setViewportSize({ width: 1280, height: 900 });

  // The header keeps its navy cover and readable text in both themes, without a sideways scroll.
  for (const [theme, where] of [['light', '/account/id12/'], ['dark', '/account/id12/'], ['dark', '/account/id8/']]) {
    reset({ displayName: 'Очень длинное имя читателя без сокращений', cover: 'illidan', frame: 'legend' }); await remember();
    await page.goto(origin + where);
    await page.evaluate(value => { document.documentElement.dataset.hsTheme = value; }, theme);
    const heading = page.getByRole('heading', { level: 1 }); await expect(heading).toHaveCSS('color', 'rgb(255, 255, 255)');
    await expect(page.locator('[data-profile-hero]:visible')).toHaveCSS('background-color', 'rgb(7, 32, 53)');
    for (const width of [320, 375, 390, 430, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth), 0, `${where} ${theme} fits ${width}px`);
    }
  }

  // Faults that readers met, each one with the way it looked before.
  await page.setViewportSize({ width: 1280, height: 900 });
  const editorStatus = page.locator('[data-reader-editor-status]'), save = page.getByRole('button', { name: 'Сохранить изменения' });
  const settings = async (changes, prepare) => {
    reset(changes); prepare?.(); await remember();
    await page.goto(`${origin}/account/`); await page.getByRole('tab', { name: 'Настройки' }).click();
    await expect(page.locator('[data-reader-display-name]')).toHaveValue(own.displayName);
  };
  const asksBeforeLeaving = () => page.evaluate(() => !dispatchEvent(new Event('beforeunload', { cancelable: true })));
  const faults = {
    async 'the marks of the owner survive a focus check and a save made during it'() {
      const mug = page.locator('[data-reader-administrator]'), crown = page.locator('[data-reader-paid]');
      await settings({}, () => { administrator = subscriber = true; });
      await expect(mug).toBeVisible(); await expect(crown).toBeVisible();
      roleHold = Promise.withResolvers(); meHold = Promise.withResolvers();
      const before = meRequests; await page.evaluate(() => dispatchEvent(new Event('focus')));
      await expect.poll(() => meRequests).toBe(before + 1);
      await expect(mug).toBeVisible(); await expect(crown).toBeVisible();
      await page.getByRole('button', { name: 'Рагнарос', exact: true }).click(); await expect(editorStatus).toHaveText('Оформление сохранено.');
      meHold.resolve(); meHold = null; roleHold.resolve(); roleHold = null;
      await expect(mug).toBeVisible(); await expect(crown).toBeVisible();
      // The answer decides: a lost subscription takes the crown away, and without an answer there are no marks.
      subscriber = false; await page.evaluate(() => dispatchEvent(new Event('focus'))); await expect(crown).toBeHidden(); await expect(mug).toBeVisible();
      roleStatus = 503; await page.evaluate(() => dispatchEvent(new Event('focus'))); await expect(mug).toBeHidden();
    },
    async 'another account does not inherit the marks'() {
      await settings({}, () => { administrator = subscriber = true; });
      await expect(page.locator('[data-reader-subscriber-nicks] button:enabled')).toHaveCount(5);
      roleHold = Promise.withResolvers(); own = { ...own, id: '223e4567-e89b-42d3-a456-426614174001', displayName: 'Борис' }; administrator = subscriber = false;
      const before = roleReads; await page.evaluate(() => dispatchEvent(new Event('focus'))); await expect.poll(() => roleReads).toBe(before + 1);
      await expect(ownHeading).toHaveText('Борис');
      await expect(page.locator('[data-reader-administrator]')).toBeHidden(); await expect(page.locator('[data-reader-paid]')).toBeHidden();
      await expect(page.locator('[data-reader-subscriber-nicks] button:enabled')).toHaveCount(0);
      roleHold.resolve(); roleHold = null;
    },
    async 'a click before the roles arrive does not lock the styles of a subscriber'() {
      await settings({}, () => { subscriber = true; roleHold = Promise.withResolvers(); });
      await page.getByRole('button', { name: 'Рагнарос', exact: true }).click(); await expect(editorStatus).toHaveText('Оформление сохранено.');
      roleHold.resolve(); roleHold = null;
      await expect(page.locator('[data-reader-subscriber-nicks] button:enabled')).toHaveCount(5);
      await expect(page.locator('[data-reader-paid]')).toBeVisible();
    },
    async 'a profile that did not load is not called missing and loads again'() {
      reset(); signedIn = false; await context.clearCookies();
      const again = publicView.getByRole('button', { name: 'Повторить' }), message = publicView.locator('[data-public-profile-status]');
      for (const fault of [502, 503, 504, 429, 'drop']) {
        readerFault = fault; await page.goto(`${origin}/account/id7/`);
        await expect(again).toBeVisible(); await expect(message).toHaveText(/временно недоступен|не загрузился/); await expect(visitorHeading).toBeHidden();
        if (fault === 502) { await again.press('Enter'); await expect(again).toBeFocused(); }
        readerFault = 0; await again.click();
        await expect(visitorHeading).toHaveText('Борис'); await expect(again).toBeHidden(); await expect(message).toHaveText('');
      }
      await page.goto(`${origin}/account/id404/`); await expect(message).toHaveText(/^Такого профиля нет/); await expect(again).toBeHidden();
    },
    async 'pasted channel links are saved as the channel itself'() {
      await settings();
      const twitch = page.locator('[data-reader-twitch]'), youtube = page.locator('[data-reader-youtube]');
      for (const [given, expected] of [
        [['m.twitch.tv/Mana_Cost/videos', 'https://youtube.com/@Manacost?si=AbC_123'], ['https://www.twitch.tv/mana_cost', 'https://www.youtube.com/@Manacost']],
        [['http://twitch.tv/mana_cost?tt=1', 'youtube.com/@Манакост/'], ['https://www.twitch.tv/mana_cost', `https://www.youtube.com/@${encodeURIComponent('Манакост')}`]],
        [['', 'https://m.youtube.com/channel/UCabcdefghijklmnopqrstuv/videos'], [null, 'https://www.youtube.com/channel/UCabcdefghijklmnopqrstuv']],
      ]) {
        const before = writes.length; await twitch.fill(given[0]); await youtube.fill(given[1]);
        await expect(account.locator('[data-reader-youtube-mark]')).toHaveAttribute('href', expected[1]);
        await save.click(); await expect.poll(() => writes.length).toBe(before + 1);
        assert.deepEqual([writes.at(-1).twitchUrl, writes.at(-1).youtubeUrl], expected);
        await expect(editorStatus).toHaveText('Изменения сохранены.'); await expect(youtube).toHaveValue(expected[1]);
      }
      const before = writes.length;
      for (const wrong of ['https://youtube.com/watch?v=abcdefghijk', 'https://evil.test/@Manacost', 'javascript:alert(1)', 'https://user:pass@youtube.com/@Manacost']) {
        await youtube.fill(wrong); await expect(account.locator('[data-reader-youtube-mark]')).toBeHidden(); await save.click();
        assert.match(await youtube.evaluate(node => node.validationMessage), /youtube\.com\/@/, wrong);
      }
      assert.equal(writes.length, before);
    },
    async 'an invisible name is refused, and outer spaces do not leave the form unsaved'() {
      await settings();
      const name = page.locator('[data-reader-display-name]'), bio = page.locator('[data-reader-bio]');
      for (const empty of ['\u3164\u3164\u3164', '\u200b\u200b\u200b', '\u2800\u2800']) {
        await name.fill(empty); await save.click(); assert.match(await name.evaluate(node => node.validationMessage), /видимая/);
      }
      assert.equal(writes.length, 0);
      await name.fill('  🃏🃏 '); await bio.fill('Играю арену\n\n'); await save.click();
      await expect(editorStatus).toHaveText('Изменения сохранены.');
      assert.deepEqual([writes[0].displayName, writes[0].bio], ['🃏🃏', 'Играю арену']);
      await expect(page.locator('[data-reader-preview-label]')).toBeHidden(); assert.equal(await asksBeforeLeaving(), false);
    },
    async 'a description of line breaks does not push the page away'() {
      reset({ bio: `Верх${'\n'.repeat(270)}Низ` }); await remember();
      await page.goto(`${origin}/account/`); await expect(ownHeading).toHaveText('Алиса');
      for (const width of [390, 1280]) {
        await page.setViewportSize({ width, height: 900 });
        assert.ok((await hero.boundingBox()).height < 1100, `the header keeps its height at ${width}px`);
      }
      // Any ordinary 280 characters are still seen to the end, on the narrowest phone too.
      own.bio = 'Щука '.repeat(56).trim(); await page.reload(); await page.setViewportSize({ width: 320, height: 900 });
      await expect(account.locator('[data-reader-preview-bio]')).toHaveText(own.bio);
      assert.ok(await account.locator('[data-reader-preview-bio]').evaluate(node => node.scrollHeight <= node.clientHeight), 'the whole text is visible');
      own.bio = Array.from({ length: 17 }, (_, index) => `${index + 1}. Колода`).join('\n'); await page.reload(); await expect(account.locator('[data-reader-preview-bio]')).toContainText('17. Колода');
      assert.ok(await account.locator('[data-reader-preview-bio]').evaluate(node => node.scrollHeight <= node.clientHeight), 'a list of short lines is visible too');
      await page.setViewportSize({ width: 1280, height: 900 });
    },
    async 'unsaved text asks before leaving and before the logout'() {
      await settings();
      assert.equal(await asksBeforeLeaving(), false);
      await page.locator('[data-reader-bio]').fill('Новый текст'); assert.equal(await asksBeforeLeaving(), true);
      page.once('dialog', dialog => dialog.dismiss()); await page.getByRole('button', { name: 'Выйти', exact: true }).click();
      assert.equal(signedIn, true); await expect(page.locator('[data-reader-bio]')).toHaveValue('Новый текст');
      await page.locator('[data-reader-bio]').fill('Играю арену'); assert.equal(await asksBeforeLeaving(), false, 'text typed back needs no question');
      await page.locator('[data-reader-bio]').fill('Новый текст'); page.once('dialog', dialog => dialog.accept());
      await page.getByRole('button', { name: 'Выйти', exact: true }).click(); await expect.poll(() => signedIn).toBe(false);
      assert.equal(await asksBeforeLeaving(), false);
    },
    async 'text typed before the session ended returns after the sign-in, only to the same profile'() {
      const name = page.locator('[data-reader-display-name]'), bio = page.locator('[data-reader-bio]');
      const stored = () => page.evaluate(() => sessionStorage.getItem('hs-reader-profile-draft'));
      const waiting = account.getByText('несохранённый текст профиля вернётся в форму'), settingsTab = page.getByRole('tab', { name: 'Настройки' });
      const type = async () => { await settings(); await name.fill('Новое имя'); await bio.fill('Длинный рассказ'); await page.locator('[data-reader-twitch]').fill('twitch.tv/mana'); };
      const expire = async how => { signedIn = false; await (how === 'save' ? save.click() : page.evaluate(() => dispatchEvent(new Event('focus')))); await expect(waiting).toBeVisible(); };
      for (const how of ['focus', 'save']) {
        await type(); await expire(how);
        await page.evaluate(() => dispatchEvent(new Event('focus'))); await page.waitForLoadState('networkidle'); await expect(waiting).toBeVisible(); // The next check does not hide the reason.
        await expect(bio).toBeHidden(); await expect(bio).toHaveValue(''); assert.equal(await asksBeforeLeaving(), false, 'the way to the sign-in is free');
        // The sign-in leads through other pages; the failed first try changes nothing.
        await page.goto(`${origin}/account/?login=failed`); await expect(account.getByText('Не получилось завершить вход')).toBeVisible();
        signedIn = true; await page.goto(`${origin}/account/`);
        await expect(settingsTab).toHaveAttribute('aria-selected', 'true'); await expect(name).toHaveValue('Новое имя'); await expect(bio).toHaveValue('Длинный рассказ');
        await expect(editorStatus).toHaveText('Несохранённый текст на месте. Проверьте его и сохраните.'); assert.equal(await stored(), null);
        await save.click(); await expect(editorStatus).toHaveText('Изменения сохранены.'); assert.equal(own.bio, 'Длинный рассказ'); assert.equal(own.twitchUrl, 'https://www.twitch.tv/mana');
      }
      // The sign-in in another tab is enough too.
      await type(); await expire('focus'); signedIn = true; await page.evaluate(() => dispatchEvent(new Event('focus'))); await expect(bio).toHaveValue('Длинный рассказ');
      // Another account, an old text and a damaged record return nothing and leave nothing behind.
      await type(); await expire('focus'); signedIn = true; own = { ...own, id: '223e4567-e89b-42d3-a456-426614174001', displayName: 'Борис', bio: '' };
      await page.goto(`${origin}/account/`); await expect(ownHeading).toHaveText('Борис'); await expect(bio).toHaveValue(''); assert.equal(await stored(), null);
      for (const record of [{ id: own.id, at: Date.now() - 36e5 - 1000, displayName: 'Старое', bio: 'Старое' }, 'не запись', null]) {
        await page.evaluate(value => sessionStorage.setItem('hs-reader-profile-draft', JSON.stringify(value)), record);
        await page.reload(); await expect(ownHeading).toHaveText('Борис'); await expect(bio).toHaveValue(''); assert.equal(await stored(), null);
      }
      // A page that nobody has touched yet leaves without a question, so the returned text waits again.
      await type(); await expire('focus'); signedIn = true;
      const fresh = await context.newPage(), cdp = await context.newCDPSession(fresh);
      const quiet = async expression => (await cdp.send('Runtime.evaluate', { expression, userGesture: false, returnByValue: true })).result.value;
      const record = await stored(); await fresh.addInitScript(value => { if (!sessionStorage.getItem('seen')) { sessionStorage.setItem('seen', '1'); sessionStorage.setItem('hs-reader-profile-draft', value); } }, record);
      let questions = 0; fresh.on('dialog', dialog => { questions++; void dialog.accept(); });
      const back = () => expect.poll(() => quiet("document.querySelector('[data-reader-bio]')?.value")).toBe('Длинный рассказ');
      await fresh.goto(`${origin}/account/`); await back(); assert.equal(await quiet('navigator.userActivation.hasBeenActive'), false);
      await fresh.reload(); await back(); assert.equal(questions, 0); await fresh.close(); await page.evaluate(() => sessionStorage.removeItem('hs-reader-profile-draft'));
      // Whoever was asked and left has lost the text by choice. Safari on a phone never asks, so there it waits. The logout keeps nothing.
      await type(); assert.equal(await asksBeforeLeaving(), true); await page.evaluate(() => dispatchEvent(new Event('pagehide'))); assert.equal(await stored(), null);
      await type(); await page.evaluate(() => dispatchEvent(new Event('pagehide'))); assert.ok(await stored());
      await page.goto(`${origin}/account/`); await expect(bio).toHaveValue('Длинный рассказ');
      await page.evaluate(() => sessionStorage.setItem('hs-reader-comment-draft', '{"postId":7,"body":"Комментарий"}'));
      page.once('dialog', dialog => dialog.accept()); await page.getByRole('button', { name: 'Выйти', exact: true }).click(); await expect.poll(() => signedIn).toBe(false); assert.equal(await stored(), null);
      assert.equal(await page.evaluate(() => sessionStorage.getItem('hs-reader-comment-draft')), null, 'the text of a comment goes with the logout too');
    },
    async 'a signed-in reader sees somebody else at once'() {
      reset(); await remember(); await page.goto(`${origin}/account/`); await expect(ownHeading).toHaveText('Алиса');
      await page.evaluate(() => sessionStorage.setItem('mc_reader_number', '12')); // header-session.js does this on every page.
      meHold = Promise.withResolvers();
      await page.goto(`${origin}/account/id7/`); await expect(visitorHeading).toHaveText('Борис'); await expect(visitorHeading).toBeVisible();
      await page.goto(`${origin}/account/id12/`); await expect(page.locator('[data-profile-page]')).toHaveAttribute('data-profile-view', 'pending');
      meHold.resolve(); meHold = null; await expect(ownHeading).toBeVisible();
      // A number left by another account on this device only decides what is shown first.
      await page.evaluate(() => sessionStorage.setItem('mc_reader_number', '77')); await page.reload(); await expect(ownHeading).toBeVisible();
      await page.evaluate(() => sessionStorage.removeItem('mc_reader_number'));
    },
    async 'a photo of a phone is made small in the browser and has time to arrive'() {
      await settings();
      // 20 megapixels and more than 4 MB: red sides and a green middle, so the cut is seen in the result.
      const sent = await page.evaluate(async () => {
        const canvas = Object.assign(document.createElement('canvas'), { width: 5200, height: 3900 }), context = canvas.getContext('2d');
        context.fillStyle = '#f00'; context.fillRect(0, 0, 5200, 3900); context.fillStyle = '#0a0'; context.fillRect(650, 0, 3900, 3900);
        for (let index = 0; index < 60000; index++) { context.fillStyle = `rgb(0,${140 + index % 60},0)`; context.fillRect(700 + (index * 7919) % 3780, (index * 104729) % 3880, 9, 9); }
        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 1));
        const files = new DataTransfer(); files.items.add(new File([blob], 'photo.jpg', { type: 'image/jpeg' }));
        const input = document.querySelector('[data-reader-avatar-input]'); input.files = files.files; input.dispatchEvent(new Event('change', { bubbles: true }));
        return blob.size;
      });
      assert.ok(sent > 4 * 1024 * 1024, `the photo is over the limit of the service: ${sent}`);
      await expect(editorStatus).toHaveText('Аватар обновлён.', { timeout: 20000 });
      assert.equal(avatars.length, 1); assert.ok(avatars[0].bytes.length < 128 * 1024, `${avatars[0].bytes.length} bytes are sent`);
      const result = await page.evaluate(async ({ data, type }) => {
        const bitmap = await createImageBitmap(await (await fetch(`data:${type};base64,${data}`)).blob());
        const canvas = Object.assign(document.createElement('canvas'), { width: bitmap.width, height: bitmap.height }), context = canvas.getContext('2d');
        context.drawImage(bitmap, 0, 0);
        return { width: bitmap.width, height: bitmap.height, edge: [...context.getImageData(3, 256, 1, 1).data] };
      }, { data: avatars[0].bytes.toString('base64'), type: avatars[0].type });
      assert.deepEqual([result.width, result.height], [512, 512]); assert.ok(result.edge[1] > 100 && result.edge[0] < 60, `the middle square is taken: ${result.edge}`);

      // Safari answers with PNG when it is asked for WebP: a photo then goes as JPEG and stays small. A canvas full of noise is not sent.
      const upload = (change, type) => page.evaluate(async ([how, mime]) => {
        const { toBlob } = HTMLCanvasElement.prototype, { getImageData } = CanvasRenderingContext2D.prototype;
        const canvas = Object.assign(document.createElement('canvas'), { width: 1600, height: 1200 }), context = canvas.getContext('2d');
        for (let index = 0; index < 4000; index++) { context.fillStyle = `hsl(${index * 37 % 360} 80% 50%)`; context.fillRect(index * 7919 % 1600, index * 104729 % 1200, 60, 60); }
        const blob = await new Promise(resolve => canvas.toBlob(resolve, mime, 0.9));
        if (how === 'safari') HTMLCanvasElement.prototype.toBlob = function (done, kind, quality) { toBlob.call(this, done, kind === 'image/webp' ? 'image/png' : kind, quality); };
        if (how === 'noise') CanvasRenderingContext2D.prototype.getImageData = function (...area) { const data = getImageData.apply(this, area); data.data.fill(7); return data; };
        if (how === 'tint') CanvasRenderingContext2D.prototype.getImageData = function (...area) { const data = getImageData.apply(this, area); data.data[1] += 2; return data; };
        const files = new DataTransfer(); files.items.add(new File([blob], 'photo', { type: mime }));
        const field = document.querySelector('[data-reader-avatar-input]'); field.files = files.files; field.dispatchEvent(new Event('change', { bubbles: true }));
        return blob.size;
      }, [change, type]);
      for (const [index, [change, given, type]] of [['safari', 'image/jpeg', 'image/jpeg'], ['safari', 'image/png', 'image/png'], ['noise', 'image/jpeg', 'image/jpeg'], ['tint', 'image/jpeg', 'image/webp']].entries()) {
        await page.reload(); await page.getByRole('tab', { name: 'Настройки' }).click(); await expect(page.locator('[data-reader-avatar-input]')).toBeEnabled();
        const size = await upload(change, given); await expect(editorStatus).toHaveText('Аватар обновлён.');
        assert.equal(avatars.length, index + 2); assert.equal(avatars.at(-1).type, type);
        assert.ok(change === 'noise' ? avatars.at(-1).bytes.length === size : avatars.at(-1).bytes.length < size, `${change} ${given}`);
      }
      avatars.length = 1; await page.reload(); await page.getByRole('tab', { name: 'Настройки' }).click();

      // A small picture goes as it is, and so does a file that the browser cannot read: the service answers about it.
      const small = readFileSync(`${plugin}default-avatar.webp`), input = page.locator('[data-reader-avatar-input]');
      await input.setInputFiles({ name: 'small.webp', mimeType: 'image/webp', buffer: small }); await expect.poll(() => avatars.length).toBe(2);
      assert.ok(avatars[1].type === 'image/webp' && avatars[1].bytes.equals(small));
      await expect(input).toBeEnabled(); await input.setInputFiles({ name: 'broken.png', mimeType: 'image/png', buffer: Buffer.alloc(5 * 1024 * 1024, 1) });
      await expect(editorStatus).toHaveText(/больше 4 МБ/); assert.equal(avatars.length, 2);
      await expect(input).toBeEnabled();
      // The answer of the service about a slow connection comes at its tenth second, not a silence of this page before it.
      const slow = await context.newPage(); await slow.clock.install(); await slow.goto(`${origin}/account/`); await slow.getByRole('tab', { name: 'Настройки' }).click();
      avatarHold = Promise.withResolvers(); await slow.locator('[data-reader-avatar-input]').setInputFiles({ name: 'small.webp', mimeType: 'image/webp', buffer: small });
      await expect.poll(() => avatars.length).toBe(3); await slow.clock.fastForward(10500);
      await expect(slow.locator('[data-reader-editor-status]')).toHaveText('Сохраняем аватар…');
      avatarHold.resolve(); avatarHold = null; await expect(slow.locator('[data-reader-editor-status]')).toHaveText('Аватар обновлён.');
      await slow.close();
    },
  };
  for (const [name, check] of Object.entries(faults)) await check().catch(error => { error.message = `${name}: ${error.message}`; throw error; });

  assert.deepEqual(errors, []);
  console.log('Reader profile page: owner, visitor, guest, logout, look saves, older service and repaired faults: PASS');
} finally {
  await browser?.close();
  server.closeAllConnections(); await new Promise(resolve => server.close(resolve));
}
