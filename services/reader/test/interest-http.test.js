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
  read(3, now, 60);
  community.favorites.save('reader', id, { postId: 3, title: 'Private', path: '/private/' });
  const counts = { reads: 1, longReads: 1, saved: 1 };
  const ranking = { ...counts, score: 8, days: 1 };
  const summary = { favoriteClass: null, articles: 1, classes: [{ ...ranking, tag: 'zhrec' }], topics: [{ ...ranking, tag: 'novosti' }] };
  assert.deepEqual(teamReport(db, number), summary);
  assert.deepEqual(await query({ number }), { report: { ...summary, number, readIds: [3, 2],
    activity: [{ date: new Date(now).toISOString().slice(0, 10), ...counts }] } });
  assert.deepEqual(await query({ nickname: 'ёЖИК' }), { matches: [number] });
  setInterests(db, id, false, now);
  assert.deepEqual(await query({ number }), { report: null });
  assert.deepEqual(await query({ nickname: 'Ёжик' }), { matches: [] });
});

test('exact nickname lookup has a deterministic limit and no private fields', async t => {
  const { community, profiles, query, db } = await fixture(t);
  for (let i = 0; i < 12; i++) {
    const { id } = profiles.getOrCreate('reader' + i, 'Ёжик');
    const key = community.history.record(id, 1);
    trackInterest(db, id, { key, hero: 'zhrec', topic: null, seconds: 15 }, Date.now());
  }
  assert.deepEqual(await query({ nickname: 'ёЖик' }), { matches: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10] });
  for (const nickname of ['ежик', 'ёж', '%жик']) assert.deepEqual(await query({ nickname }), { matches: [] });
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
  for (const invalid of ['null', '{', '{"number":"1"}', '{"number":0}', '{"number":1,"nickname":"test"}', '{"nickname":""}']) {
    assert.equal((await call(invalid)).status, 400);
  }
  assert.equal((await call(body, sign(body), '/reader-api/v1/interest-report')).status, 404);
});
