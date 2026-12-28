import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import test from 'node:test';
import { createArticleReactionRoutes, createReactionLimits } from '../article-reactions-http.js';
import { ReaderCommentError } from '../community-errors.js';
import { ReaderComments } from '../comments-store.js';
import { ReaderStore } from '../core.js';
import { createReaderHandler } from '../http.js';
import { ReaderProfiles } from '../profiles.js';

const origin = 'https://test.hs-manacost.ru';
const path = '/reader-api/v1/threads/17/reactions';
const kinds = ['like', 'thanks', 'fire', 'laugh', 'wow', 'sad', 'angry', 'dislike'];
const row = (counts, selected = null) => ({ reactions: kinds.map(kind => ({ kind, count: counts[kind] ?? 0, selected: kind === selected })) });
function fixture(t) {
  const store = new ReaderStore({ encryptionKey: randomBytes(32) }); t.after(() => store.close());
  const issuer = 'https://hearthpulse.net/identity';
  const profiles = new ReaderProfiles({ db: store.db, issuer });
  const comments = new ReaderComments({ db: store.db, issuer });
  const identity = { profile: async () => ({ displayName: 'Читатель' }), verify: async () => true };
  const editorial = { get: async ids => new Map(ids.map(id => [id, { allowed: id === 17 }])) };
  const handle = createReaderHandler({ origin, store, profiles, identity, community: { comments, editorial }, csrfKey: randomBytes(32) });
  const call = (url, { method = 'GET', headers = {}, body } = {}) => handle(new Request(origin + url, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) }));
  const guest = { origin, 'x-reader-reaction': '1', 'content-type': 'application/json', 'x-real-ip': '192.0.2.1' };
  const put = (reaction, headers = {}, url = path) => call(url, { method: 'PUT', headers: { ...guest, ...headers }, body: { reaction } });
  async function reader(subject) {
    const session = store.createSession({ userId: subject, upstreamToken: `synthetic-${subject}`, ttlMs: 300000 });
    const cookie = `__Host-manacost_reader=${session.id}`;
    const me = await (await call('/reader-api/v1/me', { headers: { cookie } })).json();
    return { profile: me.profile, headers: { cookie, origin, 'x-reader-csrf': me.csrfToken, 'content-type': 'application/json' } };
  }
  return { store, comments, identity, editorial, call, put, reader };
}
const visitorOf = response => response.headers.getSetCookie().find(value => value.startsWith('__Host-manacost_visitor='));

test('a guest reacts once per article; the cookie appears only with the first reaction', async t => {
  const f = fixture(t);
  const empty = await f.call(path);
  assert.deepEqual(await empty.json(), row({})); assert.deepEqual(empty.headers.getSetCookie(), []);
  assert.match(empty.headers.get('cache-control'), /no-store/);
  const nothing = await f.put(null);
  assert.equal(nothing.status, 200); assert.equal(visitorOf(nothing), undefined, 'nothing to remember, no cookie');
  const first = await f.put('laugh');
  assert.deepEqual(await first.json(), row({ laugh: 1 }, 'laugh'));
  assert.match(visitorOf(first), /^__Host-manacost_visitor=[\w-]{43}; Max-Age=31536000; Path=\/; HttpOnly; Secure; SameSite=Lax$/);
  const cookie = visitorOf(first).split(';')[0];
  assert.deepEqual(await (await f.call(path, { headers: { cookie } })).json(), row({ laugh: 1 }, 'laugh'));
  assert.deepEqual(await (await f.call(path)).json(), row({ laugh: 1 }), 'nobody else sees whose vote it is');
  const second = await f.put('fire', { cookie });
  assert.equal(visitorOf(second), undefined); assert.deepEqual(await second.json(), row({ fire: 1 }, 'fire'));
  assert.deepEqual(await (await f.put(null, { cookie })).json(), row({}));
  await f.put('wow', { cookie });
  const kept = JSON.stringify(f.store.db.prepare('SELECT * FROM reader_article_reactions').all());
  assert.equal(kept.includes(cookie.split('=')[1]), false, 'only a digest of the cookie is stored');
  assert.equal(kept.includes('192.0.2.1'), false, 'the address is never stored');
});

