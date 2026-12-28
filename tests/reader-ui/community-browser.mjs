import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { fileURLToPath } from 'node:url';

// Exercise shipped PHP, CSS, community helper, and comments JS in Chromium. The
// synthetic HTTP boundary records browser requests; it does not replace UI code.
const ownRoot = fileURLToPath(new URL('../../', import.meta.url));
const root = process.env.READER_UI_SOURCE_ROOT || ownRoot;
const plugin = `${root}/wordpress/mu-plugins/hs-manacost-reader`;
const ownId = '123e4567-e89b-42d3-a456-426614174000';
const authorId = '223e4567-e89b-42d3-a456-426614174000';
const commentId = '323e4567-e89b-42d3-a456-426614174000';
const firstBanId = '423e4567-e89b-42d3-a456-426614174000';
const nextCursor = '523e4567-e89b-42d3-a456-426614174000';
const json = (response, status, value) => {
  if (response.destroyed) return;
  response.writeHead(status, { 'content-type': 'application/json', 'cache-control': 'no-store' });
  response.end(JSON.stringify(value));
};
const php = "define('ABSPATH','/fixture/'); function esc_attr($v){return htmlspecialchars($v,ENT_QUOTES,'UTF-8');} function esc_html__($v){return $v;} function get_the_ID(){return 7;} function get_permalink(){return 'https://example.test/article/';} function wp_parse_url($v,$part){return '/article/';} function hs_manacost_reader_default_avatar_url(){return '/default-avatar.webp';} require $argv[1]; echo hs_reader_comments_shell();";
const shell = execFileSync('php', ['-r', php, `${plugin}/comments.php`], { encoding: 'utf8' });
const assets = new Map([
  ['/bootstrap.js', ['text/javascript', readFileSync(`${plugin}/bootstrap.js`)]],
  ['/community-ui.js', ['text/javascript', readFileSync(`${plugin}/community-ui.js`)]],
  ['/reactions.js', ['text/javascript', readFileSync(`${plugin}/reactions.js`)]],
  ['/reactions.css', ['text/css', readFileSync(`${plugin}/reactions.css`)]],
  ['/emoji-2de97932.webp', ['image/webp', readFileSync(`${plugin}/emoji-2de97932.webp`)]],
  ['/image-fit.js', ['text/javascript', readFileSync(`${plugin}/image-fit.js`)]],
  ['/comments.js', ['text/javascript', readFileSync(`${plugin}/comments.js`)]],
  ['/comments.css', ['text/css', readFileSync(`${plugin}/comments.css`)]],
  ['/ui.css', ['text/css', readFileSync(`${plugin}/ui.css`)]],
]);
// The first three kinds alone are the answer of a service older than 2026-12-28. Flows with all kinds follow at the end.
const allKinds = ['like', 'thanks', 'fire', 'laugh', 'wow', 'sad', 'angry', 'dislike'];
let kinds = allKinds.slice(0, 3);
const reactions = (selected = null, counts = [5, 2, 1, 0, 0, 0, 0, 0]) => kinds.map((kind, index) => ({ kind, count: counts[index], selected: kind === selected }));
const author = () => ({
  id: authorId, name: 'Автор', bio: 'Колоды', favoriteClass: 'mage', profileUrl: `/account/?reader=${authorId}`,
  avatarVersion: 'A'.repeat(32), avatarUrl: `/reader-api/v1/readers/${authorId}/avatar?v=${'A'.repeat(32)}`,
  paidSubscriber: false, hasTwitch: true, hasYoutube: true,
});
const comment = (overrides = {}) => ({
  id: commentId, postId: 7, parentId: null, status: 'published', version: 1, createdAt: 1700000000000,
  body: 'Комментарий для модерации', author: author(), reactions: reactions(), ...overrides,
});
const me = () => ({ profile: { id: ownId, displayName: 'Читатель', bio: '', favoriteClass: 'mage', version: 1, avatarUrl: null }, csrfToken: 'synthetic-csrf' });
const ban = (id, version) => ({ id, blocked: true, version, profile: { name: `Читатель ${version}` } });
const banId = index => `${(0x623e4567 + index).toString(16).padStart(8, '0')}-e89b-42d3-a456-426614174000`;
const requestBody = async request => {
  let text = ''; for await (const chunk of request) text += chunk;
  return text ? JSON.parse(text) : null;
};

