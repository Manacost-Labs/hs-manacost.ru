import assert from 'node:assert/strict';
import { createHmac, randomBytes } from 'node:crypto';
import { request } from 'node:http';
import test from 'node:test';
import { ReaderStore } from '../core.js';
import { ReaderProfiles } from '../profiles.js';
import { createCommunity } from '../community.js';
import { createReaderHandler } from '../http.js';
import { createReaderServer } from '../server.js';
import { teamReport, trackInterest, setInterests } from '../reading-interests.js';

const options = { origin: 'https://test.hs-manacost.ru', issuer: 'https://hearthpulse.net/identity',
  deployment: 'staging', clientId: 'manacost-reader-staging', clientSecret: randomBytes(32).toString('hex') };
const secret = randomBytes(32).toString('hex');
const directory = { page: 1, hero: '', days: 45, sort: 'recent', search: '' };
const nobody = { readers: [], total: 0, sums: { articles: 0, saved: 0, activeSeconds: 0 } };
const path = '/reader-internal/interest-report';

function sign(body, time = Math.floor(Date.now() / 1000)) {
  const nonce = randomBytes(16).toString('hex');
  const signature = createHmac('sha256', secret).update(['reader-admin-report-v1', time, nonce, body].join('\n')).digest('hex');
  return { 'X-Reader-Time': time, 'X-Reader-Nonce': nonce, 'X-Reader-Signature': signature };
}

async function fixture(t) {
  const store = new ReaderStore({ encryptionKey: randomBytes(32) });
  const { db } = store;
  const profiles = new ReaderProfiles({ db, issuer: options.issuer });
  const community = createCommunity({ options, db, env: { READER_COMMENTS_ENABLED: '1', READER_EDITORIAL_KEY: secret,
    READER_EDITORIAL_USERNAME: 'reader-editorial', READER_EDITORIAL_PASSWORD: randomBytes(32).toString('hex') } });
  const handle = createReaderHandler({ origin: options.origin, community, profiles, store, identity: {}, csrfKey: randomBytes(32) });
  const server = createReaderServer({ origin: options.origin, community, handle });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  t.after(() => { server.close(); store.close(); });
  const call = (body, headers = sign(body), url = path) => new Promise((resolve, reject) => {
    const req = request({ hostname: '127.0.0.1', port: server.address().port, path: url, method: 'POST',
      headers: { host: new URL(options.origin).host, 'content-type': 'application/json', ...headers } }, res => {
      const chunks = [];
      res.on('data', chunk => chunks.push(chunk));
      res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, body: Buffer.concat(chunks).toString() }));
    });
    req.on('error', reject);
    req.end(body);
  });
  const query = async input => {
    const response = await call(JSON.stringify(input));
    assert.equal(response.status, 200);
    assert.equal(response.headers['cache-control'], 'private, no-store');
    assert.equal(response.headers['set-cookie'], undefined);
    return JSON.parse(response.body);
  };
  return { db, community, profiles, query, call };
}

for (const legacy of [true, false]) test('private UTC report respects expiry and revocation, legacy=' + legacy, async t => {
  const { db, community, profiles, query } = await fixture(t);
  const { id, number } = profiles.getOrCreate('reader', 'Ёжик');
  assert.deepEqual(await query({ number }), { report: null });
  const now = Date.now();
  if (legacy) db.prepare('INSERT INTO reader_interest_consent VALUES (?,?)').run(id, now - 50 * 86400000);
  function read(postId, at, seconds) {
    community.history.now = () => at;
    const key = community.history.record(id, postId);
    if (seconds) trackInterest(db, id, { key, hero: 'zhrec', topic: 'novosti', seconds }, at);
  }
  read(1, now - 46 * 86400000, 60);
  read(2, now - 3000, 0);
  assert.deepEqual(await query({ number }), { report: null });
  assert.deepEqual(await query({ directory }), nobody);
  read(3, now, 60);
  community.favorites.save('reader', id, { postId: 3, title: 'Private', path: '/private/' });
  const counts = { reads: 1, longReads: 1, saved: 1 };
  const ranking = { ...counts, score: 8, days: 1 };
  const summary = { favoriteClass: null, articles: 1, classes: [{ ...ranking, tag: 'zhrec' }], topics: [{ ...ranking, tag: 'novosti' }] };
  assert.deepEqual(teamReport(db, number), summary);
  const date = new Date(now).toISOString().slice(0, 10);
  assert.deepEqual(await query({ directory }), { readers: [
    { number, nickname: 'Ёжик', avatarVersion: null, favoriteClass: null, articles: 1, saved: 1, days: 1, lastDate: date, activeSeconds: 0 },
  ], total: 1, sums: { articles: 1, saved: 1, activeSeconds: 0 } });
  assert.deepEqual(await query({ number }), { report: { ...summary, number, nickname: 'Ёжик', avatarVersion: null, readIds: [3, 2],
    reading: [{ postId: 3, date, seconds: 60, saved: true }],
    activeSeconds: 0, activeDays: [], activity: [{ date, ...counts }] } });
  assert.equal((await query({ directory: { ...directory, search: 'ёЖИ' } })).total, 1);
  setInterests(db, id, false, now);
  assert.deepEqual(await query({ directory }), nobody);
  assert.deepEqual(await query({ number }), { report: null });
  assert.deepEqual(await query({ directory: { ...directory, search: 'Ёжик' } }), nobody);
});

