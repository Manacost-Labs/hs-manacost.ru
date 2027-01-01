import assert from 'node:assert/strict';
import { randomBytes, randomUUID } from 'node:crypto';
import test from 'node:test';
import { ReaderStore } from '../core.js';
import { ReaderProfiles } from '../profiles.js';
import { createCommunity } from '../community.js';
import { createReaderHandler } from '../http.js';

const options = { origin: 'https://test.hs-manacost.ru', issuer: 'https://hearthpulse.net/identity',
  deployment: 'staging', clientId: 'manacost-reader-staging', clientSecret: 'x'.repeat(43) };
const config = { READER_COMMENTS_ENABLED: '1', READER_EDITORIAL_KEY: 'y'.repeat(43),
  READER_EDITORIAL_USERNAME: 'reader-editorial', READER_EDITORIAL_PASSWORD: 'z'.repeat(43) };
const productionOptions = { ...options, origin: 'https://hs-manacost.ru', deployment: 'production',
  clientId: 'manacost-reader-production' };

test('comments default OFF creates no schema and invalid/mixed config cannot migrate', t => {
  const store = new ReaderStore({ encryptionKey: randomBytes(32) }); t.after(() => store.close());
  new ReaderProfiles({ db: store.db, issuer: options.issuer });
  const tables = () => store.db.prepare("SELECT name FROM sqlite_master WHERE name LIKE 'reader_comment%'").all();
  assert.equal(createCommunity({ options, db: store.db, env: {} }), null);
  assert.deepEqual(tables(), []);
  for (const overrides of [{ deployment: 'production' }, { origin: 'https://hs-manacost.ru' },
    { issuer: 'https://test.hearthpulse.net/identity' }, { clientId: 'other' }]) {
    assert.throws(() => createCommunity({ options: { ...options, ...overrides }, db: store.db, env: config }));
    assert.deepEqual(tables(), []);
  }
  assert.throws(() => createCommunity({ options, db: store.db, env: { READER_COMMENTS_ENABLED: '1' } }));
  assert.deepEqual(tables(), []);
  assert.ok(createCommunity({ options, db: store.db, env: config }).comments);
  assert.ok(tables().length >= 4);
  assert.ok(createCommunity({ options, db: store.db, env: config }).comments);
});

test('production community requires the exact production bridge and a separate explicit gate', t => {
  const store = new ReaderStore({ encryptionKey: randomBytes(32) }); t.after(() => store.close());
  new ReaderProfiles({ db: store.db, issuer: options.issuer });
  const enabled = { ...config, READER_ALLOW_PRODUCTION_COMMUNITY: '1' };
  assert.throws(() => createCommunity({ options: productionOptions, db: store.db, env: config }));
  for (const overrides of [{ origin: 'https://test.hs-manacost.ru' }, { origin: 'https://hs-manacost.com' },
    { deployment: 'staging' }, { issuer: 'https://test.hearthpulse.net/identity' }, { clientId: 'manacost-reader-staging' }]) {
    assert.throws(() => createCommunity({ options: { ...productionOptions, ...overrides }, db: store.db, env: enabled }));
  }
  const community = createCommunity({ options: productionOptions, db: store.db, env: enabled });
  assert.ok(community.comments);
  const handlerConfig = { origin: productionOptions.origin, store, profiles: new ReaderProfiles({ db: store.db, issuer: options.issuer }),
    identity: {}, community, csrfKey: randomBytes(32) };
  assert.throws(() => createReaderHandler(handlerConfig));
  assert.doesNotThrow(() => createReaderHandler({ ...handlerConfig, communityProductionEnabled: true }));
});

