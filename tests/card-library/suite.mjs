// Shared by the browser parts of the card library suite: the fixture, the checks, one desktop context and the report.
// Every part is a process with a browser of its own, so history, storage and routes never leak from one to another.
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { basename } from 'node:path';
import assert from 'node:assert/strict';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { art, stubArt } from './support.mjs';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
export const fixture = JSON.parse(readFileSync('.artifacts/card-library/fixture.json', 'utf8'));
export const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const out = '.artifacts/card-library';
export const shots = `${out}/screenshots`;
mkdirSync(shots, { recursive: true });
mkdirSync(`${out}/html`, { recursive: true });
export const report = { errors: [], checks: [], html: {} };
export const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
export const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
export const local = url => url.replace(/^https?:\/\/[^/]+/, '');
// Picture filters are links: a class crest, a mana crystal, a rarity gem ('' is «all»).
export const pick = (p, key, value) => p.locator(value === '' ? `.hscl-icons--${key} a.hscl-icons__all` : `.hscl-icons--${key} a[href*="${key}=${value}"]`);

export const head = page => page.evaluate(() => ({
	marker: document.head.innerHTML.includes('<!-- IndexPilot fixture -->'),
	canonical: [...document.querySelectorAll('link[rel="canonical"]')].map(l => l.href),
	description: document.querySelector('meta[name="description"]')?.content || '',
	robots: [...document.querySelectorAll('meta[name="robots"]')].map(m => m.content).join(' '),
	ogTitle: [...document.querySelectorAll('meta[property="og:title"]')].map(m => m.content),
	ogUrl: [...document.querySelectorAll('meta[property="og:url"]')].map(m => m.content),
}));
export const save = async (page, name) => {
	const file = `${out}/html/${name}.html`;
	writeFileSync(file, await page.content());
	report.html[name] = { file, url: page.url() };
};

export const browser = await launchFixtureBrowser({ headless: true });
export const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await stubArt(context, base);
export const fetches = [];
export async function desktopPage({ grid = false } = {}) {
	const tab = await context.newPage();
	tab.on('pageerror', e => report.errors.push(e.message));
	if (grid) {
		tab.on('request', r => { if (r.resourceType() === 'fetch' && r.url().includes('/library/')) fetches.push(r.url()); });
		await tab.addInitScript(() => {
			window.hsclShift = 0;
			new PerformanceObserver(list => { for (const e of list.getEntries()) if (!e.hadRecentInput) window.hsclShift += e.value; }).observe({ type: 'layout-shift', buffered: true });
		});
	}
	return tab;
}
export const isSettled = page => page.waitForFunction(() => !document.documentElement.hasAttribute('data-hscl-busy') && !document.querySelector('#hs-card-library.hscl-loading, #hs-card-library .hscl-enter'));
export const isMarked = page => page.evaluate(() => window.hsclMarker === 1);
export const freshTitle = async url => { const other = await context.newPage(); await other.goto(url); const t = await other.title(); await other.close(); return t; };

export const warpPath = '/library/battlegrounds/timewarped-minions/';
export const warpCard = warpPath + 'timewarped-mount-136405/';
export async function addPinnedMenu(view) {
	await view.evaluate(() => {
		const menu = document.createElement('header');
		menu.className = 'hs-hdr';
		menu.style.cssText = 'position:fixed;inset:0 0 auto;height:96px;z-index:2000';
		document.body.append(menu);
	});
}

// Closes a part. ops/integration/card-library.sh joins the reports for the audit.
export async function finish() {
	check(art.requests > 0, 'Card art was requested from the art hosts');
	check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
	await browser.close();
	const part = basename(process.argv[1], '.mjs');
	writeFileSync(`${out}/report-${part}.json`, JSON.stringify(report, null, 2));
	console.log(`card-library ${part}: ${report.checks.length} checks passed`);
}
