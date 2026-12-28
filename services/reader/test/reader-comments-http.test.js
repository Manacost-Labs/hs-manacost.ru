import assert from 'node:assert/strict';
import { randomBytes, randomUUID } from 'node:crypto';
import test from 'node:test';
import { ReaderStore } from '../core.js';
import { ReaderProfiles } from '../profiles.js';
import { ReaderComments } from '../comments-store.js';
import { createReaderHandler } from '../http.js';

const origin = 'https://test.hs-manacost.ru';
function fixture(t, enabled = true) {
  const store = new ReaderStore({ encryptionKey: randomBytes(32) }); t.after(() => store.close());
  const issuer = 'https://hearthpulse.net/identity';
  const profiles = new ReaderProfiles({ db: store.db, issuer });
  const comments = new ReaderComments({ db: store.db, issuer });
  const identity = { verify: async () => true, profile: async () => ({ displayName: 'Читатель' }) };
  const editorial = { get: async ids => new Map(ids.map(postId => [postId, { postId, allowed: postId === 17, title: 'Пилот', path: '/pilot/' }])) };
  const entitlements = { get: async ids => new Map(ids.map(id => [id, id === 'paid-reader'])) };
  const handle = createReaderHandler({ origin, store, profiles, identity, csrfKey: randomBytes(32),
    ...(enabled ? { community: { comments, editorial, entitlements } } : {}) });
  const call = (path, { method = 'GET', headers = {}, body } = {}) => handle(new Request(origin + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) }));
  async function reader(subject) {
    const session = store.createSession({ userId: subject, upstreamToken: 'synthetic-token', ttlMs: 300000 });
    const cookie = `__Host-manacost_reader=${session.id}`;
    const me = await (await call('/reader-api/v1/me', { headers: { cookie } })).json();
    return { id: session.id, subject, me, headers: { cookie, origin, 'x-reader-csrf': me.csrfToken, 'content-type': 'application/json' } };
  }
  const submit = async (user, extra = {}, postId = 17) => call(`/reader-api/v1/threads/${postId}/comments`, {
    method: 'POST', headers: user.headers, body: { body: 'Полезная статья', parentId: null, operationId: randomUUID(), profileVersion: user.me.profile.version, attachmentId: null, ...extra },
  });
  return { store, profiles, comments, identity, editorial, entitlements, call, reader, submit };
}

test('comments are absent by default and reject guest, CSRF, spoofing and nonpublic articles', async t => {
  const disabled = fixture(t, false);
  assert.equal((await disabled.call('/reader-api/v1/threads/17/comments')).status, 404);
  const f = fixture(t); const user = await f.reader('one');
  assert.equal((await f.call('/reader-api/v1/threads/17/comments', { method: 'POST', body: {} })).status, 401);
  assert.equal((await f.submit({ ...user, headers: { ...user.headers, origin: 'https://evil.test' } })).status, 403);
  for (const extra of [{ paidSubscriber: true }, { authorId: 'other' }, { postId: 18 }, { publicConsent: false }]) assert.equal((await f.submit(user, extra)).status, 400);
  assert.equal((await f.submit(user, {}, 18)).status, 404);
  assert.equal((await f.call('/reader-api/v1/threads/18/comments')).status, 404);
  f.editorial.get = async () => { throw new Error('private editorial configuration'); };
  const failed = await f.submit(user); assert.equal(failed.status, 503);
  assert.ok(!(await failed.text()).includes('private editorial'));
  assert.equal(f.comments.listPending().items.length, 0);
});

