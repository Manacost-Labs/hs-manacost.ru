import assert from 'node:assert/strict';
import { randomBytes, randomUUID } from 'node:crypto';
import { request } from 'node:http';
import test from 'node:test';
import sharp from 'sharp';
import { ReaderArticleFavorites } from '../article-favorites.js';
import { ReaderCommentAttachments } from '../comment-attachments.js';
import { ReaderComments } from '../comments-store.js';
import { ReaderStore } from '../core.js';
import { createReaderHandler } from '../http.js';
import { ReaderProfiles } from '../profiles.js';
import { createReaderServer } from '../server.js';
import paths from './article-paths.json' with { type: 'json' };

const origin = 'https://test.hs-manacost.ru';

function fixture(t) {
  const issuer = 'https://hearthpulse.net/identity';
  const store = new ReaderStore({ encryptionKey: randomBytes(32) });
  t.after(() => store.close());
  const profiles = new ReaderProfiles({ db: store.db, issuer });
  const attachments = new ReaderCommentAttachments({ db: store.db, issuer });
  let revokeAfterAttachmentStage = null;
  const stageAttachment = attachments.stage.bind(attachments);
  attachments.stage = async (...args) => {
    const attachment = await stageAttachment(...args);
    if (revokeAfterAttachmentStage) {
      store.revokeSession(revokeAfterAttachmentStage);
      revokeAfterAttachmentStage = null;
    }
    return attachment;
  };
  const comments = new ReaderComments({ db: store.db, issuer, attachments });
  let savedAt = 1700000000000;
  const favorites = new ReaderArticleFavorites({ db: store.db, issuer, now: () => ++savedAt });
  const commentAllowed = new Set([17]);
  const favoriteAllowed = new Set([17]);
  let favoriteHook;
  const article = (postId, allowed) => ({ postId, allowed, ...(allowed ? { title: 'Гайд по Полям сражений', path: '/guides/battlegrounds/' } : {}) });
  const community = {
    comments,
    attachments,
    favorites,
    editorial: { get: async ids => new Map(ids.map(id => [id, article(id, commentAllowed.has(id))])) },
    favoriteEditorial: { get: async ids => {
      const records = new Map(ids.map(id => [id, article(id, favoriteAllowed.has(id))]));
      if (records.get(1)?.allowed) records.get(1).path = paths.allowed[0];
      if (favoriteHook) await favoriteHook(ids);
      return records;
    } },
    permissions: { get: async ids => new Map(ids.map(id => [id, false])) },
    entitlements: { get: async () => new Map() },
  };
  let verifyCalls = 0;
  let verifyHook = null;
  let verifyResult = true;
  const identity = {
    verify: async () => { verifyCalls += 1; if (verifyHook) await verifyHook(); return verifyResult; },
    profile: async () => ({ displayName: 'Читатель' }),
  };
  const handle = createReaderHandler({ origin, store, profiles, identity, community, csrfKey: randomBytes(32) });
  const call = (path, { method = 'GET', headers = {}, body, raw = false } = {}) => handle(new Request(origin + path, {
    method,
    headers,
    ...(body === undefined ? {} : { body: raw ? body : JSON.stringify(body) }),
    ...(raw && body instanceof ReadableStream ? { duplex: 'half' } : {}),
  }));
  async function reader(subject) {
    const session = store.createSession({ userId: subject, upstreamToken: `synthetic-${subject}`, ttlMs: 300000 });
    const cookie = `__Host-manacost_reader=${session.id}`;
    const me = await (await call('/reader-api/v1/me', { headers: { cookie } })).json();
    return { me, sessionId: session.id, headers: { cookie, origin, 'x-reader-csrf': me.csrfToken } };
  }
  return {
    handle,
    call,
    reader,
    verifyCalls: () => verifyCalls,
    onVerify: hook => { verifyHook = hook; },
    verifyAs: result => { verifyResult = result; },
    revokeAfterStage: sessionId => { revokeAfterAttachmentStage = sessionId; },
    pendingAttachments: () => store.db.prepare('SELECT count(*) count FROM reader_comment_attachments WHERE attached_comment_id IS NULL').get().count,
    denyComment: postId => commentAllowed.delete(postId),
    allowFavorite: postId => favoriteAllowed.add(postId),
    denyFavorite: postId => favoriteAllowed.delete(postId),
    onFavorites: hook => { favoriteHook = hook; },
    revoke: sessionId => store.revokeSession(sessionId),
  };
}

