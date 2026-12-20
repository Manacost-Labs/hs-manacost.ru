import assert from 'node:assert/strict';
import { Client, InMemoryTransport } from '@modelcontextprotocol/client';
import { WordPressSource } from './source.js';
import { ArticleStore } from './store.js';
import { ArticleLibrary } from './library.js';
import { createMcpServer } from './mcp.js';
import { syncArticles } from './sync.js';

// Exercise the full WordPress adapter, store and official MCP client without a network or credentials.
const origin = 'https://hs-manacost.ru';
const post = { id: 1, modified_gmt: '2026-09-29T00:00:00', link: origin + '/demo/',
  title: { rendered: 'Пробный материал' }, content: { protected: false, rendered: '<p>Текст статьи</p>' }, categories: [2] };
const source = new WordPressSource(origin, { pauseMs: 0, transport: async (url, opts) => {
  assert.equal(url.origin, origin);
  assert.equal(opts.headers.Authorization, undefined);
  assert.equal(opts.redirect, 'error');
  const posts = url.pathname === '/wp-json/wp/v2/posts';
  if (posts) assert.equal(url.searchParams.get('status'), 'publish');
  else assert.equal(url.pathname, '/wp-json/wp/v2/categories');
  return Response.json(posts ? [post] : [{id: 2, name: 'Материалы', slug: 'articles'}], {headers: {'x-wp-total': '1'}});
} });
const store = new ArticleStore(':memory:', origin);
const server = createMcpServer(new ArticleLibrary(store, source));
const client = new Client({ name: 'manacost-ci-probe', version: '1' });
try {
  const stats = await syncArticles(store, source);
  const [clientTransport, serverTransport] = InMemoryTransport.createLinkedPair();
  await server.connect(serverTransport); await client.connect(clientTransport);
  assert.equal((await client.listTools()).tools.length, 4);
  const times = []; let bytes;
  for (let i = 0; i < 5; i++) {
    const start = performance.now();
    const result = await client.callTool({ name: 'fetch', arguments: { id: String(post.id) } });
    assert.ok(!result.isError); const article = JSON.parse(result.content[0].text);
    assert.equal(article.text, "Текст статьи"); assert.equal(new URL(article.url).origin, origin);
    bytes = Buffer.byteLength(article.text); times.push(Math.round(performance.now() - start));
  }
  const title = store.get(String(post.id)).title.match(/[\p{L}\p{N}]{3,}/u)?.[0];
  assert.ok(title);
  const search = await client.callTool({ name: 'search', arguments: { query: title } });
  assert.ok(JSON.parse(search.content[0].text).results.length > 0);
  const categories = await client.callTool({ name: 'list_categories', arguments: {} }); assert.ok(!categories.isError);
  console.log(JSON.stringify({ ...stats, fetch_ms: times, article_bytes: bytes, source: 'fixture', tools: 4 }));
} finally { await client.close(); await server.close(); store.close(); }