test('new posts are immediately public with server-derived author links and paid title', async t => {
  const f = fixture(t); const user = await f.reader('paid-reader'); const other = await f.reader('other');
  const updated = f.profiles.update('paid-reader', {
    version: user.me.profile.version, displayName: 'Читатель', bio: '', favoriteClass: null,
    twitchUrl: 'https://twitch.tv/Mana_Cost', youtubeUrl: 'https://youtube.com/@Manacost',
  });
  const posted = await f.submit(user, { profileVersion: updated.version }); assert.equal(posted.status, 201); const { comment } = await posted.json();
  assert.equal((await (await f.call('/reader-api/v1/threads/17/comments')).json()).items[0].id, comment.id);
  assert.equal((await (await f.call('/reader-api/v1/threads/17/comments', { headers: other.headers })).json()).items[0].id, comment.id);
  assert.equal((await (await f.call('/reader-api/v1/threads/17/comments', { headers: user.headers })).json()).items[0].status, 'published');
  assert.equal((await f.call(`/reader-api/v1/readers/${user.me.profile.id}`)).status, 200);
  assert.equal(comment.author.paidSubscriber, false, 'POST does not fetch decoration; the subsequent GET verifies it');
  assert.deepEqual(comment.reactions, [
    { kind: 'like', count: 0, selected: false },
    { kind: 'thanks', count: 0, selected: false },
    { kind: 'fire', count: 0, selected: false },
  ], 'POST includes zero-count reaction controls without waiting for decoration');
  assert.equal(comment.author.hasTwitch, true);
  assert.equal(comment.author.hasYoutube, true);
  assert.equal(Object.hasOwn(comment.author, 'twitchUrl'), false);
  assert.equal(Object.hasOwn(comment.author, 'youtubeUrl'), false);
  assert.equal(comment.status, 'published');
  const page = await (await f.call('/reader-api/v1/threads/17/comments')).json();
  assert.equal(page.items[0].author.paidSubscriber, true);
  assert.equal(page.items[0].author.profileUrl, `/user/${user.me.profile.number}/`);
  assert.equal(page.items[0].author.hasTwitch, true);
  assert.equal(page.items[0].author.hasYoutube, true);
  assert.equal(Object.hasOwn(page.items[0].author, 'twitchUrl'), false);
  assert.equal(Object.hasOwn(page.items[0].author, 'youtubeUrl'), false);
  assert.ok(!JSON.stringify(page).includes('paid-reader'));
  const profile = await (await f.call(`/reader-api/v1/readers/${user.me.profile.id}`)).json();
  assert.equal(profile.profile.paidSubscriber, true);
  assert.equal(profile.profile.twitchUrl, 'https://www.twitch.tv/mana_cost');
  assert.equal(profile.profile.youtubeUrl, 'https://www.youtube.com/@Manacost');
  f.entitlements.get = async () => { throw new Error('private provider error'); };
  const withoutBadge = await f.call('/reader-api/v1/threads/17/comments'); assert.equal(withoutBadge.status, 200);
  assert.equal((await withoutBadge.json()).items[0].author.paidSubscriber, false);
  f.editorial.get = async ids => new Map(ids.map(id => [id, { allowed: false }]));
  assert.equal((await f.call('/reader-api/v1/threads/17/comments')).status, 404);
  assert.equal((await f.call(`/reader-api/v1/readers/${user.me.profile.id}`)).status, 404);
});

test('public comment reads never wait for viewer identity, even when a session cookie exists', async t => {
  const f = fixture(t); const user = await f.reader('one');
  let profileCalls = 0;
  f.identity.profile = async () => { profileCalls += 1; throw new Error('slow identity must not delay public rows'); };
  const response = await f.call('/reader-api/v1/threads/17/comments', { headers: user.headers });
  assert.equal(response.status, 200);
  assert.equal(profileCalls, 0);
});

test('logout during editorial work prevents posting', async t => {
  const f = fixture(t); const user = await f.reader('one');
  let entered; let release; const waiting = new Promise(resolve => { entered = resolve; });
  f.editorial.get = async ids => { entered(); await new Promise(resolve => { release = resolve; }); return new Map(ids.map(id => [id, { allowed: true }])); };
  const pending = f.submit(user); await waiting;
  await f.call('/reader-auth/logout', { method: 'POST', headers: user.headers }); release();
  assert.equal((await pending).status, 401); assert.equal(f.comments.listPending().items.length, 0);
});