test('native chunked comment image upload keeps the shared 4 MiB response contract', async t => {
  const f = fixture(t); const reader = await f.reader('oversized-image-reader');
  const server = createReaderServer({ origin, handle: f.handle });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  t.after(() => new Promise(resolve => server.close(resolve)));
  const response = await new Promise((resolve, reject) => {
    const req = request({
      hostname: '127.0.0.1', port: server.address().port,
      path: '/reader-api/v1/comment-attachments', method: 'PUT',
      headers: {
        host: new URL(origin).host, origin,
        cookie: reader.headers.cookie,
        'x-reader-csrf': reader.headers['x-reader-csrf'],
        'content-type': 'image/png', 'transfer-encoding': 'chunked',
      },
    }, res => {
      res.resume();
      res.on('end', () => resolve(res));
    });
    req.on('error', reject);
    for (let count = 0; count < 4; count++) req.write(Buffer.alloc(1024 * 1024));
    req.end(Buffer.alloc(1));
  });
  assert.equal(response.statusCode, 413);
});

test('early upload authentication failure keeps native body slots until chunked streams finish', async t => {
  const f = fixture(t);
  const firstReader = await f.reader('revoked-slow-upload-reader-1');
  const secondReader = await f.reader('revoked-slow-upload-reader-2');
  f.verifyAs(false);
  const server = createReaderServer({ origin, handle: f.handle });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  t.after(() => new Promise(resolve => server.close(resolve)));
  const openUpload = reader => {
    let resolveResponse; let rejectResponse;
    const response = new Promise((resolve, reject) => { resolveResponse = resolve; rejectResponse = reject; });
    const req = request({
      hostname: '127.0.0.1', port: server.address().port,
      path: '/reader-api/v1/comment-attachments', method: 'PUT',
      headers: {
        host: new URL(origin).host, origin,
        cookie: reader.headers.cookie,
        'x-reader-csrf': reader.headers['x-reader-csrf'],
        'content-type': 'image/png', 'transfer-encoding': 'chunked',
      },
    }, res => { res.resume(); res.on('end', () => resolveResponse(res)); });
    req.on('error', rejectResponse);
    req.write(Buffer.alloc(16));
    return { req, response };
  };
  const baseline = f.verifyCalls();
  const first = openUpload(firstReader); const second = openUpload(secondReader);
  try {
    await Promise.race([
      new Promise(resolve => {
        const ready = () => f.verifyCalls() >= baseline + 2 ? resolve() : setImmediate(ready);
        ready();
      }),
      new Promise((_, reject) => setTimeout(() => reject(new Error('authentication did not start')), 500)),
    ]);
    const third = await new Promise((resolve, reject) => {
      const req = request({
        hostname: '127.0.0.1', port: server.address().port,
        path: '/reader-api/v1/comment-attachments', method: 'PUT',
        headers: { host: new URL(origin).host, 'content-type': 'image/png', 'content-length': '16' },
      }, res => { res.resume(); res.on('end', () => resolve(res)); });
      req.on('error', reject); req.end(Buffer.alloc(16));
    });
    assert.equal(third.statusCode, 503, 'a third body cannot bypass two unfinished uploads after auth rejection');
  } finally {
    first.req.end(); second.req.end();
    await Promise.all([first.response, second.response]);
  }
});

async function sourcePng() {
  return sharp({ create: { width: 96, height: 48, channels: 3, background: '#224466' } }).png().toBuffer();
}