test('production community reads the site authors from WordPress', async t => {
  const store = new ReaderStore({ encryptionKey: randomBytes(32) }); t.after(() => store.close());
  new ReaderProfiles({ db: store.db, issuer: options.issuer });
  const { siteAuthors } = createCommunity({ options: productionOptions, db: store.db, env: { ...config, READER_ALLOW_PRODUCTION_COMMUNITY: '1' },
    transport: async (url, { body }) => {
      assert.deepEqual([url, body], ['http://127.0.0.1:18184/wp-json/manacost-reader/v1/threads', '{"authors":true}']);
      return Response.json({ site: 'hs-manacost.ru', authors: [12] });
    } });
  assert.deepEqual([...await siteAuthors.get()], [12]);
});

test('slow roles reach the next view of a thread, while rights are asked for each time', async t => {
  const store = new ReaderStore({ encryptionKey: randomBytes(32) }); t.after(() => store.close());
  const profiles = new ReaderProfiles({ db: store.db, issuer: options.issuer });
  let administrator = 'admin'; const asked = { permissions: 0, entitlements: 0 };
  const slow = async value => { await new Promise(resolve => setTimeout(resolve, 500)); return Response.json(value); };
  const community = createCommunity({ options, db: store.db, env: config, transport: async (url, { body }) => {
    const { ids, subjects } = JSON.parse(body), now = Date.now();
    if (url.endsWith('/reader-permissions')) { asked.permissions++;
      return slow({ permissions: subjects.map(subject => ({ subject, canModerateComments: subject === administrator })) }); }
    if (url.endsWith('/reader-entitlements')) { asked.entitlements++;
      return slow({ entitlements: subjects.map(subject => subject === 'payer' ? { subject, paid: true, checkedAt: now - 1000, validUntil: now + 60000 } : { subject, paid: false, checkedAt: null, validUntil: null }) }); }
    return Response.json({ site: 'test.hs-manacost.ru', ...(ids ? { threads: ids.map(postId => ({ postId, allowed: true, title: 'Пилот', path: '/pilot/' })) } : { authors: [] }) });
  } });
  const handle = createReaderHandler({ origin: options.origin, store, profiles, community, csrfKey: randomBytes(32),
    identity: { verify: async () => true, profile: async () => ({ displayName: 'Читатель' }) } });
  const call = (path, init) => handle(new Request(options.origin + path, init));
  const people = {};
  for (const subject of ['admin', 'payer', 'free']) {
    const { id } = store.createSession({ userId: subject, upstreamToken: 'synthetic-token', ttlMs: 300000 }), cookie = `__Host-manacost_reader=${id}`;
    const { csrfToken, profile } = await (await call('/reader-api/v1/me', { headers: { cookie } })).json();
    const comment = community.comments.submit(subject, { postId: 17, body: 'Полезная статья', parentId: null, operationId: randomUUID(), profileVersion: profile.version, attachmentId: null });
    people[subject] = { comment, number: profile.number, headers: { cookie, origin: options.origin, 'x-reader-csrf': csrfToken, 'content-type': 'application/json' } };
  }
  const view = async () => { const started = performance.now(), { items } = await (await call('/reader-api/v1/threads/17/comments')).json();
    const roles = Object.fromEntries(Object.entries(people).map(([subject, { number }]) => { const { author } = items.find(item => item.author.number === number); return [subject, [author.administrator, author.paidSubscriber]]; }));
    return { roles, time: performance.now() - started }; };
  assert.deepEqual((await view()).roles, { admin: [false, false], payer: [false, false], free: [false, false] });
  await new Promise(resolve => setTimeout(resolve, 400));
  const known = { admin: [true, false], payer: [false, true], free: [false, false] };
  const second = await view(); assert.deepEqual(second.roles, known);
  assert.ok(second.time < 250, `a known role costs no wait: ${second.time}`);
  assert.deepEqual(asked, { permissions: 1, entitlements: 1 });
  assert.equal((await (await call('/reader-api/v1/community/me', { headers: people.payer.headers })).json()).paidSubscriber, true, 'the own page waits for a slow answer');
  assert.equal((await (await call('/reader-api/v1/community/me', { headers: people.admin.headers })).json()).canModerateComments, true);
  administrator = null;
  const { comment } = people.free;
  const denied = await call(`/reader-api/v1/moderation/comments/${comment.id}`, { method: 'DELETE', headers: people.admin.headers, body: JSON.stringify({ version: comment.version }) });
  assert.equal(denied.status, 403, 'a revoked right ends at once');
  assert.deepEqual((await view()).roles, known, 'only the picture stays for a while');
});

