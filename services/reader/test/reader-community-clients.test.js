import assert from 'node:assert/strict';
import test from 'node:test';
import { createHmac } from 'node:crypto';
import { createEditorialClient, createFavoriteEditorialClient, createPaidTitleClient, createReaderPermissionsClient, createRoleMarks, createSiteAuthorsClient } from '../community-clients.js';
import paths from './article-paths.json' with { type: 'json' };

const editorial = { key: 'x'.repeat(43), username: 'synthetic-editorial', password: 'y'.repeat(43),
  origin: 'https://test.hs-manacost.ru' };

test('private HearthPulse community clients accept only exact staging or production Reader ids', () => {
  const clientSecret = 'z'.repeat(43);
  for (const clientId of ['manacost-reader-staging', 'manacost-reader-production']) {
    assert.doesNotThrow(() => createPaidTitleClient({ clientId, clientSecret }));
    assert.doesNotThrow(() => createReaderPermissionsClient({ clientId, clientSecret }));
  }
  for (const clientId of ['reader', 'manacost-reader-production-preview', '']) {
    assert.throws(() => createPaidTitleClient({ clientId, clientSecret }));
    assert.throws(() => createReaderPermissionsClient({ clientId, clientSecret }));
  }
});
test('editorial request is signed, fixed-destination and rejects mismatched metadata', async () => {
  let called;
  const client = createEditorialClient(editorial, async (url, options) => {
    called = { url, options };
    return Response.json({ site: 'test.hs-manacost.ru', threads: [{ postId: 17, allowed: true, title: 'Статья', path: '/article/' }] });
  });
  assert.equal((await client.get([17])).get(17).path, '/article/');
  assert.equal(called.url, 'http://127.0.0.1:18185/wp-json/manacost-reader/v1/threads');
  assert.equal(called.options.redirect, 'error');
  assert.equal(called.options.headers['x-reader-signature'], createHmac('sha256', editorial.key).update(`POST\n/manacost-reader/v1/threads\n${called.options.headers['x-reader-time']}\n${called.options.body}`).digest('hex'));
  for (const body of [
    { site: 'hs-manacost.ru', threads: [] },
    { site: 'test.hs-manacost.ru', threads: [{ postId: 18, allowed: false }] },
    { site: 'test.hs-manacost.ru', threads: [{ postId: 17, allowed: true, title: 'Private', path: '//evil.test/' }] },
    { site: 'test.hs-manacost.ru', threads: [{ postId: 17, allowed: true, title: 'Private', path: '/wp-admin/' }] },
  ]) await assert.rejects(createEditorialClient(editorial, async () => Response.json(body)).get([17]));
  await assert.rejects(client.get([17, 17]));
});

test('both signed editorial clients preserve canonical article paths and reject unsafe ones', async () => {
  for (const create of [createEditorialClient, createFavoriteEditorialClient]) {
    const fetchArticle = path => create(editorial, async () => Response.json({
      site: 'test.hs-manacost.ru', threads: [{ postId: 17, allowed: true, title: 'Статья', path }],
    })).get([17]);
    for (const path of [...paths.allowed, '/' + 'a'.repeat(1999)]) {
      assert.equal((await fetchArticle(path)).get(17).path, path);
    }
    for (const path of [...paths.denied, '/' + 'a'.repeat(2000), null, 17]) {
      await assert.rejects(fetchArticle(path), /Invalid article location/, String(path));
    }
  }
});

test('editorial clients always use the matching loopback transport endpoint', async () => {
  for (const [create, route] of [[createEditorialClient, 'threads'], [createFavoriteEditorialClient, 'favorites']]) {
    let called;
    const client = create({ ...editorial, origin: 'https://hs-manacost.ru' }, async (url) => {
      called = url;
      return Response.json({ site: 'hs-manacost.ru', threads: [{ postId: 17, allowed: false }] });
    });
    assert.equal((await client.get([17])).get(17).allowed, false);
    assert.equal(called, `http://127.0.0.1:18184/wp-json/manacost-reader/v1/${route}`);
  }
  for (const origin of ['https://hs-manacost.com', 'https://evil.test', 'https://hs-manacost.ru.evil.test']) {
    assert.throws(() => createEditorialClient({ ...editorial, origin }));
  }
  await assert.rejects(createEditorialClient({ ...editorial, origin: 'https://hs-manacost.ru' }, async () =>
    Response.json({ site: 'test.hs-manacost.ru', threads: [{ postId: 17, allowed: false }] })).get([17]));
});