test('a pasted-comment image is authenticated, private before publication, and disappears on removal', async t => {
  const f = fixture(t); const reader = await f.reader('image-reader'); const image = await sourcePng();
  const upload = await f.call('/reader-api/v1/comment-attachments', {
    method: 'PUT', headers: { ...reader.headers, 'content-type': 'image/png' }, body: image, raw: true,
  });
  assert.equal(upload.status, 201);
  assert.equal(f.verifyCalls(), 1, 'a private staged image needs one upstream identity verification, not two serial round trips');
  const staged = (await upload.json()).attachment;
  assert.match(staged.id, /^[0-9a-f-]{36}$/i); assert.deepEqual(Object.keys(staged).sort(), ['height', 'id', 'width']);
  assert.equal((await f.call(`/reader-api/v1/comments/${staged.id}/attachment`)).status, 404, 'staged bytes have no public route');
  const post = await f.call('/reader-api/v1/threads/17/comments', {
    method: 'POST', headers: { ...reader.headers, 'content-type': 'application/json' }, body: {
      body: 'Добавляю скриншот.', parentId: null, operationId: randomUUID(), profileVersion: reader.me.profile.version, attachmentId: staged.id,
    },
  });
  assert.equal(post.status, 201);
  const comment = (await post.json()).comment;
  assert.deepEqual(comment.attachment, { ...staged, url: `/reader-api/v1/comments/${comment.id}/attachment` });
  const publicImage = await f.call(comment.attachment.url);
  assert.equal(publicImage.status, 200); assert.equal(publicImage.headers.get('content-type'), 'image/webp');
  const metadata = await sharp(Buffer.from(await publicImage.arrayBuffer())).metadata();
  assert.deepEqual([metadata.width, metadata.height], [96, 48]);
  f.denyComment(17);
  assert.equal((await f.call(comment.attachment.url)).status, 404, 'an image URL follows the host article visibility decision');
  assert.equal((await f.call(`/reader-api/v1/comments/${comment.id}`, {
    method: 'DELETE', headers: { ...reader.headers, 'content-type': 'application/json' }, body: { version: comment.version },
  })).status, 200);
  assert.equal((await f.call(comment.attachment.url)).status, 404);
});

test('attachment authentication overlaps a streaming file body instead of adding another waterfall', async t => {
  const f = fixture(t); const reader = await f.reader('streamed-image-reader'); const image = await sourcePng();
  let identityStarted; const started = new Promise(resolve => { identityStarted = resolve; });
  f.onVerify(async () => { identityStarted(); });
  let releaseBody;
  const bodyReleased = new Promise(resolve => { releaseBody = resolve; });
  const stream = new ReadableStream({
    async start(controller) {
      controller.enqueue(image.subarray(0, 16));
      await bodyReleased;
      controller.enqueue(image.subarray(16));
      controller.close();
    },
  });
  const pending = f.call('/reader-api/v1/comment-attachments', {
    method: 'PUT', headers: { ...reader.headers, 'content-type': 'image/png' }, body: stream, raw: true,
  });
  try {
    const beganBeforeBodyCompleted = await Promise.race([
      started.then(() => true),
      new Promise(resolve => setTimeout(() => resolve(false), 100)),
    ]);
    assert.equal(beganBeforeBodyCompleted, true, 'identity verification should overlap the incoming file body');
  } finally {
    releaseBody();
  }
  assert.equal((await pending).status, 201);
});

test('a session change during image processing rejects and discards the private upload', async t => {
  const f = fixture(t); const reader = await f.reader('rotated-image-reader'); const image = await sourcePng();
  f.revokeAfterStage(reader.sessionId);
  const upload = await f.call('/reader-api/v1/comment-attachments', {
    method: 'PUT', headers: { ...reader.headers, 'content-type': 'image/png' }, body: image, raw: true,
  });
  assert.equal(upload.status, 401);
  assert.equal(f.verifyCalls(), 1);
  assert.equal(f.pendingAttachments(), 0, 'a rejected upload must not consume the private staging quota');
});

test('attachment uploads reject a guest, foreign origin, invalid bytes, and an oversized body', async t => {
  const f = fixture(t); const reader = await f.reader('image-reader'); const image = await sourcePng();
  assert.equal((await f.call('/reader-api/v1/comment-attachments', {
    method: 'PUT', headers: { 'content-type': 'image/png' }, body: image, raw: true,
  })).status, 401);
  assert.equal((await f.call('/reader-api/v1/comment-attachments', {
    method: 'PUT', headers: { ...reader.headers, origin: 'https://evil.example', 'content-type': 'image/png' }, body: image, raw: true,
  })).status, 403);
  assert.equal((await f.call('/reader-api/v1/comment-attachments', {
    method: 'PUT', headers: { ...reader.headers, 'content-type': 'image/png' }, body: Buffer.from('not an image'), raw: true,
  })).status, 400);
  assert.equal((await f.call('/reader-api/v1/comment-attachments', {
    method: 'PUT', headers: { ...reader.headers, 'content-type': 'image/png', 'content-length': String(4 * 1024 * 1024 + 1) }, body: image, raw: true,
  })).status, 413);
});

