import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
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
  const { siteAuthors, paidMarks, administratorMarks } = createCommunity({ options: productionOptions, db: store.db, env: { ...config, READER_ALLOW_PRODUCTION_COMMUNITY: '1' },
    transport: async (url, { body }) => {
      assert.deepEqual([url, body], ['http://127.0.0.1:18184/wp-json/manacost-reader/v1/threads', '{"authors":true}']);
      return Response.json({ site: 'hs-manacost.ru', authors: [12] });
    } });
  assert.deepEqual([...await siteAuthors.get()], [12]);
  assert.equal(typeof paidMarks.get, 'function'); assert.equal(typeof administratorMarks.get, 'function');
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
