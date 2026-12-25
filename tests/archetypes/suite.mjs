// Shared by the browser parts of the archetypes suite: the fixture, the checks, one desktop page and the report.
// Every part is a process with a browser of its own, so history, storage and routes never leak from one to another.
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { basename } from 'node:path';
import assert from 'node:assert/strict';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
export const fixture = JSON.parse(readFileSync('.artifacts/archetypes/fixture.json', 'utf8'));
export const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
export const out = '.artifacts/archetypes';
export const shots = `${out}/screenshots`;
mkdirSync(shots, { recursive: true });
mkdirSync(`${out}/html`, { recursive: true });
export const report = { errors: [], checks: [] };
export const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
export const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
export const head = page => page.evaluate(() => ({
	canonical: [...document.querySelectorAll('link[rel="canonical"]')].map(l => l.href),
	description: document.querySelector('meta[name="description"]')?.content || '',
	robots: [...document.querySelectorAll('meta[name="robots"]')].map(m => m.content).join(','),
	ogTitle: document.querySelector('meta[property="og:title"]')?.content || '',
	ogUrl: [...document.querySelectorAll('meta[property="og:url"]')].map(m => m.content),
	schema: [...document.querySelectorAll('script[type="application/ld+json"]')].map(s => s.textContent).join('\n'),
}));
export const swapsOf = p => p.evaluate(() => Number(document.getElementById('hs-archetypes').getAttribute('data-hs-arch-swaps') || 0));
export const afterSwap = (p, n) => p.waitForFunction(n => Number(document.getElementById('hs-archetypes').getAttribute('data-hs-arch-swaps') || 0) > n, n);
export const rows = page => page.locator('#hs-archetypes .hs-arch-table[data-hs-arch-sortable] tbody tr');

export const browser = await launchFixtureBrowser({ headless: true });
export const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });
export const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));
page.on('console', message => { if (message.type() === 'error' && !/favicon|Failed to load resource/.test(message.text())) report.errors.push(message.text()); });

// Closes a part. ops/integration/archetypes.sh joins the reports.
export async function finish() {
	check(report.errors.length === 0, 'No page errors: ' + report.errors.join(' | '));
	await browser.close();
	const part = basename(process.argv[1], '.mjs');
	writeFileSync(`${out}/report-${part}.json`, JSON.stringify(report, null, 2));
	console.log(`archetypes ${part}: ${report.checks.length} checks PASS`);
}