test('a reader can discard an unshared staged image without consuming the private attachment quota', async t => {
  const f = fixture(t); const reader = await f.reader('discard-reader'); const image = await sourcePng();
  const upload = await f.call('/reader-api/v1/comment-attachments', {
    method: 'PUT', headers: { ...reader.headers, 'content-type': 'image/png' }, body: image, raw: true,
  });
  assert.equal(upload.status, 201);
  const staged = (await upload.json()).attachment;
  const discarded = await f.call(`/reader-api/v1/comment-attachments/${staged.id}`, { method: 'DELETE', headers: reader.headers });
  assert.deepEqual(await discarded.json(), { id: staged.id, discarded: true });
  const again = await f.call(`/reader-api/v1/comment-attachments/${staged.id}`, { method: 'DELETE', headers: reader.headers });
  assert.deepEqual(await again.json(), { id: staged.id, discarded: false });
  assert.equal((await f.call('/reader-api/v1/threads/17/comments', {
    method: 'POST', headers: { ...reader.headers, 'content-type': 'application/json' }, body: {
      body: 'Этот файл уже убран.', parentId: null, operationId: randomUUID(), profileVersion: reader.me.profile.version, attachmentId: staged.id,
    },
  })).status, 409);
});

test('favorites use signed article data, are private, and accept no browser-controlled metadata', async t => {
  const f = fixture(t); const reader = await f.reader('favorites-reader'); const other = await f.reader('other-reader');
  const status = await f.call('/reader-api/v1/favorites/17', { headers: reader.headers });
  assert.equal(status.status, 200); const initial = await status.json(); assert.equal(initial.saved, false);
  assert.equal((await f.call('/reader-api/v1/favorites/17', {
    method: 'PUT', headers: { ...reader.headers, 'content-type': 'application/json' }, body: { title: 'browser title' },
  })).status, 400, 'a client cannot choose saved article metadata');
  const saved = await f.call('/reader-api/v1/favorites/17', { method: 'PUT', headers: reader.headers });
  assert.equal(saved.status, 201);
  const favorite = (await saved.json()).favorite;
  assert.equal(favorite.postId, 17); assert.equal(favorite.title, 'Гайд по Полям сражений');
  assert.equal(favorite.path, '/guides/battlegrounds/'); assert.match(favorite.id, /^[0-9a-f-]{36}$/i);
  assert.ok(Number.isSafeInteger(favorite.createdAt));
  const own = await (await f.call('/reader-api/v1/favorites', { headers: reader.headers })).json();
  assert.equal(own.items.length, 1);
  assert.deepEqual((await (await f.call('/reader-api/v1/favorites', { headers: other.headers })).json()).items, []);
  assert.equal((await f.call('/reader-api/v1/favorites/18', { method: 'PUT', headers: reader.headers })).status, 404);
  f.denyFavorite(17);
  assert.equal((await f.call('/reader-api/v1/favorites/17', { headers: reader.headers })).status, 404, 'a withdrawn article has no favorite status');
  assert.deepEqual((await (await f.call('/reader-api/v1/favorites', { headers: reader.headers })).json()).items, [],
    'a withdrawn article is purged before a private list can reveal its old title or path');
  assert.deepEqual(await (await f.call('/reader-api/v1/favorites/17', { method: 'DELETE', headers: reader.headers })).json(), { postId: 17, saved: false });
});

const favoritesUrl = '/reader-api/v1/favorites';