test('editorial clients may use only their matching loopback transport endpoint', async () => {
  for (const [origin, editorialOrigin] of [
    ['https://test.hs-manacost.ru', 'http://127.0.0.1:18185'],
    ['https://hs-manacost.ru', 'http://127.0.0.1:18184'],
  ]) {
    let called;
    const client = createEditorialClient({ ...editorial, origin, editorialOrigin }, async url => {
      called = url;
      return Response.json({ site: new URL(origin).host, threads: [{ postId: 17, allowed: false }] });
    });
    assert.equal((await client.get([17])).get(17).allowed, false);
    assert.equal(called, `${editorialOrigin}/wp-json/manacost-reader/v1/threads`);
  }
  for (const editorialOrigin of ['http://127.0.0.1:18184/', 'https://127.0.0.1:18184',
    'http://127.0.0.1:18185', 'http://localhost:18184', 'https://hs-manacost.ru']) {
    assert.throws(() => createEditorialClient({ ...editorial, origin: 'https://hs-manacost.ru', editorialOrigin }));
  }
});

test('editorial failures never grant visibility and oversized responses are bounded', async () => {
  for (const response of [new Response('', { status: 401 }), new Response('', { status: 429 }), new Response('', { status: 503 }), new Response('not json'), Response.json({ enormous: 'x'.repeat(33000) })]) {
    await assert.rejects(createEditorialClient(editorial, async () => response).get([17]));
  }
});

test('paid title is subject-bound, fresh, and fails closed without breaking comments', async () => {
  const options = { clientId: 'manacost-reader-staging', clientSecret: 'z'.repeat(43) };
  const now = Date.now();
  const paid = { subject: 'reader-a', paid: true, checkedAt: now - 1000, validUntil: now + 60000 };
  const client = body => createPaidTitleClient(options, async (url, request) => {
    assert.equal(url, 'https://hearthpulse.net/identity/reader-entitlements');
    assert.equal(request.redirect, 'error');
    assert.equal(Object.hasOwn(request.headers, 'cookie'), false);
    return Response.json(body);
  });
  assert.equal((await client({ entitlements: [paid] }).get(['reader-a'])).get('reader-a'), true);
  assert.equal((await client({ entitlements: [{ ...paid, paid: false }] }).get(['reader-a'])).get('reader-a'), false);
  for (const item of [
    { ...paid, subject: 'reader-b' }, { ...paid, paid: 'true' },
    { ...paid, checkedAt: now - 1800001 }, { ...paid, validUntil: now - 1 },
    { ...paid, validUntil: now + 1800001 }, { ...paid, checkedAt: now + 60000 },
    { ...paid, paid: false, validUntil: now - 1 },
  ]) assert.equal((await client({ entitlements: [item] }).get(['reader-a'])).size, 0, 'invalid evidence stays unknown, not unpaid');
  assert.equal((await client({ entitlements: [paid, { ...paid, subject: 'reader-b', validUntil: now - 1 }] })
    .get(['reader-a', 'reader-b'])).size, 0, 'an invalid batch does not expose partial subscription claims');
  const unavailable = createPaidTitleClient(options, async () => { throw new Error('private provider information'); });
  assert.equal((await unavailable.get(['reader-a'])).size, 0);
});

test('permissions use the exact authenticated server bridge and reject stale-shaped or spoofed records', async () => {
  const options = { clientId: 'manacost-reader-staging', clientSecret: 'z'.repeat(43) };
  let calls = 0; let allowed = true;
  const client = createReaderPermissionsClient(options, async (url, request) => {
    calls++;
    assert.equal(url, 'https://hearthpulse.net/identity/reader-permissions');
    assert.equal(request.redirect, 'error');
    assert.equal(request.headers.authorization, `Basic ${Buffer.from(`${options.clientId}:${options.clientSecret}`).toString('base64')}`);
    assert.equal(Object.hasOwn(request.headers, 'cookie'), false);
    return Response.json({ permissions: [{ subject: 'admin', canModerateComments: allowed }] });
  });
  assert.equal((await client.get(['admin'])).get('admin'), true);
  allowed = false;
  assert.equal((await client.get(['admin'])).get('admin'), false);
  assert.equal(calls, 2, 'permissions must not be cached');
  for (const body of [
    { permissions: [{ subject: 'other', canModerateComments: true }] },
    { permissions: [{ subject: 'admin', canModerateComments: 'true' }] },
    { permissions: [{ subject: 'admin', canModerateComments: true, role: 'admin' }] },
    { permissions: [] }, { permissions: [{ subject: 'admin', canModerateComments: true }], extra: true },
  ]) await assert.rejects(createReaderPermissionsClient(options, async () => Response.json(body)).get(['admin']));
  await assert.rejects(client.get(['admin', 'admin']));
  await assert.rejects(createReaderPermissionsClient(options, async () => new Response('down', { status: 503 })).get(['admin']));
  await assert.rejects(createReaderPermissionsClient(options, async () => Response.json({ enormous: 'x'.repeat(33000) })).get(['admin']));
});