test('payment decoration failure does not prevent immediate publication', async t => {
  const f = fixture(t); const user = await f.reader('paid-reader');
  f.entitlements.get = async () => { throw new Error('provider unavailable'); };
  const response = await f.submit(user);
  assert.equal(response.status, 201);
  const { comment } = await response.json();
  assert.equal(comment.status, 'published');
  assert.equal(comment.author.paidSubscriber, false);
  assert.equal(comment.author.profileUrl, `/user/${user.me.profile.number}/`);
  assert.equal((await (await f.call('/reader-api/v1/threads/17/comments')).json()).items[0].id, comment.id);
});

test('slow optional titles cannot hold the public thread response', async t => {
  const f = fixture(t); const user = await f.reader('paid-reader');
  await f.submit(user);
  let aborted = false;
  f.entitlements.get = (_ids, signal) => new Promise(resolve => {
    signal.addEventListener('abort', () => { aborted = true; resolve(new Map()); }, { once: true });
  });
  const response = await Promise.race([
    f.call('/reader-api/v1/threads/17/comments'),
    new Promise((_, reject) => setTimeout(() => reject(new Error('optional title exceeded its response budget')), 750)),
  ]);
  assert.equal(response.status, 200);
  assert.equal(aborted, true);
  assert.equal((await response.json()).items[0].author.paidSubscriber, false);
});

test('POST never looks up entitlements, including disallowed articles and revoked identities', async t => {
  const f = fixture(t); const user = await f.reader('paid-reader');
  let calls = 0;
  f.entitlements.get = async () => { calls++; throw new Error('must not be called by POST'); };
  assert.equal((await f.submit(user, {}, 18)).status, 404);
  assert.equal((await f.submit(user)).status, 201);
  f.identity.profile = async () => null;
  assert.equal((await f.submit(user)).status, 401);
  assert.equal(calls, 0);
  assert.equal(f.comments.list(17).items.length, 1, 'rejected requests did not persist');
});

test('erasure during public profile or avatar reads wins over their earlier snapshots', async t => {
  for (const avatar of [false, true]) {
    const f = fixture(t); const user = await f.reader('one');
    const updated = f.profiles.setAvatar('one', Buffer.from('synthetic-webp'), user.me.profile.version);
    const { comment } = await (await f.submit(user, { profileVersion: updated.version })).json();
    const version = f.profiles.avatar('one').version;
    const path = `/reader-api/v1/readers/${user.me.profile.id}${avatar ? `/avatar?v=${version}` : ''}`;
    assert.equal((await f.call(path)).status, 200);
    let entered; let release; const waiting = new Promise(resolve => { entered = resolve; });
    f.editorial.get = async ids => { entered(); await new Promise(resolve => { release = resolve; }); return new Map(ids.map(id => [id, { allowed: true }])); };
    const pending = f.call(path); await waiting;
    f.comments.erase('one'); release();
    assert.equal((await pending).status, 404);
  }
});

test('own deletion/export/erasure are authorized and clear public snapshots and images', async t => {
  const f = fixture(t); const user = await f.reader('one'); const other = await f.reader('two');
  const { comment } = await (await f.submit(user)).json();
  assert.equal((await f.call('/reader-api/v1/community/export')).status, 401);
  assert.equal((await f.call('/reader-api/v1/community/profile', {
    method: 'DELETE', headers: { ...user.headers, 'x-reader-csrf': 'wrong' },
    body: { profileId: user.me.profile.id, confirm: 'erase-community' },
  })).status, 403);
  assert.equal((await f.call(`/reader-api/v1/comments/${comment.id}`, { method: 'DELETE', headers: other.headers, body: { version: 2 } })).status, 404);
  const exported = await f.call('/reader-api/v1/community/export', { headers: user.headers });
  assert.match(exported.headers.get('cache-control'), /private, no-store/);
  assert.deepEqual((await exported.json()).items.map(item => item.id), [comment.id]);
  assert.equal((await (await f.call('/reader-api/v1/community/export', { headers: other.headers })).json()).items.length, 0);
  assert.equal((await f.call('/reader-api/v1/community/profile', { method: 'DELETE', headers: user.headers, body: { profileId: other.me.profile.id, confirm: 'erase-community' } })).status, 400);
  assert.equal((await f.call('/reader-api/v1/community/profile', { method: 'DELETE', headers: user.headers, body: { profileId: user.me.profile.id, confirm: 'erase-community' } })).status, 200);
  assert.equal((await f.call(`/reader-api/v1/readers/${user.me.profile.id}`)).status, 404);
  const page = await (await f.call('/reader-api/v1/threads/17/comments')).json();
  assert.equal(page.items[0].body, null); assert.equal(page.items[0].author, null);
  assert.equal((await f.call('/reader-api/v1/me', { headers: user.headers })).status, 200);
});