test('search matches part of a nickname literally or a whole profile number', async t => {
  const { community, profiles, query } = await fixture(t);
  const add = (name, read = true) => {
    const { id, number } = profiles.getOrCreate('reader-' + name, name);
    if (read) trackInterest(community.history.db, id, { key: community.history.record(id, 1), hero: 'zhrec', topic: null, seconds: 15 }, Date.now());
    return number;
  };
  const [hedgehog, percent, digits] = [add('Ёжик'), add('100%_Маг'), add('id1')];
  add('Ёжик без отчёта', false);
  const find = async search => (await query({ directory: { ...directory, search } })).readers.map(row => row.number).sort((a, b) => a - b);
  assert.deepEqual(await find('ёЖ'), [hedgehog]);
  for (const text of ['%_', '100%', 'маг']) assert.deepEqual(await find(text), [percent]);
  // A nickname can look like a number, so both readers stay in the list.
  assert.deepEqual(await find('id' + hedgehog), [hedgehog, digits]);
  for (const text of ['№' + percent, '№ ' + percent, '#' + percent, String(percent), ' ' + percent, `https://hs-manacost.ru/account/id${percent}/`,
    `/account/id${percent}?from=mail`, `https://hs-manacost.ru/user/${percent}/#top`]) assert.deepEqual(await find(text), [percent]);
  for (const text of ['ежик', '%ж', '_', '№' + 10 ** 15, '999', percent + '?', `/post/${percent}/`]) assert.deepEqual(await find(text), text === '_' ? [percent] : []);
});

test('private report requires fresh single-use signatures over exact bytes and direct requests', async t => {
  const { call, community } = await fixture(t);
  const body = '{"number":17}';
  const external = new Request(options.origin + path, { method: 'POST', body,
    headers: { 'content-type': 'application/json', ...sign(body) } });
  assert.equal((await community.interestReport(external, '192.0.2.1')).status, 403);
  assert.equal((await call(body, sign(body), path + '?number=17')).status, 404);
  const signed = sign(body);
  assert.equal((await call(body, signed)).status, 200);
  for (const headers of [{}, signed, sign(body + ' '), sign(body, Math.floor(Date.now() / 1000) - 120),
    ...['cookie', 'origin', 'forwarded', 'x-forwarded-for', 'x-real-ip'].map(name => ({ ...sign(body), [name]: 'test' }))]) {
    const result = await call(body, headers);
    assert.equal(result.status, 403);
    assert.equal(result.headers['cache-control'], 'private, no-store');
    assert.ok(!result.body.includes('report'));
  }
  for (const invalid of ['null', '{', '{"number":"1"}', '{"number":0}', '{"number":1,"directory":{}}', '{"nickname":"test"}']) {
    assert.equal((await call(invalid)).status, 400);
  }
  assert.equal((await call(body, sign(body), '/reader-api/v1/interest-report')).status, 404);
});