let rows, community, reactionStatus, holdPermission, holdReaction, holdHydration, heldPermissions, heldReactions, heldHydrations;
let reactionWrites, hydrationCalls, deleteWrites, banWrites, unbanWrites, banListCalls, commentPosts, bans, postedComment, threadCalls;
function reset({ moderator = false, blocked = false } = {}) {
  rows = [comment()]; community = { canModerateComments: moderator, commentingBlocked: blocked };
  postedComment = null; threadCalls = 0;
  reactionStatus = 200; holdPermission = holdReaction = holdHydration = false;
  heldPermissions = []; heldReactions = []; heldHydrations = [];
  reactionWrites = []; hydrationCalls = 0; deleteWrites = []; banWrites = []; unbanWrites = []; banListCalls = []; commentPosts = 0; bans = [];
}
function reactionReply(value) {
  const item = rows.find(row => row.id === commentId), old = item.reactions;
  const selected = old.find(reaction => reaction.selected)?.kind ?? null, counts = old.map(reaction => reaction.count);
  if (value && value !== selected) { if (selected) counts[kinds.indexOf(selected)]--; counts[kinds.indexOf(value)]++; }
  if (value === null && selected) counts[kinds.indexOf(selected)]--;
  item.reactions = reactions(value, counts); return { reactions: item.reactions };
}
function release(queue, status, value) {
  const response = queue.shift(); assert.ok(response, 'expected delayed browser request'); json(response, status, value);
}
async function waitForQueuedRequest(queue, label) {
  await Promise.race([
    new Promise(resolve => {
      const ready = () => queue.length ? resolve() : setImmediate(ready);
      ready();
    }),
    new Promise((_, reject) => setTimeout(() => reject(new Error(`${label} request was not queued`)), 2000)),
  ]);
  assert.equal(queue.length, 1, `${label} body is genuinely delayed`);
}