test('account activity lists own comments, replies from others and totals for public articles only', async t => {
  const f = fixture(t); const user = await f.reader('one'); const other = await f.reader('two');
  assert.equal((await f.call('/reader-api/v1/community/activity')).status, 401);
  assert.equal((await f.call('/reader-api/v1/community/activity?x=1', { headers: user.headers })).status, 400);
  const empty = await (await f.call('/reader-api/v1/community/activity', { headers: user.headers })).json();
  assert.deepEqual(empty, { totals: { comments: 0, reactions: 0 }, comments: [], replies: [] });
  const { comment } = await (await f.submit(user)).json();
  const answer = await f.submit(other, { body: 'Согласен, спасибо', parentId: comment.id });
  assert.equal(answer.status, 201);
  f.comments.reactions.set('two', comment.id, 'like');
  const own = await (await f.call('/reader-api/v1/community/activity', { headers: user.headers })).json();
  assert.deepEqual(own.totals, { comments: 1, reactions: 1 });
  assert.equal(own.comments.length, 1);
  assert.equal(own.comments[0].id, comment.id);
  assert.equal(own.comments[0].title, 'Пилот');
  assert.equal(own.comments[0].path, '/pilot/');
  assert.equal(own.comments[0].replies, 1);
  assert.equal(own.comments[0].reactions, 1);
  assert.equal(own.replies.length, 1);
  assert.equal(own.replies[0].body, 'Согласен, спасибо');
  assert.equal(own.replies[0].author.name, 'Читатель');
  assert.equal(own.replies[0].author.profileUrl, `/user/${other.me.profile.number}/`);
  assert.ok(!JSON.stringify(own).includes('"two"') && !JSON.stringify(own).includes('"one"'), 'upstream subjects stay private');
  const theirs = await (await f.call('/reader-api/v1/community/activity', { headers: other.headers })).json();
  assert.equal(theirs.comments.length, 1);
  assert.equal(theirs.replies.length, 0, 'a reader never sees replies addressed to someone else');
  f.editorial.get = async ids => new Map(ids.map(postId => [postId, { postId, allowed: false }]));
  const hidden = await (await f.call('/reader-api/v1/community/activity', { headers: user.headers })).json();
  assert.deepEqual([hidden.comments.length, hidden.replies.length], [0, 0], 'unpublished articles drop out of the account lists');
  assert.equal((await f.call('/reader-api/v1/community/activity', { method: 'POST', headers: user.headers })).status, 404);
});

test('the numbered profile lists the latest public comments with their articles', async t => {
  const f = fixture(t); const user = await f.reader('one'); const other = await f.reader('two');
  const { number } = user.me.profile;
  const empty = await (await f.call(`/reader-api/v1/readers/${number}`)).json();
  assert.deepEqual(empty.recent, []);
  const { comment } = await (await f.submit(user, { body: 'Первый отзыв' })).json();
  await f.submit(other, { body: 'Ответ', parentId: comment.id });
  const { comment: reply } = await (await f.submit(user, { body: 'Спасибо за ответ', parentId: comment.id })).json();
  f.comments.reactions.set('two', comment.id, 'like');
  const { profile, recent } = await (await f.call(`/reader-api/v1/readers/${number}`)).json();
  assert.equal(profile.comments, 2);
  assert.deepEqual(recent.map(item => [item.id, item.body, item.reply, item.title, item.path]),
    [[reply.id, 'Спасибо за ответ', true, 'Пилот', '/pilot/'], [comment.id, 'Первый отзыв', false, 'Пилот', '/pilot/']]);
  assert.deepEqual([recent[1].reactions, recent[1].replies], [1, 2]);
  assert.ok(recent.every(item => Number.isSafeInteger(item.createdAt) && item.postId === 17));
  assert.equal(JSON.stringify(recent).includes('"one"') || JSON.stringify(recent).includes('"two"'), false, 'upstream subjects stay private');
  // Unpublished articles drop out; an editorial outage keeps the profile and omits the feed.
  f.editorial.get = async ids => new Map(ids.map(postId => [postId, { postId, allowed: false }]));
  assert.deepEqual((await (await f.call(`/reader-api/v1/readers/${number}`)).json()).recent, []);
  f.editorial.get = async () => { throw new Error('editorial down'); };
  const degraded = await f.call(`/reader-api/v1/readers/${number}`);
  assert.equal(degraded.status, 200);
  const body = await degraded.json();
  assert.equal(body.profile.number, number); assert.equal('recent' in body, false);
});