test('directory filters by latest qualifying read and profile class, retaining full metrics', async t => {
  const { db, community, profiles, query } = await fixture(t);
  const day = 86400000;
  const now = Date.now();
  function read({ id }, postId, age, seconds = 15) {
    const at = now - age * day;
    community.history.now = () => at;
    const key = community.history.record(id, postId);
    if (seconds) trackInterest(db, id, { key, hero: 'zhrec', topic: null, seconds }, at);
  }
  const a = profiles.getOrCreate('a', 'First');
  const b = profiles.getOrCreate('b', 'Second');
  const c = profiles.getOrCreate('c', 'Third');
  profiles.update('b', { version: 1, displayName: 'Second', bio: '', favoriteClass: 'mage' });
  const other = new ReaderProfiles({ db, issuer: 'https://other.example' }).getOrCreate('b', 'Other');
  read(other, 1, 0);
  assert.deepEqual(await query({ number: other.number }), { report: null });
  read(a, 1, 0);
  read(b, 1, 40);
  read(b, 2, 5, 60);
  read(b, 3, 0, 0);
  community.favorites.save('b', b.id, { postId: 1, title: 'Saved', path: '/saved/' });
  for (const post of [1, 2, 3]) read(c, post, 30);
  assert.equal((await query({ number: b.number })).report.nickname, 'Second');
  const list = async filters => (await query({ directory: { ...directory, ...filters } })).readers;
  const numbers = async filters => (await list(filters)).map(row => row.number);
  assert.deepEqual(await numbers({ days: 1 }), [a.number]);
  assert.deepEqual(await numbers({ days: 30 }), [a.number, b.number]);
  assert.deepEqual(await numbers({}), [a.number, b.number, c.number]);
  assert.deepEqual(await numbers({ sort: 'articles' }), [c.number, b.number, a.number]);
  assert.deepEqual(await numbers({ sort: 'saved' }), [b.number, a.number, c.number]);
  assert.deepEqual(await numbers({ sort: 'days' }), [b.number, a.number, c.number]);
  const spend = db.prepare('INSERT INTO reader_active_days VALUES (?,?,?,?)');
  spend.run(c.id, Math.floor(now / day), 90, now);
  spend.run(a.id, Math.floor(now / day), 30, now);
  assert.deepEqual(await numbers({ sort: 'time' }), [c.number, a.number, b.number]);
  const { total, sums } = await query({ directory: { ...directory, page: 2 } });
  assert.deepEqual([total, sums.articles], [0, 0]);
  assert.deepEqual((await query({ directory })).sums, { articles: 6, saved: 1, activeSeconds: 120 });
  assert.deepEqual((await query({ directory: { ...directory, days: 30 } })).sums, { articles: 3, saved: 1, activeSeconds: 30 });
  const date = age => new Date(now - age * day).toISOString().slice(0, 10);
  assert.deepEqual(await list({ hero: 'mage', days: 7 }), [
    { number: b.number, nickname: 'Second', avatarVersion: null, favoriteClass: 'mage', articles: 2, saved: 1, days: 2, lastDate: date(5), activeSeconds: 0 },
  ]);
  assert.deepEqual((await query({ number: b.number })).report.reading, [
    { postId: 2, date: date(5), seconds: 60, saved: false },
    { postId: 1, date: date(40), seconds: 15, saved: true },
  ]);
  community.history.clear(b.id);
  assert.deepEqual(await numbers({ hero: 'mage' }), []);
});

test('directory pages break ties by public number and reject invalid selectors', async t => {
  const { db, community, profiles, query, call } = await fixture(t);
  const now = Date.now();
  community.history.now = () => now;
  const numbers = [];
  for (let i = 0; i < 21; i++) {
    const { id, number } = profiles.getOrCreate('reader' + i, 'Reader');
    numbers.push(number);
    const key = community.history.record(id, 1);
    trackInterest(db, id, { key, hero: null, topic: 'novosti', seconds: 15 }, now);
  }
  const first = await query({ directory });
  assert.equal(first.total, 21);
  assert.deepEqual(first.readers.map(row => row.number), numbers.slice(0, 20));
  const second = await query({ directory: { ...directory, page: 2 } });
  assert.equal(second.total, 21);
  assert.deepEqual(second.readers.map(row => row.number), numbers.slice(20));
  for (const bad of [{ page: 0 }, { page: 1.5 }, { page: '1' }, { days: 2 }, { days: '7' },
    { hero: 'zhrec' }, { hero: null }, { sort: 'number' }, { extra: true }, { sort: undefined },
    { search: undefined }, { search: 1 }, { search: 'a\nb' }, { search: 'я'.repeat(81) }]) {
    assert.equal((await call(JSON.stringify({ directory: { ...directory, ...bad } }))).status, 400);
  }
});