test('writes come only from our own page, for open articles and with exact input', async t => {
  const f = fixture(t); const user = await f.reader('one');
  for (const headers of [{ origin: 'https://evil.example' }, { 'x-reader-reaction': '' }, { 'sec-fetch-site': 'cross-site' }, { 'sec-fetch-site': 'same-site' }]) {
    assert.equal((await f.put('like', headers)).status, 403, JSON.stringify(headers));
  }
  assert.equal((await f.put('like', { 'sec-fetch-site': 'same-origin' })).status, 200);
  assert.equal((await f.put('like', { cookie: user.headers.cookie })).status, 403, 'a signed-in reader needs the CSRF value');
  assert.equal((await f.put('like', {}, '/reader-api/v1/threads/18/reactions')).status, 404);
  for (const body of [{ reaction: 'love' }, { reaction: 'like', count: 9 }, {}, { reaction: ['like'] }]) {
    assert.equal((await f.call(path, { method: 'PUT', headers: { ...user.headers }, body })).status, 400, JSON.stringify(body));
  }
  assert.equal((await f.call(`${path}?who=1`)).status, 400);
  assert.equal((await f.call('/reader-api/v1/threads/0/reactions')).status, 404);
  assert.equal((await f.call(path, { method: 'DELETE', headers: user.headers })).status, 404);
  f.editorial.get = async () => { throw new Error('private editorial configuration'); };
  const failed = await f.put('like');
  assert.equal(failed.status, 503); assert.deepEqual(await failed.json(), { error: 'comments_unavailable' });
});

test('a browser vote follows the reader into the account and out of it', async t => {
  const f = fixture(t); const user = await f.reader('one');
  const visitor = visitorOf(await f.put('fire')).split(';')[0];
  const both = { ...user.headers, cookie: `${user.headers.cookie}; ${visitor}` };
  assert.deepEqual(await (await f.call(path, { headers: both })).json(), row({ fire: 1 }, 'fire'));
  const changed = await f.call(path, { method: 'PUT', headers: both, body: { reaction: 'sad' } });
  assert.deepEqual(await changed.json(), row({ sad: 1 }, 'sad'), 'still one vote'); assert.equal(visitorOf(changed), undefined);
  assert.deepEqual(await (await f.call(path, { headers: user.headers })).json(), row({ sad: 1 }, 'sad'), 'on another device too');
  const mine = await (await f.call('/reader-api/v1/community/export', { headers: user.headers })).json();
  assert.deepEqual(mine.articleReactions.map(({ postId, kind }) => ({ postId, kind })), [{ postId: 17, kind: 'sad' }]);
  f.identity.verify = async () => { throw new Error('identity is away'); };
  assert.deepEqual(await (await f.call(path, { headers: user.headers })).json(), row({ sad: 1 }), 'the counts do not wait for the account');
  assert.equal((await f.call(path, { method: 'PUT', headers: user.headers, body: { reaction: 'like' } })).status, 503);
  f.identity.verify = async () => false;
  assert.equal((await f.call(path, { method: 'PUT', headers: user.headers, body: { reaction: 'like' } })).status, 401);
});

test('a slow account keeps the counts waiting a moment, not until the request dies', async t => {
  const f = fixture(t); const user = await f.reader('one'); await f.put('wow');
  f.identity.verify = () => new Promise(() => {}); // does not even listen to the signal
  // A running server keeps the event loop busy; here nothing else does.
  const alive = setInterval(() => {}, 100); t.after(() => clearInterval(alive));
  const from = Date.now();
  assert.deepEqual(await (await f.call(path, { headers: user.headers })).json(), row({ wow: 1 }));
  assert.ok(Date.now() - from < 3000);
});

test('a request that has already ended does not wait for the account', { timeout: 5000 }, async t => {
  const f = fixture(t); const user = await f.reader('one'); const id = user.headers.cookie.split('=')[1];
  f.identity.verify = () => new Promise(() => {}); // does not listen to the signal
  const route = createArticleReactionRoutes({ community: { comments: f.comments, editorial: f.editorial }, store: f.store, profiles: {}, identity: f.identity, origin,
    validWrite: () => false, json: (status, body) => Response.json(body, { status }), readCookie: () => null });
  const alive = setInterval(() => {}, 100); t.after(() => clearInterval(alive));
  const request = new Request(origin + path);
  assert.equal((await route(request, new URL(request.url), id, AbortSignal.abort())).status, 503);
});

test('metrics keep one line for all articles', async t => {
  const f = fixture(t);
  for (const post of [17, 18, 19]) await f.call(`/reader-api/v1/threads/${post}/reactions`);
  const { routes } = await (await f.call('/reader-internal/metrics')).json();
  assert.equal(routes['/reader-api/v1/threads/:id/reactions'].requests, 3);
  assert.equal(Object.keys(routes).some(route => /\d{2}/.test(route)), false);
});

test('a logout while the article is being checked wins over the vote', async t => {
  const f = fixture(t); const user = await f.reader('one');
  const allowed = f.editorial.get; let release;
  const reached = new Promise(resolve => { f.editorial.get = async ids => { resolve(); await new Promise(done => { release = done; }); return allowed(ids); }; });
  const pending = f.call(path, { method: 'PUT', headers: user.headers, body: { reaction: 'like' } });
  await reached; await new Promise(resolve => setImmediate(resolve));
  f.store.revokeAndQueue(user.headers.cookie.split('=')[1]); release();
  assert.equal((await pending).status, 401);
  assert.equal(f.store.db.prepare('SELECT count(*) n FROM reader_article_reactions').get().n, 0);
});