async function savedArticles(t, count) {
  const f = fixture(t);
  const { headers, sessionId } = await f.reader('owner');
  const saved = [];
  for (let postId = 1; postId <= count; postId++) {
    f.allowFavorite(postId);
    const response = await f.call(favoritesUrl + '/' + postId, { method: 'PUT', headers });
    assert.equal(response.status, 201);
    saved.unshift((await response.json()).favorite);
  }
  const list = async (cursor, readerHeaders = headers) => {
    const response = await f.call(favoritesUrl + (cursor ? '?cursor=' + encodeURIComponent(cursor) : ''), {
      headers: { ...readerHeaders, 'x-reader-favorites-cursor': 'v1' },
    });
    assert.match(response.headers.get('cache-control'), /private, no-store/);
    return response;
  };
  return { ...f, headers, sessionId, saved, list };
}

test('cached account pages receive a UUID and only links they can render, without deleting newer links', async t => {
  const f = await savedArticles(t, 23);
  f.denyFavorite(f.saved[19].postId);
  const { headers } = f;
  const first = await (await f.call(favoritesUrl, { headers })).json();
  assert.equal(first.nextCursor, f.saved[18].id);
  assert.equal(first.items.length, 19);
  const second = await f.call(favoritesUrl + '?cursor=' + first.nextCursor, { headers });
  assert.match(f.saved.at(-1).path, /%/);
  assert.deepEqual(await second.json(), { items: f.saved.slice(20, -1), nextCursor: null });
  const modern = await f.list(first.nextCursor);
  assert.deepEqual(await modern.json(), { items: f.saved.slice(20), nextCursor: null });
});

test('a stale tab cannot read another account or expire its valid cookie', async t => {
  const f = await savedArticles(t, 2);
  const a = await f.reader('previous-owner');
  const b = await f.reader('owner');
  const batches = [];
  f.onFavorites(ids => batches.push(ids));
  for (const [stale, current] of [[a, b], [b, a]]) {
    const headers = { ...current.headers, 'x-reader-profile': stale.me.profile.id };
    for (const url of [favoritesUrl, favoritesUrl + '?cursor=' + f.saved[0].id,
      '/reader-api/v1/community/activity', '/reader-api/v1/community/me']) {
      const conflict = await f.call(url, { headers });
      assert.equal(conflict.headers.get('x-reader-profile'), null);
      assert.equal(conflict.headers.get('set-cookie'), null, 'the current session must remain signed in');
      assert.equal(conflict.status, 409);
      assert.deepEqual(await conflict.json(), { error: 'profile_changed' });
      const session = await f.call('/reader-api/v1/bootstrap', { headers: current.headers });
      assert.equal((await session.json()).profile.id, current.me.profile.id);
    }
  }
  assert.deepEqual(batches, []);
  const same = await f.list(null, { ...b.headers, 'x-reader-profile': b.me.profile.id });
  assert.deepEqual(await same.json(), { items: f.saved, nextCursor: null });
  assert.equal(same.headers.get('x-reader-profile'), b.me.profile.id);
});

test('only an authenticated matching account receives confirmation on a private read', async t => {
  const f = await savedArticles(t, 1);
  const { headers, me } = await f.reader('owner');
  const expected = { ...headers, 'x-reader-profile': me.profile.id };
  for (const path of [favoritesUrl, '/reader-api/v1/community/activity', '/reader-api/v1/community/me']) {
    const result = await f.call(path, { headers: expected });
    assert.equal(result.status, 200, path);
    assert.equal(result.headers.get('x-reader-profile'), me.profile.id, path);
    assert.match(result.headers.get('cache-control'), /private, no-store/);
    const old = await f.call(path, { headers });
    assert.equal(old.headers.get('x-reader-profile'), null, 'legacy responses stay unchanged');
    const guest = await f.call(path, { headers: { 'x-reader-profile': me.profile.id } });
    assert.equal(guest.headers.get('x-reader-profile'), null, 'a guest cannot manufacture a confirmation');
  }
  const cursor = await f.list('not-a-cursor', expected);
  assert.equal(cursor.status, 400);
  assert.equal(cursor.headers.get('x-reader-profile'), me.profile.id);
  assert.deepEqual(await cursor.json(), { error: 'invalid_cursor' });
});