test('community passes only the configured matching loopback editorial endpoint', t => {
  const store = new ReaderStore({ encryptionKey: randomBytes(32) }); t.after(() => store.close());
  new ReaderProfiles({ db: store.db, issuer: options.issuer });
  const community = createCommunity({ options, db: store.db, env: {
    ...config, READER_EDITORIAL_ORIGIN: 'http://127.0.0.1:18185',
  } });
  assert.ok(community.editorial);
  assert.throws(() => createCommunity({ options, db: store.db, env: {
    ...config, READER_EDITORIAL_ORIGIN: 'http://127.0.0.1:18184',
  } }));
});

const historyUrl = '/reader-api/v1/reading-history';

function historyFixture(t) {
  const store = new ReaderStore({ encryptionKey: randomBytes(32) });
  t.after(() => store.close());
  const profiles = new ReaderProfiles({ db: store.db, issuer: options.issuer });
  const community = createCommunity({ options, db: store.db, env: config });
  community.favoriteEditorial.get = async ids => new Map(ids.map(postId => [postId, { postId, allowed: postId !== 404 }]));
  const identity = { verify: async () => true, profile: async () => ({ displayName: 'Читатель' }) };
  const handle = createReaderHandler({ origin: options.origin, store, profiles, identity, community, csrfKey: randomBytes(32) });
  const call = (headers, method = 'GET', body, path = historyUrl) =>
    handle(new Request(options.origin + path, { method, headers, body: JSON.stringify(body) }));
  async function login(userId) {
    const { id } = store.createSession({ userId, upstreamToken: 'synthetic', ttlMs: 300000 });
    const cookie = '__Host-manacost_reader=' + id;
    const { csrfToken } = await (await call({ cookie }, 'GET', undefined, '/reader-api/v1/favorites/17')).json();
    assert.ok(csrfToken);
    return { id, headers: { cookie, origin: options.origin, 'Content-Type': 'application/json', 'X-Reader-CSRF': csrfToken } };
  }
  return { store, profiles, community, call, login };
}

test('reading history follows the account across sessions, deduplicates rereads and clears privately', async t => {
  const { call, login, profiles } = historyFixture(t);
  const a = (await login('a')).headers;
  const b = (await login('b')).headers;
  const second = (await login('a')).headers;
  const read = async headers => {
    const response = await call(headers);
    assert.equal(response.status, 200);
    assert.equal(response.headers.get('cache-control'), 'private, no-store');
    return response.json();
  };
  assert.deepEqual(await read(a), { postIds: [], favoriteClass: null, csrfToken: a['X-Reader-CSRF'] });
  profiles.update('a', { version: profiles.row('a').version, favoriteClass: 'mage', displayName: 'Читатель', bio: '' });
  assert.equal((await read(second)).favoriteClass, 'mage');
  assert.equal((await read(b)).favoriteClass, null);
  for (const postId of [17, 18, 17]) assert.ok((await call(a, 'PUT', { postId })).ok);
  assert.deepEqual((await read(second)).postIds, [17, 18]);
  assert.deepEqual((await read(b)).postIds, []);
  assert.ok((await call(b, 'PUT', { postId: 18 })).ok);
  const { csrfToken } = await read(second);
  assert.ok((await call({ ...second, 'X-Reader-CSRF': csrfToken }, 'DELETE')).ok);
  assert.deepEqual((await read(a)).postIds, []);
  assert.deepEqual((await read(b)).postIds, [18]);
});

