import assert from 'node:assert/strict';
import { expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import paths from '../../services/reader/test/article-paths.json' with { type: 'json' };

// Synthetic HTTP only: exercise the shipped shells and browser code without a WP runtime,
// browser storage, a real session, or reader data. READER_UI_SOURCE_ROOT lets integration
// tests point this fixture at the candidate implementation instead of this test worktree.
const ownRoot = fileURLToPath(new URL('../../', import.meta.url));
const root = process.env.READER_UI_SOURCE_ROOT || ownRoot;
const plugin = `${root}/wordpress/mu-plugins/hs-manacost-reader`;
const sharedUi = `${plugin}/ui.css`;
const id = '123e4567-e89b-42d3-a456-426614174000';
const otherId = '223e4567-e89b-42d3-a456-426614174000';
const commentId = '323e4567-e89b-42d3-a456-426614174000';
const avatarVersion = 'A'.repeat(32);
const json = (response, status, value) => {
  response.writeHead(status, { 'content-type': 'application/json', 'cache-control': 'no-store' });
  response.end(JSON.stringify(value));
};
const shell = (file, call, extra = '') => execFileSync('php', ['-r', `define('ABSPATH','/fixture/'); function wp_json_encode($v,$f=0){return json_encode($v,$f);} function esc_attr($v){return htmlspecialchars($v,ENT_QUOTES,'UTF-8');} function esc_html__($v){return $v;} function esc_html($v){return htmlspecialchars($v,ENT_QUOTES,'UTF-8');} function get_the_ID(){return 7;} function get_permalink(){return 'https://example.test/article/';} function wp_parse_url($v,$p){return '/article/';} require $argv[1]; require_once dirname($argv[1]).'/profile-look.php'; ${extra} echo ${call};`, file], { encoding: 'utf8' });
const defaultAvatarPath = '/wp-content/mu-plugins/hs-manacost-reader/default-avatar.webp?ver=a1b2c3d4e5f6';
const avatarUrl = `${defaultAvatarPath}`;
const commentShell = shell(`${plugin}/comments.php`, 'hs_reader_comments_shell()', `function hs_manacost_reader_default_avatar_url(){return '${defaultAvatarPath}';}`);
const numberedShell = shell(`${plugin}/public-profile.php`, `hs_reader_public_profile_shell('12')`, `function hs_manacost_reader_default_avatar_url(){return '${defaultAvatarPath}';}`);
let numberedProfile = null;
let numberedRecent;
const profileShell = shell(`${plugin}/public-profile.php`, `hs_reader_public_profile_shell('${id}')`, `function hs_manacost_reader_default_avatar_url(){return '${defaultAvatarPath}';}`);
const assets = new Map([
  ['/bootstrap.js', ['text/javascript', readFileSync(`${plugin}/bootstrap.js`)]],
  ['/community-ui.js', ['text/javascript', readFileSync(`${plugin}/community-ui.js`)]],
  ['/reactions.js', ['text/javascript', readFileSync(`${plugin}/reactions.js`)]],
  ['/reactions.css', ['text/css', readFileSync(`${plugin}/reactions.css`)]],
  ['/image-fit.js', ['text/javascript', readFileSync(`${plugin}/image-fit.js`)]],
  ['/comments.js', ['text/javascript', readFileSync(`${plugin}/comments.js`)]],
  ['/public-profile.js', ['text/javascript', readFileSync(`${plugin}/public-profile.js`)]],
  ['/profile.css', ['text/css', readFileSync(`${plugin}/profile.css`)]],
  ['/profile-look.js', ['text/javascript', readFileSync(`${plugin}/profile-look.js`)]],
  ['/comments.css', ['text/css', readFileSync(`${plugin}/comments.css`)]],
  ['/ui.css', ['text/css', readFileSync(sharedUi)]],
  ['/theme.css', ['text/css', readFileSync(`${root}/wordpress/themes/Newspaper_new/style.css`)]],
  ['/theme-boxed.css', ['text/css', readFileSync(`${root}/wordpress/plugins/td-composer/legacy/Newspaper/assets/css/td_legacy_main.css`)]],
  ['/dark.css', ['text/css', readFileSync(`${root}/wordpress/mu-plugins/manacost-color-scheme/dark.css`)]],
  ...['priest', 'mage'].map(name => [`/wp-content/mu-plugins/hs-manacost-reader/class-icons/${name}.png`, ['image/png', readFileSync(`${plugin}/class-icons/${name}.png`)]]),
  [defaultAvatarPath, ['image/webp', readFileSync(`${plugin}/default-avatar.webp`)]],
]);

const author = (overrides = {}) => ({
  id, name: 'Я <script>window.injected=1</script>', bio: 'Люблю колоды', favoriteClass: 'mage',
  avatarVersion, avatarUrl: `/reader-api/v1/readers/${id}/avatar?v=${avatarVersion}`,
  profileUrl: `/account/?reader=${id}`, paidSubscriber: true, hasTwitch: false, hasYoutube: false, twitchUrl: null, youtubeUrl: null, ...overrides,
});
let meFields = {}, subscriber = false;
const me = (version = 1) => ({ profile: { id, displayName: 'Я', bio: '', favoriteClass: 'mage', version, avatarUrl: null, ...meFields }, csrfToken: `csrf-${version}` });
const row = (overrides = {}) => ({ id: commentId, postId: 7, parentId: null, status: 'published', version: 1, createdAt: 1700000000000, body: 'Серверный текст', author: author(), ...overrides });

let meVersion = 1;
let comments = [];
let postStatus = 201;
let writes = [];
let postHeaders = [];
let postPartial = false;
let exportPages = [];
let exportCalls = [];
let eraseStatus = 200;
let eraseCalls = [];
let held = { me: [], comments: [], profile: [], post: [] };
let hold = { me: false, comments: false, profile: false };
let publicStatus = 200;
let publicProfile = author();
let refreshCalls = [], refreshStatus = 200;
const release = (kind, status, value) => {
  const request = held[kind].shift();
  assert.ok(request, `expected delayed ${kind} request`);
  json(request.response, status, value);
};
const server = createServer(async (request, response) => {
  // Decorative reader art and small class crests are static plugin files.
  const readerArt = /^\/wp-content\/mu-plugins\/hs-manacost-reader\/((?:art|class-icons\/small)\/[a-z0-9-]+\.webp)$/.exec(request.url || '');
  if (readerArt) { response.writeHead(200, { 'Content-Type': 'image/webp' }); response.end(readFileSync(`${plugin}/${readerArt[1]}`)); return; }
  const drawing = /^(?:\/wp-content\/mu-plugins\/hs-manacost-reader)?\/(frames\/[a-z]+-small-[a-f0-9]{8}\.webp|roles\/[a-z]+\.svg(?=\?v=[a-f0-9]{8}$))/.exec(request.url || '')?.[1];
  if (drawing) { response.writeHead(200, { 'Content-Type': drawing.endsWith('.webp') ? 'image/webp' : 'image/svg+xml' }); response.end(readFileSync(`${plugin}/${drawing}`)); return; }
  if (/^\/emoji-[a-f0-9]{8}\.webp$/.test(request.url || '')) { response.writeHead(200, { 'Content-Type': 'image/webp' }); response.end(readFileSync(`${plugin}${request.url}`)); return; }
  const asset = assets.get(request.url);
  if (asset) { response.writeHead(200, { 'content-type': asset[0] }); response.end(asset[1]); return; }
  if (request.url === '/') {
    response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
    response.end(`<!doctype html><meta charset=utf-8><meta name=viewport content="width=device-width"><link rel=stylesheet href=/ui.css><link rel=stylesheet href=/comments.css><link rel=stylesheet href=/reactions.css><body>${commentShell}<script src=/bootstrap.js></script><script src=/reactions.js></script><script src=/community-ui.js></script><script src=/image-fit.js></script><script src=/comments.js></script>`); return;
  }
  if (request.url === '/account/id12/' || request.url === '/profile') {
    const profile = request.url === '/profile' ? profileShell : numberedShell;
    response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
    response.end(`<!doctype html><meta charset=utf-8><meta name=viewport content="width=device-width"><title>Профиль читателя</title>
      <link rel=stylesheet href=/theme.css><link rel=stylesheet href=/theme-boxed.css>
      <link rel=stylesheet href=/ui.css><link rel=stylesheet href=/profile.css><link rel=stylesheet href=/dark.css>
      <body class="td-boxed-layout"><main class="td-main-content-wrap td-container-wrap mc-reader-page">
      <div class=td-container><div class=td-page-content>${profile}</div></div></main>
      <footer>Манакост</footer><script src=/profile-look.js></script><script src=/public-profile.js></script>`); return;
  }
  if (request.url === '/reader-api/v1/readers/12') { json(response, numberedProfile ? 200 : 404, numberedProfile ? { profile: numberedProfile, ...(numberedRecent ? { recent: numberedRecent } : {}) } : { error: 'not_found' }); return; }
  if (request.url.startsWith('/reader-api/v1/readers/12/avatar')) { response.writeHead(200, { 'content-type': 'image/svg+xml' }); response.end('<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"/>'); return; }
  if (request.url === '/reader-api/v1/community/me') { json(response, 200, { canModerateComments: false, commentingBlocked: false, paidSubscriber: subscriber }); return; }
  if (request.url.startsWith('/reader-api/v1/community/reactions?')) {
    const ids = new URL(request.url, 'http://fixture').searchParams.getAll('comment');
    json(response, 200, { items: ids.map(commentId => ({
      commentId,
      reactions: (comments.find(comment => comment.id === commentId)?.reactions ?? []).map(reaction => ({ ...reaction, selected: false })),
    })) });
    return;
  }
  if (request.url === '/reader-api/v1/bootstrap') {
    if (hold.me) { request.resume(); held.me.push({ response }); return; }
    json(response, 200, me(meVersion)); return;
  }
  if (request.url.startsWith('/reader-api/v1/threads/7/comments') && request.method === 'GET') {
    if (hold.comments) { request.resume(); held.comments.push({ response }); return; }
    json(response, 200, { items: comments, nextCursor: null }); return;
  }
  if (request.url === '/reader-api/v1/threads/7/comments' && request.method === 'POST') {
    let text = ''; for await (const chunk of request) text += chunk;
    writes.push(JSON.parse(text));
    postHeaders.push(request.headers);
    if (postPartial) {
      response.writeHead(201, { 'content-type': 'application/json', 'cache-control': 'no-store' });
      response.write('{"comment":'); held.post.push({ response }); return;
    }
    if (postStatus === 401) { json(response, 401, { error: 'not_authenticated' }); return; }
    if (postStatus === 409) { json(response, 409, { error: 'profile_conflict' }); return; }
    json(response, postStatus, { comment: row({ status: 'published', body: writes.at(-1).body, reactions: [
      { kind: 'like', count: 0, selected: false }, { kind: 'thanks', count: 0, selected: false },
      { kind: 'fire', count: 0, selected: false },
    ] }) }); return;
  }
  if (/^\/reader-api\/v1\/comments\/[0-9a-f-]{36}$/i.test(request.url) && request.method === 'DELETE') {
    for await (const _chunk of request) { /* Version is asserted by comments-browser. */ }
    const removed = request.url.split('/').at(-1);
    comments = comments.filter(comment => comment.id !== removed);
    json(response, 200, {}); return;
  }
  if (request.url.startsWith('/reader-api/v1/community/export') && request.method === 'GET') {
    const cursor = new URL(request.url, 'http://fixture').searchParams.get('cursor');
    exportCalls.push(cursor);
    const page = exportPages.find(candidate => candidate.cursor === cursor);
    if (!page) { json(response, 503, { error: 'comments_unavailable' }); return; }
    json(response, page.status ?? 200, page.value); return;
  }
  if (request.url === '/reader-api/v1/community/profile' && request.method === 'DELETE') {
    let text = ''; for await (const chunk of request) text += chunk;
    eraseCalls.push({ body: JSON.parse(text), headers: request.headers });
    if (eraseStatus !== 200) { json(response, eraseStatus, { error: 'erase_failed' }); return; }
    comments = []; json(response, 200, { erased: true }); return;
  }
  if (request.url === '/reader-api/v1/community/profile' && request.method === 'PUT') {
    let text = ''; for await (const chunk of request) text += chunk;
    refreshCalls.push({ body: JSON.parse(text), headers: request.headers });
    if (refreshStatus !== 200) { json(response, refreshStatus, { error: 'refresh_failed' }); return; }
    comments = comments.map(item => ({ ...item, author: author({ name: meFields.displayName, hasTwitch: true }) }));
    json(response, 200, { profile: me(meVersion).profile }); return;
  }
  if (request.url.startsWith('/reader-api/v1/profile/avatar?')) {
    response.writeHead(200, { 'content-type': 'image/svg+xml' });
    response.end('<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"><circle cx="20" cy="20" r="20" fill="#766"/></svg>'); return;
  }
  if (request.url === `/reader-api/v1/readers/${id}`) {
    if (hold.profile) { request.resume(); held.profile.push({ response }); return; }
    json(response, publicStatus, publicStatus === 200 ? { profile: publicProfile } : { error: 'not_found' }); return;
  }
  if (request.url.startsWith(`/reader-api/v1/readers/${id}/avatar`)) { response.writeHead(200, { 'content-type': 'image/svg+xml' }); response.end('<svg xmlns="http://www.w3.org/2000/svg"/>'); return; }
  response.writeHead(404); response.end();
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
let browser;
try {
  browser = await launchFixtureBrowser({ headless: true, ...(process.env.READER_TEST_CHROMIUM ? { executablePath: process.env.READER_TEST_CHROMIUM } : {}) });
  const page = await browser.newPage();
  page.setDefaultTimeout(4000);
  const loadComments = async () => { await page.goto(`${origin}/`); await page.getByLabel('Комментарий', { exact: true }).waitFor(); };
  const submit = async body => { await page.getByLabel('Комментарий', { exact: true }).fill(body); await page.getByRole('button', { name: 'Опубликовать' }).click(); };

  // Check an empty guest thread without changing the authenticated flow below.
  for (const width of [1280, 390]) {
    const guest = await browser.newPage({ viewport: { width, height: 844 } });
    await guest.route('**/reader-api/v1/bootstrap*', route => route.fulfill({ status: 401, json: {} }));
    await guest.route('**/reader-api/v1/threads/7/comments*', route => route.fulfill({ json: { items: [], nextCursor: null } }));
    await guest.goto(origin);
    const field = guest.locator('[data-comments-body]');
    const login = guest.locator('[data-comments-login]');
    await field.waitFor();
    await guest.getByText('Пока нет комментариев.', { exact: true }).waitFor();
    const box = await guest.locator('[data-mc-comments]').boundingBox();
    assert.ok(box.height <= 120, 'An empty guest form fits 120px at ' + width + ': ' + box.height);
    const initial = await field.boundingBox();
    await field.focus();
    assert.ok((await field.boundingBox()).height > initial.height && await login.isHidden());
    if (width === 390) {
      await guest.locator('[data-comments-submit]').click();
      await expect(guest.getByRole('button', { name: 'Telegram' })).toBeFocused();
    } else {
      await field.fill('А');
      await guest.keyboard.press('Tab');
      await expect(guest.getByRole('button', { name: 'Telegram' })).toBeFocused();
    }
    const rects = await login.locator('button, a').evaluateAll(nodes => nodes.map(n => n.getBoundingClientRect().toJSON()));
    assert.equal(rects.length, 5);
    assert.ok(rects.every(r => r.height >= 44 && r.width >= 44 && r.top === rects[0].top && r.right <= width));
    assert.ok(await guest.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    if (width === 390) {
      await guest.route('**/reader-auth/email?**', route => route.fulfill({ status: 503, json: {} }));
      await field.fill('Удалённый текст');
      await guest.getByRole('button', { name: 'Telegram' }).click();
      await guest.locator('[data-comments-social-error]').waitFor();
      const saved = () => guest.evaluate(() => sessionStorage.getItem('hs-reader-comment-draft'));
      assert.equal(await saved(), null);
      await guest.evaluate(() => sessionStorage.setItem('hs-reader-comment-draft', JSON.stringify({ postId: 7, body: 'Старый текст' })));
      await field.fill('');
      const email = login.locator('a');
      await email.evaluate(link => link.addEventListener('click', event => event.preventDefault()));
      await email.click();
      assert.equal(await saved(), null, 'Empty email sign-in clears the previous draft for this article');
    }
    await guest.close();
  }

  // Reading starts alongside identity verification, but private pending rows wait for identity.
  hold.me = hold.comments = true;
  await page.goto(`${origin}/`, { waitUntil: 'domcontentloaded' });
  await expect.poll(() => held.me.length).toBe(1);
  await expect.poll(() => held.comments.length, { message: 'comments request starts while identity is held' }).toBe(1);
  const loading = page.locator('[data-comments-status]');
  assert.equal(await loading.getAttribute('data-loading'), 'true');
  // The outline of a comment is drawn instead of the words, which stay for screen readers.
  assert.equal(await loading.textContent(), 'Загружаем комментарии…');
  const outline = await loading.evaluate(node => {
    const range = document.createRange();
    range.selectNodeContents(node);
    const box = node.getBoundingClientRect();
    return { height: box.height, wordsSeen: range.getBoundingClientRect().left < box.right, drawn: getComputedStyle(node, '::before').backgroundImage.split('gradient(').length - 1 };
  });
  assert.deepEqual(outline, { height: 92, wordsSeen: false, drawn: 4 }, 'a skeleton of one comment while the thread loads');
  release('comments', 200, { items: [
    row({ body: 'Публичный комментарий без ожидания профиля' }),
    row({ id: '423e4567-e89b-42d3-a456-426614174000', status: 'pending', body: 'Только после проверки входа', author: author({ profileUrl: null, avatarUrl: null, avatarVersion: null, paidSubscriber: false }) }),
    row({ id: '523e4567-e89b-42d3-a456-426614174000', status: 'pending', body: 'Чужой ожидающий до входа', author: author({ id: otherId, profileUrl: null, avatarUrl: null, avatarVersion: null, paidSubscriber: false }) }),
  ], nextCursor: null });
  await page.getByText('Публичный комментарий без ожидания профиля').waitFor();
  assert.equal(await page.locator('[data-comments-status]').getAttribute('data-loading'), null);
  assert.equal(await page.getByText('Только после проверки входа').count(), 0);
  assert.equal(await page.getByText('Чужой ожидающий до входа').count(), 0);
  release('me', 200, me());
  await page.getByText('Только после проверки входа').waitFor();
  assert.equal(await page.getByText('Чужой ожидающий до входа').count(), 0);
  hold.me = hold.comments = false;

  // If the thread resolves first with only the viewer's pending row, the empty
  // message is cleared as soon as the independently verified identity reveals it.
  hold.me = hold.comments = true;
  await page.goto(`${origin}/`, { waitUntil: 'domcontentloaded' });
  await expect.poll(() => held.me.length).toBe(1);
  await expect.poll(() => held.comments.length).toBe(1);
  release('comments', 200, { items: [
    row({ status: 'pending', body: 'Мой ожидающий после профиля', author: author({ profileUrl: null, avatarUrl: null, avatarVersion: null, paidSubscriber: false }) }),
  ], nextCursor: null });
  await page.getByText('Пока нет комментариев.', { exact: true }).waitFor();
  assert.equal(await page.getByText('Мой ожидающий после профиля').count(), 0);
  release('me', 200, me());
  await page.getByText('Мой ожидающий после профиля').waitFor();
  assert.equal(await page.locator('[data-comments-status]').textContent(), '');
  hold.me = hold.comments = false;

  // 1. Only the viewer's pending DTO is valid/rendered; it intentionally has no public identity.
  comments = [
    row({ status: 'pending', body: 'Мой ожидающий', author: author({ profileUrl: null, avatarUrl: null, avatarVersion: null, paidSubscriber: false }) }),
    row({ id: '423e4567-e89b-42d3-a456-426614174000', status: 'pending', body: 'Чужой ожидающий', author: author({ id: otherId, profileUrl: null, avatarUrl: null, avatarVersion: null, paidSubscriber: false }) }),
  ];
  await loadComments();
  assert.deepEqual(await page.locator('[data-mc-comments]').evaluate(root => ({
    background: getComputedStyle(root).backgroundColor,
    color: getComputedStyle(root).color,
    colorScheme: getComputedStyle(root).colorScheme,
    composerBackground: getComputedStyle(root.querySelector('[data-comments-form]')).backgroundColor,
  })), {
    background: 'rgba(0, 0, 0, 0)', color: 'rgb(39, 56, 67)', colorScheme: 'light', composerBackground: 'rgb(255, 255, 255)',
  });
  assert.equal(await page.getByText('Мой ожидающий').count(), 1);
  assert.equal(await page.getByText('Чужой ожидающий').count(), 0);
  assert.equal(await page.locator('.mc-comments__pending').count(), 1);
  assert.equal(await page.locator('.mc-comments__pending').locator('..').getByRole('link').count(), 0);

  // 2. Authentication loss wipes the private state, keeps the typed text and returns to the login affordance.
  comments = [row()];
  postStatus = 401; await submit('Потерянный черновик');
  await page.getByRole('button', { name: 'Telegram', exact: true }).waitFor();
  assert.equal(await page.locator('[data-comments-login] a').getAttribute('href'), '/account/#login=%2Farticle%2F%23reader-comments');
  await page.getByText('Сессия завершена. Войдите снова: текст комментария сохранён.').waitFor();
  assert.equal(await page.locator('[data-comments-body]').inputValue(), 'Потерянный черновик');
  assert.equal(await page.locator('[data-comments-consent]').count(), 0, 'publication does not require a separate checkbox');
  assert.equal(await page.getByRole('button', { name: 'Повторить отправку' }).isHidden(), true);
  assert.equal(await page.locator('[data-mc-comments]').getAttribute('data-guest'), '', 'the composer falls back to the write-first guest form');
  assert.equal(await page.getByRole('button', { name: 'Telegram', exact: true }).isVisible(), true);
  // One-click sign-in from the composer: the draft is kept, the Reader
  // service issues OAuth state and a detached form posts it to HearthPulse.
  assert.deepEqual(await page.locator('[data-comments-social] button').evaluateAll(nodes => nodes.map(node => node.dataset.provider)), ['telegram', 'discord', 'google', 'yandex']);
  assert.equal(await page.locator('[data-comments-form] form').count(), 0, 'sign-in buttons never nest a form inside the comment form');
  const socialAttempts = []; let socialPost = null;
  let unlock;
  const delayedLogin = new Promise(resolve => { unlock = resolve; });
  await page.route('**/reader-auth/email?**', async route => {
    socialAttempts.push({ url: route.request().url(), method: route.request().method(), header: route.request().headers()['x-reader-email'] });
    await delayedLogin;
    return route.fulfill({ status: 200, json: { intent: 'a'.repeat(64), state: 'S'.repeat(43), nonce: 'N'.repeat(43), codeChallenge: 'C'.repeat(43) } });
  });
  await page.route('https://hearthpulse.net/identity/reader/social', route => {
    socialPost = Object.fromEntries(new URLSearchParams(route.request().postData()));
    return route.fulfill({ status: 200, contentType: 'text/html', body: '<p>provider</p>' });
  });
  await page.getByRole('button', { name: 'Ответить', exact: true }).click();
  await page.getByLabel('Комментарий', { exact: true }).fill('Первый ответ');
  await page.getByRole('button', { name: 'Discord', exact: true }).click();
  await expect.poll(() => socialAttempts.length).toBe(1);
  await page.getByLabel('Комментарий', { exact: true }).fill('Текст до входа');
  await page.getByRole('button', { name: 'Отменить ответ' }).click();
  unlock();
  await page.waitForURL('https://hearthpulse.net/identity/reader/social');
  assert.equal(socialAttempts.length, 1);
  assert.equal(new URL(socialAttempts[0].url).searchParams.get('returnTo'), '/article/#reader-comments');
  assert.deepEqual([socialAttempts[0].method, socialAttempts[0].header], ['POST', '1']);
  assert.deepEqual(socialPost, { method: 'discord', consent: 'reader-30d', state: 'S'.repeat(43), nonce: 'N'.repeat(43), codeChallenge: 'C'.repeat(43) });
  // The page we return to restores (and consumes) the saved draft itself; a
  // second navigation would race that and find the draft already taken.
  await page.goBack(); await page.getByLabel('Комментарий', { exact: true }).waitFor();
  await expect(page.getByLabel('Комментарий', { exact: true })).toHaveValue('Текст до входа');
  await expect(page.locator('[data-comments-cancel]')).toBeHidden();
  await page.unroute('**/reader-auth/email?**'); await page.unroute('https://hearthpulse.net/identity/reader/social');
  await page.getByLabel('Комментарий', { exact: true }).fill('');

  // 3. A 409 preserves text but fetches a newer profile version; the next fresh submit gets a fresh operation ID.
  postStatus = 409; meVersion = 1; comments = [];
  await loadComments(); meVersion = 2; await submit('Сохранённый после конфликта');
  await page.getByText(/Профиль или обсуждение изменились/).waitFor();
  assert.equal(await page.getByLabel('Комментарий').inputValue(), 'Сохранённый после конфликта');
  postStatus = 201; await submit('После новой версии');
  await page.getByText('Комментарий опубликован.').waitFor();
  assert.equal(await page.locator(`[data-comment-id="${commentId}"] [data-reaction]`).count(), 4,
    'the canonical publish response renders reaction controls without waiting for reconciliation');
  assert.equal(writes.at(-1).profileVersion, 2);
  assert.notEqual(writes.at(-1).operationId, writes.at(-2).operationId);

  // 4. Real delayed HTTP bodies completing after bfcache lifecycle events cannot restore rows or private state.
  hold = { me: false, comments: true, profile: false }; comments = [row({ body: 'Старое приватное' })];
  await page.goto(`${origin}/`, { waitUntil: 'domcontentloaded' });
  // The initial shell has no data-guest either. Wait for the composer and the independent GET.
  const signedInForm = page.locator('[data-mc-comments]:not([data-guest]) [data-comments-form]');
  await signedInForm.waitFor();
  await expect.poll(() => held.comments.length, { message: 'initial comments body must remain genuinely in flight' }).toBe(1);
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true })));
  assert.equal(await page.locator('[data-mc-comments]').getAttribute('data-guest'), '');
  release('comments', 200, { items: [row({ body: 'Старое приватное' })], nextCursor: null }); // Deliberately complete the stale body after pagehide.
  hold.me = true;
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
  await page.waitForFunction(() => document.querySelector('[data-mc-comments]').hasAttribute('data-guest'));
  await expect.poll(() => held.me.length).toBe(1);
  release('me', 200, me(10)); // The restored generation gets its own delayed /me body.
  await signedInForm.waitFor();
  await expect.poll(() => held.comments.length, { message: 'the restored page must request its own comments' }).toBe(1);
  const list = page.locator('[data-comments-list]');
  await expect(list).not.toContainText('Старое приватное');
  release('comments', 200, { items: [row({ body: 'После восстановления' })], nextCursor: null });
  await expect(list).toContainText('После восстановления');
  hold.comments = hold.me = false;

  // 5. The public shell uses textContent for Russian/XSS input, accepts only an exact self-avatar, clears failures, and ignores stale completion.
  publicStatus = 200; publicProfile = author({ name: 'Жрец <img src=x onerror=window.injected=1>', bio: 'Русский текст <b>не HTML</b>', favoriteClass: 'priest', twitchUrl: 'https://www.twitch.tv/mana_cost', youtubeUrl: 'https://www.youtube.com/@Manacost' });
  await page.goto(`${origin}/profile`); await page.getByRole('heading', { name: /Жрец/ }).waitFor();
  assert.equal(await page.evaluate(() => window.injected), undefined);
  if (process.env.READER_UI_SCREENSHOTS) {
    for (const width of [1440, 390]) {
      await page.setViewportSize({ width, height: 900 });
      await page.screenshot({ path: `${process.env.READER_UI_SCREENSHOTS}/public-profile-${width}.png`, fullPage: true });
    }
  }
  assert.equal(await page.locator('[data-public-profile-class]').textContent(), 'Жрец');
  assert.match(await page.locator('[data-public-profile-class-crest]').getAttribute('src'), /class-icons\/priest\.png$/);
  assert.equal(await page.locator('[data-public-profile-avatar]').getAttribute('src'), publicProfile.avatarUrl);
  assert.equal(await page.locator('[data-public-profile-twitch]').getAttribute('href'), 'https://www.twitch.tv/mana_cost');
  assert.equal(await page.locator('[data-public-profile-youtube]').getAttribute('href'), 'https://www.youtube.com/@Manacost');
  assert.equal(await page.locator('[data-public-profile-twitch] svg').isVisible(), true);
  assert.equal(await page.locator('[data-public-profile-youtube] svg').isVisible(), true);
  assert.equal(await page.locator('[data-public-profile-paid]').innerText(), 'VIP');
  await page.setViewportSize({ width: 320, height: 900 });
  const publicMobileGeometry = await page.locator('[data-mc-public-profile]').evaluate(element => {
    const rect = node => { const { left, right } = node.getBoundingClientRect(); return { left, right }; };
    return { paid: rect(element.querySelector('[data-public-profile-paid]')), hero: rect(element.querySelector('[data-profile-hero]')),
      overflow: document.documentElement.scrollWidth - innerWidth };
  });
  assert.equal(publicMobileGeometry.overflow, 0, 'public profile must not create horizontal scrolling at 320px');
  assert.ok(publicMobileGeometry.paid.left >= publicMobileGeometry.hero.left && publicMobileGeometry.paid.right <= publicMobileGeometry.hero.right,
    `the subscriber mark must stay inside the cover at 320px: ${JSON.stringify(publicMobileGeometry)}`);
  await page.setViewportSize({ width: 1280, height: 720 });
  await expect(page.locator('[data-profile-hero]')).toHaveCSS('background-color', 'rgb(7, 32, 53)');
  publicProfile = author({ twitchUrl: 'https://evil.test/channel', youtubeUrl: 'https://youtube.com/watch?v=not-a-channel' });
  await page.reload(); await page.locator('[data-public-profile-content]').waitFor();
  await page.waitForFunction(() => !document.querySelector('[data-mc-public-profile]').hasAttribute('data-loading'));
  assert.equal(await page.locator('[data-profile-hero] a:visible').count(), 0, 'unrecognised public URLs must never become outbound links');
  publicProfile = author({ avatarVersion: null, avatarUrl: null });
  await page.reload(); await page.locator('[data-public-profile-content]').waitFor();
  await expect(page.locator('[data-public-profile-avatar]')).toHaveAttribute('src', avatarUrl);
  for (const status of [404, 503]) {
    publicStatus = status; await page.reload(); await page.getByText(status === 503 ? /Сервис профилей/ : /^Такого профиля нет/).waitFor();
    assert.equal(await page.locator('[data-public-profile-content]').isHidden(), true);
    assert.equal(await page.locator('[data-public-profile-name]').textContent(), '');
  }
  publicStatus = 200; publicProfile = author({ name: 'Старый ответ' }); hold.profile = true;
  await page.goto(`${origin}/profile`, { waitUntil: 'domcontentloaded' });
  await expect.poll(() => held.profile.length).toBe(1);
  assert.ok(await page.locator('footer').evaluate(element => element.getBoundingClientRect().top >= innerHeight),
    'the footer must stay below the viewport while profile data is pending');
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true })));
  release('profile', 200, { profile: publicProfile });
  await page.waitForFunction(() => document.querySelector('[data-public-profile-name]').textContent === '');
  hold.profile = false;

	// 6. A real 201 whose JSON body never finishes reaches the request deadline, locks retry state, then retries the exact operation once.
  postPartial = true; postStatus = 201;
  await loadComments(); await submit('Неполный ответ сервера');
  await page.getByText('Результат отправки неизвестен. Повторите тот же комментарий — повторная попытка не создаст дубликат.').waitFor({ timeout: 9000 });
  assert.equal(held.post.length, 1, 'the 201 response must have sent headers but hold its JSON body');
  assert.equal(await page.getByLabel('Комментарий').isDisabled(), true);
  const unknown = writes.at(-1);
	assert.equal(postHeaders.at(-1)['x-reader-csrf'], `csrf-${meVersion}`);
  postPartial = false;
  await page.getByRole('button', { name: 'Повторить отправку' }).click();
  await page.getByText('Комментарий опубликован.').waitFor();
  assert.deepEqual(writes.at(-1), unknown);
  assert.equal(writes.filter(payload => payload.operationId === unknown.operationId).length, 2);
  // 9. A private avatar is previewed, never silently published. Explicit refresh updates old comments in-place.
  meVersion = 9;
  meFields = { displayName: 'Зулут', avatarUrl: `/reader-api/v1/profile/avatar?v=${avatarVersion}`, twitchUrl: 'https://www.twitch.tv/mana_cost', youtubeUrl: null };
  const oldRow = row({ author: author({ name: 'Зулут', avatarVersion: null, avatarUrl: null, hasTwitch: false }) });
  comments = [oldRow];
  await loadComments();
  const refresh = page.getByRole('button', { name: 'Обновить данные', exact: true });
  await refresh.waitFor();
  await expect(page.locator('[data-comments-me] img')).toBeVisible();
  await expect(page.locator('[data-comments-me] img')).toHaveAttribute('src', meFields.avatarUrl);
  assert.equal(await refresh.isDisabled(), false, 'an explicit profile refresh action needs no additional checkbox');
  assert.equal(refreshCalls.length, 0, 'reading must not publish private profile data');
  await expect(page.locator('[data-comments-list] img.mc-comments__avatar')).toHaveAttribute('src', avatarUrl);
  await page.getByLabel('Комментарий', { exact: true }).fill('Черновик останется здесь');
  await expect(page.locator('[data-comments-count]')).toHaveText('24 / 1000');
  await refresh.click();
  await page.getByText('Фото и значки в комментариях обновлены.', { exact: true }).waitFor();
  assert.deepEqual(refreshCalls.at(-1).body, { profileVersion: 9 });
  assert.equal(refreshCalls.at(-1).headers['x-reader-csrf'], 'csrf-9');
  await expect(page.locator('[data-comments-list] img.mc-comments__avatar')).toHaveAttribute('src', author().avatarUrl);
  await expect(page.locator('[data-comments-list] .mc-comments__author-badge--twitch')).toBeVisible();
  assert.equal(comments.length, 1, 'refresh never creates an extra comment');
  assert.equal(await page.getByLabel('Комментарий', { exact: true }).inputValue(), 'Черновик останется здесь');
  await expect(refresh).toBeHidden();

  // The look of an author: name style, title and frame, static and without moving the text of other comments.
  const other = fields => author({ id: otherId, profileUrl: `/account/?reader=${otherId}`, avatarVersion: null, avatarUrl: null, ...fields });
  const replyId = '723e4567-e89b-42d3-a456-426614174000';
  comments = [
    row({ author: author({ name: 'Простой', paidSubscriber: false }) }),
    row({ id: '623e4567-e89b-42d3-a456-426614174000', createdAt: 1700000001000, author: other({ name: 'Нарядный', nick: 'arcane', title: 'murloc-lord', frame: 'dragon', siteAuthor: true, hasTwitch: true }) }),
    row({ id: replyId, parentId: commentId, createdAt: 1700000002000, author: other({ name: 'Ответчик', nick: 'ruby', title: null, frame: 'legend', administrator: true, siteAuthor: true }) }),
    row({ id: '823e4567-e89b-42d3-a456-426614174000', createdAt: 1700000003000, author: other({ name: 'Странный', nick: '"><b>', title: 'unknown-title', frame: '../x', administrator: false, siteAuthor: 'yes' }) }),
  ];
  Object.assign(meFields, { nick: 'void', title: 'collector', frame: 'frost' });
  await loadComments();
  const dressed = page.locator('.mc-comments__comment', { hasText: 'Нарядный' }), odd = page.locator('.mc-comments__comment', { hasText: 'Странный' });
  await expect(dressed.locator('.mc-comments__name')).toHaveAttribute('data-nick', 'arcane');
  await expect(dressed.locator('.mc-comments__name')).toHaveCSS('animation-name', 'none');
  await expect(dressed.locator('.mc-comments__title')).toHaveText('Повелитель мурлоков');
  await expect(dressed.locator('.mc-comments__frame')).toHaveCSS('animation-name', 'none');
  await expect(odd.locator('.mc-comments__title, .mc-comments__frame, [data-nick]')).toHaveCount(0);
  // An administrator who also writes keeps one mark, and only the server's true gives a mark.
  await expect(dressed.locator('.mc-comments__role').first()).toHaveText('Автор');
  await expect(page.locator('.mc-comments__reply .mc-comments__role').first()).toHaveText('Администратор');
  await expect(page.locator('.mc-comments__role:not(.mc-comments__role--vip)')).toHaveCount(2);
  const mine = page.locator('[data-comments-me]');
  await expect(mine.locator('.mc-comments__title')).toHaveText('Коллекционер'); await expect(mine.locator('.mc-comments__frame')).toHaveCount(1);
  await expect(mine.locator('.mc-comments__name')).not.toHaveAttribute('data-nick');
  for (const width of [320, 390, 768, 1280]) {
    await page.setViewportSize({ width, height: 900 });
    const places = await page.locator('.mc-comments__comment').evaluateAll(nodes => nodes.map(node => {
      const left = selector => node.querySelector(selector)?.getBoundingClientRect().left ?? null;
      return { box: node.getBoundingClientRect().left, name: left('.mc-comments__identity-text'), body: left('.mc-comments__body'), frame: left('.mc-comments__frame'), reply: node.classList.contains('mc-comments__reply') };
    }));
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth), 0, `comments fit ${width}px`);
    for (const place of places) {
      // On a phone the text starts under the avatar, so only the names line up.
      if (width > 560) assert.ok(Math.abs(place.name - place.body) < 1.1, `a frame does not move the name off the text at ${width}px: ${JSON.stringify(place)}`);
      else if (!place.reply) assert.ok(Math.abs(place.name - places[0].name) < 1.1, `a frame does not move the name at ${width}px: ${JSON.stringify(place)}`);
      if (place.frame !== null) assert.ok(place.frame >= place.box - .6, `the frame is not cut at ${width}px: ${JSON.stringify(place)}`);
    }
    if (process.env.READER_UI_SCREENSHOTS) await page.screenshot({ path: `${process.env.READER_UI_SCREENSHOTS}/comments-look-${width}.png`, fullPage: true });
    // Name, role and date share one text line, and the drawing sits on its middle.
    const lines = await page.locator('.mc-comments__comment:has(.mc-comments__role)').evaluateAll(nodes => nodes.map(node => {
      const baseline = selector => {
        const probe = document.createElement('span'); probe.style.cssText = 'display:inline-block;width:0;height:0';
        node.querySelector(selector).prepend(probe); const { bottom } = probe.getBoundingClientRect(); probe.remove(); return bottom;
      };
      const middle = selector => { const box = node.querySelector(selector)?.getBoundingClientRect(); return box ? box.top + box.height / 2 : null; };
      return { crown: middle('.mc-comments__role--vip'), middle: middle('.mc-comments__role'), name: baseline('.mc-comments__name'), role: baseline('.mc-comments__role'), time: baseline('time'), row: node.querySelector('.mc-comments__identity-text').getBoundingClientRect().height };
    }));
    for (const line of lines) {
      if (width > 390) assert.ok(line.row < 26, `the drawing does not make the row higher at ${width}px: ${JSON.stringify(line)}`);
      // A wider font may move the crown to the next line; then there is nothing to compare.
      if (line.crown !== null && Math.abs(line.crown - line.middle) < 13) assert.ok(Math.abs(line.crown - line.middle) < 1.1, `the crown stands level with the role at ${width}px: ${JSON.stringify(line)}`);
      if (line.row < 26) assert.ok(Math.abs(line.name - line.role) < .6, `the role stands on the line of the name at ${width}px: ${JSON.stringify(line)}`);
      if (width > 560) assert.ok(Math.abs(line.name - line.time) < .6, `the date stands on the line of the name at ${width}px: ${JSON.stringify(line)}`);
    }
  }
  subscriber = true; await loadComments();
  await expect(mine.locator('.mc-comments__name')).toHaveAttribute('data-nick', 'void');
  subscriber = false; for (const key of ['nick', 'title', 'frame']) delete meFields[key];

  // A changed profile needs a fresh version; failures leave public identity and draft intact.
  comments = [oldRow]; refreshStatus = 409;
  await loadComments(); meVersion = 10;
  await page.getByLabel('Комментарий', { exact: true }).fill('Не потерять текст');
  await refresh.click();
  await page.getByText('Профиль изменился. Проверьте его и обновите комментарии ещё раз.').waitFor();
  assert.equal(await page.getByLabel('Комментарий', { exact: true }).inputValue(), 'Не потерять текст');
  refreshStatus = 503;
  await refresh.click();
  await page.getByText('Не удалось обновить профиль в комментариях. Повторите попытку.').waitFor();
  assert.equal(refreshCalls.at(-1).body.profileVersion, 10);
  await expect(page.locator('[data-comments-list] img.mc-comments__avatar')).toHaveAttribute('src', avatarUrl);
  refreshStatus = 401;
  await refresh.click();
  await page.getByRole('button', { name: 'Telegram', exact: true }).waitFor();
  assert.equal(await page.locator('[data-comments-me] img').count(), 0, 'expired identity removes private avatar URL from DOM');
  assert.equal(await page.locator('[data-comments-body]').inputValue(), 'Не потерять текст');
  // The text returns after the sign-in, once and only to its author; an edit made while signed out counts.
  const keptDraft = () => page.evaluate(() => JSON.parse(sessionStorage.getItem('hs-reader-comment-draft')));
  const keptOwner = await keptDraft(); assert.ok(keptOwner.owner && keptOwner.owner !== otherId);
  // Somebody who clears the field and writes anew writes their own text.
  await page.locator('[data-comments-body]').fill(''); assert.equal(await keptDraft(), null);
  await page.evaluate(draft => sessionStorage.setItem('hs-reader-comment-draft', JSON.stringify(draft)), keptOwner);
  await page.route('**/reader-api/v1/bootstrap*', route => route.fulfill({ status: 401, json: {} }));
  await page.reload(); await expect(page.locator('[data-comments-body]')).toHaveValue('Не потерять текст'); await page.unroute('**/reader-api/v1/bootstrap*');
  await page.locator('[data-comments-body]').fill('Не потерять текст, дописано');
  meFields.avatarUrl = 'https://evil.test/photo.png';
  await loadComments();
  await page.getByText('Вы вошли — текст на месте. Нажмите «Опубликовать».').waitFor();
  assert.equal(await page.locator('[data-comments-body]').inputValue(), 'Не потерять текст, дописано'); assert.equal(await keptDraft(), null);
  await page.evaluate(owner => sessionStorage.setItem('hs-reader-comment-draft', JSON.stringify({ postId: 7, body: 'Чужой текст', parentId: null, owner, at: Date.now() })), otherId);
  await loadComments();
  await expect(page.locator('[data-comments-me]')).toContainText('Зулут'); await expect.poll(keptDraft).toBe(null);
  assert.equal(await page.locator('[data-comments-body]').inputValue(), '');
  await expect(page.locator('[data-comments-me]')).toContainText('Зулут');
  await expect(page.locator('[data-comments-me] img')).toHaveAttribute('src', avatarUrl);

  // 10. Reconciling one changed row keeps unrelated comment nodes and keyboard focus.
  meFields = {}; meVersion = 1; refreshStatus = 200; postStatus = 201;
  const neighbour = author({ id: otherId, name: 'Соседний читатель', profileUrl: `/account/?reader=${otherId}`, paidSubscriber: false });
  const zeroReactions = [{ kind: 'like', count: 2, selected: false }, { kind: 'thanks', count: 0, selected: false }, { kind: 'fire', count: 0, selected: false }];
  const keyed = ['a1', 'a2', 'a3'].map((prefix, index) => row({
    id: `${prefix}3e4567-e89b-42d3-a456-426614174000`, createdAt: 1600000000000 + index,
    body: `Соседний комментарий ${index + 1}`, author: neighbour, reactions: zeroReactions,
  }));
  const keyedIds = keyed.map(item => item.id);
  const rowNodes = () => page.evaluate(ids => ids.map(value => window.__keyedRows.get(value) === document.querySelector(`[data-comment-id="${value}"]`)), keyedIds);
  const focusedControl = () => page.evaluate(() => ({
    row: document.activeElement?.closest('[data-comments-list] [data-comment-id]')?.dataset.commentId ?? null,
    text: document.activeElement?.textContent ?? '', reaction: document.activeElement?.dataset.reaction ?? null,
  }));
  comments = keyed;
  await loadComments();
  await page.getByText('Соседний комментарий 3').waitFor();
  await page.waitForFunction(count => document.querySelectorAll('[data-comments-list] [data-reaction]').length === count, keyed.length * 4);
  await page.evaluate(() => { window.__keyedRows = new Map([...document.querySelectorAll('[data-comments-list] [data-comment-id]')].map(node => [node.dataset.commentId, node])); });
  await submit('Новый ответ в ключевом списке');
  await page.getByText('Комментарий опубликован.').waitFor();
  comments = [keyed[0], { ...keyed[1], version: 2, body: 'Соседний комментарий 2 исправлен' }, keyed[2],
    row({ body: 'Новый ответ в ключевом списке', reactions: zeroReactions })];
  await page.locator(`[data-comment-id="${keyed[0].id}"]`).getByRole('button', { name: 'Ответить' }).focus();
  await page.getByText('Соседний комментарий 2 исправлен').waitFor();
  assert.deepEqual(await rowNodes(), [true, false, true], 'only the changed row is rebuilt during reconciliation');
  assert.deepEqual(await focusedControl(), { row: keyed[0].id, text: 'Ответить', reaction: null }, 'an unchanged reply control keeps keyboard focus');
  assert.equal(await page.getByText('Новый ответ в ключевом списке').count(), 1);

  await submit('Повторная правка соседа');
  await page.getByText('Комментарий опубликован.').waitFor();
  comments = [{ ...keyed[0], version: 2, body: 'Соседний комментарий 1 исправлен' }, comments[1], keyed[2], comments[3]];
  await page.locator(`[data-comment-id="${keyed[2].id}"] [data-reaction="like"]`).focus();
  await page.getByText('Соседний комментарий 1 исправлен').waitFor();
  assert.deepEqual((await rowNodes())[2], true, 'an untouched row survives a second reconciliation');
  assert.deepEqual(await focusedControl(), { row: keyed[2].id, text: '2', reaction: 'like' }, 'a focused reaction remains the active control');

  await page.evaluate(() => { window.__keyedRows = new Map([...document.querySelectorAll('[data-comments-list] [data-comment-id]')].map(node => [node.dataset.commentId, node])); });
  hold.comments = true; // Focus the row before its replacement arrives, so the rebuild has to move focus.
  await submit('Правка сфокусированной строки');
  await page.getByText('Комментарий опубликован.').waitFor();
  await expect.poll(() => held.comments.length).toBe(1);
  comments = [comments[0], { ...keyed[1], version: 3, body: 'Соседний комментарий 2 исправлен снова' }, keyed[2], comments[3]];
  await page.locator(`[data-comment-id="${keyed[1].id}"]`).getByRole('button', { name: 'Ответить' }).focus();
  hold.comments = false; release('comments', 200, { items: comments, nextCursor: null });
  await page.getByText('Соседний комментарий 2 исправлен снова').waitFor();
  assert.equal((await rowNodes())[1], false, 'the focused row itself is rebuilt');
  assert.deepEqual(await focusedControl(), { row: keyed[1].id, text: 'Ответить', reaction: null }, 'a rebuilt row restores focus to its equivalent action, not the profile link');

  const ownDelete = page.locator(`[data-comment-id="${commentId}"]`).getByRole('button', { name: 'Удалить' });
  await ownDelete.focus();
  page.once('dialog', dialog => dialog.accept());
  await page.keyboard.press('Enter');
  await page.locator(`[data-comment-id="${commentId}"]`).waitFor({ state: 'detached' });
  const fallback = await focusedControl();
  assert.ok(keyedIds.includes(fallback.row), `deleting the focused row moves focus to a neighbouring comment control: ${JSON.stringify(fallback)}`);

  // A cached row the server now reports deleted must lose its node; the reader's own pending row appears.
  const pendingId = '623e4567-e89b-42d3-a456-426614174000';
  comments = [comments[0], comments[1], { ...keyed[2], status: 'deleted', version: 2, body: null, author: null },
    row({ id: pendingId, createdAt: 1700000000001, status: 'pending', body: 'Мой ожидающий в ключевом списке', author: author({ profileUrl: null, avatarUrl: null, avatarVersion: null, paidSubscriber: false }) })];
  await submit('Обновление удалённой строки');
  await page.getByText('Мой ожидающий в ключевом списке').waitFor();
  assert.equal(await page.locator(`[data-comment-id="${keyed[2].id}"]`).count(), 0, 'a cached row reported deleted is removed from the DOM');
  assert.equal(await page.getByText('Соседний комментарий 3').count(), 0, 'deleted text does not survive in a reused node');
  assert.equal(await page.locator(`[data-comments-list] [data-comment-id="${pendingId}"][data-pending="true"]`).count(), 1);

  // Clicking outside while deletion waits must win over the remembered disabled button.
  hold.comments = true;
  await submit('Удаление с уходом фокуса');
  await page.getByText('Комментарий опубликован.').waitFor();
  await expect.poll(() => held.comments.length).toBeGreaterThan(0);
  let beginDelete, finishDelete;
  const deletionStarted = new Promise(resolve => { beginDelete = resolve; });
  const deletionAllowed = new Promise(resolve => { finishDelete = resolve; });
  const deletionUrl = `**/reader-api/v1/comments/${commentId}`;
  const holdDelete = async route => {
    if (route.request().method() === 'DELETE') { beginDelete(); await deletionAllowed; }
    await route.continue();
  };
  await page.route(deletionUrl, holdDelete);
  await ownDelete.focus();
  page.once('dialog', dialog => dialog.accept());
  await page.keyboard.press('Enter');
  await deletionStarted;
  await page.mouse.click(1, 1);
  assert.equal(await page.evaluate(() => document.activeElement === document.body), true);
  assert.deepEqual(await page.locator('[data-comments-form]').evaluate(node => [node.querySelector('textarea').offsetHeight, node.querySelector('[data-comments-submit]').disabled, node.querySelector('[data-comments-submit]').offsetHeight]),
    [44, true, 0], 'work elsewhere does not open the empty form: the list under it would jump');
  const beforeDeleteRefresh = held.comments.length;
  finishDelete();
  await page.locator(`[data-comment-id="${commentId}"]`).waitFor({ state: 'detached' });
  assert.equal(await page.evaluate(() => document.activeElement === document.body), true, 'deletion must not steal focus after a click outside the list');
  await page.unroute(deletionUrl, holdDelete);
  await expect.poll(() => held.comments.length, { message: 'deletion refresh joins the held reconciliation' }).toBeGreaterThan(beforeDeleteRefresh);
  hold.comments = false;
  while (held.comments.length) release('comments', 200, { items: comments, nextCursor: null });
  await expect(page.getByLabel('Комментарий', { exact: true })).toBeEnabled();

  postStatus = 401; await submit('Сессия истекла');
  await page.getByRole('button', { name: 'Telegram', exact: true }).waitFor();
  await page.getByText('Соседний комментарий 2 исправлен снова').waitFor();
  assert.equal(await page.locator('[data-comments-list]').getByRole('button', { name: 'Удалить' }).count(), 0, 'expired identity leaves no owner actions on reused rows');
  assert.equal(await page.locator('[data-comments-list] [data-pending="true"]').count(), 0, 'expired identity reveals no pending rows');
  assert.equal(await page.locator(`[data-comment-id="${pendingId}"], [data-comment-id="${keyed[2].id}"]`).count(), 0, 'private reset drops the cached pending and deleted rows');
  assert.equal(await page.getByText('Мой ожидающий в ключевом списке').count(), 0);
  postStatus = 201;

  // 11. Numbered public profiles: live data at /account/id<number>/, and legacy UUID links move there.
  numberedProfile = { ...author({ name: 'Алиса', bio: 'Играю арену', favoriteClass: 'mage', paidSubscriber: false }), number: 12, profileUrl: '/user/12/',
    avatarVersion: 'B'.repeat(32), avatarUrl: `/reader-api/v1/readers/12/avatar?v=${'B'.repeat(32)}`, comments: 7 };
  await page.goto(`${origin}/account/id12/`); await page.getByRole('heading', { name: /Алиса/ }).waitFor();
  assert.equal(await page.locator('[data-public-profile-number]').textContent(), 'ID 12');
  assert.equal(await page.locator('[data-public-profile-comments]').textContent(), '7');
  assert.equal(await page.locator('[data-public-profile-avatar]').getAttribute('src'), numberedProfile.avatarUrl);
  assert.equal(await page.title(), 'Алиса — профиль читателя');
  assert.equal(await page.locator('[data-public-profile-feed]').isHidden(), true, 'no feed without data (editorial outage)');
  // The feed: latest comments link to their article; invalid items are dropped, text stays text.
  const feedRow = (extra = {}) => ({ id: randomUUID(), postId: 17, reply: false, body: 'Отличный гайд', createdAt: Date.UTC(new Date().getFullYear(), 5, 15, 12), title: 'Гайд по магу', path: '/guide-mage/', reactions: 3, replies: 1, ...extra });
  numberedProfile = { ...numberedProfile, comments: 2 };
  numberedRecent = [feedRow({ reply: true, body: '<b>ответ</b>', path: '/%d0%b3%d0%b0%d0%b9%d0%b4/', reactions: 0, replies: 0 }), feedRow(),
    feedRow({ path: '//evil.example/' }), feedRow({ path: '/account/' }), feedRow({ id: 'x' })];
  await page.reload(); await page.getByRole('heading', { name: 'Последние комментарии' }).waitFor();
  const posts = page.locator('[data-public-profile-recent] > li');
  assert.equal(await posts.count(), 2);
  assert.deepEqual(await posts.locator('a').evaluateAll(links => links.map(link => link.getAttribute('href'))), ['/%d0%b3%d0%b0%d0%b9%d0%b4/#reader-comments', '/guide-mage/#reader-comments']);
  assert.match(await posts.nth(0).locator('.mc-profile__post-meta').innerText(), /^ответ в статье Гайд по магу · 15 июня/);
  assert.equal(await posts.nth(0).locator('b').count(), 0, 'comment bodies render as text');
  assert.equal(await posts.nth(1).locator('.mc-profile__post-meta').textContent(), 'Гайд по магу · 15 июня · 3 реакции · 1 ответ');
  for (const width of [320, 390, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    const families = await page.locator('[data-mc-public-profile] :is(h1, h2, p, a, span, time)').evaluateAll(elements =>
      [...new Set(elements.map(element => getComputedStyle(element).fontFamily.split(',')[0]))]);
    assert.deepEqual(families, ['Roboto'], `profile headings, captions and text at ${width}px`);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `profile overflow at ${width}px`);
    if (process.env.READER_UI_SCREENSHOTS && [390, 1440].includes(width)) {
      await page.screenshot({ path: `${process.env.READER_UI_SCREENSHOTS}/numbered-profile-${width}.png`, fullPage: true });
    }
  }
  for (const [theme, text, link] of [['light', 'rgb(39, 56, 67)', 'rgb(6, 59, 81)'], ['dark', 'rgb(195, 201, 205)', 'rgb(121, 184, 236)']]) {
    await page.evaluate(value => { document.documentElement.dataset.hsTheme = value; }, theme);
    await expect(posts.first().locator('.mc-profile__post-body')).toHaveCSS('color', text);
    await expect(page.locator('[data-profile-hero]')).toHaveCSS('background-color', 'rgb(7, 32, 53)');
    await expect(posts.first().locator('a')).toHaveCSS('color', link);
  }
  for (let offset = 0; offset < paths.denied.length; offset += 15) {
    numberedRecent = [...paths.allowed, ...paths.denied.slice(offset, offset + 15)].map(path => feedRow({ path }));
    await page.reload(); await page.getByRole('heading', { name: 'Последние комментарии' }).waitFor();
    assert.deepEqual(await posts.locator('a').evaluateAll(links => links.map(link => link.getAttribute('href'))),
      paths.allowed.map(path => path + '#reader-comments'));
  }
  numberedProfile = { ...numberedProfile, comments: 0 }; numberedRecent = [];
  await page.reload(); await page.getByText('Пока без комментариев.').waitFor();
  numberedRecent = undefined;
  numberedProfile = { ...numberedProfile, profileUrl: '/account/?reader=' + id };
  await page.reload(); await page.getByText('Такого профиля нет: возможно, ссылка устарела или профиль скрыт.').waitFor();
  assert.equal(await page.locator('[data-public-profile-feed]').isHidden(), true);
  numberedProfile = null;
  await page.reload(); await page.getByText('Такого профиля нет: возможно, ссылка устарела или профиль скрыт.').waitFor();
  publicStatus = 200; publicProfile = author({ number: 12, profileUrl: '/user/12/' });
  numberedProfile = { ...author({ name: 'Алиса' }), number: 12, profileUrl: '/user/12/', comments: 0 };
  await page.goto(`${origin}/profile`); await page.waitForURL(`${origin}/account/id12/`);
  await page.getByRole('heading', { name: /Алиса/ }).waitFor();
  console.log('comments-flows: pass (11 focused flows)');
} finally {
  for (const values of Object.values(held)) for (const request of values) request.response.destroy();
  await browser?.close(); server.closeAllConnections(); await new Promise(resolve => server.close(resolve));
}