test('every profile has a social preview card built from public fields only', async t => {
  const f = fixture(t); const user = await f.reader('card-reader');
  const { number } = user.me.profile;
  const updated = f.profiles.update('card-reader', { version: user.me.profile.version, displayName: 'Алиса <script>', bio: 'секретный текст', favoriteClass: 'mage',
    twitchUrl: null, youtubeUrl: null });
  f.profiles.setAvatarPreset('card-reader', 'mage', updated.version);
  const response = await f.call(`/reader-api/v1/readers/${number}/card.jpg`);
  assert.equal(response.status, 200);
  assert.equal(response.headers.get('content-type'), 'image/jpeg');
  assert.equal(response.headers.get('cache-control'), 'public, max-age=600');
  assert.equal(response.headers.get('pragma'), null);
  assert.equal(response.headers.get('set-cookie'), null);
  const bytes = Buffer.from(await response.arrayBuffer());
  const { default: sharp } = await import('sharp');
  const meta = await sharp(bytes).metadata();
  assert.deepEqual([meta.format, meta.width, meta.height], ['jpeg', 1200, 630]);
  assert.equal((await f.call(`/reader-api/v1/readers/${number}/card.jpg?v=1`)).status, 400);
  assert.equal((await f.call('/reader-api/v1/readers/999/card.jpg')).status, 404);
  assert.equal((await f.call(`/reader-api/v1/readers/${number}/card.png`)).status === 200, false);
  f.comments.bans.block(user.me.profile.id, { version: 0, actor: 'moderator' });
  assert.equal((await f.call(`/reader-api/v1/readers/${number}/card.jpg`)).status, 404);
});

test('every profile is public by number with live data, no comment needed, and a ban hides it', async t => {
  const f = fixture(t); const user = await f.reader('paid-reader');
  const { number } = user.me.profile;
  assert.equal(user.me.profile.profileUrl, `/user/${number}/`);
  const updated = f.profiles.update('paid-reader', { version: user.me.profile.version, displayName: 'Алиса', bio: 'Играю арену', favoriteClass: 'mage',
    twitchUrl: 'https://twitch.tv/Mana_Cost', youtubeUrl: null });
  const dressed = f.profiles.update('paid-reader', { version: updated.version, cover: 'illidan', frame: 'fel' });
  const withPortrait = f.profiles.setAvatarPreset('paid-reader', 'mage', dressed.version);
  const response = await f.call(`/reader-api/v1/readers/${number}`);
  assert.equal(response.status, 200);
  const { profile } = await response.json();
  assert.equal(profile.name, 'Алиса'); assert.equal(profile.bio, 'Играю арену'); assert.equal(profile.number, number);
  assert.equal(profile.profileUrl, `/user/${number}/`); assert.equal(profile.paidSubscriber, true); assert.equal(profile.comments, 0);
  assert.equal(profile.twitchUrl, 'https://www.twitch.tv/mana_cost');
  assert.deepEqual([profile.cover, profile.frame], ['illidan', 'fel']);
  assert.equal(JSON.stringify(profile).includes('paid-reader'), false, 'the upstream subject stays private');
  const version = new URL(withPortrait.avatarUrl, origin).searchParams.get('v');
  assert.equal(profile.avatarUrl, `/reader-api/v1/readers/${number}/avatar?v=${version}`);
  const image = await f.call(profile.avatarUrl);
  assert.equal(image.status, 200); assert.equal(image.headers.get('content-type'), 'image/webp');
  assert.equal((await f.call(`/reader-api/v1/readers/${number}/avatar?v=${'A'.repeat(32)}`)).status, 404);
  assert.equal((await f.call(`/reader-api/v1/readers/${number}?x=1`)).status, 400);
  assert.equal((await f.call('/reader-api/v1/readers/999')).status, 404);
  assert.equal((await f.call('/reader-api/v1/readers/01')).status, 404);
  f.comments.bans.block(user.me.profile.id, { version: 0, actor: 'moderator' });
  assert.equal((await f.call(`/reader-api/v1/readers/${number}`)).status, 404);
  assert.equal((await f.call(profile.avatarUrl)).status, 404);
});

