// The same pages on a site hidden from search engines, as on staging: every view keeps noindex, nofollow and
// no sitemap is served. Saves the HTML for the port audit with the staging policy.
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/archetypes/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
mkdirSync('.artifacts/archetypes/html', { recursive: true });
const pages = [['standard', '/archetypes/'], ['wild', '/archetypes/wild/'], ['detail', `/archetypes/${fixture.top.slug}/`], ['slice', '/archetypes/?rank=legend&class=druid']];
for (const [name, path] of pages) {
	const answer = await fetch(base + path, { redirect: 'manual' });
	assert.equal(answer.status, 200, path);
	const html = await answer.text();
	const robots = [...html.matchAll(/<meta name=['"]robots['"] content=['"]([^'"]*)['"]/g)].map(m => m[1]).join(',');
	assert.ok(robots.includes('noindex') && robots.includes('nofollow') && !/(^|,\s*)follow/.test(robots), `${path} keeps noindex, nofollow: ${robots}`);
	writeFileSync(`.artifacts/archetypes/html/hidden-${name}.html`, html);
}
const sitemap = await fetch(`${base}/sitemap-archetypes.xml`, { redirect: 'manual' });
assert.notEqual(sitemap.status, 200, 'No archetype sitemap on a hidden site');
console.log('archetypes hidden site: PASS');
