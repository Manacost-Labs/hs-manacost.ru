import assert from 'node:assert/strict';
import { DatabaseSync } from 'node:sqlite';
import { ReaderArticleFavorites } from '../../services/reader/article-favorites.js';
import paths from '../../services/reader/test/article-paths.json' with { type: 'json' };

// Use the service's real ordering and cursors. Only the HTTP boundary is synthetic.
export async function testFavoritePages({ page, ready, profileId, assertFits, partialResponse }) {
  const db = new DatabaseSync(':memory:');
  let now = 1700000000000;
  const store = new ReaderArticleFavorites({ db, issuer: 'fixture', now: () => ++now });
  const subject = 'fixture-reader';
  for (let postId = 1; postId <= 21; postId++) {
    store.save(subject, profileId, { postId, title: 'Закладка ' + postId, path: postId === 1 ? paths.allowed[0] : '/guide-' + postId + '/' });
  }
  let first = store.list(subject, profileId);
  const pattern = '**/reader-api/v1/favorites**';
  const more = page.locator('[data-reader-favorites-more]');
  const status = page.locator('[data-reader-favorites-status]');
  const links = page.locator('[data-reader-favorites-list] a');
  const last = page.getByRole('link', { name: 'Закладка 1', exact: true });
  let empty = false, legacy = false, failOnce = false, pendingRemoval, pendingRetry;
  const reads = [];
  const accountReads = [];
  const trackProfile = request => {
    if (/\/reader-api\/v1\/community\/(me|activity)$/.test(request.url())) {
      accountReads.push(request.headers()['x-reader-profile']);
    }
  };
  page.on('request', trackProfile);
  let switched = false;
  const headers = { 'X-Reader-Profile': profileId };
  const handler = async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.method() === 'DELETE') {
      if (pendingRemoval) {
        await pendingRemoval.promise;
        if (pendingRemoval.status) return route.fulfill({ status: pendingRemoval.status, json: { error: 'unavailable' } });
      }
      return route.fulfill({ json: store.remove(subject, profileId, Number(url.pathname.split('/').at(-1))) });
    }
    assert.equal(request.headers()['x-reader-favorites-cursor'], 'v1');
    reads.push(request.headers()['x-reader-profile']);
    if (switched) {
      return route.fulfill({ json: { items: [{ ...first.items[0], title: 'Чужая закладка' }], nextCursor: null } });
    }
    const cursor = url.searchParams.get('cursor');
    if (!cursor && pendingRetry) {
      const waiting = pendingRetry;
      pendingRetry = null;
      waiting.started?.resolve();
      await waiting.promise;
    }
    if (!cursor) return route.fulfill({ headers, json: {
      items: empty ? [] : first.items,
      nextCursor: legacy ? first.items.at(-1).id : first.nextCursor,
    } });
    if (failOnce) {
      failOnce = false;
      return route.fulfill({ status: 503, json: { error: 'unavailable' } });
    }
    try { return await route.fulfill({ headers, json: store.list(subject, profileId, { cursor }) }); }
    catch { return route.fulfill({ status: 400, headers, json: { error: 'invalid_cursor' } }); }
  };
  await page.route(pattern, handler);
  const open = async () => {
    await ready();
    await page.locator('[data-reader-favorites-sentinel]').scrollIntoViewIfNeeded();
    await more.waitFor();
    assert.equal(await more.textContent(), 'Показать ещё');
  };
  try {
    await open();
    const removed = page.getByRole('button', { name: 'Убрать «Закладка 2» из закладок' });
    await Promise.all([page.waitForResponse('**/reader-api/v1/favorites/2'), removed.click()]);
    failOnce = true;
    await more.press('Enter');
    await more.getByText('Повторить').waitFor();
    assert.equal(await links.count(), 19, 'a failed page keeps previous rows');
    await more.click();
    await last.waitFor({ timeout: 3000 });
    assert.equal(await last.getAttribute('href'), paths.allowed[0]);
    assert.equal(await removed.count(), 0);
    assert.equal(await links.count(), 20);
    assert.equal(await more.isHidden(), true);

    first = store.list(subject, profileId, { limit: 19 });
    await open();
    pendingRemoval = Promise.withResolvers();
    pendingRemoval.status = 503;
    await Promise.all([page.waitForRequest('**/reader-api/v1/favorites/21'),
      page.getByRole('button', { name: 'Убрать «Закладка 21» из закладок' }).click()]);
    // Let the last page arrive first, the DELETE fail second, and its decorative cover arrive last.
    const cover = Promise.withResolvers();
    const artwork = '/wp-content/mu-plugins/hs-manacost-reader/art/hp-flame-72.webp';
    const cardURL = url => url.pathname === '/wp-json/manacost-reader/v1/cards' && url.searchParams.get('ids') === '1';
    const delayedCard = async route => {
      await cover.promise;
      const image = new URL(artwork, route.request().url()).href;
      await route.fulfill({ json: { items: [{ postId: 1, image, section: 'Новости' }] } });
    };
    await page.route(cardURL, delayedCard);
    try {
      await more.click();
      await last.waitFor({ timeout: 3000 });
      pendingRemoval.resolve();
      await status.filter({ hasText: 'Не удалось убрать статью' }).waitFor({ timeout: 3000 });
      assert.equal(await links.count(), 20, 'a failed removal restores its own row without losing a later page');
      assert.equal(await last.isVisible(), true);
      await last.focus();
      cover.resolve();
      await last.locator(`img[src$="${artwork}"]`).waitFor({ state: 'attached', timeout: 3000 });
      assert.equal(new URL(await last.locator('img').getAttribute('src')).pathname, artwork);
      assert.match(await status.textContent(), /Не удалось убрать статью/, 'cover metadata must not clear a removal error');
      assert.ok(await last.evaluate(link => document.activeElement === link), 'the focused bookmark survives a late cover');
    } finally {
      cover.resolve();
      await page.unroute(cardURL, delayedCard);
    }

    await page.setViewportSize({ width: 320, height: 900 });
    empty = true;
    for (legacy of [false, true]) {
      await open();
      assert.doesNotMatch(await status.textContent(), /Пока пусто/, 'a hidden page can still have later bookmarks');
      await assertFits();
      await more.click();
      await last.waitFor({ timeout: 3000 });
      assert.equal(await links.count(), 1);
      assert.equal(await more.isHidden(), true);
    }

    // A cached UUID cannot be resumed after its bookmark disappears. Retry from the top.
    empty = false;
    legacy = true;
    const cached = first;
    await open();
    store.remove(subject, profileId, first.items.at(-1).postId);
    await more.click();
    await more.getByText('Повторить').waitFor();
    first = store.list(subject, profileId);
    legacy = false;
    // Refocusing while retrying from the top supersedes that response.
    const retry = Promise.withResolvers();
    pendingRetry = retry;
    try {
      await Promise.all([page.waitForRequest('**/reader-api/v1/favorites'), more.click()]);
      await Promise.all([
        page.waitForResponse('**/reader-api/v1/{me,bootstrap}'),
        page.evaluate(() => window.dispatchEvent(new Event('focus'))),
      ]);
    } finally {
      retry.resolve();
    }
    await last.waitFor({ timeout: 3000 });
    assert.deepEqual(await links.allTextContents(), first.items.map(item => item.title));
    assert.equal(await more.isHidden(), true);

    // Reverse the response order. On focus the browser now has another session's cookie.
    first = cached;
    legacy = true;
    await open();
    await more.click();
    await more.getByText('Повторить').waitFor();
    first = store.list(subject, profileId);
    legacy = false;
    const restarted = Promise.withResolvers();
    const started = Promise.withResolvers();
    pendingRetry = { ...restarted, started };
    const bootstrap = '**/reader-api/v1/{me,bootstrap}';
    const refresh = Promise.withResolvers();
    const failRefresh = async route => {
      await refresh.promise;
      await route.fulfill({ status: 503, json: { error: 'unavailable' } });
    };
    await page.route(bootstrap, failRefresh);
    try {
      await Promise.all([page.waitForRequest('**/reader-api/v1/favorites'), more.click()]);
      await started.promise;
      const before = reads.length;
      switched = true;
      await Promise.all([page.waitForRequest(bootstrap), page.evaluate(() => window.dispatchEvent(new Event('focus')))]);
      const oldResponse = page.waitForResponse('**/reader-api/v1/favorites');
      restarted.resolve();
      await (await oldResponse).finished();
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      refresh.resolve();
      await page.locator('[data-reader-refresh-session]').waitFor();
      assert.equal(reads.length, before, 'a pending or unavailable identity must not trigger a retry');
      assert.equal(await page.getByText('Чужая закладка').count(), 0);
    } finally {
      switched = false;
      restarted.resolve();
      refresh.resolve();
      await page.unroute(bootstrap, failRefresh);
    }
    await page.locator('[data-reader-refresh-session]').click();
    await last.waitFor({ timeout: 3000 });
    assert.deepEqual(await links.allTextContents(), first.items.map(item => item.title));
    assert.ok(reads.every(owner => owner === profileId), 'each read is tied to the last verified profile');

    // A revoked session can fail a DELETE on either side of a failed focus check.
    // Do not display the old row again until the server confirms the list owner.
    for (const [failure, deleteFirst] of [[401, true], [401, false], [503, true], [403, false]]) {
      first = store.list(subject, profileId, { limit: 10 });
      await open();
      const item = first.items[0];
      const row = page.getByRole('link', { name: item.title, exact: true });
      const url = '**/reader-api/v1/favorites/' + item.postId;
      pendingRemoval = { ...Promise.withResolvers(), status: failure };
      const check = Promise.withResolvers();
      const outage = async route => {
        await check.promise;
        await route.fulfill({ status: 503, json: { error: 'unavailable' } });
      };
      const retrySession = page.locator('[data-reader-refresh-session]');
      const bio = page.locator('[data-reader-bio]');
      const draft = 'Черновик во время проверки входа';
      await page.route(bootstrap, outage);
      try {
        await Promise.all([page.waitForRequest(url),
          page.getByRole('button', { name: 'Убрать «' + item.title + '» из закладок' }).click()]);
        assert.equal(await row.count(), 0);
        await page.locator('[data-reader-open-editor]').click();
        await bio.fill(draft);
        await page.getByRole('tab', { name: /Закладки/ }).click();
        await Promise.all([page.waitForRequest(bootstrap), page.evaluate(() => window.dispatchEvent(new Event('focus')))]);
        const before = reads.length;
        const rejectRemoval = async () => {
          const response = page.waitForResponse(url);
          pendingRemoval.resolve();
          await (await response).finished();
          await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
          assert.equal(await row.count(), 0, 'a stale DELETE failure cannot reinsert a private row');
        };
        if (deleteFirst) await rejectRemoval();
        check.resolve();
        await retrySession.waitFor();
        if (!deleteFirst) await rejectRemoval();
        assert.equal(await links.count(), 0, 'the unconfirmed session cannot keep private rows');
        assert.equal(await page.locator('[data-reader-count="favorites"]').textContent(), '');
        assert.equal(reads.length, before);
        assert.equal(await bio.inputValue(), draft);
      } finally {
        check.resolve();
        pendingRemoval.resolve();
        await page.unroute(bootstrap, outage);
      }
      first.items[0] = { ...item, title: 'Проверенная закладка' };
      await retrySession.click();
      await page.locator('[data-reader-favorites-sentinel]').scrollIntoViewIfNeeded();
      await page.getByRole('link', { name: 'Проверенная закладка', exact: true }).waitFor({ timeout: 3000 });
      assert.equal(await row.count(), 0);
      assert.equal(await bio.inputValue(), draft);
    }

    // A failed DELETE across a focus check must restart with a fresh first page.
    for (const overlap of ['in-flight page', 'pending focus', 'retry first page']) {
      first = store.list(subject, profileId, { limit: 10 });
      await open();
      const item = first.items[0];
      const url = '**/reader-api/v1/favorites/' + item.postId;
      pendingRemoval = { ...Promise.withResolvers(), status: 503 };
      const resume = Promise.withResolvers();
      const pages = [];
      const holdCheck = async route => { await resume.promise; await route.fallback(); };
      const intercept = async route => {
        if (route.request().method() !== 'GET') return route.fallback();
        const next = new URL(route.request().url()).searchParams.has('cursor');
        pages.push(next ? 'more' : 'first');
        if (next && overlap === 'in-flight page') {
          await resume.promise;
        }
        if (overlap === 'retry first page' && pages.length === 1) return route.fulfill({ status: 503 });
        await route.fallback();
      };
      const settled = () => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      if (overlap === 'pending focus') await page.route(bootstrap, holdCheck);
      await page.route(pattern, intercept);
      try {
        await Promise.all([page.waitForRequest(url),
          page.getByRole('button', { name: 'Убрать «' + item.title + '» из закладок' }).click()]);
        const pending = overlap === 'pending focus';
        await Promise.all([pending ? page.waitForRequest(bootstrap) : page.waitForResponse(bootstrap),
          page.evaluate(() => window.dispatchEvent(new Event('focus')))]);
        if (!pending) await settled();
        if (overlap === 'in-flight page') {
          await Promise.all([page.waitForRequest('**/reader-api/v1/favorites?cursor=*', { timeout: 3000 }), more.click()]);
        }
        first.items[0] = { ...item, title: 'Свежая закладка' };
        const failed = page.waitForResponse(url);
        pendingRemoval.resolve();
        await (await failed).finished();
        await settled();
        if (overlap === 'pending focus') {
          await more.click();
          assert.deepEqual(pages, [], 'no private reads while the session is unconfirmed');
        }
        resume.resolve();
        if (overlap === 'retry first page') {
          await more.getByText('Повторить').waitFor({ timeout: 3000 });
          await more.click();
        }
        await page.getByRole('link', { name: 'Свежая закладка', exact: true }).waitFor({ timeout: 3000 });
        const expected = overlap === 'in-flight page' ? ['more', 'first'] : overlap === 'pending focus' ? ['first'] : ['first', 'first'];
        assert.deepEqual(pages, expected, overlap);
        assert.deepEqual(await links.allTextContents(), first.items.map(value => value.title));
        await more.click();
        await last.waitFor({ timeout: 3000 });
        assert.equal(await links.count(), store.list(subject, profileId).items.length);
      } finally {
        pendingRemoval.resolve();
        resume.resolve();
        if (overlap === 'pending focus') await page.unroute(bootstrap, holdCheck);
        await page.unroute(pattern, intercept);
      }
    }

    // A replacement GET may still contain the item the reader has just removed.
    for (const [postId, deleteFirst] of [[21, true], [20, false]]) {
      first = cached;
      legacy = true;
      await open();
      await more.click();
      await more.getByText('Повторить').waitFor();
      first = store.list(subject, profileId);
      legacy = false;
      const read = Promise.withResolvers(), remove = Promise.withResolvers();
      pendingRetry = read;
      pendingRemoval = remove;
      const deleteUrl = '**/reader-api/v1/favorites/' + postId;
      const title = 'Закладка ' + postId;
      try {
        await Promise.all([page.waitForRequest('**/reader-api/v1/favorites'), more.click()]);
        await Promise.all([page.waitForRequest(deleteUrl),
          page.getByRole('button', { name: 'Убрать «' + title + '» из закладок' }).click()]);
        const completeRemoval = async () => {
          const response = page.waitForResponse(deleteUrl);
          remove.resolve();
          assert.equal((await response).status(), 200);
        };
        if (deleteFirst) await completeRemoval();
        read.resolve();
        await last.waitFor({ timeout: 3000 });
        if (!deleteFirst) await completeRemoval();
        assert.equal(await page.getByRole('link', { name: title, exact: true }).count(), 0);
        assert.deepEqual(await links.allTextContents(), store.list(subject, profileId).items.map(item => item.title));
      } finally {
        read.resolve();
        remove.resolve();
      }
    }

    // The cookie now belongs to a different profile. Clear the old rows and counters before bootstrap.
    first = cached;
    legacy = true;
    await open();
    first = store.list(subject, profileId);
    legacy = false;
    // A changed session invalidates the displayed list as soon as the status arrives.
    const changed = route => partialResponse(route, 409);
    const resume = Promise.withResolvers();
    const holdBootstrap = async route => { await resume.promise; await route.fallback(); };
    await page.route(pattern, changed, { times: 1 });
    await page.route(bootstrap, holdBootstrap);
    try {
      await Promise.all([page.waitForRequest(bootstrap, { timeout: 3000 }), more.click()]);
      assert.equal(await links.count(), 0);
      assert.equal(await page.locator('[data-reader-count="favorites"]').textContent(), '');
      assert.equal(await page.locator('[data-reader-count="favorites"]').textContent(), '');
    } finally {
      resume.resolve();
      await page.unroute(bootstrap, holdBootstrap);
      await page.unroute(pattern, changed);
    }
    await page.locator('[data-reader-favorites-sentinel]').scrollIntoViewIfNeeded();
    await last.waitFor({ timeout: 3000 });
    assert.ok(accountReads.length > 0 && accountReads.every(owner => owner === profileId));

    // Repeated conflicts must stop instead of starting an automatic refresh loop.
    let conflicts = 0;
    const changeAgain = route => {
      conflicts++;
      return conflicts === 1 ? route.fulfill({ status: 409, json: { error: 'profile_changed' } }) : changed(route);
    };
    const permissions = '**/reader-api/v1/community/me';
    await page.route(permissions, changeAgain);
    try {
      await ready();
      await page.getByText('Аккаунт изменился. Обновите вход.').waitFor({ timeout: 5000 });
      assert.equal(conflicts, 2);
      assert.equal(await links.count(), 0);
    } finally {
      await page.unroute(permissions, changeAgain);
    }
    await page.locator('[data-reader-actions]').getByRole('button', { name: 'Повторить' }).click();
    await page.locator('[data-reader-favorites-sentinel]').scrollIntoViewIfNeeded();
    await last.waitFor({ timeout: 3000 });

    // A cached tab can outlive an API rollback. A legacy server ignores the
    // expected profile and may return another account's otherwise valid page.
    const reload = page.getByRole('button', { name: 'Обновить страницу', exact: true });
    const foreign = { items: [{ ...cached.items[0], title: 'Чужая закладка' }], nextCursor: null };
    for (const reply of [
      { json: foreign },
      { headers: { 'X-Reader-Profile': '223e4567-e89b-42d3-a456-426614174001' }, json: foreign },
    ]) {
      first = cached;
      legacy = true;
      await open();
      await more.click();
      await more.getByText('Повторить').waitFor();
      const oldReader = route => route.fulfill(reply);
      await page.route(pattern, oldReader, { times: 1 });
      try {
        await Promise.all([page.waitForResponse('**/reader-api/v1/favorites'), more.click()]);
        await page.waitForFunction(() => document.body.textContent.includes('Чужая закладка')
          || document.querySelector('[data-reader-actions]').textContent.includes('Обновить страницу'));
        assert.equal(await page.getByText('Чужая закладка').count(), 0, 'unconfirmed pages stay private');
        assert.equal(await links.count(), 0);
        assert.equal(await reload.isVisible(), true);
      } finally {
        await page.unroute(pattern, oldReader);
      }
    }
    for (const code of ['invalid_cursor', 'invalid_input']) {
      legacy = code === 'invalid_cursor';
      await open();
      const oldReader = route => route.fulfill({ status: 400, json: { error: code } });
      await page.route(pattern, oldReader, { times: 1 });
      try {
        await more.click();
        await reload.waitFor({ timeout: 3000 });
        assert.equal(await links.count(), 0);
        assert.equal(await more.isVisible(), false, 'a rollback cannot loop over an unsupported cursor');
      } finally {
        await page.unroute(pattern, oldReader);
      }
    }
    const activity = '**/reader-api/v1/community/activity';
    const releaseActivity = Promise.withResolvers();
    const expired = async route => {
      await releaseActivity.promise;
      await partialResponse(route, 401);
    };
    await page.route(activity, expired);
    try {
      const pending = page.waitForRequest(activity, { timeout: 5000 });
      await open();
      await pending;
      const done = page.waitForResponse(activity);
      releaseActivity.resolve();
      await done;
      await page.getByText('Сессия завершена. Войдите через HearthPulse снова.').waitFor({ timeout: 3000 });
      assert.equal(await links.count(), 0, '401 on activity clears prior bookmarks');
    } finally {
      releaseActivity.resolve();
      await page.unroute(activity, expired);
    }
    for (const scenario of ['withdrawn', 'renamed', 'older page']) {
      await concurrentRemovals({ page, ready, profileId, pattern, links, more, permissions, status }, scenario);
    }
    await open();
  } finally {
    page.off('request', trackProfile);
    pendingRemoval?.resolve();
    await page.unroute(pattern, handler);
    await page.setViewportSize({ width: 1440, height: 900 });
    db.close();
  }
}

