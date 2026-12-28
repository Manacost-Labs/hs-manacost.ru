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
const scripts = ['bootstrap.js', 'profile-look.js', 'profile-picker.js', 'reader-email.js', 'public-profile.js', 'profile-editor.js', 'reader.js'];
const types = { css: 'text/css', js: 'text/javascript', webp: 'image/webp', svg: 'image/svg+xml', png: 'image/png' };

const uuid = '123e4567-e89b-42d3-a456-426614174000', csrf = 'synthetic-only';
const plain = { cover: null, frame: null, nick: null, title: null, phrase: null, tone: null, effect: null, cards: [] };
const library = ['Рагнарос', 'Изера', 'Рено Джексон', 'Доктор Бум', 'Лирой Дженкинс'].map((name, index) => {
  const picture = width => `https://api.hs-manacost.ru/v1/renders/CARD_${index}/normal_${width}.webp?v=0123456789ab`;
  return { id: `CARD_${index}`, name, image: picture(256), full: picture(512) };
});
let signedIn, own, hold, writes, synced, meStatus, meRequests, publicReads, subscriber, cardsDown, cardReads, readerHold;
const reset = (changes = {}) => {
  signedIn = true; hold = null; writes = []; synced = 0; meStatus = 0; meRequests = 0; publicReads = 0; subscriber = false; cardsDown = false; cardReads = 0; readerHold = null;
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
  let text = ''; for await (const chunk of request) text += chunk;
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
    const profile = others[reader]?.();
    return json(profile ? 200 : 404, profile ? { profile: { id: uuid, number: Number(reader), profileUrl: `/user/${reader}/`, avatarVersion: null, avatarUrl: null,
      paidSubscriber: false, administrator: false, siteAuthor: true, twitchUrl: null, youtubeUrl: null, comments: 0, ...profile }, recent: [] } : { error: 'not_found' });
  }
  if (pathname === '/reader-auth/logout') { signedIn = false; return json(204); }
  if (pathname === '/reader-api/v1/profile' && request.method === 'PATCH') {
    const body = JSON.parse(text); writes.push(body);
    if (hold) await hold.promise;
    if (body.version !== own.version) return json(409, { error: 'version_conflict' });
    own = { ...own, ...body, version: own.version + 1 };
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
    meRequests++;
    if (meStatus) return json(meStatus, { error: 'identity_unavailable' });
    return signedIn ? json(200, { user: { displayName: own.displayName }, profile: own, csrfToken: csrf }) : json(401, { error: 'not_authenticated' });
  }
  if (pathname === '/reader-api/v1/favorites') return json(200, { items: [], nextCursor: null });
  if (pathname === '/reader-api/v1/community/activity') return json(200, { totals: { comments: 0, reactions: 0 }, comments: [], replies: [] });
  if (pathname === '/reader-api/v1/community/me') return json(200, { canModerateComments: false, paidSubscriber: subscriber, siteAuthor: true, commentingBlocked: false });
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

  // The owner: /account/ opens at the numbered address and keeps working there.
  reset(); await remember();
  await page.goto(`${origin}/account/?from=header`); await path('/account/id12/');
  await expect(ownHeading).toHaveText('Алиса');
  await expect(account).toContainText('ID 12');
  assert.equal(await page.getByText('Публичный профиль').count(), 0);
  await page.reload(); await expect(ownHeading).toHaveText('Алиса');
  await expect(publicView).toBeHidden();
  await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
  assert.deepEqual(await page.getByRole('tab').evaluateAll(tabs => tabs.map(tab => tab.dataset.readerTab)), ['favorites', 'comments', 'settings']);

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
  assert.deepEqual(errors, []);
  console.log('Reader profile page: owner, visitor, guest, logout, look saves and older service: PASS');
} finally {
  await browser?.close();
  server.closeAllConnections(); await new Promise(resolve => server.close(resolve));
}