const look = { cover: null, frame: null, nick: null, title: null, phrase: null, tone: null, effect: null, cards: [] };
const firstAuthor = async f => (await (await f.call('/reader-api/v1/threads/17/comments')).json()).items[0].author;

test('comments and the public profile show the current name style, title and frame', async t => {
  const f = fixture(t); const user = await f.reader('one');
  const { comment } = await (await f.submit(user)).json();
  assert.deepEqual([comment.author.nick, comment.author.title, comment.author.frame], [null, null, null]);
  f.profiles.update('one', { version: user.me.profile.version, ...look, nick: 'fire', title: 'collector', frame: 'dragon', phrase: 'wow', cards: ['EX1_298'] });
  // The look applies to earlier comments at once and brings nothing else into a thread.
  const author = await firstAuthor(f);
  assert.deepEqual([author.nick, author.title, author.frame], ['fire', 'collector', 'dragon']);
  for (const field of ['phrase', 'cards', 'cover', 'tone', 'effect', 'look']) assert.equal(field in author, false, field);
  const { profile } = await (await f.call(`/reader-api/v1/readers/${user.me.profile.number}`)).json();
  assert.deepEqual([profile.nick, profile.title, profile.phrase, profile.cards], ['fire', 'collector', 'wow', ['EX1_298']]);
});

test('subscriber name styles need a subscription or the administrator role, when saved and when shown', async t => {
  const f = fixture(t);
  f.permissions = { get: async ids => new Map(ids.map(id => [id, id === 'admin'])) };
  const handle = createReaderHandler({ origin, store: f.store, profiles: f.profiles, identity: f.identity, csrfKey: randomBytes(32),
    community: { comments: f.comments, editorial: f.editorial, entitlements: f.entitlements, permissions: f.permissions } });
  const sessions = [];
  const wear = async (subject, input) => {
    const session = f.store.createSession({ userId: subject, upstreamToken: 'synthetic-token', ttlMs: 300000 }); sessions.push(session.id);
    const cookie = `__Host-manacost_reader=${session.id}`;
    const me = await (await handle(new Request(`${origin}/reader-api/v1/me`, { headers: { cookie } }))).json();
    const response = await handle(new Request(`${origin}/reader-api/v1/profile`, { method: 'PATCH', body: JSON.stringify({ version: me.profile.version, ...look, ...input }),
      headers: { cookie, origin, 'x-reader-csrf': me.csrfToken, 'content-type': 'application/json' } }));
    return { status: response.status, body: await response.json(), number: me.profile.number };
  };
  const shown = async number => (await (await handle(new Request(`${origin}/reader-api/v1/readers/${number}`))).json()).profile.nick;
  const plain = await wear('one', { nick: 'golden' });
  assert.deepEqual([plain.status, plain.body.error], [400, 'subscribers_only']);
  assert.equal((await wear('one', { nick: 'fire' })).status, 200);
  const paid = await wear('paid-reader', { nick: 'golden' });
  assert.equal(paid.status, 200); assert.equal(await shown(paid.number), 'golden');
  assert.equal((await wear('admin', { nick: 'void' })).status, 200);
  // The subscription ended: the style is not shown, and the rest of the look can still be edited.
  f.entitlements.get = async ids => new Map(ids.map(id => [id, false]));
  assert.equal(await shown(paid.number), null);
  assert.equal((await wear('paid-reader', { nick: 'golden', title: 'collector' })).status, 200);
  assert.equal((await wear('paid-reader', { nick: 'diamond' })).status, 400);
  // No answer from the subscription service is not a refusal.
  f.entitlements.get = async () => new Map();
  assert.equal((await wear('one', { nick: 'golden' })).status, 503);
  assert.equal((await wear('one', { nick: 'frost' })).status, 200);
  // A logout while the subscription service answers wins over the save.
  f.entitlements.get = async ids => { for (const id of sessions) f.store.revokeSession(id); return new Map(ids.map(id => [id, true])); };
  assert.equal((await wear('one', { nick: 'golden' })).status, 401);
  f.entitlements.get = async ids => new Map(ids.map(id => [id, true]));
  assert.equal((await wear('one', { title: 'collector' })).status, 200);
});