test('reading history requires a verified session and accepts only an allowed editorial ID', async t => {
  const { call, login, store, community } = historyFixture(t);
  const { headers, id } = await login('a');
  assert.equal((await call({})).status, 401);
  assert.equal((await call({ ...headers, 'X-Reader-Profile': 'changed' })).status, 409);
  for (const method of ['PUT', 'DELETE']) {
    assert.equal((await call({ ...headers, 'X-Reader-CSRF': '' }, method)).status, 403);
    assert.equal((await call({ ...headers, origin: 'https://other.invalid' }, method)).status, 403);
  }
  for (const body of [{ postId: '17' }, { postId: 0 }, { postId: 1.5 }, { postId: 17, owner: 'b' }]) {
    assert.equal((await call(headers, 'PUT', body)).status, 400);
  }
  assert.equal((await call(headers, 'DELETE', { postId: 17 })).status, 400);
  assert.equal((await call(headers, 'PUT', { postId: 404 })).status, 404);
  community.favoriteEditorial.get = async () => {
    store.revokeSession(id);
    return new Map([[17, { postId: 17, allowed: true }]]);
  };
  assert.equal((await call(headers, 'PUT', { postId: 17 })).status, 401);
  assert.deepEqual((await (await call((await login('a')).headers)).json()).postIds, []);
});

test('history retains 100 recent IDs and expires even inactive accounts after 45 days', async t => {
  const { call, login, community, store } = historyFixture(t);
  const { headers } = await login('a');
  const start = Date.now();
  community.history.now = () => start;
  for (let postId = 1; postId <= 101; postId++) assert.ok((await call(headers, 'PUT', { postId })).ok);
  const read = async () => (await (await call(headers)).json()).postIds;
  assert.deepEqual(await read(), Array.from({ length: 100 }, (_, i) => 101 - i));
  const count = () => store.db.prepare('SELECT count(*) AS n FROM reader_reading_history').get().n;
  assert.equal(count(), 100);
  community.history.now = () => start + 45 * 86400000 - 1;
  community.history.cleanup();
  assert.equal((await read()).length, 100);
  assert.ok((await call(headers, 'PUT', { postId: 2 })).ok);
  community.history.now = () => start + 45 * 86400000;
  assert.deepEqual(await read(), [2]);
  community.history.cleanup();
  assert.equal(count(), 1);
  community.history.now = () => start + 90 * 86400000;
  assert.deepEqual(await read(), []);
  community.history.cleanup();
  assert.equal(count(), 0);
});

test('account history pages include only public articles and the owner’s bookmark state', async t => {
  const { call, login, profiles, community } = historyFixture(t);
  const { headers } = await login('a');
  const profile = profiles.row('a');
  const page = offset => call({ ...headers, 'X-Reader-Profile': profile.id, 'X-Reader-History-Offset': String(offset) });
  for (let id = 1; id <= 21; id++) community.history.record(profile.id, id);
  community.history.record(profile.id, 404);
  const article = postId => ({ postId, title: 'Гайд ' + postId, path: '/guide-' + postId + '/' });
  community.favoriteEditorial.get = async ids => new Map(ids.map(id => [id, { ...article(id), allowed: id !== 404 }]));
  community.favorites.save('a', profile.id, article(21));
  const result = await page(0);
  assert.equal(result.headers.get('cache-control'), 'private, no-store');
  const first = await result.json();
  assert.equal(first.nextOffset, 20);
  assert.deepEqual(first.items[0], { ...article(21), saved: true });
  assert.equal(first.items.length, 19);
  assert.deepEqual(await (await page(20)).json(), { items: [2, 1].map(id => ({ ...article(id), saved: false })), nextOffset: null });
  assert.equal((await page(-1)).status, 400);
  await call(headers, 'DELETE');
  assert.deepEqual(await (await page(0)).json(), { items: [], nextOffset: null });
});

test('a session revoked while checking public titles receives no history', async t => {
  const { call, login, profiles, community, store } = historyFixture(t);
  const { headers, id } = await login('a');
  const profile = profiles.row('a');
  community.history.record(profile.id, 17);
  community.favoriteEditorial.get = async () => {
    store.revokeSession(id);
    return new Map([[17, { postId: 17, allowed: true, title: 'Гайд', path: '/guide/' }]]);
  };
  const response = await call({ ...headers, 'X-Reader-Profile': profile.id, 'X-Reader-History-Offset': '0' });
  assert.equal(response.status, 401);
  assert.deepEqual(await response.json(), { error: 'not_authenticated' });
});