test('the list of site authors is signed, cached and survives an outage of WordPress', async () => {
  let time = 1000, answer = { site: 'test.hs-manacost.ru', authors: [12, 7] };
  const calls = [];
  const client = createSiteAuthorsClient(editorial, async (url, options) => { calls.push({ url, options });
    return answer ? Response.json(answer) : new Response('{}', { status: 400 }); }, () => time);
  assert.deepEqual([...await client.get()], [12, 7], 'the first comments wait for the list');
  const read = async () => { await client.get(); await new Promise(setImmediate); return [...await client.get()]; };
  assert.deepEqual(await read(), [12, 7]); assert.deepEqual(await read(), [12, 7]);
  assert.equal(calls.length, 1, 'the list is kept for ten minutes');
  assert.equal(calls[0].url, 'http://127.0.0.1:18185/wp-json/manacost-reader/v1/threads');
  assert.equal(calls[0].options.body, '{"authors":true}');
  assert.match(calls[0].options.headers['x-reader-signature'], /^[a-f0-9]{64}$/);
  answer = { site: 'test.hs-manacost.ru', authors: [7] }; time += 600001;
  assert.deepEqual(await read(), [7]);
  for (const bad of [null, { site: 'hs-manacost.ru', authors: [1] }, { site: 'test.hs-manacost.ru', authors: ['1'] }, { site: 'test.hs-manacost.ru', authors: Array.from({ length: 201 }, (_, index) => index + 1) }, { site: 'test.hs-manacost.ru', authors: [1], extra: 1 }]) {
    answer = bad; time += 600001;
    assert.deepEqual(await read(), [7], 'a failed read keeps the last good list');
  }
  assert.equal(calls.length, 7, 'a failed read is not repeated at once');
});

test('the first read of site authors never holds comments longer than the caller allows', async () => {
  const client = createSiteAuthorsClient(editorial, (url, { signal }) => new Promise((resolve, reject) => signal.addEventListener('abort', () => reject(signal.reason))));
  const abort = new AbortController(); const list = client.get(abort.signal); abort.abort();
  assert.equal((await list).size, 0);
});

test('a slow identity service shows roles from the next view on, and a changed role within five minutes', async () => {
  let time = 0, role = true; const asked = [], waiting = [];
  const marks = createRoleMarks(subjects => { asked.push(subjects); return new Promise((resolve, reject) => waiting.push({ subjects, resolve, reject })); }, () => time);
  const answer = async () => { const { subjects, resolve } = waiting.shift(); resolve(new Map(subjects.map(subject => [subject, role]))); await new Promise(setImmediate); };
  const view = subjects => { const limit = new AbortController(); const result = marks.get(subjects, limit.signal); limit.abort(); return result; };
  assert.deepEqual([...await view(['admin'])], [], 'comments do not wait past their limit');
  await view(['admin']); assert.equal(asked.length, 1, 'one read at a time for a reader');
  await answer();
  assert.deepEqual([...await view(['admin', 'other'])], [['admin', true]]);
  assert.deepEqual(asked, [['admin'], ['other']], 'only an unknown reader is asked for');
  await answer(); role = false; time = 300001;
  assert.equal((await view(['admin'])).get('admin'), true); await answer();
  assert.equal((await view(['admin'])).get('admin'), false);
  // An outage keeps the last answer for six hours and never throws.
  time += 300001; assert.equal((await view(['admin'])).get('admin'), false);
  waiting.shift().reject(new Error('down')); await new Promise(setImmediate);
  time += 21600001; assert.equal((await view(['admin'])).has('admin'), false);
});

test('a fast identity service shows roles at once', async () => {
  const marks = createRoleMarks(async subjects => new Map(subjects.map(subject => [subject, true])));
  assert.equal((await marks.get(['admin'], AbortSignal.timeout(350))).get('admin'), true);
});

test('a reader without a subscription does not hide the crowns of the others', async () => {
  const now = Date.now(), identity = { clientId: 'manacost-reader-staging', clientSecret: 'z'.repeat(43) };
  // The real answer of HearthPulse for a reader without a confirmed subscription has no dates.
  let records = [{ subject: 'paid', paid: true, checkedAt: now - 1000, validUntil: now + 60000 }, { subject: 'free', paid: false, checkedAt: null, validUntil: null }];
  const client = createPaidTitleClient(identity, async () => records ? Response.json({ entitlements: records }) : new Response('{}', { status: 503 }));
  assert.deepEqual([...await client.shown(['paid', 'free'])], [['paid', true], ['free', false]]);
  assert.equal((await client.get(['paid', 'free'])).size, 0, 'advertising still sees an unknown subscription');
  records[0].validUntil = now - 1;
  assert.equal((await client.shown(['paid', 'free'])).get('paid'), false, 'an ended subscription takes the crown away');
  records = null; await assert.rejects(client.shown(['paid', 'free']), 'an outage is not an answer');
});