test('a thread shows a subscriber name style only while the subscription is confirmed', async t => {
  const f = fixture(t); const user = await f.reader('paid-reader'); await f.submit(user);
  f.profiles.update('paid-reader', { version: user.me.profile.version, ...look, nick: 'golden', frame: 'dragon' });
  assert.equal((await firstAuthor(f)).nick, 'golden');
  for (const answer of [async ids => new Map(ids.map(id => [id, false])), async () => new Map(), async () => { throw new Error('down'); }]) {
    f.entitlements.get = answer;
    const author = await firstAuthor(f); assert.deepEqual([author.nick, author.frame], [null, 'dragon']);
  }
});

test('the author mark comes only from the site list and shows in the thread and on the profile', async t => {
  const store = new ReaderStore({ encryptionKey: randomBytes(32) }); t.after(() => store.close());
  const issuer = 'https://hearthpulse.net/identity';
  const profiles = new ReaderProfiles({ db: store.db, issuer }), comments = new ReaderComments({ db: store.db, issuer });
  const numbers = new Set();
  const community = { comments, entitlements: { get: async () => new Map() }, siteAuthors: { get: async () => numbers },
    permissions: { get: async ids => new Map(ids.map(id => [id, false])) },
    editorial: { get: async ids => new Map(ids.map(postId => [postId, { postId, allowed: true, title: 'Пилот', path: '/pilot/' }])) } };
  const handle = createReaderHandler({ origin, store, profiles, community, csrfKey: randomBytes(32),
    identity: { verify: async () => true, profile: async () => ({ displayName: 'Читатель' }) } });
  const own = {};
  for (const subject of ['writer', 'visitor']) {
    const { id } = store.createSession({ userId: subject, upstreamToken: 'synthetic-token', ttlMs: 300000 });
    own[subject] = async path => (await handle(new Request(origin + path, { headers: { cookie: `__Host-manacost_reader=${id}` } }))).json();
    const { profile } = await own[subject]('/reader-api/v1/me'); own[subject].number = profile.number; own[subject].id = profile.id;
    comments.submit(subject, { postId: 17, body: 'Полезная статья', parentId: null, operationId: randomUUID(), profileVersion: profile.version, attachmentId: null });
  }
  numbers.add(own.writer.number);
  const read = async path => (await handle(new Request(origin + path))).json();
  const thread = await read('/reader-api/v1/threads/17/comments');
  assert.deepEqual(new Map(thread.items.map(({ author }) => [author.number, author.siteAuthor])), new Map([[own.writer.number, true], [own.visitor.number, false]]));
  for (const subject of ['writer', 'visitor']) {
    assert.equal((await read(`/reader-api/v1/readers/${own[subject].number}`)).profile.siteAuthor, subject === 'writer');
    assert.equal((await read(`/reader-api/v1/readers/${own[subject].id}`)).profile.siteAuthor, subject === 'writer', 'old profile links too');
    assert.equal((await own[subject]('/reader-api/v1/community/me')).siteAuthor, subject === 'writer');
  }
});