reset();
const server = createServer(async (request, response) => {
  // Decorative reader art and small class crests are static plugin files.
  const readerArt = /^\/wp-content\/mu-plugins\/hs-manacost-reader\/((?:art|class-icons\/small)\/[a-z0-9-]+\.webp)$/.exec(request.url || '');
  if (readerArt) { response.writeHead(200, { 'Content-Type': 'image/webp' }); response.end(readFileSync(`${plugin}/${readerArt[1]}`)); return; }
  const asset = assets.get(request.url.replace(/\?v=[0-9a-f]{8}$/, ''));
  if (asset) { response.writeHead(200, { 'content-type': asset[0] }); response.end(asset[1]); return; }
  if (request.url === '/') {
    response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
    response.end(`<!doctype html><meta charset=utf-8><meta name=viewport content="width=device-width"><link rel=stylesheet href=/ui.css><link rel=stylesheet href=/comments.css><link rel=stylesheet href=/reactions.css><body>${shell}<script src=/bootstrap.js></script><script src=/reactions.js></script><script src=/community-ui.js></script><script src=/image-fit.js></script><script src=/comments.js></script>`);
    return;
  }
  if (request.url === '/reader-api/v1/bootstrap') { json(response, 200, me()); return; }
  if (request.url.startsWith('/reader-api/v1/threads/7/comments') && request.method === 'GET') { threadCalls++; json(response, 200, { items: rows, nextCursor: null }); return; }
  if (request.url === '/reader-api/v1/community/me') {
    if (holdPermission) { request.resume(); heldPermissions.push(response); return; }
    json(response, 200, community); return;
  }
  if (request.url.startsWith('/reader-api/v1/community/reactions?')) {
    hydrationCalls++;
    const ids = new URL(request.url, 'http://fixture').searchParams.getAll('comment');
    if (holdHydration) { request.resume(); heldHydrations.push(response); return; }
    json(response, 200, { items: ids.map(id => ({
      commentId: id,
      reactions: rows.find(row => row.id === id)?.reactions ?? reactions(),
    })) });
    return;
  }
  if (request.url === `/reader-api/v1/comments/${commentId}/reaction` && request.method === 'PUT') {
    const write = await requestBody(request); reactionWrites.push(write);
    if (holdReaction) { heldReactions.push({ response, write }); return; }
    if (reactionStatus !== 200) { json(response, reactionStatus, { error: reactionStatus === 401 ? 'not_authenticated' : 'comments_unavailable' }); return; }
    json(response, 200, reactionReply(write.reaction)); return;
  }
  if (request.url === `/reader-api/v1/moderation/comments/${commentId}` && request.method === 'DELETE') {
    deleteWrites.push(await requestBody(request));
    rows = rows.map(row => row.id === commentId ? { ...row, status: 'deleted', body: null, author: null, version: 2 } : row);
    json(response, 200, { id: commentId, status: 'deleted', version: 2 }); return;
  }
  if (request.url === `/reader-api/v1/moderation/readers/${authorId}/ban`) {
    if (request.method === 'GET') { json(response, 200, { ban: { id: null, blocked: false, version: 0 } }); return; }
    banWrites.push(await requestBody(request)); json(response, 200, { ban: { id: firstBanId, blocked: true, version: 1 } }); return;
  }
  if (request.url.startsWith('/reader-api/v1/moderation/bans') && request.method === 'GET') {
    const cursor = new URL(request.url, 'http://fixture').searchParams.get('cursor'); banListCalls.push(cursor);
    json(response, 200, cursor ? { items: bans.slice(20), nextCursor: null } : { items: bans.slice(0, 20), nextCursor: bans.length > 20 ? nextCursor : null }); return;
  }
  if (request.url.startsWith('/reader-api/v1/moderation/bans/') && request.method === 'PUT') { unbanWrites.push(await requestBody(request)); json(response, 200, { ban: { id: firstBanId, blocked: false, version: 2 } }); return; }
  if (request.url === '/reader-api/v1/threads/7/comments' && request.method === 'POST') { commentPosts++; await requestBody(request); json(response, 201, { comment: postedComment ?? comment() }); return; }
  if (request.url.startsWith(`/reader-api/v1/readers/${authorId}/avatar`)) { response.writeHead(200, { 'content-type': 'image/svg+xml' }); response.end('<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"><circle cx="20" cy="20" r="20"/></svg>'); return; }
  response.writeHead(404); response.end();
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;

let browser;
try {
  browser = await launchFixtureBrowser({ headless: true, ...(process.env.READER_TEST_CHROMIUM ? { executablePath: process.env.READER_TEST_CHROMIUM } : {}) });
  const page = await browser.newPage(); page.setDefaultTimeout(4000);
  const draft = () => page.getByRole('textbox', { name: 'Комментарий', exact: true });
  const reaction = kind => page.locator(`[data-comment-id="${commentId}"] [data-reaction="${kind}"]`);
  // The page shows a choice before it sends it. The buttons stay locked until the server has answered.
  const saved = (kind, chosen) => page.waitForFunction(([id, kind, chosen]) => {
    const button = document.querySelector(`[data-comment-id="${id}"] [data-reaction="${kind}"]`);
    return button?.getAttribute('aria-pressed') === String(chosen) && !button.disabled;
  }, [commentId, kind, chosen]);
  const moderation = () => page.getByText('Модерация', { exact: true });
  const load = async () => { await page.goto(`${origin}/`); await page.getByRole('button', { name: /Нравится/ }).first().waitFor(); await draft().waitFor(); };
  const confirm = () => page.once('dialog', dialog => dialog.accept());

  reset(); await page.setViewportSize({ width: 320, height: 760 }); await load();
  assert.equal(await page.locator(`[data-comment-id="${commentId}"] [data-reaction]`).count(), 4, 'the three kinds of an earlier service and the button for more render');
  assert.equal(await page.locator('.mc-comments__author-badge--twitch svg').count(), 1, 'Twitch mark is SVG');
  assert.equal(await page.locator('.mc-comments__author-badge--youtube svg').count(), 1, 'YouTube mark is SVG');
  assert.match(await page.locator('[data-comments-list] .mc-comments__avatar').first().getAttribute('src'), new RegExp(`/readers/${authorId}/avatar`), 'public author avatar is used');
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false, '320px shell has no overflow');
  assert.ok((await reaction('like').boundingBox()).height >= 44, 'reaction touch target is at least 44px');
  assert.equal(await moderation().count(), 0, 'regular readers have no moderator UI');

  reset(); holdHydration = true; await load();
  await waitForQueuedRequest(heldHydrations, 'reaction hydration');
  await reaction('like').click();
  await saved('like', true);
  holdHydration = false;
  release(heldHydrations, 200, { items: [{ commentId, reactions: reactions() }] });
  await page.waitForTimeout(20);
  assert.equal(await reaction('like').getAttribute('aria-pressed'), 'true', 'stale hydration cannot overwrite a newer reaction');

  reset(); holdHydration = holdReaction = true; await load();
  await waitForQueuedRequest(heldHydrations, 'reaction hydration');
  await reaction('like').click();
  await page.waitForFunction(() => document.querySelector('[data-reaction="like"]').disabled);
  await waitForQueuedRequest(heldReactions, 'reaction');
  const failedReaction = heldReactions.shift();
  json(failedReaction.response, 503, { error: 'comments_unavailable' });
  await page.getByText('Не удалось сохранить реакцию. Попробуйте ещё раз.').waitFor();
  holdReaction = holdHydration = false;
  release(heldHydrations, 200, { items: [{ commentId, reactions: reactions() }] });
  await Promise.race([
    new Promise(resolve => {
      const retried = () => hydrationCalls >= 2 ? resolve() : setImmediate(retried);
      retried();
    }),
    new Promise((_, reject) => setTimeout(() => reject(new Error('reaction hydration did not retry')), 500)),
  ]);
  assert.equal(hydrationCalls, 2, 'failed PUT causes a retry after stale hydration is released');
  assert.equal(await reaction('like').getAttribute('aria-pressed'), 'false', 'retry restores the authoritative reaction state');

	// The fastest of up to three presses. Next to other scripts a page can lose the processor for a moment.
	let optimisticMs = Infinity;
	for (let press = 0; press < 3 && optimisticMs >= 100; press++) {
		if (press) await waitForQueuedRequest(heldReactions, 'reaction');
		reset(); await load();
		holdReaction = true;
		optimisticMs = await page.evaluate(async () => {
			const started = performance.now();
			document.querySelector('[data-reaction="like"]').click();
			await new Promise(requestAnimationFrame);
			return performance.now() - started;
		});
	}
	assert.ok(optimisticMs < 100, `reaction feedback must appear within 100ms, got ${optimisticMs}ms`);
  await page.waitForFunction(() => document.querySelector('[data-reaction="like"]').disabled);
  assert.equal(await reaction('like').getAttribute('aria-pressed'), 'true', 'a reaction changes locally before the server response returns');
	assert.equal(await reaction('like').evaluate(element => getComputedStyle(element).opacity), '1', 'pending optimistic state remains fully visible');
	assert.equal(await page.locator('.mc-comments__reactions').getAttribute('aria-busy'), 'true', 'pending reaction is exposed without dimming the choice');
  await reaction('like').dispatchEvent('click');
  await waitForQueuedRequest(heldReactions, 'reaction');
  assert.equal(reactionWrites.length, 1, 'pending reaction cannot duplicate request');
  holdReaction = false; const pendingLike = heldReactions.shift(); json(pendingLike.response, 200, reactionReply(pendingLike.write.reaction));
  await saved('like', true);
  await reaction('thanks').click(); await saved('thanks', true);
  await reaction('thanks').click(); await saved('thanks', false);
  assert.deepEqual(reactionWrites.map(write => write.reaction), ['like', 'thanks', null], 'toggle, switch, and withdrawal are explicit API states');

  await draft().fill('Черновик переживает 503'); reactionStatus = 503; await reaction('fire').click();
  await page.getByText('Не удалось сохранить реакцию. Попробуйте ещё раз.').waitFor();
  assert.equal(await draft().inputValue(), 'Черновик переживает 503', '503 preserves draft');
  assert.equal(await reaction('fire').getAttribute('aria-pressed'), 'false', '503 preserves reactions');
  reactionStatus = 401; await reaction('like').click(); await page.getByRole('button', { name: 'Telegram', exact: true }).waitFor();
  assert.equal(await page.locator('[data-mc-comments]').getAttribute('data-guest'), '', '401 returns to the guest composer');
  assert.equal(await page.locator('[data-comments-body]').inputValue(), 'Черновик переживает 503', '401 keeps the typed text');

  reset({ moderator: true }); await load(); await moderation().click(); await page.getByRole('button', { name: 'Удалить комментарий' }).waitFor();
  await draft().fill('Черновик при понижении роли'); community.canModerateComments = false;
  await page.getByRole('button', { name: 'Удалить комментарий' }).click(); await page.waitForFunction(() => !document.querySelector('[data-community-admin]'));
  assert.equal(deleteWrites.length, 0, 'role demotion before action sends no DELETE');
  assert.equal(await draft().inputValue(), 'Черновик при понижении роли', 'denied moderation keeps draft');

  reset({ moderator: true }); await load(); await draft().fill('Черновик настоящего администратора'); await moderation().click(); confirm();
  await page.getByRole('button', { name: 'Удалить комментарий' }).click(); await page.waitForFunction(() => document.querySelector('[data-comments-status]').textContent === 'Комментарий удалён.');
  assert.deepEqual(deleteWrites.at(-1), { version: 1 }, 'genuine admin DELETE sends version only');
  assert.equal(await draft().inputValue(), 'Черновик настоящего администратора', 'admin deletion keeps unrelated draft');

  reset({ moderator: true }); bans = Array.from({ length: 21 }, (_, index) => ban(index === 0 ? firstBanId : banId(index), index + 1)); await load();
  assert.deepEqual(banListCalls, [], 'ban pagination is not automatic');
  assert.equal(await page.locator('.mc-comments__bans').count(), 0, 'blocked-reader panel does not clutter comments');
  assert.deepEqual(banListCalls, [], 'removed panel makes no ban-list requests');

  reset({ moderator: true }); await load(); await moderation().click(); await page.getByRole('button', { name: 'Запретить комментировать' }).waitFor(); confirm();
  await page.getByRole('button', { name: 'Запретить комментировать' }).click(); await page.getByText('Комментирование запрещено.').waitFor();
  assert.deepEqual(banWrites.at(-1), { version: 0 }, 'ban uses fresh server version');

  reset({ blocked: true }); await load(); await draft().fill('Черновик заблокированного читателя');
  // The ban arrives with its own answer, after the comments. A blocked user cannot submit.
  await page.getByRole('button', { name: 'Опубликовать', disabled: true }).waitFor();
  await page.getByRole('button', { name: 'Ответить' }).click();
  assert.equal(await page.getByRole('button', { name: 'Отменить ответ' }).isHidden(), true, 'blocked user cannot reply');
  assert.equal(await draft().inputValue(), 'Черновик заблокированного читателя');
	assert.equal(await page.locator('[data-comments-data]').count(), 0, 'privacy tools do not clutter every article composer');
  assert.equal(commentPosts, 0);

  // Keyed controls: an unrelated render and the 1s reconcile keep groups, open menus and focus.
  const secondId = '723e4567-e89b-42d3-a456-426614174000', postedId = '823e4567-e89b-42d3-a456-426614174000';
  const reconciled = async calls => {
    await Promise.race([
      new Promise(resolve => { const ready = () => threadCalls > calls ? resolve() : setTimeout(ready, 10); ready(); }),
      new Promise((_, reject) => setTimeout(() => reject(new Error('thread was not reconciled')), 3000)),
    ]);
    await page.waitForTimeout(150);
  };
  const publish = async text => {
    await draft().fill(text); await page.getByRole('button', { name: 'Опубликовать' }).click();
    await page.getByText('Комментарий опубликован.').waitFor();
  };
  reset({ moderator: true });
  rows = [comment(), comment({ id: secondId, createdAt: 1700000000001, body: 'Соседний комментарий' })];
  postedComment = comment({ id: postedId, createdAt: 1700000000002, body: 'Новый комментарий' });
  await load(); await page.locator(`[data-comment-id="${secondId}"] [data-community-admin]`).waitFor();
  const controlIds = [commentId, secondId];
  await page.evaluate(ids => {
    window.__controls = ids.map(id => [document.querySelector(`[data-comment-id="${id}"] .mc-comments__reactions`), document.querySelector(`[data-comment-id="${id}"] [data-community-admin]`)]);
  }, controlIds);
  await page.locator(`[data-comment-id="${secondId}"] [data-community-admin] summary`).click();
  await publish('Новый комментарий');
  const callsBeforeReconcile = threadCalls;
  await page.locator(`[data-comment-id="${secondId}"] [data-reaction="thanks"]`).focus();
  await reconciled(callsBeforeReconcile);
  assert.deepEqual(await page.evaluate(ids => ids.map((id, index) => [
    window.__controls[index][0] === document.querySelector(`[data-comment-id="${id}"] .mc-comments__reactions`),
    window.__controls[index][1] === document.querySelector(`[data-comment-id="${id}"] [data-community-admin]`),
  ]), controlIds), [[true, true], [true, true]], 'unrelated renders keep reaction groups and moderation controls');
  assert.equal(await page.locator(`[data-comment-id="${secondId}"] details[data-community-admin]`).evaluate(node => node.open), true, 'an open moderation menu stays open');
  assert.deepEqual(await page.evaluate(() => [document.activeElement?.closest('[data-comment-id]')?.dataset.commentId, document.activeElement?.dataset.reaction]),
    [secondId, 'thanks'], 'a focused reaction keeps focus through reconciliation');
  assert.equal(await page.locator(`[data-comment-id="${postedId}"] [data-reaction]`).count(), 4, 'a new row receives its own reactions');
  assert.equal(await page.locator(`[data-comment-id="${postedId}"] [data-community-admin]`).count(), 1, 'a new row receives moderation controls');

  // Same version, new server selection: a reused group must toggle the latest row, not a captured one.
  reset(); postedComment = comment({ id: postedId, createdAt: 1700000000002, body: 'Новый комментарий' });
  await load();
  assert.equal(await reaction('like').getAttribute('aria-pressed'), 'false');
  rows = [comment({ reactions: reactions('like', [6, 2, 1]) })];
  const callsBeforeSelection = threadCalls;
  await publish('Новый комментарий');
  await reconciled(callsBeforeSelection);
  await page.waitForFunction(id => document.querySelector(`[data-comment-id="${id}"] [data-reaction="like"]`).getAttribute('aria-pressed') === 'true', commentId);
  await reaction('like').click();
  await saved('like', false);
  assert.deepEqual(reactionWrites.at(-1), { reaction: null }, 'a reloaded selected reaction toggles off');
  await reaction('thanks').click();
  await saved('thanks', true);
  assert.deepEqual(reactionWrites.map(write => write.reaction), [null, 'thanks'], 'later choices use the latest row');

  // Session reset leaves no private selection or moderator action behind.
  reset({ moderator: true }); rows = [comment({ reactions: reactions('fire') })];
  await load(); await page.waitForFunction(() => document.querySelector('[data-reaction="fire"]').getAttribute('aria-pressed') === 'true');
  await moderation().click();
  const staleDelete = await page.getByRole('button', { name: 'Удалить комментарий' }).elementHandle();
  holdReaction = true; await reaction('thanks').click(); await waitForQueuedRequest(heldReactions, 'reaction');
  rows = [comment()];
  const expiredReaction = heldReactions.shift(); json(expiredReaction.response, 401, { error: 'not_authenticated' }); holdReaction = false;
  await page.getByRole('button', { name: 'Telegram', exact: true }).waitFor();
  assert.equal(await page.locator('[data-community-admin]').count(), 0, 'session reset removes moderator controls');
  assert.equal(await page.locator('[data-reaction][aria-pressed="true"]').count(), 0, 'session reset clears the previous reader selection');
  await staleDelete.evaluate(button => button.click()); await page.waitForTimeout(100);
  assert.equal(deleteWrites.length, 0, 'a detached moderator control cannot act after session reset');
  await page.getByRole('button', { name: /Нравится/ }).waitFor();
  const writesAfterReset = reactionWrites.length;
  await reaction('like').click(); await page.waitForTimeout(100);
  assert.equal(reactionWrites.length, writesAfterReset, 'a reused reaction after logout offers login instead of writing');

  reset({ moderator: true }); holdPermission = true;
  await page.goto(`${origin}/`, { waitUntil: 'domcontentloaded' }); await page.getByRole('button', { name: /Нравится/ }).waitFor();
  await waitForQueuedRequest(heldPermissions, 'permission');
  holdReaction = true; await reaction('like').click(); await waitForQueuedRequest(heldReactions, 'reaction');
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true })));
  release(heldPermissions, 200, { canModerateComments: true, commentingBlocked: false });
  const staleReaction = heldReactions.shift(); json(staleReaction.response, 200, reactionReply(staleReaction.write.reaction));
  await page.waitForFunction(() => document.querySelector('[data-mc-comments]').hasAttribute('data-guest'));
  assert.equal(await page.locator('[data-community-admin]').count(), 0, 'stale permission cannot restore admin UI after pagehide');
  assert.equal(await reaction('like').count(), 0, 'stale reaction cannot restore cleared pagehide rows');

  // All kinds: only those somebody chose stand under a comment, the last button shows the rest.
  kinds = allKinds;
  const visible = () => page.locator(`[data-comment-id="${commentId}"] [data-reaction]:visible`).evaluateAll(nodes => nodes.map(node => node.dataset.reaction + (node.getAttribute('aria-label').match(/: \d+$/)?.[0] ?? '')));
  const more = page.locator(`[data-comment-id="${commentId}"]`).getByRole('button', { name: 'Другая реакция' });
  const less = page.locator(`[data-comment-id="${commentId}"]`).getByRole('button', { name: 'Свернуть реакции' });
  const focused = () => page.evaluate(() => document.activeElement?.dataset.reaction ?? null);
  for (const width of [320, 390, 1280]) {
    reset(); rows = [comment({ reactions: reactions(null, [0, 2, 0, 0, 0, 0, 0, 0]) }), comment({ id: secondId, parentId: commentId, reactions: reactions(null, [1200, 1, 1, 1, 1, 1, 1, 1]) })];
    await page.setViewportSize({ width, height: 760 }); await load();
    assert.deepEqual(await visible(), ['like: 0', 'thanks: 2', 'more']);
    assert.match(await page.locator(`[data-comment-id="${secondId}"] [data-reaction="like"]`).innerText(), /^1,2К$/);
    await more.click();
    assert.deepEqual(await visible(), ['like: 0', 'thanks: 2', 'fire: 0', 'laugh: 0', 'wow: 0', 'sad: 0', 'angry: 0', 'dislike: 0', 'more']);
    const boxes = await page.locator('.mc-comments__reactions').evaluateAll(groups => groups.map(group => {
      const limit = group.closest('.mc-comments__comment').getBoundingClientRect().right;
      return [...group.children].map(node => { const box = node.getBoundingClientRect(); return { width: box.width, height: box.height, over: box.right - limit }; });
    }));
    assert.ok(boxes.flat().every(box => box.width >= 44 && box.height >= 44 && box.over <= .5), `reactions fit and are easy to press at ${width}px: ${JSON.stringify(boxes)}`);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false, `all reactions fit ${width}px`);
  }
  assert.equal(await page.locator('.mc-emoji--sad').first().evaluate(async node => {
    const image = new Image(); image.src = getComputedStyle(node).backgroundImage.slice(5, -2); await image.decode(); return image.naturalWidth / image.naturalHeight;
  }), 8, 'the pictures are one strip of eight');
  // Keyboard: Escape closes and returns to the button, a choice closes and keeps the focus on what was chosen.
  await less.focus(); await page.keyboard.press('Escape'); await more.waitFor();
  assert.equal(await focused(), 'more'); assert.deepEqual(await visible(), ['like: 0', 'thanks: 2', 'more']);
  await page.keyboard.press('Enter'); await less.waitFor();
  await page.keyboard.press('Shift+Tab'); await page.keyboard.press('Enter'); await saved('dislike', true);
  await page.waitForFunction(() => document.activeElement?.dataset.reaction === 'dislike');
  assert.deepEqual(await visible(), ['like: 0', 'thanks: 2', 'dislike: 1', 'more']);
  await page.keyboard.press('Enter'); await saved('dislike', false);
  await page.waitForFunction(() => document.activeElement?.dataset.reaction === 'more');
  assert.deepEqual(await visible(), ['like: 0', 'thanks: 2', 'more'], 'a kind nobody has chosen leaves, the focus stays in the row');
  assert.deepEqual(reactionWrites.map(write => write.reaction), ['dislike', null]);
  await more.click(); await draft().click(); await more.waitFor();
  assert.deepEqual(await visible(), ['like: 0', 'thanks: 2', 'more'], 'a press elsewhere closes the row');
  console.log('community-browser: pass');
} finally {
  await browser?.close(); server.closeAllConnections(); await new Promise(resolve => server.close(resolve));
}