// A failed optimistic removal can only reveal a row in the latest server list.
async function concurrentRemovals({ page, ready, profileId, pattern, links, more, permissions, status }, scenario) {
  const size = scenario === 'older page' ? 45 : 3;
  const second = size === 45 ? 1 : 2;
  const subject = 'parallel';
  const db = new DatabaseSync(':memory:');
  let now = 1700000000000;
  const store = new ReaderArticleFavorites({ db, issuer: 'parallel', now: () => ++now });
  const gates = new Map([size, second].map(id => [id, Promise.withResolvers()]));
  const row = postId => ({ postId, title: 'Статья ' + postId, path: '/story-' + postId + '/' });
  for (let id = 1; id <= size; ++id) store.save(subject, profileId, row(id));
  const respond = async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.method() === 'DELETE') {
      await gates.get(Number(url.pathname.split('/').at(-1))).promise;
      return route.fulfill({ status: 503, json: { error: 'unavailable' } });
    }
    const cursor = url.searchParams.get('cursor') || null;
    return route.fulfill({ headers: { 'X-Reader-Profile': profileId }, json: store.list(subject, profileId, { cursor }) });
  };
  const title = id => page.getByRole('link', { name: row(id).title, exact: true });
  const endpoint = id => '**/reader-api/v1/favorites/' + id;
  const remove = id => Promise.all([page.waitForRequest(endpoint(id)),
    page.getByRole('button', { name: 'Убрать «' + row(id).title + '» из закладок' }).click()]);
  await page.route(pattern, respond);
  try {
    await ready();
    await page.locator('[data-reader-favorites-sentinel]').scrollIntoViewIfNeeded();
    await title(size).waitFor();
    if (size === 45) {
      await more.click();
      await title(6).waitFor();
      await more.click();
      await title(1).waitFor();
    }
    await remove(size);
    // The role lookup starts only after the account has accepted the session.
    await Promise.all([page.waitForRequest(permissions),
      page.evaluate(() => window.dispatchEvent(new Event('focus')))]);
    await remove(second);
    if (scenario === 'withdrawn') store.remove(subject, profileId, second);
    if (scenario === 'renamed') store.save(subject, profileId, { ...row(second), title: 'Новое название' });
    gates.get(size).resolve();
    await title(size).waitFor({ timeout: 3000 });
    const pending = store.list(subject, profileId).items.filter(item => item.postId !== second);
    assert.deepEqual(await links.allTextContents(), pending.map(item => item.title), 'pending removal remains hidden');
    gates.get(second).resolve();
    await status.filter({ hasText: 'Не удалось убрать статью' }).waitFor({ timeout: 3000 });
    const expected = [];
    let cursor = null;
    do {
      const current = store.list(subject, profileId, { cursor });
      expected.push(...current.items.map(item => item.title));
      assert.deepEqual(await links.allTextContents(), expected, scenario + ' keeps the order of the current list');
      assert.equal(await page.locator('[data-reader-count="favorites"]').textContent(),
        expected.length + (current.nextCursor ? '+' : ''), scenario);
      cursor = current.nextCursor;
      if (cursor) {
        const next = store.list(subject, profileId, { cursor }).items.at(-1);
        await more.click();
        await title(next.postId).waitFor({ timeout: 3000 });
      }
    } while (cursor);
    assert.ok(await more.isHidden());
  } finally {
    for (const gate of gates.values()) gate.resolve();
    await page.unroute(pattern, respond);
    db.close();
  }
}
