import assert from 'node:assert/strict';
import { DatabaseSync } from 'node:sqlite';
import { ReaderArticleFavorites } from '../../services/reader/article-favorites.js';
import paths from '../../services/reader/test/article-paths.json' with { type: 'json' };

// Use the service's real ordering and cursors. Only the HTTP boundary is synthetic.
export async function testFavoritePages({ page, ready, profileId, assertFits }) {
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
  let switched = false;
  const handler = async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.method() === 'DELETE') {
      if (pendingRemoval) {
        await pendingRemoval.promise;
        return route.fulfill({ status: 503, json: { error: 'unavailable' } });
      }
      return route.fulfill({ json: store.remove(subject, profileId, Number(url.pathname.split('/').at(-1))) });
    }
    assert.equal(request.headers()['x-reader-favorites-cursor'], 'v1');
    reads.push(request.headers()['x-reader-favorites-profile']);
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
    if (!cursor) return route.fulfill({ json: {
      items: empty ? [] : first.items,
      nextCursor: legacy ? first.items.at(-1).id : first.nextCursor,
    } });
    if (failOnce) {
      failOnce = false;
      return route.fulfill({ status: 503, json: { error: 'unavailable' } });
    }
    try { return await route.fulfill({ json: store.list(subject, profileId, { cursor }) }); }
    catch { return route.fulfill({ status: 400, json: { error: 'invalid_cursor' } }); }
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
    const removed = page.getByRole('button', { name: 'Убрать «Закладка 2» из избранного' });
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
    await Promise.all([page.waitForRequest('**/reader-api/v1/favorites/21'),
      page.getByRole('button', { name: 'Убрать «Закладка 21» из избранного' }).click()]);
    await more.click();
    await last.waitFor({ timeout: 3000 });
    pendingRemoval.resolve();
    await status.filter({ hasText: 'Не удалось убрать статью' }).waitFor();
    assert.equal(await links.count(), 20, 'a failed removal restores its own row without losing a later page');
    assert.equal(await last.isVisible(), true);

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
  } finally {
    pendingRemoval?.resolve();
    await page.unroute(pattern, handler);
    await page.setViewportSize({ width: 1440, height: 900 });
    db.close();
  }
}