test('bookmark search finds older Russian titles across pages within the signed-in profile', async t => {
  const { call, login, profiles, community } = historyFixture(t);
  const { headers } = await login('a');
  const profile = profiles.row('a');
  const articles = new Map();
  let time = 1700000000000;
  community.favorites.now = () => ++time;
  for (let postId = 1; postId <= 25; postId++) {
    const article = { postId, allowed: true, title: postId === 1 ? 'Чёрный рыцарь' : 'Гайд ' + postId, path: '/guide-' + postId + '/' };
    articles.set(postId, article);
    community.favorites.save('a', profile.id, article);
  }
  await login('b');
  community.favorites.save('b', profiles.row('b').id, { ...articles.get(1), postId: 26 });
  articles.set(26, { ...articles.get(1), postId: 26 });
  community.favoriteEditorial.get = async () => articles;
  const search = async query => call({ ...headers, 'X-Reader-Favorites-Search': encodeURIComponent(query) }, 'GET', undefined, '/reader-api/v1/favorites');
  assert.deepEqual((await (await search('ЧЕРНЫЙ')).json()).items.map(item => item.postId), [1]);
  assert.equal((await search('a'.repeat(121))).status, 400);
});

test('interest reports default on and respect account-wide opt-out across sessions and restarts', async t => {
  const { call, login, profiles, community, store } = historyFixture(t);
  const a = (await login('a')).headers, b = (await login('b')).headers;
  const settings = { ...a, 'X-Reader-Interests': 'v1' };
  const set = enabled => call(settings, 'PUT', { enabled });
  const read = async () => (await call(a, 'PUT', { postId: 7 })).json();
  const home = async headers => (await call({ ...headers, 'X-Reader-Interests': 'home' })).json();
  const signal = (headers, key, seconds, hero = 'mage-hearthstone') => call(
    { ...headers, 'X-Reader-Interests': 'signal' }, 'PUT',
    { signal: { key, seconds, hero, topic: 'polya-srazhenij' } });
  assert.deepEqual(await (await call(settings)).json(), { enabled: true, weights: {} });
  const first = await read();
  assert.ok((await signal(a, first.interestKey, 60)).ok);
  assert.equal((await home(a)).weights['mage-hearthstone'], 4);
  assert.deepEqual(await (await set(false)).json(), { enabled: false, weights: {} });
  assert.equal((await signal(a, first.interestKey, 60)).status, 404);
  await call(a, 'DELETE');
  createCommunity({ options, db: store.db, env: config });
  const second = (await login('a')).headers;
  assert.deepEqual(await (await call(second, 'PUT', { postId: 7 })).json(), { ok: true });
  assert.deepEqual((await home(second)).weights, {});
  assert.deepEqual(await (await call(settings)).json(), { enabled: false, weights: {} });
  assert.equal((await call({ ...settings, 'X-Reader-CSRF': 'invalid' }, 'PUT', { enabled: true })).status, 403);
  assert.equal((await set('yes')).status, 400);
  const stale = { ...settings, 'X-Reader-Profile': profiles.row('b').id };
  assert.equal((await call(stale, 'PUT', { enabled: true })).status, 409);
  assert.deepEqual(await read(), { ok: true });
  assert.deepEqual(await (await set(true)).json(), { enabled: true, weights: {} });
  const { interestKey } = await read();
  assert.match(interestKey, /^[a-f0-9]{32}$/);
  assert.equal((await signal(a, interestKey, 15, 'private-text')).status, 400);
  assert.equal((await signal(a, interestKey, 17)).status, 400);
  assert.equal((await signal(b, interestKey, 60)).status, 404);
  assert.ok((await signal(a, interestKey, 15)).ok);
  assert.equal((await home(a)).weights['mage-hearthstone'], 2);
  assert.ok((await signal(a, interestKey, 60)).ok);
  assert.ok((await signal(a, interestKey, 15)).ok);
  assert.equal((await home(a)).weights['mage-hearthstone'], 4);
  assert.deepEqual((await home(b)).weights, {});
  const profile = profiles.row('a');
  community.favorites.save('a', profile.id, { postId: 7, title: 'Secret', path: '/private/' });
  const { teamReport } = await import('../reading-interests.js');
  const report = () => teamReport(store.db, profile.public_number);
  assert.equal(report().articles, 1);
  assert.deepEqual(report().classes, [{ tag: 'mage-hearthstone', reads: 1, longReads: 1, saved: 1, days: 1, score: 8 }]);
  assert.equal(report().topics[0].tag, 'polya-srazhenij');
  assert.ok(!JSON.stringify(report()).includes('Secret'));
  assert.equal(teamReport(store.db, profiles.row('b').public_number), null);
  await call(a, 'DELETE');
  assert.equal(report().articles, 0);
  assert.equal((await signal(a, interestKey, 60)).status, 404);
  const next = await read();
  await signal(a, next.interestKey, 15);
  assert.ok((await set(false)).ok);
  assert.equal(report(), null);
  await set(true);
  assert.equal((await signal(a, next.interestKey, 60)).status, 404);
  assert.deepEqual((await home(a)).weights, {});
});