test('the digest of a guest is forgotten when the cookie has expired, the count stays', async t => {
  t.mock.timers.enable({ apis: ['Date'], now: Date.now() });
  const f = fixture(t); const user = await f.reader('one');
  const cookie = visitorOf(await f.put('fire')).split(';')[0];
  await f.call(path, { method: 'PUT', headers: user.headers, body: { reaction: 'sad' } });
  const marks = () => f.store.db.prepare('SELECT who FROM reader_article_reactions ORDER BY kind').all().map(({ who }) => who.split(':')[0]);
  const pass = days => { t.mock.timers.tick(days * 86_400_000); f.comments.cleanup(); };
  pass(365); assert.deepEqual(marks(), ['guest', 'reader']);
  pass(2); assert.deepEqual(marks(), ['past', 'reader']);
  assert.deepEqual(await (await f.call(path, { headers: { cookie } })).json(), row({ fire: 1, sad: 1 }));
});

test('one address adds a bounded number of guest votes, changes of a vote are free', async t => {
  const f = fixture(t);
  const cookie = visitorOf(await f.put('like')).split(';')[0];
  for (let index = 1; index < 60; index++) assert.equal((await f.put('like')).status, 200);
  const refused = await f.put('like');
  assert.equal(refused.status, 429); assert.equal(refused.headers.get('retry-after'), '60'); assert.equal(visitorOf(refused), undefined);
  assert.equal((await f.put('fire', { cookie })).status, 200, 'a vote that is there may change');
  assert.equal((await f.put('like', { 'x-real-ip': '192.0.2.2' })).status, 200);
  assert.deepEqual(await (await f.call(path)).json(), row({ like: 60, fire: 1 }));
});

test('one address adds a bounded number of guest votes a day over all articles', async t => {
  const f = fixture(t); f.editorial.get = async ids => new Map(ids.map(id => [id, { allowed: true }]));
  const vote = post => f.put('like', {}, `/reader-api/v1/threads/${post}/reactions`);
  for (let post = 1; post <= 300; post++) assert.equal((await vote(post)).status, 200, `article ${post}`);
  assert.equal((await vote(301)).status, 429);
  const user = await f.reader('one');
  assert.equal((await f.call(path, { method: 'PUT', headers: { ...user.headers, 'x-real-ip': '192.0.2.1' }, body: { reaction: 'like' } })).status, 200, 'a reader behind the same address votes on');
});

test('an address over its daily limit leaves no new names in the memory', async t => {
  const names = []; const guests = key => { names.push(key); };
  const days = () => { throw new ReaderCommentError(429, 'reaction_rate_limited'); };
  const f = fixture(t); const session = { getSession: () => null };
  const route = createArticleReactionRoutes({ community: { comments: f.comments, editorial: f.editorial }, store: session, profiles: {}, identity: f.identity, origin,
    validWrite: () => false, json: (status, body) => Response.json(body, { status }), readCookie: () => null, guests, days });
  const request = new Request(origin + path, { method: 'PUT', headers: { origin, 'x-reader-reaction': '1', 'content-type': 'application/json', 'x-real-ip': '192.0.2.1' }, body: '{"reaction":"like"}' });
  assert.equal((await route(request, new URL(request.url), null, AbortSignal.timeout(5000))).status, 429);
  assert.deepEqual(names, ['write 192.0.2.1']);
});

test('writes in an hour are bounded for an address and for a session', async t => {
  t.mock.timers.enable({ apis: ['Date'], now: Date.now() });
  const f = fixture(t); const user = await f.reader('one');
  // The general limit of the service counts by the minute and must stay out of the way.
  const repeat = async (times, press) => {
    for (let index = 1; index <= times; index++) { if (index % 100 === 0) t.mock.timers.tick(60_000); assert.equal((await press()).status, 200, `write ${index}`); }
    assert.equal((await press()).status, 429);
  };
  await repeat(120, () => f.call(path, { method: 'PUT', headers: user.headers, body: { reaction: 'like' } }));
  await repeat(600, () => f.put(null));
  assert.equal((await f.put(null, { 'x-real-ip': '192.0.2.2' })).status, 200);
});

test('the limiter forgets a window and, when full, the oldest name instead of refusing everyone', () => {
  let time = 0; const take = createReactionLimits({ now: () => time, capacity: 2 });
  const refused = fn => assert.throws(fn, error => error.status === 429 && error.code === 'reaction_rate_limited');
  take('a', 2, 1000); take('a', 2, 1000); refused(() => take('a', 2, 1000));
  time = 1000; take('a', 2, 1000);
  take('b', 1, 1000); take('c', 1, 1000);
  refused(() => take('b', 1, 1000)); refused(() => take('c', 1, 1000)); // «a» has made room
});
