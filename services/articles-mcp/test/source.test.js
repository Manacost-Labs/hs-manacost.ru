import test from 'node:test';
import assert from 'node:assert/strict';
import { WordPressSource } from '../source.js';
import { ArticleStore } from '../store.js';
import { syncArticles } from '../sync.js';
import { ArticleLibrary } from '../library.js';

const origin = 'https://hs-manacost.ru';
const post = { id: 1, modified_gmt: '2026-09-29T00:00:00', title: { rendered: 'Гайд' }, link: `${origin}/guide/`, content: { protected: false, rendered: '<p>Полный текст</p>' }, categories: [] };
const response = (body, total = 1) => new Response(JSON.stringify(body), { headers: { 'Content-Type': 'application/json', 'X-WP-Total': String(total) } });

test('real source parser preserves full body; validation reads never render article content', async () => {
  const calls = [];
  const source = new WordPressSource(origin, { pauseMs: 0, transport: async (url, init) => { calls.push([url, init]); return response([post]); } });
  const store = new ArticleStore(':memory:', origin);
  await syncArticles(store, source);
  assert.equal(store.get('1').text, 'Полный текст');
  await source.visible([1]); assert.equal(calls.at(-1)[0].searchParams.get('_fields'), 'id,modified_gmt,content.protected');
  assert.ok(calls.every(([url, init]) => url.origin === origin && init.redirect === 'error' && init.signal)); store.close();
});

test('fails closed on malformed, denied, throttled and unavailable upstream responses', async () => {
  for (const status of [401, 403, 429, 500]) {
    const source = new WordPressSource(origin, { transport: async () => new Response('failure', { status }) });
    await assert.rejects(source.visible([1]), new RegExp(`source_http_${status}`));
  }
  const source = new WordPressSource(origin, { transport: async () => response([{ id: 1 }]) });
  await assert.rejects(source.visible([1]));
  await assert.rejects(new WordPressSource(origin, { transport: async () => { throw new Error('timeout'); } }).visible([1]), /timeout/);
});

test('a changing or duplicate catalog is rejected before reconciliation', async () => {
  const source = new WordPressSource(origin, { pauseMs: 0, transport: async () => response([post, post], 2) });
  await assert.rejects(source.catalog(), /incomplete_scan/);
  assert.throws(() => new WordPressSource('https://evil.example'), /invalid_source_origin/);
  assert.throws(() => new WordPressSource(origin, { authorization: 'fixture' }), /staging_only/);
});

test('an inconsistent HTTP 200 document batch cannot replace the last searchable snapshot', async t => {
  const store = new ArticleStore(':memory:', origin);
  t.after(() => store.close());
  const second = { ...post, id: 2, link: origin + '/second/' };
  const catalog = [post, second];
  let batch = () => response(catalog, 2);
  const source = new WordPressSource(origin, { pauseMs: 0, transport: async url =>
    url.searchParams.get('_fields').includes('content.rendered') ? batch() : response(catalog, 2) });
  await syncArticles(store, source);
  const lastSync = store.lastSync();
  const changed = { ...post, title: { rendered: 'Обновление' } };
  for (const [body, total] of [
    [[], 0], [[changed], 1], [[changed, changed], 2], [[changed, { ...second, id: 3 }], 2],
    [[changed, second], 3], [[changed, second], ''], [[changed, second, { ...second, id: 3 }], 3],
  ]) {
    batch = () => response(body, total);
    await assert.rejects(syncArticles(store, source, { full: true }), /source_incomplete_documents/);
    assert.equal(store.lastSync(), lastSync);
    assert.deepEqual(store.search('гайд').map(item => item.id), ['1', '2']);
    assert.equal(store.get('1').title, 'Гайд');
  }
  // An article withdrawn between scans is still hidden by the live visibility check.
  const library = new ArticleLibrary(store, source);
  catalog.pop();
  await assert.rejects(library.fetch('2'), /article_not_found/);
  catalog.push(second);
  batch = () => response([second, changed], 2);
  assert.deepEqual(await syncArticles(store, source, { full: true }), { articles: 2, updated: 2 });
  assert.equal((await library.fetch('1')).title, 'Обновление');
});

test('an empty total header is not a confirmation that the catalog has been emptied', async () => {
  const source = new WordPressSource(origin, { transport: async () => response([], '') });
  await assert.rejects(source.catalog(), /source_invalid_total/);
});

test('retries changed versions on the next scan and withdraws explicitly protected bodies', async t => {
  const store = new ArticleStore(':memory:', origin);
  t.after(() => store.close());
  let document = post;
  const source = new WordPressSource(origin, { pauseMs: 0, transport: async url =>
    response([url.searchParams.has('include') ? document : post]) });
  await syncArticles(store, source);
  document = { ...post, modified_gmt: '2026-09-30T00:00:00' };
  await assert.rejects(syncArticles(store, source, { full: true }), /source_changed_during_scan/);
  assert.equal(store.get('1').modified, post.modified_gmt);
  document.content = { protected: true };
  assert.deepEqual(await syncArticles(store, source, { full: true }), { articles: 0, updated: 0 });
  assert.deepEqual(store.search('гайд'), []);
});