test('interest report counts distinct days, decays, respects expiry and excludes older bookmarks', async t => {
  const { call, login, profiles, community, store } = historyFixture(t);
  const { headers } = await login('a');
  const profile = profiles.row('a');
  const { teamReport } = await import('../reading-interests.js');
  const day = 86400000;
  let now = Date.UTC(2026, 8, 1);
  community.history.now = community.favorites.now = () => now;
  const report = () => teamReport(store.db, profile.public_number, now);
  community.favorites.save('a', profile.id, { postId: 7, title: 'Guide', path: '/guide/' });
  now++;
  const settings = { ...headers, 'X-Reader-Profile': profile.id, 'X-Reader-Interests': 'v1' };
  const state = await call(settings);
  assert.equal(state.headers.get('x-reader-profile'), profile.id);
  assert.equal(state.headers.get('cache-control'), 'private, no-store');
  assert.equal((await state.json()).enabled, true);
  const put = async postId => {
    const { interestKey: key } = await (await call(headers, 'PUT', { postId })).json();
    const result = await call({ ...headers, 'X-Reader-Interests': 'signal' }, 'PUT',
      { signal: { key, hero: 'zhrec', topic: null, seconds: 60 } });
    assert.ok(result.ok);
  };
  await put(7);
  await put(7);
  assert.equal(report().articles, 1);
  assert.equal(report().classes[0].saved, 0);
  now += 14 * day;
  assert.equal(report().classes[0].score, 2);
  await put(8);
  assert.deepEqual(report().classes[0], { tag: 'zhrec', reads: 2, days: 2, longReads: 2, saved: 0, score: 6 });
  now += 31 * day;
  assert.equal(report().articles, 1);
  community.history.cleanup();
  const count = () => store.db.prepare('SELECT count(*) AS n FROM reader_report_signals').get().n;
  assert.equal(count(), 1);
  store.db.prepare('DELETE FROM reader_profiles WHERE id=?').run(profile.id);
  assert.equal(report(), null);
  assert.equal(count(), 0);
  assert.deepEqual(store.db.prepare('PRAGMA foreign_key_check').all(), []);
});