for (const scenario of ['removed after reading', 'withdrawn by WordPress', 'first 20 withdrawn']) {
  test('favorites still reach article 21 with the page boundary ' + scenario, async t => {
    const f = await savedArticles(t, 21);
    const boundary = f.saved[19];
    if (scenario === 'withdrawn by WordPress') f.denyFavorite(boundary.postId);
    if (scenario === 'first 20 withdrawn') f.saved.slice(0, 20).forEach(item => f.denyFavorite(item.postId));
    const first = await (await f.list()).json();
    if (scenario === 'first 20 withdrawn') {
      assert.deepEqual(first, { items: f.saved.slice(20), nextCursor: null });
      return;
    }
    assert.deepEqual(first.items, f.saved.slice(0, scenario === 'removed after reading' ? 20 : 19));
    if (scenario === 'removed after reading') {
      assert.equal((await f.call(favoritesUrl + '/' + boundary.postId, { method: 'DELETE', headers: f.headers })).status, 200);
    }
    const second = await f.list(first.nextCursor);
    assert.equal(second.status, 200);
    assert.deepEqual(await second.json(), { items: f.saved.slice(20), nextCursor: null });
    assert.equal((await f.list(first.nextCursor, {})).status, 401);
    const foreign = await f.reader('other-reader');
    assert.equal((await f.list(first.nextCursor, foreign.headers)).status, 400);
  });
}

test('favorites bound editorial work and never expose withdrawn rows in an empty page', async t => {
  const f = await savedArticles(t, 41);
  f.saved.slice(0, 40).forEach(item => f.denyFavorite(item.postId));
  const batches = [];
  f.onFavorites(ids => batches.push(ids.length));
  const first = await (await f.list()).json();
  assert.deepEqual(batches, [20, 20]);
  assert.deepEqual(first.items, []);
  assert.ok(first.nextCursor && first.nextCursor.length <= 256);
  for (const item of f.saved) assert.ok(!first.nextCursor.includes(item.id));
  assert.deepEqual(await (await f.list(first.nextCursor)).json(), { items: f.saved.slice(40), nextCursor: null });
  assert.deepEqual(batches, [20, 20, 1]);
});

test('favorites recheck the session after each editorial batch and before purging', async t => {
  const f = await savedArticles(t, 21);
  f.saved.forEach(item => f.denyFavorite(item.postId));
  f.onFavorites(ids => { if (ids.includes(1)) f.revoke(f.sessionId); });
  const rejected = await f.list();
  assert.equal(rejected.status, 401);
  assert.match(rejected.headers.get('set-cookie'), /__Host-manacost_reader=; Max-Age=0/);
  assert.deepEqual(await rejected.json(), { error: 'not_authenticated' });
  f.onFavorites(null);
  f.allowFavorite(1);
  const fresh = await f.reader('owner');
  assert.deepEqual(await (await f.list(null, fresh.headers)).json(), { items: f.saved.slice(20), nextCursor: null });
});

test('a failed second editorial batch leaks no saved data and can be retried', async t => {
  const f = await savedArticles(t, 21);
  f.saved.slice(0, 20).forEach(item => f.denyFavorite(item.postId));
  f.onFavorites(ids => { if (ids.includes(1)) throw new Error('editorial unavailable'); });
  const response = await f.list();
  assert.equal(response.status, 503);
  assert.deepEqual(await response.json(), { error: 'comments_unavailable' });
  f.onFavorites(null);
  assert.deepEqual(await (await f.list()).json(), { items: f.saved.slice(20), nextCursor: null });
});

test('a stale editorial denial cannot remove a newly saved favorite', async t => {
  const f = await savedArticles(t, 1);
  f.denyFavorite(1);
  let replacement;
  f.onFavorites(async () => {
    f.onFavorites(null);
    f.allowFavorite(1);
    const url = favoritesUrl + '/1';
    await f.call(url, { method: 'DELETE', headers: f.headers });
    replacement = (await (await f.call(url, { method: 'PUT', headers: f.headers })).json()).favorite;
  });
  assert.deepEqual(await (await f.list()).json(), { items: [], nextCursor: null });
  assert.notEqual(replacement.id, f.saved[0].id);
  assert.deepEqual(await (await f.list()).json(), { items: [replacement], nextCursor: null });
});