test('disabling before the first read prevents a report even after clearing history', async t => {
  const { call, login, profiles, store } = historyFixture(t);
  const { teamReport } = await import('../reading-interests.js');
  const { headers } = await login('a');
  const profile = profiles.row('a');
  const settings = { ...headers, 'X-Reader-Profile': profile.id, 'X-Reader-Interests': 'v1' };
  for (let i = 0; i < 2; i++) {
    assert.deepEqual(await (await call(settings, 'PUT', { enabled: false })).json(), { enabled: false, weights: {} });
  }
  assert.ok((await call(headers, 'DELETE')).ok);
  assert.deepEqual(await (await call(headers, 'PUT', { postId: 7 })).json(), { ok: true });
  assert.equal(teamReport(store.db, profile.public_number), null);
  assert.deepEqual((await (await call(headers)).json()).postIds, [7]);
  store.db.prepare('DELETE FROM reader_profiles WHERE id=?').run(profile.id);
  assert.equal(store.db.prepare('SELECT count(*) AS n FROM reader_report_preferences').get().n, 0);
});

test('interest upgrade preserves existing reports, skips old history and erases either generation on opt-out', async t => {
  const { call, login, profiles, store } = historyFixture(t);
  const { teamReport } = await import('../reading-interests.js');
  const db = store.db, now = Date.now();
  const a = (await login('a')).headers, b = (await login('b')).headers;
  const old = profiles.row('a'), fresh = profiles.row('b');
  for (const profile of [old, fresh]) {
    db.prepare('INSERT INTO reader_reading_history VALUES (?,7,?)').run(profile.id, now - 1000);
  }
  db.prepare('INSERT INTO reader_interest_consent VALUES (?,?)').run(old.id, now - 2000);
  db.prepare('INSERT INTO reader_interest_signals VALUES (?,7,?,NULL,?,15)').run(old.id, 'a'.repeat(32), 'arena-hearthstone');
  createCommunity({ options, db, env: config });
  assert.equal(teamReport(db, old.public_number).articles, 1);
  assert.equal(teamReport(db, fresh.public_number), null);
  for (const [headers, profile, expected] of [[a, old, 2], [b, fresh, 1]]) {
    const { interestKey: key } = await (await call(headers, 'PUT', { postId: 8 })).json();
    const send = () => call({ ...headers, 'X-Reader-Interests': 'signal' }, 'PUT',
      { signal: { key, hero: 'zhrec', topic: null, seconds: 60 } });
    assert.ok((await send()).ok);
    assert.equal(teamReport(db, profile.public_number).articles, expected);
    const settings = { ...headers, 'X-Reader-Profile': profile.id, 'X-Reader-Interests': 'v1' };
    assert.ok((await call(settings, 'PUT', { enabled: false })).ok);
    assert.equal(teamReport(db, profile.public_number), null);
    assert.equal((await send()).status, 404);
    assert.deepEqual((await (await call(headers)).json()).postIds, [8, 7]);
    assert.ok((await call(settings, 'PUT', { enabled: true })).ok);
    assert.equal(teamReport(db, profile.public_number).articles, 0);
  }
  assert.equal(db.prepare('SELECT count(*) AS n FROM reader_interest_consent').get().n, 0);
  assert.equal(db.prepare('SELECT count(*) AS n FROM reader_interest_signals').get().n, 0);
  assert.equal(db.prepare('SELECT count(*) AS n FROM reader_report_signals').get().n, 0);
});

test('site time requires the current authenticated profile, CSRF and only bounded seconds', async t => {
  const { call, login, profiles, store } = historyFixture(t);
  const { headers, id } = await login('a');
  const time = { ...headers, 'X-Reader-Interests': 'time' };
  const send = (h, body = { seconds: 1 }) => call(h, 'PUT', body);
  assert.equal((await send(time)).status, 409);
  assert.equal((await send({ ...time, 'X-Reader-Profile': randomUUID() })).status, 409);
  time['X-Reader-Profile'] = profiles.row('a').id;
  assert.equal((await send({ ...time, cookie: '' })).status, 401);
  assert.equal((await send({ ...time, 'X-Reader-CSRF': '' })).status, 403);
  for (const seconds of [0, -1, 31, 1.5, '5', null]) assert.equal((await send(time, { seconds })).status, 400);
  assert.equal((await send(time, { seconds: 1, url: '/private/' })).status, 400);
  assert.deepEqual(await (await send(time)).json(), { ok: true });
  store.revokeAndQueue(id);
  assert.equal((await send(time)).status, 401);
});

for (const legacy of [false, true]) test('site time respects opt-out, clearing and deletion, legacy=' + legacy, async t => {
  const { call, login, profiles, store, community } = historyFixture(t);
  const { headers } = await login('a');
  const { id } = profiles.row('a');
  community.history.now = () => Date.UTC(2026, 0, 1, 12);
  if (legacy) store.db.prepare('INSERT INTO reader_interest_consent VALUES (?,?)').run(id, community.history.now());
  const owner = { ...headers, 'X-Reader-Profile': id };
  const send = () => call({ ...owner, 'X-Reader-Interests': 'time' }, 'PUT', { seconds: 10 });
  const enable = enabled => call({ ...owner, 'X-Reader-Interests': 'v1' }, 'PUT', { enabled });
  const count = () => store.db.prepare('SELECT count(*) AS n FROM reader_active_days').get().n;
  async function check(enabled) {
    for (const path of ['me', 'bootstrap']) {
      const account = await (await call(headers, 'GET', undefined, '/reader-api/v1/' + path)).json();
      assert.equal(account.activityEnabled, enabled);
      assert.equal(account.profile.activityEnabled, undefined);
    }
  }
  await check(true);
  assert.ok((await send()).ok);
  assert.equal(count(), 1);
  assert.ok((await call(headers, 'DELETE')).ok);
  assert.equal(count(), 0);
  assert.ok((await send()).ok);
  assert.ok((await enable(false)).ok);
  await check(undefined);
  assert.equal((await send()).status, 403);
  assert.equal(count(), 0);
  assert.ok((await enable(true)).ok);
  await check(true);
  assert.ok((await send()).ok);
  assert.equal(count(), 1);
  store.db.prepare('DELETE FROM reader_profiles WHERE id=?').run(id);
  assert.equal(count(), 0);
});

test('overlapping site time spans UTC days independently of eligible reads and expires after 45 dates', async t => {
  const { adminDirectory, adminReport, trackInterest } = await import('../reading-interests.js');
  const { call, login, profiles, store: { db }, community: { history } } = historyFixture(t);
  const { headers } = await login('a');
  const second = (await login('a')).headers;
  const { id, public_number: number } = profiles.row('a');
  let now = Date.UTC(2026, 0, 1, 23, 59, 57);
  history.now = () => now;
  const send = h => call({ ...h, 'X-Reader-Profile': id, 'X-Reader-Interests': 'time' }, 'PUT', { seconds: 30 });
  const list = () => adminDirectory(db, options.issuer, { page: 1, hero: '', days: 45, sort: 'recent', search: '' }, now).readers;
  const report = () => adminReport(db, options.issuer, number, now);
  for (const result of await Promise.all([send(headers), send(second)])) assert.ok(result.ok);
  now += 8000;
  assert.ok((await send(second)).ok);
  assert.deepEqual(list(), []);
  assert.equal(report(), null);
  const key = history.record(id, 17);
  trackInterest(db, id, { key, hero: 'zhrec', topic: null, seconds: 15 }, now);
  assert.equal(list()[0].activeSeconds, 38);
  assert.equal(report().activeSeconds, 38);
  assert.deepEqual(report().activeDays, [{ date: '2026-01-01', seconds: 33 }, { date: '2026-01-02', seconds: 5 }]);
  assert.deepEqual(report().activity, [{ date: '2026-01-02', reads: 1, longReads: 0, saved: 0 }]);
  now = Date.UTC(2026, 1, 14, 23, 59, 59);
  assert.equal(report().activeSeconds, 38);
  now += 1000;
  assert.equal(list()[0].activeSeconds, 5);
  assert.deepEqual(report().activeDays, [{ date: '2026-01-02', seconds: 5 }]);
  history.cleanup();
  assert.equal(db.prepare('SELECT count(*) AS n FROM reader_active_days').get().n, 1);
});
